<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Browser\Exception\CommandFailed;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Crawl\Browser\Exception\BrowserRenderException;
use Pam\Crawl\Browser\Exception\JavaScriptError;
use Pam\Crawl\Browser\Exception\RenderTimeout;
use Pam\Crawl\Browser\Exception\Unsupported;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Render\RenderOptions;

/**
 * Renders one request in one tab, following crawl4ai's _crawl_web order:
 * configure → navigate (wait_until) → body → images → full-page scan →
 * js_code_before_wait → simulate user → wait_for → virtual scroll → delay →
 * js_code → image dimensions → iframes → consent/overlays → HTML → PDF/MHTML/screenshot.
 *
 * run() is a generator driven by the Scheduler (yield = "waiting").
 */
final class RenderJob
{
    /** @var list<string> */
    private array $warnings = [];
    private float $start;
    /** @var array<string, float> phase => seconds since start */
    private array $marks = [];

    public function __construct(
        public readonly Tab $tab,
        public readonly Request $request,
        public readonly RenderOptions $options,
        public readonly BrowserConfig $config,
    ) {
        $this->start = microtime(true);
    }

    /** Hard deadline for the whole job (the scheduler enforces it). */
    public function deadline(): float
    {
        $o = $this->options;
        $budget = $o->pageTimeout + ($o->waitFor !== null ? $o->waitForTimeout : 0.0) + 30.0
            + ($o->virtualScroll !== null ? $o->virtualScroll->scrollCount * ($o->virtualScroll->waitAfterScroll + 1.0) : 0.0);
        return $this->start + $budget;
    }

