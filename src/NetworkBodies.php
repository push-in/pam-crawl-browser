<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Crawl\Render\RenderOptions;

/**
 * Response bodies for captured network entries (RenderOptions::$extra['networkBodies'] with
 * captureNetwork). Pure selection and attachment; RenderJob fetches the bodies with
 * Network.getResponseBody. Bounded per body and in total; binary bodies are skipped
 * unless extra['networkBinaryBodies'] is true (then base64).
 */
final readonly class NetworkBodies
{
    public const int DEFAULT_MAX_BYTES = 1024 * 1024;
    public const int DEFAULT_TOTAL_BYTES = 16 * 1024 * 1024;

    public function __construct(
        public int $maxBytes = self::DEFAULT_MAX_BYTES,
        public int $totalBytes = self::DEFAULT_TOTAL_BYTES,
        public bool $binary = false,
    ) {
    }

    /** null when bodies are not requested. */
    public static function fromOptions(RenderOptions $o): ?self
    {
        $x = $o->extra;
        if (!$o->captureNetwork || ($x['networkBodies'] ?? false) !== true) {
            return null;
        }
        $int = static fn (string $k, int $default): int => is_int($x[$k] ?? null) && $x[$k] > 0 ? $x[$k] : $default;

        return new self(
            $int('networkBodyMaxBytes', self::DEFAULT_MAX_BYTES),
            $int('networkBodyTotalBytes', self::DEFAULT_TOTAL_BYTES),
            ($x['networkBinaryBodies'] ?? false) === true,
        );
    }

    public static function isText(string $mime): bool
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        return $mime === '' ? false : (str_starts_with($mime, 'text/')
            || preg_match('#[/+](json|xml|javascript|ecmascript|x-www-form-urlencoded|graphql|csv|yaml|x-ndjson|ld\+json)$#', $mime) === 1
            || in_array($mime, ['application/json', 'application/javascript', 'application/xml', 'image/svg+xml', 'application/manifest+json'], true));
    }

    /** Bodies whose transfer exceeds this are never requested (they would overflow the CDP frame cap). */
    public const int MAX_TRANSFER_BYTES = 32 * 1024 * 1024;

    /**
     * Which `response` entries get a body: those whose request finished (not failed), not
     * redirects/204/304, by index in $network. `skip` is the reason a body is not fetched
     * (binary, too_large), null when it is.
     *
     * @param list<array<string, mixed>> $network
     * @return array<int, array{id: string, skip: ?string}>
     */
    public function plan(array $network): array
    {
        $finished = [];
        foreach ($network as $entry) {
            if (($entry['event_type'] ?? null) === 'request_finished' && is_string($entry['request_id'] ?? null)) {
                $finished[$entry['request_id']] = is_numeric($entry['encoded_data_length'] ?? null) ? (int) $entry['encoded_data_length'] : 0;
            }
        }
        $out = [];
        foreach ($network as $i => $entry) {
            $id = $entry['request_id'] ?? null;
            if (($entry['event_type'] ?? null) !== 'response' || !is_string($id) || !isset($finished[$id])) {
                continue;
            }
            $status = is_numeric($entry['status'] ?? null) ? (int) $entry['status'] : 0;
            if ($status === 204 || $status === 304 || ($status >= 300 && $status < 400)) {
                continue;
            }
            $mime = is_string($entry['mime_type'] ?? null) ? $entry['mime_type'] : '';
            $out[$i] = ['id' => $id, 'skip' => match (true) {
                !$this->binary && !self::isText($mime) => 'binary',
                $finished[$id] > self::MAX_TRANSFER_BYTES => 'too_large',
                default => null,
            }];
        }
        return $out;
    }

    /**
     * Fold a Network.getResponseBody result into the entry. Text is kept as UTF-8 and cut at
     * maxBytes (body_truncated); binary is base64 and dropped when larger than maxBytes.
     * Returns the bytes charged to the total budget.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $result {body, base64Encoded}
     */
    public function attach(array &$entry, array $result, int $budget): int
    {
        $body = is_string($result['body'] ?? null) ? $result['body'] : '';
        $encoded = ($result['base64Encoded'] ?? false) === true;
        $text = self::isText(is_string($entry['mime_type'] ?? null) ? $entry['mime_type'] : '');
        $raw = $encoded ? (string) base64_decode($body, true) : $body;
        $limit = min($this->maxBytes, max(0, $budget));
        $entry['body_size'] = strlen($raw);
        if ($text || (!$encoded && $this->binary && mb_check_encoding($raw, 'UTF-8'))) {
            if (!mb_check_encoding($raw, 'UTF-8')) {
                $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
            }
            $cut = strlen($raw) > $limit ? mb_strcut($raw, 0, $limit, 'UTF-8') : $raw;
            $entry['body'] = $cut;
            $entry['body_base64'] = false;
            $entry['body_truncated'] = strlen($cut) < strlen($raw);
            return strlen($cut);
        }
        if (strlen($raw) > $limit) {
            $entry['body'] = null;
            $entry['body_skipped'] = 'too_large';
            return 0;
        }
        $entry['body'] = base64_encode($raw);
        $entry['body_base64'] = true;
        $entry['body_truncated'] = false;
        return strlen($raw);
    }
}
