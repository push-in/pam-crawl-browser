<?php

/**
 * Tiny wss:// CDP stand-in for SecureCdpIntegrationTest: TLS with the given PEM
 * (cert + key), RFC 6455 handshake, answers every CDP command with
 * {"id": N, "result": {"product": "FakeTLS/1.0", "method": ...}}. Prints its port,
 * exits after 30 s or when stdin closes.
 *
 *   php tls-ws-server.php /path/to/cert-and-key.pem
 */

declare(strict_types=1);

$pem = $argv[1] ?? '';
$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'allow_self_signed' => true, 'verify_peer' => false]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1)."\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$deadline = microtime(true) + 30;
while (microtime(true) < $deadline) {
    if (feof(STDIN)) {
        break;
    }
    $client = @stream_socket_accept($server, 0.5);
    if ($client === false) {
        continue; // timeout, or a client that rejected our certificate
    }
    stream_set_timeout($client, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && !feof($client)) {
        $chunk = fread($client, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }
    if (preg_match('/^Sec-WebSocket-Key:\s*(\S+)/mi', $head, $m) !== 1) {
        fclose($client);
        continue;
    }
    $accept = base64_encode(sha1($m[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
    $buffer = '';
    while (!feof($client) && microtime(true) < $deadline) {
        $chunk = fread($client, 65536);
        if ($chunk === false || $chunk === '') {
            if (stream_get_meta_data($client)['timed_out']) {
                continue;
            }
            break;
        }
        $buffer .= $chunk;
        while (strlen($buffer) >= 2) {
            $opcode = ord($buffer[0]) & 0x0F;
            $length = ord($buffer[1]) & 0x7F;
            $offset = 2;
            if ($length === 126) {
                $length = (int) (unpack('n', substr($buffer, 2, 2)) ?: [1 => 0])[1];
                $offset = 4;
            } elseif ($length === 127) {
                $length = (int) (unpack('J', substr($buffer, 2, 8)) ?: [1 => 0])[1];
                $offset = 10;
            }
            if (strlen($buffer) < $offset + 4 + $length) {
                break;
            }
            $mask = substr($buffer, $offset, 4);
            $payload = substr($buffer, $offset + 4, $length);
            $buffer = substr($buffer, $offset + 4 + $length);
            $data = '';
            for ($i = 0; $i < $length; $i++) {
                $data .= $payload[$i] ^ $mask[$i % 4];
            }
            if ($opcode === 0x8) {
                fwrite($client, "\x88\x00");
                break 2;
            }
            $message = json_decode($data, true);
            if (!is_array($message) || !isset($message['id'])) {
                continue;
            }
            $reply = (string) json_encode(['id' => $message['id'], 'result' => ['product' => 'FakeTLS/1.0', 'method' => $message['method'] ?? null]]);
            $size = strlen($reply);
            $frame = "\x81".($size < 126 ? chr($size) : "\x7E".pack('n', $size)).$reply;
            fwrite($client, $frame);
        }
    }
    fclose($client);
}
fclose($server);