    /** @return \Generator<int, float, mixed, Response> */
    public function run(): \Generator
    {
        $o = $this->options;
        $tab = $this->tab;
        $engine = $tab->engine;
        if (($o->screenshot && !$engine->supports('screenshot')) || ($o->pdf && !$engine->supports('pdf')) || ($o->mhtml && !$engine->supports('mhtml'))) {
            throw new Unsupported(sprintf('%s cannot produce screenshots/PDF/MHTML.', $engine->name()));
        }
        $tab->state = new PageState($tab->targetId, $o->captureNetwork, $o->captureConsole, self::intExtra($o, 'maxCaptureEntries', 2000));
        yield from $this->configure();

        $state = $tab->state;
        $error = null;
        $jsOnly = ($o->extra['jsOnly'] ?? false) === true && $tab->uses > 0;
        if ($tab->sessionKey !== null && $tab->uses > 0) {
            yield from $this->tryEvaluate('window.stop()', 2.0); // abort pending loads of the previous step
        }

        $this->mark('configured');
        // ---- navigation
        if (!$jsOnly) {
            $params = ['url' => $this->request->url];
            foreach ($this->request->headers as $name => $value) {
                if (strtolower($name) === 'referer') {
                    $params['referrer'] = $value;
                }
            }
            $nav = yield from $tab->call('Page.navigate', $params, $o->pageTimeout);
            $state->loaderId = is_string($nav['loaderId'] ?? null) ? $nav['loaderId'] : $state->loaderId;
            $navError = is_string($nav['errorText'] ?? null) && $nav['errorText'] !== '' ? $nav['errorText'] : null;
            if ($navError !== null) {
                if (str_contains($navError, 'ERR_ABORTED') && $engine->supports('downloads')) {
                    $download = yield from $this->awaitDownloads(3.0);
                    if ($download !== null) {
                        return $this->response('', null, [], $download);
                    }
                }
                return $this->response('', 'Navigation failed: '.$navError);
            }
            $deadline = $this->start + $o->pageTimeout;
            $waitUntil = strtolower($o->waitUntil);
            while (!$state->reached($waitUntil)) {
                if ($state->mainError !== null && !str_contains($state->mainError, 'ERR_ABORTED')) {
                    return $this->response('', 'Navigation failed: '.$state->mainError);
                }
                if (microtime(true) > $deadline) {
                    if (!$state->reached('domcontentloaded')) {
                        return $this->response('', sprintf('Navigation timeout after %.1fs (wait_until=%s)', $o->pageTimeout, $waitUntil));
                    }
                    $this->warnings[] = sprintf('wait_until=%s not reached after %.1fs; continuing', $waitUntil, $o->pageTimeout);
                    break;
                }
                yield 0.02;
            }
        }

        $this->mark('navigated');
        // ---- body visible (crawl4ai waits for body; ignored when it never shows)
        yield from $this->poll(Scripts::bodyReady(), min(3.0, $o->pageTimeout), 0.05);
        if (!$jsOnly && $o->waitFor === null && ($o->extra['settle'] ?? true) !== false) {
            yield from $this->settle(self::floatExtra($o, 'settleTimeout', 5.0), self::floatExtra($o, 'settleQuiet', 0.4));
        }

        if ($o->waitForImages) {
            if (!(yield from $this->poll(Scripts::imagesLoaded(), min(5.0, $o->pageTimeout), 0.1))) {
                $this->warnings[] = 'Some images failed to load within timeout';
            }
        }
        if ($o->scanFullPage) {
            yield from $this->scanFullPage();
        }
        $artifacts = [];
        if ($o->jsBeforeWait !== []) {
            $artifacts['jsBeforeWait'] = yield from $this->runScripts($o->jsBeforeWait);
        }
        if ($o->simulateUser) {
            yield from $this->simulateUser();
        }
        if ($o->waitFor !== null) {
            $failure = yield from $this->waitFor($o->waitFor, $o->waitForTimeout);
            if ($failure !== null) {
                $error = 'Wait condition failed: '.$failure;
            }
        }
        if ($o->virtualScroll !== null) {
            $artifacts['virtualScroll'] = yield from $this->virtualScroll();
        }
        if ($o->delayBeforeReturn > 0) {
            yield $o->delayBeforeReturn;
        }
        if ($o->js !== []) {
            $artifacts['js'] = yield from $this->runScripts($o->js);
        }
        yield from $this->tryEvaluate(Scripts::invoke('update_image_dimensions'), 2.0);
        if ($o->processIframes) {
            $artifacts['iframes'] = yield from $this->inlineIframes();
        }
        if ($o->removeConsentPopups) {
            yield from $this->tryEvaluate(Scripts::invoke('remove_consent_popups'), 10.0);
        }
        if ($o->removeOverlays) {
            yield from $this->tryEvaluate(Scripts::invoke('remove_overlay_elements'), 10.0);
        }

        $this->mark('ready');
        // ---- HTML
        $html = null;
        if ($o->flattenShadowDom) {
            $flat = yield from $this->tryEvaluate(Scripts::flattenShadowDom(), 15.0);
            $html = is_string($flat) && $flat !== '' ? $flat : null;
            if ($html === null) {
                $this->warnings[] = 'Shadow DOM flattening returned no content, falling back to the document HTML';
            }
        }
        if ($html === null) {
            $html = yield from $this->html();
        }

        $this->mark('html');
        $bodies = NetworkBodies::fromOptions($o);
        if ($bodies !== null) {
            yield from $this->networkBodies($bodies);
        }
        // ---- exports (pixels need the tab in front: one capture at a time per browser)
        if ($o->pdf || $o->screenshot) {
            yield from $this->acquireCapture();
        }
        try {
            yield from $this->exports($artifacts);
        } finally {
            if ($engine->capturing === $tab) {
                $engine->capturing = null;
            }
        }
        $file = null;
        if ($state->downloads !== []) {
            $file = yield from $this->awaitDownloads(self::floatExtra($o, 'downloadTimeout', 30.0));
        }

        return $this->response($html, $error, array_filter($artifacts, static fn (mixed $v): bool => $v !== null), $file);
    }

    private function mark(string $phase): void
    {
        $this->marks[$phase] = round(microtime(true) - $this->start, 4);
    }

