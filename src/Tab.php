<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Browser\Protocol\Event;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Exception\JavaScriptError;
use Pam\Crawl\Browser\Exception\RenderTimeout;

/**
 * One browser tab (CDP target + flattened session). Its async helpers are
 * generators: they yield while waiting so the scheduler can drive other tabs.
 * A yielded float is "resume me after this many seconds" (0.0 = after the next I/O pump).
 */
final class Tab
{
    public int $uses = 0;
    public PageState $state;
    /** fingerprint of the per-tab configuration applied last (emulation, scripts...) */
    public ?string $configKey = null;
    /** @var list<string> Page.addScriptToEvaluateOnNewDocument identifiers */
    public array $scriptIds = [];
    public bool $interception = false;
    /** @var list<string> resource types failed by Fetch.requestPaused */
    public array $blocked = [];
    /** @var array{string, string}|null proxy credentials for Fetch.authRequired */
    public ?array $credentials = null;
    public ?string $sessionKey = null;
    public bool $closed = false;
    /** Target.setAutoAttach is on (processIframes): out-of-process iframes get their own sessions */
    public bool $autoAttach = false;
    /** @var array<string, string> out-of-process iframe target id (= frame id) => flattened CDP session id */
    public array $frames = [];

    public function __construct(
        public readonly Engine $engine,
        public readonly Client $client,
        public readonly string $targetId,
        public readonly string $sessionId,
        public readonly ?string $browserContextId = null,
    ) {
        $this->state = new PageState($targetId);
    }

    public function onEvent(Event $event): void
    {
        switch ($event->method) {
            case 'Fetch.requestPaused':
                $this->requestPaused($event->parameters);
                return;
            case 'Fetch.authRequired':
                $id = $event->parameters['requestId'] ?? null;
                if (is_string($id)) {
                    $answer = $this->credentials !== null
                        ? ['response' => 'ProvideCredentials', 'username' => $this->credentials[0], 'password' => $this->credentials[1]]
                        : ['response' => 'Default'];
                    $this->fire('Fetch.continueWithAuth', ['requestId' => $id, 'authChallengeResponse' => $answer]);
                }
                return;
            case 'Target.attachedToTarget':
                $info = is_array($event->parameters['targetInfo'] ?? null) ? $event->parameters['targetInfo'] : [];
                $child = $event->parameters['sessionId'] ?? null;
                if (($info['type'] ?? null) === 'iframe' && is_string($info['targetId'] ?? null) && is_string($child) && count($this->frames) < 256) {
                    $this->frames[$info['targetId']] = $child;
                }
                return;
            case 'Target.detachedFromTarget':
                $child = $event->parameters['sessionId'] ?? null;
                $target = $event->parameters['targetId'] ?? null;
                foreach ($this->frames as $frameId => $session) {
                    if ($session === $child || $frameId === $target) {
                        unset($this->frames[$frameId]);
                    }
                }
                return;
            case 'Page.javascriptDialogOpening':
                // like Playwright: dialogs never block the page
                $this->fire('Page.handleJavaScriptDialog', ['accept' => ($event->parameters['type'] ?? '') === 'beforeunload']);
                return;
        }
        $this->state->handle($event);
    }

    /**
     * @param array<string, mixed> $params
     * @param string|null $session another flattened session of this tab (an out-of-process iframe)
     * @return \Generator<int, float, mixed, array<string, mixed>>
     */
    public function call(string $method, array $params = [], float $timeout = 30.0, bool $browserLevel = false, ?string $session = null): \Generator
    {
        $id = $this->client->send($method, $params, $browserLevel ? null : ($session ?? $this->sessionId));
        $deadline = microtime(true) + $timeout;
        while (($result = $this->client->result($id)) === null) {
            if ($this->closed || $this->client->closed()) {
                $this->client->forget($id);
                throw new \Pam\Browser\Exception\ProtocolException('The tab was closed.');
            }
            if ($this->state->crashed) {
                $this->client->forget($id);
                throw new \Pam\Browser\Exception\ProtocolException('The tab crashed.');
            }
            if (microtime(true) > $deadline) {
                $this->client->forget($id);
                throw new RenderTimeout(sprintf('Timed out after %.1fs waiting for %s.', $timeout, $method));
            }
            yield 0.0;
        }

        return $result;
    }

    /** @param array<string, mixed> $params */
    public function fire(string $method, array $params = []): void
    {
        if (!$this->closed && !$this->client->closed()) {
            $this->client->send($method, $params, $this->sessionId, false);
        }
    }

    /**
     * Runtime.evaluate returning the JSON value. Promises are awaited.
     *
     * @return \Generator<int, float, mixed, mixed>
     */
    public function evaluate(string $expression, float $timeout = 30.0, bool $userGesture = false): \Generator
    {
        $result = yield from $this->call('Runtime.evaluate', [
            'expression' => $expression,
            'returnByValue' => true,
            'awaitPromise' => true,
            'userGesture' => $userGesture,
            'timeout' => (int) ($timeout * 1000),
        ], $timeout + 1.0);

        return self::value($result);
    }

    /** @param array<string, mixed> $result Runtime.evaluate / callFunctionOn result */
    public static function value(array $result): mixed
    {
        if (is_array($result['exceptionDetails'] ?? null)) {
            $d = $result['exceptionDetails'];
            $exception = is_array($d['exception'] ?? null) ? $d['exception'] : [];
            $message = is_string($exception['description'] ?? null) ? $exception['description'] : (is_string($d['text'] ?? null) ? $d['text'] : 'JavaScript error');
            throw new JavaScriptError($message);
        }
        $remote = is_array($result['result'] ?? null) ? $result['result'] : [];
        if (array_key_exists('value', $remote)) {
            return $remote['value'];
        }
        if (($remote['type'] ?? null) === 'number' && is_string($remote['unserializableValue'] ?? null)) {
            return $remote['unserializableValue'];
        }
        return null;
    }

    /** @param array<string, mixed> $p */
    private function requestPaused(array $p): void
    {
        $id = $p['requestId'] ?? null;
        if (!is_string($id)) {
            return;
        }
        $type = strtolower(is_string($p['resourceType'] ?? null) ? $p['resourceType'] : 'other');
        $type = match ($type) {
            'fetch' => 'xhr',
            'texttrack', 'eventsource', 'websocket', 'manifest', 'signedexchange', 'ping', 'cspviolationreport', 'preflight' => 'other',
            default => $type,
        };
        if ($type !== 'document' && in_array($type, $this->blocked, true)) {
            $this->fire('Fetch.failRequest', ['requestId' => $id, 'errorReason' => 'BlockedByClient']);
            return;
        }
        if ($this->engine->network !== null) {
            $this->engine->network->start($this, $p); // the URL guard decides; curl fetches
            return;
        }
        $this->fire('Fetch.continueRequest', ['requestId' => $id]);
    }
}
