<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\NetworkBodies;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\TestCase;

final class NetworkBodiesTest extends TestCase
{
    public function testOnlyWithCaptureNetworkAndTheFlag(): void
    {
        self::assertNull(NetworkBodies::fromOptions(new RenderOptions(captureNetwork: true)));
        self::assertNull(NetworkBodies::fromOptions(new RenderOptions(extra: ['networkBodies' => true])));
        $b = NetworkBodies::fromOptions(new RenderOptions(captureNetwork: true, extra: ['networkBodies' => true, 'networkBodyMaxBytes' => 10, 'networkBodyTotalBytes' => 20, 'networkBinaryBodies' => true]));
        self::assertNotNull($b);
        self::assertSame([10, 20, true], [$b->maxBytes, $b->totalBytes, $b->binary]);
        $d = NetworkBodies::fromOptions(new RenderOptions(captureNetwork: true, extra: ['networkBodies' => true]));
        self::assertSame([NetworkBodies::DEFAULT_MAX_BYTES, NetworkBodies::DEFAULT_TOTAL_BYTES, false], [$d?->maxBytes, $d?->totalBytes, $d?->binary]);
    }

    public function testTextMimeTypes(): void
    {
        foreach (['text/html; charset=utf-8', 'application/json', 'application/ld+json', 'application/javascript', 'image/svg+xml', 'application/vnd.api+json', 'application/xml'] as $mime) {
            self::assertTrue(NetworkBodies::isText($mime), $mime);
        }
        foreach (['image/png', 'font/woff2', 'application/octet-stream', 'video/mp4', ''] as $mime) {
            self::assertFalse(NetworkBodies::isText($mime), $mime);
        }
    }

    public function testPlanPicksFinishedResponses(): void
    {
        $network = [
            ['event_type' => 'request', 'request_id' => '1'],
            ['event_type' => 'response', 'request_id' => '1', 'status' => 200, 'mime_type' => 'text/html'],
            ['event_type' => 'request_finished', 'request_id' => '1', 'encoded_data_length' => 100],
            ['event_type' => 'response', 'request_id' => '2', 'status' => 200, 'mime_type' => 'image/png'],
            ['event_type' => 'request_finished', 'request_id' => '2', 'encoded_data_length' => 100],
            ['event_type' => 'response', 'request_id' => '3', 'status' => 200, 'mime_type' => 'application/json'],
            ['event_type' => 'request_failed', 'request_id' => '3'],
            ['event_type' => 'response', 'request_id' => '4', 'status' => 204, 'mime_type' => 'text/plain'],
            ['event_type' => 'request_finished', 'request_id' => '4'],
            ['event_type' => 'response', 'request_id' => '5', 'status' => 200, 'mime_type' => 'application/json'],
            ['event_type' => 'request_finished', 'request_id' => '5', 'encoded_data_length' => NetworkBodies::MAX_TRANSFER_BYTES + 1],
        ];
        self::assertSame([1 => ['id' => '1', 'skip' => null], 3 => ['id' => '2', 'skip' => 'binary'], 9 => ['id' => '5', 'skip' => 'too_large']], (new NetworkBodies())->plan($network));
        self::assertNull((new NetworkBodies(binary: true))->plan($network)[3]['skip']);
    }

    public function testAttachTruncatesTextAndBase64sBinary(): void
    {
        $b = new NetworkBodies(maxBytes: 5, binary: true);
        $entry = ['mime_type' => 'text/plain'];
        self::assertSame(5, $b->attach($entry, ['body' => 'héllo world', 'base64Encoded' => false], 100));
        self::assertSame('héll', $entry['body'], 'cut on a UTF-8 boundary');
        self::assertTrue($entry['body_truncated']);
        self::assertFalse($entry['body_base64']);
        self::assertSame(12, $entry['body_size']);

        $entry = ['mime_type' => 'application/json'];
        $b->attach($entry, ['body' => base64_encode('{"a":1}'), 'base64Encoded' => true], 2);
        self::assertSame('{"', $entry['body'], 'base64 text is decoded; total budget applies');

        $entry = ['mime_type' => 'image/png'];
        self::assertSame(4, $b->attach($entry, ['body' => base64_encode("\x89PNG"), 'base64Encoded' => true], 100));
        self::assertSame(base64_encode("\x89PNG"), $entry['body']);
        self::assertTrue($entry['body_base64']);

        $entry = ['mime_type' => 'image/png'];
        self::assertSame(0, $b->attach($entry, ['body' => base64_encode(str_repeat("\x00", 9)), 'base64Encoded' => true], 100));
        self::assertNull($entry['body']);
        self::assertSame('too_large', $entry['body_skipped']);
    }
}
