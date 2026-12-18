<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

/**
 * The network of an engine launched with a URL guard (BrowserConfig::$urlGuard).
 *
 * Chrome resolves and connects nothing itself (`--host-resolver-rules="MAP * ~NOTFOUND"`,
 * which also stops WebSockets, IP literals included). Every request a page makes is paused
 * by Fetch and handed to start(): the URL goes through the guard, then curl fetches it with
 * the guard's curl options (pam-crawl's UrlGuard re-checks the connected peer address in
 * CURLOPT_PREREQFUNCTION) and the answer is fulfilled. When the guard returns curl options for
 * the URL (pam-crawl 0.1.5+: UrlGuard::pin() resolves the host, checks every address and returns
 * CURLOPT_RESOLVE), they apply to that transfer last, so curl connects only to the address the
 * guard checked. A refused URL fails with AccessDenied,
 * a transfer error with Failed. Redirects are not followed here: the 3xx goes to Chrome,
 * which requests the next URL through Fetch, and so through the guard, again.
 *
 * Transfers run concurrently on one curl multi handle that the engine drives from pump(),
 * within bounds a page cannot raise: 32 transfers, 512 waiting requests, 16 MiB per request
 * or response body and 64 MiB of request and response bodies in memory at once, waiting
 * requests included (a request over a bound fails with Aborted). Chrome sends a request body
 * inside Fetch.requestPaused (twice: postData and postDataEntries), so a waiting request keeps
 * only the parsed request, never the event.
 */
final class GuardedNetwork
{
    /** per request or response body: a fulfilled body travels base64-encoded inside one CDP message */
    public const int MAX_BODY_BYTES = 16 * 1024 * 1024;
    /** request and response bodies of all transfers, waiting ones included: a page cannot make PHP hold more */
    public const int MAX_BUFFERED_BYTES = 64 * 1024 * 1024;
    public const int MAX_TRANSFERS = 32;
    /** paused requests waiting for a transfer; more fail at once */
    public const int MAX_WAITING = 512;

    /** request headers curl writes itself (or that describe the hop, not the request) */
    private const array DROPPED_REQUEST_HEADERS = [
        'host', 'content-length', 'connection', 'keep-alive', 'proxy-connection', 'proxy-authorization',
        'transfer-encoding', 'te', 'trailer', 'upgrade', 'accept-encoding', 'expect',
    ];
    /** response headers that no longer describe the body curl decoded */
    private const array DROPPED_RESPONSE_HEADERS = [
        'content-encoding', 'content-length', 'transfer-encoding', 'connection', 'keep-alive', 'trailer',
    ];

    private ?\CurlMultiHandle $multi = null;
    /** @var array<int, array{tab: Tab, requestId: string, handle: \CurlHandle, head: list<string>, body: string, sent: int, overflow: bool}> */
    private array $transfers = [];
    /** @var list<array{Tab, string, array{url: string, method: string, headers: list<string>, body: ?string}, array<int, mixed>}> paused requests waiting for a free transfer, with the guard's options */
    private array $waiting = [];
    /** body bytes held: request bodies of waiting and running transfers, response bodies received so far */
    private int $buffered = 0;

    /**
     * @param \Closure(string): mixed $check throws \InvalidArgumentException for a URL the page may
     *        not fetch; an array it returns holds curl options for that transfer, applied last
     * @param array<int, mixed> $curlOptions applied last to every transfer
     */
    public function __construct(
        private readonly \Closure $check,
        private readonly array $curlOptions = [],
        private readonly bool $verifyTls = true,
        private readonly ?string $proxy = null,
        private readonly float $timeout = 30.0,
        private readonly int $maxBodyBytes = self::MAX_BODY_BYTES,
        private readonly int $maxBufferedBytes = self::MAX_BUFFERED_BYTES,
    ) {
    }

