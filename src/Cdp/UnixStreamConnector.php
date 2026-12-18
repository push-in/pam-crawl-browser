<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Cdp;

use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\ByteStream;
use Pam\Browser\Transport\StreamConnector;

/**
 * pam-browser StreamConnector that opens a Unix-domain socket, whatever tcp:// address
 * pam-browser asks for: the WebSocket handshake and frames then travel over a socket
 * that file permissions protect, instead of a loopback port any local account can reach.
 */
final readonly class UnixStreamConnector implements StreamConnector
{
    public function __construct(public string $path)
    {
    }

    public function connect(string $address, float $timeoutSeconds): ByteStream
    {
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client('unix://'.$this->path, $errno, $error, max(0.1, $timeoutSeconds));
        if (!is_resource($socket)) {
            throw new ProtocolException(sprintf('Unable to connect to unix://%s: %s', $this->path, $error !== '' ? $error : 'error '.$errno));
        }
        stream_set_blocking($socket, false);
        stream_set_write_buffer($socket, 0);

        return new NativeByteStream($socket);
    }
}