    /**
     * Network.getResponseBody for the captured responses (bounded, at most 16 in flight).
     *
     * @return \Generator<int, float, mixed, void>
     */
    private function networkBodies(NetworkBodies $bodies): \Generator
    {
        $state = $this->tab->state;
        $budget = $bodies->totalBytes;
        $plan = $bodies->plan($state->network);
        $batch = [];
        foreach ($plan as $index => $item) {
            if ($item['skip'] !== null || $budget <= 0) {
                $state->network[$index]['body'] = null;
                $state->network[$index]['body_skipped'] = $item['skip'] ?? 'total_limit';
                continue;
            }
            $batch[$index] = $item['id'];
            if (count($batch) >= 16) {
                $budget = yield from $this->fetchBodies($bodies, $batch, $budget);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->fetchBodies($bodies, $batch, $budget);
        }
    }

    /**
     * @param array<int, string> $batch network index => request id
     * @return \Generator<int, float, mixed, int> remaining total budget
     */
    private function fetchBodies(NetworkBodies $bodies, array $batch, int $budget): \Generator
    {
        $tab = $this->tab;
        $state = $tab->state;
        $ids = [];
        foreach ($batch as $index => $requestId) {
            $ids[$index] = $tab->client->send('Network.getResponseBody', ['requestId' => $requestId], $tab->sessionId);
        }
        $results = [];
        $deadline = microtime(true) + 15.0;
        while ($ids !== []) {
            foreach ($ids as $index => $id) {
                try {
                    $result = $tab->client->result($id);
                } catch (CommandFailed $e) {
                    $results[$index] = $e->protocolMessage;
                    unset($ids[$index]);
                    continue;
                }
                if ($result !== null) {
                    $results[$index] = $result;
                    unset($ids[$index]);
                }
            }
            if ($ids === []) {
                break;
            }
            if (microtime(true) > $deadline || $tab->closed || $tab->client->closed()) {
                foreach ($ids as $index => $id) {
                    $tab->client->forget($id);
                    $results[$index] = 'timeout';
                }
                break;
            }
            yield 0.0;
        }
        ksort($results);
        foreach ($results as $index => $result) {
            if (is_string($result)) {
                $state->network[$index]['body'] = null;
                $state->network[$index]['body_error'] = $result;
            } elseif ($budget <= 0) {
                $state->network[$index]['body'] = null;
                $state->network[$index]['body_skipped'] = 'total_limit';
            } else {
                $budget -= $bodies->attach($state->network[$index], $result, $budget);
            }
        }
        return $budget;
    }

    /** @return \Generator<int, float, mixed, void> */
    private function acquireCapture(): \Generator
    {
        $engine = $this->tab->engine;
        while ($engine->capturing !== null && $engine->capturing !== $this->tab && !$engine->capturing->closed) {
            yield 0.02;
        }
        $engine->capturing = $this->tab;
        try {
            yield from $this->tab->call('Target.activateTarget', ['targetId' => $this->tab->targetId], 5.0, true);
        } catch (CommandFailed) {
            // not every CDP server knows it
        }
    }

    /**
     * PDF, MHTML and screenshot artifacts.
     *
     * @param array<string, mixed> $artifacts
     * @return \Generator<int, float, mixed, void>
     */
    private function exports(array &$artifacts): \Generator
    {
        $o = $this->options;
        $tab = $this->tab;
        // an artifact over the CDP message limit is left out with a warning; the page still renders
        if ($o->pdf) {
            try {
                $pdf = yield from $tab->call('Page.printToPDF', ['printBackground' => true, 'preferCSSPageSize' => true], 60.0);
                $artifacts['pdf'] = base64_decode(is_string($pdf['data'] ?? null) ? $pdf['data'] : '', true) ?: null;
            } catch (MessageTooLarge $e) {
                $this->warnings[] = 'PDF not captured: '.$e->getMessage();
            }
        }
        if ($o->mhtml) {
            try {
                $mhtml = yield from $tab->call('Page.captureSnapshot', ['format' => 'mhtml'], 60.0);
                $artifacts['mhtml'] = is_string($mhtml['data'] ?? null) ? $mhtml['data'] : null;
            } catch (MessageTooLarge $e) {
                $this->warnings[] = 'MHTML not captured: '.$e->getMessage();
            }
        }
        if ($o->screenshot) {
            $wait = $o->extra['screenshotWait'] ?? null;
            if (is_numeric($wait) && (float) $wait > 0) {
                yield (float) $wait;
            }
            try {
                $chunks = yield from $this->screenshot();
            } catch (MessageTooLarge $e) {
                $this->warnings[] = 'Screenshot not captured: '.$e->getMessage();
                $chunks = [];
            }
            $stitched = count($chunks) > 1 ? ScreenshotStitcher::stitch($chunks) : ($chunks[0] ?? null);
            $artifacts['screenshot'] = $stitched ?? ($chunks[0] ?? null);
            if (count($chunks) > 1 && $stitched === null) {
                $artifacts['screenshots'] = $chunks;
                $this->warnings[] = 'Tall page captured in chunks (install ext-gd to stitch them): see artifacts["screenshots"]';
            }
        }
    }

    /**
     * Wait until client-side rendering settles: no network activity and no DOM
     * mutation for $quiet seconds (capped by $timeout). Catches SPAs that render
     * after DOMContentLoaded without a wait_for. extra['settle'] = false disables it.
     *
     * @return \Generator<int, float, mixed, void>
     */
    private function settle(float $timeout, float $quiet): \Generator
    {
        $state = $this->tab->state;
        $deadline = microtime(true) + max(0.0, $timeout);
        while (microtime(true) < $deadline) {
            $domQuiet = yield from $this->tryEvaluate(Scripts::domQuietFor(), 2.0);
            $idle = microtime(true) - $state->lastNetworkActivity;
            if ($state->inflight === [] && $idle >= $quiet && (is_int($domQuiet) || is_float($domQuiet)) && $domQuiet >= $quiet * 1000) {
                return;
            }
            yield 0.05;
        }
        $this->warnings[] = sprintf('Page did not settle within %.1fs', $timeout);
    }

    /** @return \Generator<int, float, mixed, void> */
    private function configure(): \Generator
    {
        $o = $this->options;
        $tab = $this->tab;
        $engine = $tab->engine;
        $commands = CommandPlan::tabCommands($o, $engine->network !== null);
        $scripts = CommandPlan::initScripts($o);
        $key = CommandPlan::key($commands, $scripts);
        $pending = [];
        if ($tab->configKey !== $key) {
            foreach ($tab->scriptIds as $id) {
                $tab->fire('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $id]);
            }
            $tab->scriptIds = [];
            if ($tab->interception && !in_array('Fetch.enable', array_column($commands, 0), true)) {
                $tab->fire('Fetch.disable');
                $tab->interception = false;
            }
            foreach ($commands as [$method, $params, $browserLevel]) {
                $pending[$method] = $browserLevel
                    ? $tab->client->send($method, $params)
                    : $tab->client->send($method, $params, $tab->sessionId);
            }
            $scriptCalls = [];
            foreach ($scripts as $source) {
                $scriptCalls[] = $tab->client->send('Page.addScriptToEvaluateOnNewDocument', ['source' => $source], $tab->sessionId);
            }
            $tab->blocked = CommandPlan::blockedTypes($o);
            $tab->credentials = CommandPlan::credentials($o);
            $tab->interception = isset($pending['Fetch.enable']);
            $tab->configKey = $key;
            foreach ($scriptCalls as $id) {
                $result = yield from $this->await($id, 'Page.addScriptToEvaluateOnNewDocument');
                if (is_string($result['identifier'] ?? null)) {
                    $tab->scriptIds[] = $result['identifier'];
                }
            }
        }
        foreach (CommandPlan::requestCommands($o, $this->request, $engine->defaultUserAgent(), $engine->supports('permissions')) as [$method, $params, $browserLevel]) {
            $pending[$method.'#r'] = $browserLevel
                ? $tab->client->send($method, $params)
                : $tab->client->send($method, $params, $tab->sessionId);
        }
        foreach ($pending as $method => $id) {
            yield from $this->await($id, $method);
        }
        if ($tab->autoAttach !== $o->processIframes) {
            // out-of-process (cross-site) iframes get flattened sessions of their own (processIframes)
            $tab->autoAttach = $o->processIframes;
            if (!$o->processIframes) {
                $tab->frames = [];
            }
            try {
                yield from $tab->call('Target.setAutoAttach', [
                    'autoAttach' => $o->processIframes,
                    'waitForDebuggerOnStart' => false,
                    'flatten' => true,
                    'filter' => [['type' => 'iframe', 'exclude' => false], ['exclude' => true]],
                ], 10.0);
            } catch (CommandFailed) {
                // CDP servers without auto-attach: only same-origin iframes are inlined
            }
        }
    }

    /**
     * crawl4ai process_iframes: same-origin iframes in page JS, then cross-origin ones through
     * CDP: out-of-process frames in their own session, in-process ones in an isolated world;
     * each <iframe> (DOM.getFrameOwner) is replaced by a div with the frame's body HTML.
     *
     * @return \Generator<int, float, mixed, mixed>
     */
    private function inlineIframes(): \Generator
    {
        $tab = $this->tab;
        $same = yield from $this->tryEvaluate(Scripts::inlineIframes(), 10.0);
        $stats = is_array($same) ? $same : ['inlined' => 0, 'skipped' => 0];
        $frameIds = array_keys($tab->frames);
        try {
            $tree = yield from $tab->call('Page.getFrameTree', [], 10.0);
            $root = is_array($tree['frameTree'] ?? null) ? $tree['frameTree'] : [];
            foreach (is_array($root['childFrames'] ?? null) ? $root['childFrames'] : [] as $child) {
                $id = is_array($child) && is_array($child['frame'] ?? null) ? ($child['frame']['id'] ?? null) : null;
                if (is_string($id) && !in_array($id, $frameIds, true)) {
                    $frameIds[] = $id;
                }
            }
        } catch (CommandFailed) {
            // no frame tree: out-of-process frames only
        }
        $cross = 0;
        foreach (array_slice($frameIds, 0, 64) as $frameId) {
            try {
                $owner = yield from $tab->call('DOM.getFrameOwner', ['frameId' => $frameId], 5.0);
                $backend = $owner['backendNodeId'] ?? null;
                if (!is_int($backend)) {
                    continue; // nested deeper than the top document
                }
                $session = $tab->frames[$frameId] ?? null;
                $params = ['expression' => Scripts::frameContent(), 'returnByValue' => true, 'awaitPromise' => true, 'timeout' => 10_000];
                if ($session === null) {
                    $world = yield from $tab->call('Page.createIsolatedWorld', ['frameId' => $frameId, 'worldName' => 'pam-crawl-iframe'], 5.0);
                    $context = $world['executionContextId'] ?? null;
                    if (!is_int($context)) {
                        continue;
                    }
                    $params['contextId'] = $context;
                }
                $content = Tab::value(yield from $tab->call('Runtime.evaluate', $params, 11.0, false, $session));
                if (!is_array($content) || !is_string($content['html'] ?? null)) {
                    continue;
                }
                $node = yield from $tab->call('DOM.resolveNode', ['backendNodeId' => $backend], 5.0);
                $objectId = is_array($node['object'] ?? null) ? ($node['object']['objectId'] ?? null) : null;
                if (!is_string($objectId)) {
                    continue;
                }
                $html = strlen($content['html']) > 5 * 1024 * 1024 ? mb_strcut($content['html'], 0, 5 * 1024 * 1024, 'UTF-8') : $content['html'];
                $replaced = yield from $tab->call('Runtime.callFunctionOn', [
                    'objectId' => $objectId,
                    'functionDeclaration' => Scripts::replaceFrameOwner(),
                    'arguments' => [['value' => $html], ['value' => is_string($content['url'] ?? null) ? $content['url'] : '']],
                    'returnByValue' => true,
                ], 5.0);
                $tab->fire('Runtime.releaseObject', ['objectId' => $objectId]);
                if (Tab::value($replaced) === true) {
                    $cross++;
                }
            } catch (CommandFailed | JavaScriptError $e) {
                $this->warnings[] = 'Cross-origin iframe not inlined: '.self::firstLine($e->getMessage());
            }
        }
        $inlined = is_int($stats['inlined'] ?? null) ? $stats['inlined'] : 0;
        $skipped = is_int($stats['skipped'] ?? null) ? $stats['skipped'] : 0;

        return ['inlined' => $inlined + $cross, 'skipped' => max(0, $skipped - $cross), 'crossOrigin' => $cross];
    }

    /**
     * Await an async command; failures of optional settings become warnings.
     *
     * @return \Generator<int, float, mixed, array<string, mixed>>
     */
    private function await(int $id, string $method): \Generator
    {
        $client = $this->tab->client;
        $deadline = microtime(true) + 10.0;
        while (true) {
            try {
                $result = $client->result($id);
            } catch (CommandFailed $e) {
                if (str_starts_with($method, 'Fetch.enable')) {
                    throw $e; // blocking/auth would silently not work
                }
                $this->warnings[] = $method.': '.$e->protocolMessage;
                return [];
            }
            if ($result !== null) {
                return $result;
            }
            if (microtime(true) > $deadline) {
                $client->forget($id);
                throw new RenderTimeout('Timed out configuring the tab ('.$method.').');
            }
            yield 0.0;
        }
    }

    /**
     * Poll a boolean expression until true or timeout.
     *
     * @return \Generator<int, float, mixed, bool>
     */
    private function poll(string $expression, float $timeout, float $interval): \Generator
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $value = yield from $this->tryEvaluate($expression, max(1.0, $timeout));
            if ($value === true) {
                return true;
            }
            if (microtime(true) + $interval > $deadline) {
                return false;
            }
            yield $interval;
        }
    }