    /**
     * Fetch.requestPaused of $tab: fetch the request, or fail it when the guard refuses it.
     *
     * @param array<string, mixed> $paused
     */
    public function start(Tab $tab, array $paused): void
    {
        $requestId = $paused['requestId'] ?? null;
        if (!is_string($requestId)) {
            return;
        }
        $request = self::request($paused);
        $pin = $request === null ? null : $this->guard($request['url']);
        if ($request === null || $pin === null) {
            $tab->fire('Fetch.failRequest', ['requestId' => $requestId, 'errorReason' => 'AccessDenied']);
            return;
        }
        $size = strlen($request['body'] ?? '');
        $saturated = count($this->transfers) >= self::MAX_TRANSFERS;
        if ($size > $this->maxBodyBytes || $this->buffered + $size > $this->maxBufferedBytes
            || ($saturated && count($this->waiting) >= self::MAX_WAITING)) {
            $tab->fire('Fetch.failRequest', ['requestId' => $requestId, 'errorReason' => 'Aborted']);
            return;
        }
        $this->buffered += $size; // until the transfer ends
        if ($saturated) {
            $this->waiting[] = [$tab, $requestId, $request, $pin];
            return;
        }
        $this->launch($tab, $requestId, $request, $pin);
    }

    public function pending(): bool
    {
        return $this->transfers !== [] || $this->waiting !== [];
    }

    /** Moves the transfers forward and answers the finished ones. */
    public function tick(): void
    {
        if ($this->multi === null || $this->transfers === []) {
            $this->startWaiting();
            return;
        }
        do {
            $status = curl_multi_exec($this->multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);
        while (($info = curl_multi_info_read($this->multi)) !== false) {
            $handle = $info['handle'];
            $id = spl_object_id($handle);
            $transfer = $this->transfers[$id] ?? null;
            unset($this->transfers[$id]);
            curl_multi_remove_handle($this->multi, $handle);
            if ($transfer === null) {
                continue;
            }
            $this->buffered -= strlen($transfer['body']) + $transfer['sent'];
            $tab = $transfer['tab'];
            if ($info['result'] !== CURLE_OK || $transfer['overflow']) {
                $tab->fire('Fetch.failRequest', ['requestId' => $transfer['requestId'], 'errorReason' => $transfer['overflow'] ? 'Aborted' : 'Failed']);
                continue;
            }
            $tab->fire('Fetch.fulfillRequest', self::fulfillParams(
                $transfer['requestId'],
                (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                $transfer['head'],
                $transfer['body'],
            ));
        }
        $this->startWaiting();
    }

    /** Drops the transfers of a closed tab. */
    public function forget(Tab $tab): void
    {
        foreach ($this->transfers as $id => $transfer) {
            if ($transfer['tab'] === $tab) {
                if ($this->multi !== null) {
                    curl_multi_remove_handle($this->multi, $transfer['handle']);
                }
                $this->buffered -= strlen($transfer['body']) + $transfer['sent'];
                unset($this->transfers[$id]);
            }
        }
        $kept = [];
        foreach ($this->waiting as $entry) {
            if ($entry[0] === $tab) {
                $this->buffered -= strlen($entry[2]['body'] ?? '');
            } else {
                $kept[] = $entry;
            }
        }
        $this->waiting = $kept;
    }

    public function close(): void
    {
        foreach ($this->transfers as $transfer) {
            if ($this->multi !== null) {
                curl_multi_remove_handle($this->multi, $transfer['handle']);
            }
        }
        $this->transfers = [];
        $this->waiting = [];
        $this->buffered = 0;
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
            $this->multi = null;
        }
    }

    /**
     * The request of a Fetch.requestPaused event (pure; unit-tested).
     *
     * @param array<string, mixed> $paused
     * @return array{url: string, method: string, headers: list<string>, body: ?string}|null
     */
    public static function request(array $paused): ?array
    {
        $request = is_array($paused['request'] ?? null) ? $paused['request'] : [];
        $url = $request['url'] ?? null;
        $method = strtoupper(is_string($request['method'] ?? null) ? $request['method'] : 'GET');
        if (!is_string($url) || $url === '' || preg_match('/^[A-Z]{1,16}$/D', $method) !== 1) {
            return null;
        }
        $headers = [];
        foreach (is_array($request['headers'] ?? null) ? $request['headers'] : [] as $name => $value) {
            if (!is_string($name) || !is_scalar($value) || in_array(strtolower($name), self::DROPPED_REQUEST_HEADERS, true)) {
                continue;
            }
            $value = (string) $value;
            if (preg_match('/[\r\n\0]/', $name.$value) === 1 || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
                continue;
            }
            $headers[] = $name.': '.$value;
        }
        $body = null;
        if (is_array($request['postDataEntries'] ?? null)) {
            $body = '';
            foreach ($request['postDataEntries'] as $entry) {
                $bytes = is_array($entry) && is_string($entry['bytes'] ?? null) ? base64_decode($entry['bytes'], true) : false;
                $body .= is_string($bytes) ? $bytes : '';
            }
        } elseif (is_string($request['postData'] ?? null)) {
            $body = $request['postData'];
        }

        return ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => $body];
    }

