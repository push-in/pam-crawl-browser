<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Cdp;

use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\ByteStream;
use Pam\Browser\Transport\StreamConnector;

/**
 * pam-browser StreamConnector on plain PHP sockets (stream_socket_client), so the
 * CDP client runs on stock PHP 8.4+ as well as on the PAM runtime. With TLS
 * options (wss:// endpoints) the tcp:// address pam-browser asks for is opened
 * as tls:// with certificate and host name verification.
 */
final readonly class NativeStreamConnector implements StreamConnector
{
    /** @param array<string, mixed>|null $tls `ssl` stream context options; null = plain TCP */
    public function __construct(public ?array $tls = null)
    {
    }

    /** A verifying TLS connector for $host (SNI + peer name); $caFile adds a private CA bundle. */
    public static function tls(string $host, ?string $caFile = null): self
    {
        return new self(self::tlsOptions($host, $caFile));
    }

    /**
     * `ssl` context options for a verified client connection (pure; unit-tested).
     *
     * @return array<string, mixed>
     */
    public static function tlsOptions(string $host, ?string $caFile = null): array
    {
        $name = trim($host, '[]');
        $options = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $name,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if ($caFile !== null && $caFile !== '') {
            $options['cafile'] = $caFile;
        }

        return $options;
    }

    /** The socket address actually opened: tcp:// becomes tls:// when TLS is on. */
    public function address(string $address): string
    {
        return $this->tls !== null ? (string) preg_replace('#^(tcp|ssl|tls)://#', 'tls://', $address) : $address;
    }

    public function connect(string $address, float $timeoutSeconds): ByteStream
    {
        $errno = 0;
        $error = '';
        $target = $this->address($address);
        $context = stream_context_create($this->tls !== null ? ['ssl' => $this->tls] : []);
        // the TLS handshake (and certificate verification) completes inside the blocking connect
        $socket = @stream_socket_client($target, $errno, $error, max(0.1, $timeoutSeconds), STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            $reason = $error !== '' ? $error : 'error '.$errno;
            if ($this->tls !== null && ($last = error_get_last()) !== null && str_contains($last['message'], 'SSL')) {
                $reason .= ' ('.$last['message'].')';
            }
            throw new ProtocolException(sprintf('Unable to connect to %s: %s', $target, $reason));
        }
        stream_set_blocking($socket, false);
        stream_set_write_buffer($socket, 0);

        return new NativeByteStream($socket);
    }
}
