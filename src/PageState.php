<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Browser\Protocol\Event;

/**
 * Everything one navigation produces, filled from CDP events: lifecycle, main
 * document status/headers, redirects, in-flight requests (network idle),
 * captured network and console entries, downloads. Bounded.
 */
final class PageState
{
    /** request body bytes kept by network capture (and asked of Chrome, Engine::networkParams()) */
    public const int MAX_POST_DATA = 65_536;

    public float $startedAt;
    public ?string $loaderId = null;
    public string $url = '';
    /** @var array<string, array<string, true>> lifecycle event names by loader id */
    public array $lifecycle = [];
    public bool $domContentFired = false;
    public bool $loadFired = false;
    public ?string $mainRequestId = null;
    /** @var array<string, mixed>|null main document response (CDP Network.Response) */
    public ?array $mainResponse = null;
    public ?string $mainError = null;
    /** @var list<array{url: string, status: int}> */
    public array $redirects = [];
    /** @var array<string, float> requestId => start (monotonic CDP seconds) */
    public array $inflight = [];
    public float $lastNetworkActivity;
    /** @var list<array<string, mixed>> */
    public array $network = [];
    /** @var list<array<string, mixed>> */
    public array $console = [];
    /** @var array<string, array{url: string, suggestedFilename: string, state: string, path: ?string}> */
    public array $downloads = [];
    public bool $crashed = false;
    /** @var array<string, array{url: string, method: string, type: string}> */
    private array $requests = [];

    public function __construct(
        public readonly string $mainFrameId,
        public readonly bool $captureNetwork = false,
        public readonly bool $captureConsole = false,
        public readonly int $maxEntries = 2000,
    ) {
        $this->startedAt = $this->lastNetworkActivity = microtime(true);
    }

    public function handle(Event $event): void
    {
        $p = $event->parameters;
        switch ($event->method) {
            case 'Page.lifecycleEvent':
                if (($p['frameId'] ?? null) === $this->mainFrameId && is_string($p['loaderId'] ?? null) && is_string($p['name'] ?? null)) {
                    if (!isset($this->lifecycle[$p['loaderId']]) && count($this->lifecycle) >= 16) {
                        array_shift($this->lifecycle);
                    }
                    $this->lifecycle[$p['loaderId']][$p['name']] = true;
                }
                break;
            case 'Page.domContentEventFired':
                $this->domContentFired = true;
                break;
            case 'Page.loadEventFired':
                $this->loadFired = true;
                break;
            case 'Page.frameNavigated':
                $frame = is_array($p['frame'] ?? null) ? $p['frame'] : [];
                if (($frame['id'] ?? null) === $this->mainFrameId && is_string($frame['url'] ?? null)) {
                    $this->url = $frame['url'];
                }
                break;
            case 'Page.navigatedWithinDocument':
                if (($p['frameId'] ?? null) === $this->mainFrameId && is_string($p['url'] ?? null)) {
                    $this->url = $p['url'];
                }
                break;
            case 'Network.requestWillBeSent':
                $this->requestWillBeSent($p);
                break;
            case 'Network.responseReceived':
                $this->responseReceived($p);
                break;
            case 'Network.loadingFinished':
                $this->finished($p, null);
                break;
            case 'Network.loadingFailed':
                $this->finished($p, is_string($p['errorText'] ?? null) ? $p['errorText'] : 'failed');
                break;
            case 'Runtime.consoleAPICalled':
                if ($this->captureConsole) {
                    $this->console(self::str($p['type'] ?? 'log'), self::consoleText($p['args'] ?? []), $p);
                }
                break;
            case 'Runtime.exceptionThrown':
                if ($this->captureConsole) {
                    $d = is_array($p['exceptionDetails'] ?? null) ? $p['exceptionDetails'] : [];
                    $exception = is_array($d['exception'] ?? null) ? $d['exception'] : [];
                    $text = is_string($exception['description'] ?? null) ? $exception['description'] : self::str($d['text'] ?? 'Uncaught error');
                    $this->console('pageerror', $text, ['url' => $d['url'] ?? null, 'line' => $d['lineNumber'] ?? null, 'column' => $d['columnNumber'] ?? null]);
                }
                break;
            case 'Log.entryAdded':
                if ($this->captureConsole && is_array($p['entry'] ?? null)) {
                    $e = $p['entry'];
                    $this->console(self::str($e['level'] ?? 'info'), self::str($e['text'] ?? ''), ['source' => $e['source'] ?? null, 'url' => $e['url'] ?? null]);
                }
                break;
            case 'Browser.downloadWillBegin':
                if (is_string($p['guid'] ?? null)) {
                    $this->downloads[$p['guid']] = ['url' => self::str($p['url'] ?? ''), 'suggestedFilename' => self::str($p['suggestedFilename'] ?? ''), 'state' => 'inProgress', 'path' => null];
                }
                break;
            case 'Browser.downloadProgress':
                if (is_string($p['guid'] ?? null) && isset($this->downloads[$p['guid']])) {
                    $this->downloads[$p['guid']]['state'] = self::str($p['state'] ?? 'inProgress');
                    if (is_string($p['filePath'] ?? null)) {
                        $this->downloads[$p['guid']]['path'] = $p['filePath'];
                    }
                }
                break;
            case 'Inspector.targetCrashed':
                $this->crashed = true;
                break;
        }
    }

