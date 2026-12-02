<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Cdp;

use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\ByteStream;

/** Non-blocking socket with select()-based timeouts. '' means "timed out". */
final class NativeByteStream implements ByteStream
{
    /** @var resource|null */
    private $socket;

    /** @param resource $socket */
    public function __construct($socket)
    {
        $this->socket = $socket;
    }

    public function read(int $length, float $timeoutSeconds): string
    {
        $socket = $this->open();
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            $data = fread($socket, max(1, $length));
            if (is_string($data) && $data !== '') {
                return $data;
            }
            if ($data === false || feof($socket)) {
                throw new ProtocolException('The CDP connection was closed by the browser.');
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                return '';
            }
            // readable can also mean TLS records without application data (TLS 1.3 session
            // tickets): read again until data arrives or the deadline passes
            $read = [$socket];
            $write = $except = null;
            $seconds = (int) $remaining;
            $micro = (int) (($remaining - $seconds) * 1_000_000);
            if (@stream_select($read, $write, $except, $seconds, $micro) < 1) {
                return '';
            }
        }
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        $socket = $this->open();
        $total = strlen($data);
        $written = 0;
        $deadline = microtime(true) + max(0.1, $timeoutSeconds);
        while ($written < $total) {
            $n = @fwrite($socket, $written === 0 ? $data : substr($data, $written));
            if ($n === false) {
                throw new ProtocolException('Writing to the CDP connection failed.');
            }
            $written += $n;
            if ($written >= $total) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new ProtocolException('Timed out writing to the CDP connection.');
            }
            $read = $except = null;
            $write = [$socket];
            @stream_select($read, $write, $except, 0, (int) min(200_000, $remaining * 1_000_000));
        }

        return $written;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    /** @return resource */
    private function open()
    {
        if (!is_resource($this->socket)) {
            throw new ProtocolException('The CDP connection is closed.');
        }
        return $this->socket;
    }
}