    /**
     * Evaluate, turning page-side errors into warnings (null result).
     *
     * @return \Generator<int, float, mixed, mixed>
     */
    private function tryEvaluate(string $expression, float $timeout): \Generator
    {
        try {
            return yield from $this->tab->evaluate($expression, $timeout);
        } catch (JavaScriptError $e) {
            $this->warnings[] = 'Script error: '.self::firstLine($e->getMessage());
            return null;
        } catch (CommandFailed $e) {
            if (str_contains($e->protocolMessage, 'context') || str_contains($e->protocolMessage, 'navigat')) {
                $this->warnings[] = 'Script interrupted by a navigation';
                return null;
            }
            throw $e;
        }
    }

    /**
     * crawl4ai robust_execute_user_script: run each script as an async function
     * body; a navigation it triggers is awaited; results in order.
     *
     * @param list<string> $scripts
     * @return \Generator<int, float, mixed, list<mixed>>
     */
    private function runScripts(array $scripts): \Generator
    {
        $results = [];
        foreach ($scripts as $script) {
            $loader = $this->tab->state->loaderId;
            try {
                $value = yield from $this->tab->evaluate(Scripts::userScript($script), max(5.0, $this->options->pageTimeout), true);
                $results[] = $value;
            } catch (JavaScriptError $e) {
                $results[] = ['success' => false, 'error' => self::firstLine($e->getMessage())];
            } catch (CommandFailed $e) {
                if (!str_contains($e->protocolMessage, 'context') && !str_contains($e->protocolMessage, 'navigat')) {
                    throw $e;
                }
                $results[] = ['success' => true, 'info' => 'Navigation triggered, ignoring context destroyed error'];
            }
            // a script may have navigated: wait for the new document
            yield 0.05;
            $state = $this->tab->state;
            if ($state->mainRequestId !== null && $state->loaderId !== $loader) {
                $state->loaderId = $state->mainRequestId;
            }
            yield from $this->poll("document.readyState !== 'loading'", 5.0, 0.05);
        }
        return $results;
    }

