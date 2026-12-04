<?php

/**
 * A server that plays one scenario, for SocketTransportTest, on one connection or, for a retry, two:
 *
 *   php fake-server.php <scenario> <record file>
 *
 * It prints "PORT <n>" once it listens, and writes the bytes it read from the client to the record file, one
 * string per connection. It plays what the real server cannot be made to do on demand: hold a connection open
 * after an answer, close without one, never answer, stop reading.
 */

declare(strict_types=1);

[, $scenario, $record] = $argv;

$server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    \fwrite(\STDERR, "cannot listen: {$errstr}\n");
    exit(1);
}
$name = (string) \stream_socket_get_name($server, false);
echo 'PORT ' . \substr($name, \strrpos($name, ':') + 1) . "\n";

$client = null;
$received = '';
/** @var list<string> $connections what each connection before the current one sent */
$connections = [];

/** Takes the next connection, once the client opens it. The one before is closed, and what it sent kept. */
$accept = static function () use ($server, &$client, &$received, &$connections): void {
    if ($client !== null) {
        \fclose($client);
        $connections[] = $received;
        $received = '';
    }
    $client = @\stream_socket_accept($server, 10);
    if ($client === false) {
        \fwrite(\STDERR, "no client\n");
        exit(1);
    }
    \stream_set_blocking($client, false);
};
$accept();

/** Reads for up to `$seconds`, until `$enough` says the bytes so far are enough, or the client closes. */
$read = static function (float $seconds, ?callable $enough = null) use (&$client, &$received): void {
    $deadline = \microtime(true) + $seconds;
    while (($remaining = $deadline - \microtime(true)) > 0) {
        if ($enough !== null && $enough($received)) {
            return;
        }
        $streams = [$client];
        $none = null;
        if (\stream_select($streams, $none, $none, 0, (int) (\min($remaining, 0.05) * 1_000_000)) === 0) {
            continue;
        }
        $data = \fread($client, 65536);
        if ($data === false || ($data === '' && \feof($client))) {
            return;
        }
        $received .= $data;
    }
};

$headRead = static fn (string $bytes): bool => \str_contains($bytes, "\r\n\r\n");

$requestRead = static function (string $bytes): bool {
    $headEnd = \strpos($bytes, "\r\n\r\n");
    if ($headEnd === false) {
        return false;
    }
    if (\preg_match('/^Content-Length: (\d+)/mi', \substr($bytes, 0, $headEnd), $match) === 1) {
        return \strlen($bytes) >= $headEnd + 4 + (int) $match[1];
    }

    return \str_ends_with($bytes, "\r\n0\r\n\r\n");
};

$respond = static function (int $status, string $reason, array $body, bool $chunked = false) use (&$client): void {
    $json = \json_encode($body, \JSON_THROW_ON_ERROR);
    $head = "HTTP/1.1 {$status} {$reason}\r\nContent-Type: application/json\r\nConnection: close\r\n";
    if ($chunked) {
        $first = \substr($json, 0, \intdiv(\strlen($json), 2));
        $second = \substr($json, \strlen($first));
        $payload = $head . "Transfer-Encoding: chunked\r\n\r\n"
            . \dechex(\strlen($first)) . "\r\n{$first}\r\n" . \dechex(\strlen($second)) . "\r\n{$second}\r\n0\r\n\r\n";
    } else {
        $payload = $head . 'Content-Length: ' . \strlen($json) . "\r\n\r\n{$json}";
    }
    \stream_set_blocking($client, true);
    \fwrite($client, $payload);
    \stream_set_blocking($client, false);
};

$closed = ['stream' => 'fake', 'lastEventId' => 2, 'closed' => true, 'outcome' => 'end'];

switch ($scenario) {
    case 'answer':
        $read(5, $requestRead);
        $respond(200, 'OK', $closed);
        break;
    case 'answer-chunked':
        $read(5, $requestRead);
        $respond(200, 'OK', $closed, chunked: true);
        break;
    case 'early':
        // Answers once the head is in, and keeps the connection open: the client must see the answer and
        // write nothing more, without any error from the connection to tell it.
        $read(5, $headRead);
        $respond(408, 'Request Timeout', ['stream' => 'fake', 'lastEventId' => 0, 'closed' => false, 'error' => 'read_timeout']);
        $read(1);
        break;
    case 'silent-close':
        $read(5, $headRead);
        break;
    case 'mute':
        $read(3);
        break;
    case 'unavailable-then-answer':
        // A cluster's 503, with Connection: close. The connection is held open to record anything more the client
        // writes to it, and the retry is answered on a new one.
        $read(5, $requestRead);
        $respond(503, 'Service Unavailable', ['error' => 'unavailable']);
        $read(1);
        $accept();
        $read(5, $requestRead);
        $respond(200, 'OK', ['stream' => 'fake', 'lastEventId' => 0, 'closed' => false]);
        break;
    case 'answer-then-continue':
        // A publish answered before its body ended, with Connection: close, as every passed-through request is.
        // The connection is held open as above, and the stream continues on a new one.
        $read(5, $headRead);
        $respond(408, 'Request Timeout', ['stream' => 'fake', 'lastEventId' => 0, 'closed' => false, 'error' => 'read_timeout']);
        $read(1);
        $accept();
        $read(5, $requestRead);
        $respond(200, 'OK', ['stream' => 'fake', 'lastEventId' => 1, 'closed' => true, 'outcome' => 'end']);
        break;
    case 'stall':
        // Stops reading after the head, so that the client's writes fill the buffers.
        $read(5, $headRead);
        \usleep(3_000_000);
        break;
    default:
        \fwrite(\STDERR, "unknown scenario {$scenario}\n");
        exit(1);
}

\fclose($client);
$connections[] = $received;
\file_put_contents($record, \serialize($connections));
