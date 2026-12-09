<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Options;
use Pam\Crawl\Render\RenderOptions;

/**
 * Pure mapping from RenderOptions (+ the crawl's transport settings in `extra`)
 * to the CDP commands that configure a tab. Unit-tested without a browser.
 */
final class CommandPlan
{
    /** @var list<string> */
    public const array RESOURCE_TYPES = ['image', 'media', 'font', 'stylesheet', 'script', 'xhr', 'other'];

    /**
     * Stable tab configuration (applied when a tab starts serving these options):
     * [method, params, browserLevel].
     *
     * @return list<array{string, array<string, mixed>, bool}>
     */
    public static function tabCommands(RenderOptions $o, bool $guarded = false): array
    {
        $commands = [];
        [$width, $height] = $o->viewport;
        $commands[] = ['Emulation.setDeviceMetricsOverride', [
            'width' => max(1, $width),
            'height' => max(1, $height),
            'deviceScaleFactor' => $o->deviceScaleFactor > 0 ? $o->deviceScaleFactor : 1.0,
            'mobile' => $o->mobile,
            'screenWidth' => max(1, $width),
            'screenHeight' => max(1, $height),
        ], false];
        if ($o->mobile) {
            $commands[] = ['Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 5], false];
        }
        if ($o->locale !== null) {
            $commands[] = ['Emulation.setLocaleOverride', ['locale' => $o->locale], false];
        }
        if ($o->timezone !== null) {
            $commands[] = ['Emulation.setTimezoneOverride', ['timezoneId' => $o->timezone], false];
        }
        if ($o->geolocation !== null) {
            $commands[] = ['Emulation.setGeolocationOverride', [
                'latitude' => (float) $o->geolocation['latitude'],
                'longitude' => (float) $o->geolocation['longitude'],
                'accuracy' => (float) ($o->geolocation['accuracy'] ?? 10.0),
            ], false];
        }
        $blocked = self::blockedTypes($o);
        $credentials = self::credentials($o);
        // guarded: every request is paused and fetched through the URL guard (GuardedNetwork)
        if ($blocked !== [] || $credentials !== null || $guarded) {
            $commands[] = ['Fetch.enable', [
                'patterns' => [['urlPattern' => '*', 'requestStage' => 'Request']],
                'handleAuthRequests' => $credentials !== null,
            ], false];
        }
        return $commands;
    }

    /**
     * Per-request commands (identity can rotate per request): user agent,
     * extra headers, cookies, geolocation permission.
     *
     * @return list<array{string, array<string, mixed>, bool}>
     */
    public static function requestCommands(RenderOptions $o, Request $request, ?string $browserUserAgent, bool $permissions = true): array
    {
        $commands = [];
        $ua = self::userAgent($o, $request, $browserUserAgent);
        if ($ua !== null || $o->locale !== null) {
            $params = ['userAgent' => $ua ?? $browserUserAgent ?? Options::DEFAULT_USER_AGENT];
            if ($o->locale !== null) {
                $params['acceptLanguage'] = self::acceptLanguage($o->locale);
            }
            $platform = self::platform($params['userAgent']);
            if ($platform !== null) {
                $params['platform'] = $platform;
            }
            $commands[] = ['Network.setUserAgentOverride', $params, false];
        }
        $headers = self::headers($o, $request);
        $commands[] = ['Network.setExtraHTTPHeaders', ['headers' => $headers === [] ? new \stdClass() : $headers], false];
        $cookies = self::cookies($o, $request);
        if ($cookies !== []) {
            $commands[] = ['Network.setCookies', ['cookies' => $cookies], false];
        }
        $origin = self::origin($request->url);
        if ($o->geolocation !== null && $permissions && $origin !== null) {
            $commands[] = ['Browser.grantPermissions', ['permissions' => ['geolocation'], 'origin' => $origin], true];
        }
        return $commands;
    }

    /**
     * Scripts added with Page.addScriptToEvaluateOnNewDocument, in order.
     *
     * @return list<string>
     */
    public static function initScripts(RenderOptions $o): array
    {
        $scripts = [];
        if (($o->extra['settle'] ?? true) !== false && $o->waitFor === null) {
            $scripts[] = Scripts::mutationClock();
        }
        if ($o->stealth || $o->simulateUser || ($o->extra['overrideNavigator'] ?? false) === true) {
            $scripts[] = Scripts::stealth($o->locale);
        }
        if ($o->flattenShadowDom) {
            $scripts[] = Scripts::openShadowRoots();
        }
        foreach ($o->initScripts as $script) {
            $scripts[] = $script;
        }
        return $scripts;
    }

    /** @return list<string> normalized resource types to block */
    public static function blockedTypes(RenderOptions $o): array
    {
        $out = [];
        foreach ($o->blockResources as $type) {
            $type = strtolower(trim($type));
            $type = match ($type) {
                'images', 'img' => 'image',
                'fonts' => 'font',
                'css', 'stylesheets' => 'stylesheet',
                'video', 'audio' => 'media',
                'scripts', 'js' => 'script',
                'fetch' => 'xhr',
                default => $type,
            };
            if (in_array($type, self::RESOURCE_TYPES, true) && !in_array($type, $out, true)) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /**
     * User agent to present: the request's own header, a rotated one, an explicit
     * one, else the browser's real UA (null = leave the browser alone).
     */
    public static function userAgent(RenderOptions $o, Request $request, ?string $browserUserAgent): ?string
    {
        foreach ($request->headers as $name => $value) {
            if (strtolower($name) === 'user-agent' && $value !== '') {
                return $value;
            }
        }
        $list = $o->extra['userAgents'] ?? [];
        if (is_array($list) && $list !== []) {
            $list = array_values(array_filter($list, 'is_string'));
            if ($list !== []) {
                return $list[mt_rand(0, count($list) - 1)];
            }
        }
        $ua = $o->extra['userAgent'] ?? null;
        if (is_string($ua) && $ua !== '' && $ua !== Options::DEFAULT_USER_AGENT) {
            return $ua;
        }
        // the core's default UA would lie about the real Chrome version: use the browser's own, minus "Headless"
        return $browserUserAgent;
    }

    /** @return array<string, string> extra request headers (crawl headers + request headers), without UA/cookie */
    public static function headers(RenderOptions $o, Request $request): array
    {
        $headers = [];
        $base = is_array($o->extra['headers'] ?? null) ? $o->extra['headers'] : [];
        foreach ([$base, $request->headers] as $set) {
            foreach ($set as $name => $value) {
                if (!is_string($name) || !is_scalar($value)) {
                    continue;
                }
                $lower = strtolower($name);
                if (in_array($lower, ['user-agent', 'cookie', 'host', 'content-length', 'accept-encoding', 'connection'], true)) {
                    continue;
                }
                foreach (array_keys($headers) as $existing) {
                    if (strtolower($existing) === $lower) {
                        unset($headers[$existing]);
                    }
                }
                $headers[$name] = (string) $value;
            }
        }
        return $headers;
    }

    /** @return list<array{name: string, value: string, url: string}> */
    public static function cookies(RenderOptions $o, Request $request): array
    {
        $pairs = [];
        $cookies = is_array($o->extra['cookies'] ?? null) ? $o->extra['cookies'] : [];
        foreach ($cookies as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $pairs[$name] = (string) $value;
            }
        }
        foreach ($request->headers as $name => $value) {
            if (strtolower($name) === 'cookie') {
                foreach (explode(';', $value) as $pair) {
                    $kv = explode('=', trim($pair), 2);
                    if (count($kv) === 2 && $kv[0] !== '') {
                        $pairs[$kv[0]] = $kv[1];
                    }
                }
            }
        }
        $origin = self::origin($request->url);
        if ($origin === null) {
            return [];
        }
        $out = [];
        foreach ($pairs as $name => $value) {
            $out[] = ['name' => (string) $name, 'value' => $value, 'url' => $origin.'/'];
        }
        return $out;
    }

    /** @return array{string, string}|null */
    public static function credentials(RenderOptions $o): ?array
    {
        $proxy = $o->extra['proxy'] ?? null;
        return Engine\ChromeEngine::proxyCredentials(is_string($proxy) && $proxy !== '' ? $proxy : null);
    }

    public static function acceptLanguage(string $locale): string
    {
        $primary = explode('-', $locale)[0];
        return $primary !== $locale ? $locale.','.$primary.';q=0.9' : $locale;
    }

    public static function origin(string $url): ?string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || !in_array($p['scheme'], ['http', 'https'], true)) {
            return null;
        }
        return $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }

    private static function platform(string $ua): ?string
    {
        return match (true) {
            str_contains($ua, 'Windows') => 'Win32',
            str_contains($ua, 'Android') => 'Linux armv8l',
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'Macintosh') => 'MacIntel',
            str_contains($ua, 'Linux') => 'Linux x86_64',
            default => null,
        };
    }

    /**
     * Fingerprint of a tab configuration, to skip re-applying identical settings.
     *
     * @param list<array{string, array<string, mixed>, bool}> $commands
     * @param list<string> $scripts
     */
    public static function key(array $commands, array $scripts): string
    {
        return hash('xxh128', serialize([$commands, $scripts]));
    }
}