    /**
     * crawl4ai smart_wait: css:, js:, function, or a bare selector (falls back to JS when not a valid selector).
     *
     * @return \Generator<int, float, mixed, ?string> null on success, else the failure reason
     */
    private function waitFor(string $condition, float $timeout): \Generator
    {
        [$kind, $value] = Scripts::waitKind($condition);
        $deadline = microtime(true) + $timeout;
        $expression = $kind === 'js' ? Scripts::jsCondition($value) : Scripts::cssCondition($value);
        while (true) {
            $result = yield from $this->tryEvaluate($expression, max(1.0, $timeout));
            if (is_array($result)) {
                if (($result['ok'] ?? false) === true) {
                    return null;
                }
                if (($result['invalid'] ?? false) === true) {
                    if ($kind === 'css') {
                        return sprintf("Invalid CSS selector: '%s'", $value);
                    }
                    // bare condition that is not a selector: try it as a JS function body
                    $kind = 'js';
                    $expression = Scripts::jsCondition('() => {'.$value.'}');
                    continue;
                }
                if (isset($result['error']) && $kind === 'js') {
                    return 'Error evaluating condition: '.(is_string($result['error']) ? $result['error'] : 'error');
                }
            }
            if (microtime(true) > $deadline) {
                return sprintf("Timeout after %dms waiting for %s '%s'", (int) ($timeout * 1000), $kind === 'js' ? 'condition' : 'selector', $value);
            }
            yield 0.1;
        }
    }