    /**
     * Fetch.fulfillRequest parameters for a fetched response (pure; unit-tested). $head holds
     * the header lines of the final response; the body is already decoded by curl.
     *
     * @param list<string> $head
     * @return array<string, mixed>
     */
    public static function fulfillParams(string $requestId, int $status, array $head, string $body): array
    {
        $headers = [];
        foreach ($head as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = trim(substr($line, 0, $colon));
            if (in_array(strtolower($name), self::DROPPED_RESPONSE_HEADERS, true)) {
                continue;
            }
            $headers[] = ['name' => $name, 'value' => trim(substr($line, $colon + 1))];
        }

        return [
            'requestId' => $requestId,
            'responseCode' => $status >= 100 && $status <= 999 ? $status : 502,
            'responseHeaders' => $headers,
            'body' => base64_encode($body),
        ];
    }

    /**
     * The guard's curl options for $url ([] when it returns none), or null when it refuses it.
     *
     * @return array<int, mixed>|null
     */
    private function guard(string $url): ?array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        try {
            $options = ($this->check)($url);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return is_array($options) ? $options : [];
    }

    /**
     * @param array{url: string, method: string, headers: list<string>, body: ?string} $request
     * @param array<int, mixed> $pin the guard's options for this URL
     */
    private function launch(Tab $tab, string $requestId, array $request, array $pin): void
    {
        $handle = curl_init();
        $id = spl_object_id($handle);
        $this->transfers[$id] = ['tab' => $tab, 'requestId' => $requestId, 'handle' => $handle, 'head' => [], 'body' => '', 'sent' => strlen($request['body'] ?? ''), 'overflow' => false];
        $options = [
            CURLOPT_URL => $request['url'],
            CURLOPT_CUSTOMREQUEST => $request['method'],
            CURLOPT_HTTPHEADER => $request['headers'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ACCEPT_ENCODING => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min($this->timeout, 15.0) * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_MAXFILESIZE_LARGE => $this->maxBodyBytes,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $h, string $line) use ($id): int {
                $trimmed = rtrim($line, "\r\n");
                if (isset($this->transfers[$id])) {
                    if (str_starts_with($trimmed, 'HTTP/')) {
                        $this->transfers[$id]['head'] = []; // a new response (after 100 Continue)
                    } elseif ($trimmed !== '') {
                        $this->transfers[$id]['head'][] = $trimmed;
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $h, string $data) use ($id): int {
                if (!isset($this->transfers[$id])) {
                    return 0;
                }
                if (strlen($this->transfers[$id]['body']) + strlen($data) > $this->maxBodyBytes
                    || $this->buffered + strlen($data) > $this->maxBufferedBytes) {
                    $this->transfers[$id]['overflow'] = true;
                    return 0;
                }
                $this->transfers[$id]['body'] .= $data;
                $this->buffered += strlen($data);

                return strlen($data);
            },
        ];
        // CURLOPT_PROTOCOLS_STR needs libcurl 7.85 (PAM's PHP links 7.81)
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($request['method'] === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($request['body'] !== null && $request['method'] !== 'GET' && $request['method'] !== 'HEAD') {
            $options[CURLOPT_POSTFIELDS] = $request['body'];
        }
        if ($this->proxy !== null) {
            $options[CURLOPT_PROXY] = $this->proxy;
        }
        // the guard's options go last: nothing above may replace its address checks
        curl_setopt_array($handle, array_replace($options, $this->curlOptions, $pin));
        $this->multi ??= curl_multi_init();
        curl_multi_add_handle($this->multi, $handle);
    }

    private function startWaiting(): void
    {
        while ($this->waiting !== [] && count($this->transfers) < self::MAX_TRANSFERS) {
            [$tab, $requestId, $request, $pin] = array_shift($this->waiting);
            if ($tab->closed) {
                $this->buffered -= strlen($request['body'] ?? '');
                continue;
            }
            $this->launch($tab, $requestId, $request, $pin);
        }
    }
}