    /** Whether the main document reached $event ('domcontentloaded' | 'load' | 'networkidle'). */
    public function reached(string $event, float $idleFor = 0.5): bool
    {
        $names = $this->loaderId !== null ? ($this->lifecycle[$this->loaderId] ?? []) : [];
        return match ($event) {
            'commit' => $this->loaderId !== null,
            'domcontentloaded' => isset($names['DOMContentLoaded']) || isset($names['load']) || $this->domContentFired || $this->loadFired,
            'load' => isset($names['load']) || $this->loadFired,
            'networkidle', 'networkidle0', 'networkidle2' => isset($names['networkIdle'])
                || (($this->loadFired || isset($names['load'])) && $this->inflight === [] && microtime(true) - $this->lastNetworkActivity >= $idleFor),
            default => isset($names['load']) || $this->loadFired,
        };
    }

    public function downloading(): bool
    {
        foreach ($this->downloads as $download) {
            if ($download['state'] === 'inProgress') {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, list<string>> lower-cased response headers of the main document */
    public function headers(): array
    {
        $out = [];
        $headers = is_array($this->mainResponse['headers'] ?? null) ? $this->mainResponse['headers'] : [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                continue;
            }
            foreach (explode("\n", (string) $value) as $line) {
                $out[strtolower($name)][] = $line;
            }
        }
        return $out;
    }

    public function status(): int
    {
        $status = $this->mainResponse['status'] ?? 0;
        return is_int($status) || is_float($status) ? (int) $status : 0;
    }

    /** @param array<string, mixed> $p */
    private function requestWillBeSent(array $p): void
    {
        $id = self::str($p['requestId'] ?? '');
        $request = is_array($p['request'] ?? null) ? $p['request'] : [];
        $url = self::str($request['url'] ?? '');
        $type = self::str($p['type'] ?? 'Other');
        $timestamp = is_numeric($p['timestamp'] ?? null) ? (float) $p['timestamp'] : 0.0;
        $this->lastNetworkActivity = microtime(true);
        if (($p['frameId'] ?? null) === $this->mainFrameId && $type === 'Document') {
            if (is_array($p['redirectResponse'] ?? null) && $id === $this->mainRequestId) {
                $this->redirects[] = ['url' => self::str($p['redirectResponse']['url'] ?? ''), 'status' => (int) (is_numeric($p['redirectResponse']['status'] ?? null) ? $p['redirectResponse']['status'] : 0)];
            }
            $this->mainRequestId = $id;
            $this->mainResponse = null;
            $this->mainError = null;
        }
        if (!isset($this->inflight[$id]) && count($this->inflight) < 10_000) {
            $this->inflight[$id] = $timestamp;
        }
        if (count($this->requests) < $this->maxEntries) {
            $this->requests[$id] = ['url' => $url, 'method' => self::str($request['method'] ?? 'GET'), 'type' => $type];
        }
        if ($this->captureNetwork) {
            $this->record([
                'event_type' => 'request',
                'url' => $url,
                'method' => self::str($request['method'] ?? 'GET'),
                'headers' => is_array($request['headers'] ?? null) ? $request['headers'] : [],
                'post_data' => is_string($request['postData'] ?? null) ? substr($request['postData'], 0, self::MAX_POST_DATA) : null,
                'resource_type' => strtolower($type),
                'is_navigation_request' => $type === 'Document',
                'request_id' => $id,
                'timestamp' => is_numeric($p['wallTime'] ?? null) ? (float) $p['wallTime'] : microtime(true),
            ]);
        }
    }

    /** @param array<string, mixed> $p */
    private function responseReceived(array $p): void
    {
        $id = self::str($p['requestId'] ?? '');
        $response = is_array($p['response'] ?? null) ? $p['response'] : [];
        $this->lastNetworkActivity = microtime(true);
        if ($id !== '' && $id === $this->mainRequestId) {
            $this->mainResponse = $response;
        }
        if ($this->captureNetwork) {
            $this->record([
                'event_type' => 'response',
                'url' => self::str($response['url'] ?? ''),
                'status' => $response['status'] ?? 0,
                'status_text' => self::str($response['statusText'] ?? ''),
                'headers' => is_array($response['headers'] ?? null) ? $response['headers'] : [],
                'mime_type' => self::str($response['mimeType'] ?? ''),
                'from_service_worker' => (bool) ($response['fromServiceWorker'] ?? false),
                'from_cache' => (bool) ($response['fromDiskCache'] ?? false),
                'remote_ip' => $response['remoteIPAddress'] ?? null,
                'protocol' => $response['protocol'] ?? null,
                'request_timing' => is_array($response['timing'] ?? null) ? $response['timing'] : null,
                'resource_type' => strtolower(self::str($p['type'] ?? 'other')),
                'request_id' => $id,
                'timestamp' => microtime(true),
            ]);
        }
    }

    /** @param array<string, mixed> $p */
    private function finished(array $p, ?string $error): void
    {
        $id = self::str($p['requestId'] ?? '');
        $timestamp = is_numeric($p['timestamp'] ?? null) ? (float) $p['timestamp'] : 0.0;
        $start = $this->inflight[$id] ?? null;
        unset($this->inflight[$id]);
        $this->lastNetworkActivity = microtime(true);
        $request = $this->requests[$id] ?? ['url' => '', 'method' => 'GET', 'type' => 'Other'];
        unset($this->requests[$id]);
        if ($error !== null && $id === $this->mainRequestId) {
            $this->mainError = $error;
        }
        if ($this->captureNetwork) {
            $duration = $start !== null && $start > 0 && $timestamp > 0 ? round(($timestamp - $start) * 1000, 3) : null;
            $this->record($error === null ? [
                'event_type' => 'request_finished',
                'url' => $request['url'],
                'encoded_data_length' => $p['encodedDataLength'] ?? null,
                'duration_ms' => $duration,
                'request_id' => $id,
                'timestamp' => microtime(true),
            ] : [
                'event_type' => 'request_failed',
                'url' => $request['url'],
                'method' => $request['method'],
                'resource_type' => strtolower($request['type']),
                'failure_text' => $error,
                'blocked_reason' => $p['blockedReason'] ?? null,
                'canceled' => (bool) ($p['canceled'] ?? false),
                'duration_ms' => $duration,
                'request_id' => $id,
                'timestamp' => microtime(true),
            ]);
        }
    }

    /** @param array<string, mixed> $entry */
    private function record(array $entry): void
    {
        if (count($this->network) < $this->maxEntries) {
            $this->network[] = $entry;
        }
    }

    /** @param array<array-key, mixed> $extra */
    private function console(string $type, string $text, array $extra): void
    {
        if (count($this->console) >= $this->maxEntries) {
            return;
        }
        $entry = ['type' => $type, 'text' => $text, 'timestamp' => microtime(true)];
        $trace = is_array($extra['stackTrace'] ?? null) && is_array($extra['stackTrace']['callFrames'] ?? null) ? $extra['stackTrace']['callFrames'] : [];
        if (is_array($trace[0] ?? null)) {
            $frame = $trace[0];
            $entry['location'] = ['url' => $frame['url'] ?? null, 'line' => $frame['lineNumber'] ?? null, 'column' => $frame['columnNumber'] ?? null];
        } elseif (isset($extra['url']) || isset($extra['source'])) {
            foreach (['url', 'line', 'column', 'source'] as $key) {
                if (isset($extra[$key])) {
                    $entry[$key] = $extra[$key];
                }
            }
        }
        $this->console[] = $entry;
    }

    private static function consoleText(mixed $args): string
    {
        $parts = [];
        foreach (is_array($args) ? $args : [] as $arg) {
            if (!is_array($arg)) {
                continue;
            }
            if (array_key_exists('value', $arg)) {
                $v = $arg['value'];
                $parts[] = is_string($v) ? $v : (string) json_encode($v);
            } elseif (is_string($arg['description'] ?? null)) {
                $parts[] = $arg['description'];
            } elseif (is_string($arg['type'] ?? null)) {
                $parts[] = $arg['type'];
            }
        }
        return implode(' ', $parts);
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