    /**
     * crawl4ai _handle_full_page_scan: scroll by viewport heights (lazy content), then back to the top.
     *
     * @return \Generator<int, float, mixed, void>
     */
    private function scanFullPage(): \Generator
    {
        $o = $this->options;
        $maxSteps = $o->maxScrollSteps ?? 10;
        $deadline = microtime(true) + $o->pageTimeout;
        $viewport = max(100, $o->viewport[1]);
        $position = $viewport;
        yield from $this->tryEvaluate(Scripts::scrollTo($position), 5.0);
        yield $o->scrollDelay;
        $total = self::height(yield from $this->tryEvaluate(Scripts::dimensions(), 5.0));
        $steps = 0;
        while ($position < $total && $steps < $maxSteps && microtime(true) < $deadline) {
            $position = min($position + $viewport, $total);
            yield from $this->tryEvaluate(Scripts::scrollTo($position), 5.0);
            yield $o->scrollDelay;
            $steps++;
            $total = max($total, self::height(yield from $this->tryEvaluate(Scripts::dimensions(), 5.0)));
        }
        if (microtime(true) >= $deadline) {
            $this->warnings[] = 'Full page scan timed out, continuing with partial scroll';
        }
        yield from $this->tryEvaluate(Scripts::scrollTo(0), 5.0);
    }

