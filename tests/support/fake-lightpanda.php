<?php

/**
 * Stand-in for `lightpanda serve --unix-socket <path>` (Lightpanda 1.0.2+), for
 * LightpandaEngineTest: same option rules as upstream (an absolute path without ':',
 * never with --host or --port, exit 1 otherwise), binds the path, then chmod 0600
 * like upstream, and answers CDP over WebSocket: Target.createTarget and
 * Target.attachToTarget with ids, every other command with an empty result.
 *
 * FAKE_LIGHTPANDA_LOG: file that gets the command line as JSON, then one line per CDP
 * method received. FAKE_LIGHTPANDA_OLD=1: behave like Lightpanda 1.0.1, which has no
 * --unix-socket and exits on it.
 */

declare(strict_types=1);

/** @var list<string> $argv */
$argv = $_SERVER['argv'] ?? [];
$args = array_slice($argv, 1);
$log = (string) getenv('FAKE_LIGHTPANDA_LOG');
$record = static function (string $line) use ($log): void {
    if ($log !== '') {
        file_put_contents($log, $line."\n", FILE_APPEND);
    }
};
$record((string) json_encode($args));

$path = null;
for ($i = 1; $i < count($args); $i++) {
    if (in_array($args[$i], ['--host', '--port'], true)) {
        fwrite(STDERR, "--unix-socket cannot be combined with --host, --port or --advertise-host\n");
        exit(1);
    }
    if ($args[$i] === '--unix-socket') {
        $path = $args[$i + 1] ?? null;
    }
}
if (($args[0] ?? '') !== 'serve' || $path === null || getenv('FAKE_LIGHTPANDA_OLD') === '1') {
    fwrite(STDERR, "unknown or missing option\n");
    exit(1);
}
if (!str_starts_with($path, '/') || str_contains($path, ':')) {
    fwrite(STDERR, "--unix-socket must be an absolute path without ':'\n");
    exit(1);
}
$server = @stream_socket_server('unix://'.$path, $errno, $error);
if ($server === false) {
    fwrite(STDERR, "address already in use: {$error}\n");
    exit(1);
}
chmod($path, 0600);
$stop = static function () use ($path): never {
    @unlink($path);
    exit(0);
};
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, $stop);
}

$frame = static function (string $payload): string {
    $size = strlen($payload);
    return "\x81".($size < 126 ? chr($size) : ($size < 65536 ? "\x7E".pack('n', $size) : "\x7F".pack('J', $size))).$payload;
};
/** @var array<int, resource> $sockets */
$sockets = [];
/** @var array<int, string> $buffers bytes read and not handled yet */
$buffers = [];
/** @var array<int, bool> $open WebSocket handshake done */
$open = [];
$drop = static function (int $id) use (&$sockets, &$buffers, &$open): void {
    fclose($sockets[$id]);
    unset($sockets[$id], $buffers[$id], $open[$id]);
};
$targets = 0;
$deadline = microtime(true) + 60;
while (microtime(true) < $deadline) {
    $read = [$server];
    foreach ($sockets as $client) {
        $read[] = $client;
    }
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 200_000) < 1) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted !== false) {
                $sockets[(int) $accepted] = $accepted;
                $buffers[(int) $accepted] = '';
                $open[(int) $accepted] = false;
            }
            continue;
        }
        $id = (int) $socket;
        $chunk = fread($socket, 65536);
        if ($chunk === false || $chunk === '') {
            $drop($id);
            continue;
        }
        $buffer = $buffers[$id].$chunk;
        if (!$open[$id]) {
            $end = strpos($buffer, "\r\n\r\n");
            if ($end === false) {
                $buffers[$id] = $buffer;
                continue;
            }
            if (preg_match('/^Sec-WebSocket-Key:\s*(\S+)/mi', substr($buffer, 0, $end), $m) !== 1) {
                $drop($id);
                continue;
            }
            $accept = base64_encode(sha1($m[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
            $buffer = substr($buffer, $end + 4);
            $open[$id] = true;
        }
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
                fwrite($socket, "\x88\x00");
                break;
            }
            $message = json_decode($data, true);
            if (!is_array($message) || !is_int($message['id'] ?? null)) {
                continue;
            }
            $method = is_string($message['method'] ?? null) ? $message['method'] : '';
            $record($method);
            $result = match ($method) {
                'Target.createTarget' => ['targetId' => 'T'.(++$targets)],
                'Target.attachToTarget' => ['sessionId' => 'S'.$targets],
                default => new stdClass(),
            };
            $reply = ['id' => $message['id'], 'result' => $result];
            if (isset($message['sessionId'])) {
                $reply['sessionId'] = $message['sessionId'];
            }
            fwrite($socket, $frame((string) json_encode($reply)));
        }
        $buffers[$id] = $buffer;
    }
}
$stop();