    /** @return \Generator<int, float, mixed, void> */
    private function simulateUser(): \Generator
    {
        $tab = $this->tab;
        foreach ([[mt_rand(100, 300), mt_rand(150, 300)], [mt_rand(300, 600), mt_rand(200, 400)]] as [$x, $y]) {
            yield from $this->optional('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $x, 'y' => $y]);
        }
        yield from $this->optional('Input.dispatchMouseEvent', ['type' => 'mouseWheel', 'x' => 300, 'y' => 300, 'deltaX' => 0, 'deltaY' => mt_rand(200, 400)]);
        yield 0.05;
        unset($tab);
    }

    /**
     * @param array<string, mixed> $params
     * @return \Generator<int, float, mixed, void>
     */
    private function optional(string $method, array $params): \Generator
    {
        try {
            yield from $this->tab->call($method, $params, 5.0);
        } catch (CommandFailed $e) {
            $this->warnings[] = $method.': '.$e->protocolMessage;
        }
    }

    /**
     * crawl4ai _handle_virtual_scroll, driven step by step from PHP.
     *
     * @return \Generator<int, float, mixed, array<string, mixed>>
     */
    private function virtualScroll(): \Generator
    {
        $vs = $this->options->virtualScroll;
        if ($vs === null) {
            return [];
        }
        $state = yield from $this->tryEvaluate(Scripts::virtualScrollState($vs->container), 10.0);
        if (!is_array($state)) {
            $this->warnings[] = 'Virtual scroll container not found: '.$vs->container;
            return ['success' => false];
        }
        $amount = match (true) {
            is_numeric($vs->scrollBy) => (int) $vs->scrollBy,
            $vs->scrollBy === 'page_height' => self::int($state['viewport'] ?? 0),
            default => self::int($state['offset'] ?? 0),
        };
        $amount = max(1, $amount);
        $merger = new VirtualScrollMerger();
        $previous = is_string($state['html'] ?? null) ? $state['html'] : '';
        $current = $previous;
        $steps = 0;
        for ($i = 0; $i < $vs->scrollCount; $i++) {
            yield from $this->tryEvaluate(Scripts::virtualScrollBy($vs->container, $amount), 5.0);
            yield max(0.0, $vs->waitAfterScroll);
            $state = yield from $this->tryEvaluate(Scripts::virtualScrollState($vs->container), 10.0);
            if (!is_array($state)) {
                break;
            }
            $current = is_string($state['html'] ?? null) ? $state['html'] : '';
            $merger->step($previous, $current);
            $previous = $current;
            $steps++;
            if (self::int($state['top'] ?? 0) + self::int($state['client'] ?? 0) >= self::int($state['height'] ?? 0) - 10) {
                break; // reached the end
            }
        }
        $merged = $merger->finish($current);
        if ($merger->replaced()) {
            yield from $this->tryEvaluate(Scripts::setInnerHtml($vs->container, $merged['html']), 10.0);
        }
        return ['success' => true, 'steps' => $steps, 'replaced' => $merger->replaced(), 'chunksCount' => $merged['chunks'], 'uniqueCount' => $merged['unique']];
    }

    /** @return \Generator<int, float, mixed, string> */
    private function html(): \Generator
    {
        try {
            $html = yield from $this->tab->evaluate(Scripts::html(), 30.0);
            if (is_string($html) && $html !== '') {
                return $html;
            }
        } catch (JavaScriptError) {
            // fall back to the DOM domain
        }
        $doc = yield from $this->tab->call('DOM.getDocument', ['depth' => 0], 30.0);
        $root = is_array($doc['root'] ?? null) ? $doc['root'] : [];
        $outer = yield from $this->tab->call('DOM.getOuterHTML', ['nodeId' => $root['nodeId'] ?? 0], 30.0);
        return is_string($outer['outerHTML'] ?? null) ? $outer['outerHTML'] : '';
    }

    /**
     * PNG chunks: one for normal pages, several for pages taller than the
     * screenshot height threshold (crawl4ai screenshot_height_threshold).
     *
     * @return \Generator<int, float, mixed, list<string>>
     */
    private function screenshot(): \Generator
    {
        $o = $this->options;
        if (!$o->fullPageScreenshot) {
            return [self::png(yield from $this->tab->call('Page.captureScreenshot', ['format' => 'png'], 60.0))];
        }
        $dims = yield from $this->tryEvaluate(Scripts::dimensions(), 10.0);
        $width = max(1, is_array($dims) ? self::int($dims['width'] ?? 0) : $o->viewport[0]);
        $height = max(1, self::height($dims));
        $threshold = max(500, $this->config->screenshotHeightThreshold);
        $chunks = [];
        for ($y = 0; $y < $height; $y += $threshold) {
            $clip = ['x' => 0, 'y' => $y, 'width' => $width, 'height' => min($threshold, $height - $y), 'scale' => 1];
            $chunks[] = self::png(yield from $this->tab->call('Page.captureScreenshot', [
                'format' => 'png',
                'captureBeyondViewport' => true,
                'clip' => $clip,
            ], 60.0));
            if (count($chunks) >= 50) {
                $this->warnings[] = 'Screenshot truncated at 50 chunks';
                break;
            }
        }
        return array_values(array_filter($chunks, static fn (string $c): bool => $c !== ''));
    }

    /** @return \Generator<int, float, mixed, ?string> path of the first finished download */
    private function awaitDownloads(float $timeout): \Generator
    {
        $state = $this->tab->state;
        $deadline = microtime(true) + $timeout;
        while (($state->downloads === [] || $state->downloading()) && microtime(true) < $deadline) {
            yield 0.1;
        }
        foreach ($state->downloads as $guid => $download) {
            if ($download['state'] === 'completed') {
                if ($download['path'] !== null) {
                    return $download['path'];
                }
                $dir = $this->config->downloadsPath;
                if ($dir !== null) {
                    foreach ([$download['suggestedFilename'], $guid] as $name) {
                        if ($name !== '' && is_file($dir.'/'.$name)) {
                            return $dir.'/'.$name;
                        }
                    }
                }
            }
        }
        return null;
    }

    /** @param array<string, mixed> $artifacts */
    private function response(string $html, ?string $error, array $artifacts = [], ?string $file = null): Response
    {
        $state = $this->tab->state;
        $engine = $this->tab->engine;
        $main = $state->mainResponse ?? [];
        $status = $state->status();
        if ($status === 0 && $error === null && $html !== '') {
            $status = 200; // engines that do not report the document response
        }
        $headers = $state->headers();
        $original = $headers['content-type'][0] ?? null;
        unset($headers['content-length'], $headers['content-encoding'], $headers['transfer-encoding']);
        if ($html !== '') {
            $headers['content-type'] = ['text/html; charset=utf-8']; // the body is the serialized DOM
        }
        $timing = is_array($main['timing'] ?? null) ? $main['timing'] : [];
        $ttfb = is_numeric($timing['receiveHeadersEnd'] ?? null) ? max(0.0, (float) $timing['receiveHeadersEnd'] / 1000) : 0.0;
        $artifacts = ['renderer' => $engine->name()] + $artifacts;
        if ($this->options->captureNetwork) {
            $artifacts['network'] = $state->network;
        }
        if ($this->options->captureConsole) {
            $artifacts['console'] = $state->console;
        }
        if ($state->redirects !== []) {
            $artifacts['redirects'] = $state->redirects;
        }
        if ($state->downloads !== []) {
            $artifacts['downloads'] = array_values(array_filter(array_column($state->downloads, 'path')));
        }
        if ($original !== null && !str_contains(strtolower($original), 'html')) {
            $artifacts['contentType'] = $original;
        }
        if ($this->tab->sessionKey !== null) {
            $artifacts['sessionId'] = $this->tab->sessionKey;
        }
        if ($this->warnings !== []) {
            $artifacts['warnings'] = $this->warnings;
        }
        $artifacts['timing'] = $this->marks + ['total' => round(microtime(true) - $this->start, 4)];
        $protocol = is_string($main['protocol'] ?? null) ? strtolower($main['protocol']) : '';

        return new Response(
            $this->request,
            $state->url !== '' && $state->url !== 'about:blank' ? $state->url : $this->request->url,
            $status,
            $headers,
            $html,
            microtime(true) - $this->start,
            $error,
            false,
            match (true) {
                $protocol === 'h2' => '2',
                $protocol === 'h3' || str_starts_with($protocol, 'h3') => '3',
                str_starts_with($protocol, 'http/') => substr($protocol, 5),
                default => '',
            },
            is_string($main['remoteIPAddress'] ?? null) ? $main['remoteIPAddress'] : '',
            $ttfb,
            $file,
            null,
            $artifacts,
        );
    }

    /** @param array<string, mixed> $result */
    private static function png(array $result): string
    {
        $data = is_string($result['data'] ?? null) ? base64_decode($result['data'], true) : false;
        if (!is_string($data) || !str_starts_with($data, "\x89PNG")) {
            throw new BrowserRenderException('The browser returned no PNG screenshot.');
        }
        return $data;
    }

    private static function height(mixed $dims): int
    {
        return is_array($dims) ? self::int($dims['height'] ?? 0) : 0;
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    private static function intExtra(RenderOptions $o, string $key, int $default): int
    {
        return is_int($o->extra[$key] ?? null) ? $o->extra[$key] : $default;
    }

    private static function floatExtra(RenderOptions $o, string $key, float $default): float
    {
        return is_numeric($o->extra[$key] ?? null) ? (float) $o->extra[$key] : $default;
    }

    private static function firstLine(string $message): string
    {
        return strtok($message, "\n") ?: $message;
    }
}
