<?php

declare(strict_types=1);

namespace IQStream\Transport;

use IQStream\Answer;
use IQStream\ServerUrl;

use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hrtime;
use function implode;
use function is_resource;
use function restore_error_handler;
use function set_error_handler;
use function str_replace;
use function stream_context_create;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_client;
use function strlen;
use function substr;

use const STREAM_CLIENT_CONNECT;

/**
 * One request's connection: a non-blocking socket, written to only while the server has not answered.
 *
 * Before each write it looks whether the socket has something to read. A server that answered early (a 408
 * after a silence, a refusal before the body) has nothing more to read from this request, so the write is not
 * made, and the answer waits to be read.
 *
 * @internal
 */
final class Connection
{
    /** The server's answers are small JSON objects: anything larger is not one. */
    private const MAX_ANSWER_BYTES = 1_048_576;

    private const READ_CHUNK = 65536;

    /** @var resource|null */
    private $socket;

    /** Bytes of the server's answer read so far. */
    private string $received = '';

    /** The server closed its side of the connection. */
    private bool $peerClosed = false;

    private ?Answer $answer = null;

    /**
     * @param resource|null $socket
     * @param string|null $failure why nothing more can be written, when it is not the server's answer
     */
    private function __construct(mixed $socket, private ?string $failure = null)
    {
        $this->socket = $socket;
    }

    /** Connects and, for https://, completes the TLS handshake, within `$timeout` seconds. */
    public static function open(ServerUrl $server, TlsOptions $tls, float $timeout): self
    {
        $context = stream_context_create([
            // Each line leaves at once, rather than wait for the previous one to be acknowledged.
            'socket' => ['tcp_nodelay' => true],
            'ssl' => $tls->contextOptions($server->peerName()),
        ]);

        // PHP reports why a connection or a handshake failed in warnings: the OpenSSL error is only there.
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = str_replace('stream_socket_client(): ', '', $message);

            return true;
        });
        try {
            $socket = stream_socket_client($server->socketAddress(), $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if ($socket === false) {
            $detail = $warnings !== [] ? implode('; ', $warnings) : "{$errstr} ({$errno})";

            return new self(null, "cannot connect to {$server}: {$detail}");
        }

        stream_set_blocking($socket, false);

        return new self($socket);
    }

    /** The moment `$seconds` from now, on the clock deadlines are measured with. */
    public static function deadline(float $seconds): float
    {
        return self::now() + $seconds;
    }

    /**
     * Writes all of `$bytes`, unless the server answers first, the connection is lost or `$deadline` passes.
     * False then, and nothing more can be written.
     */
    public function send(string $bytes, float $deadline): bool
    {
        while ($bytes !== '') {
            $writable = $this->wait(true, $deadline);
            // Whatever arrived is read first: an answer wins over the write, even when both are ready at once.
            if ($this->settled()) {
                return false;
            }
            if ($writable === null) {
                // A chunk may be half written: the body cannot go on.
                $this->failure = 'write timed out: the server stopped reading';

                return false;
            }
            if (!$writable) {
                // A signal, or a readable socket that held no answer, such as TLS session tickets.
                continue;
            }

            $written = @fwrite($this->socket, $bytes);
            if ($written === false) {
                // The server closed the connection; an answer it sent before may still be there to read.
                $this->failure = 'the connection was lost while writing';

                return false;
            }
            $bytes = substr($bytes, $written);
        }

        return true;
    }

    /** True once the server has started to answer, or nothing more can be written. Looks without waiting. */
    public function settled(): bool
    {
        if ($this->failure !== null || $this->received !== '' || $this->peerClosed || !is_resource($this->socket)) {
            return true;
        }

        $this->read();

        return $this->failure !== null || $this->received !== '' || $this->peerClosed;
    }

    /** Waits until `$deadline` for the server's whole answer. Answer::none() when none came. */
    public function receive(float $deadline): Answer
    {
        return $this->answer ??= $this->awaitAnswer($deadline);
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->failure ??= 'the connection was closed';
    }

    private function awaitAnswer(float $deadline): Answer
    {
        while (is_resource($this->socket)) {
            $this->read();

            if ($this->received === '' && $this->peerClosed) {
                return Answer::none($this->failure ?? 'the connection closed without an answer');
            }
            if ($this->received !== '') {
                try {
                    $response = HttpResponse::parse($this->received, $this->peerClosed);
                } catch (MalformedResponse $malformed) {
                    return Answer::none("unreadable answer: {$malformed->getMessage()}");
                }
                if ($response instanceof HttpResponse) {
                    return Answer::fromResponse($response->status, $response->body);
                }
            }

            if ($this->wait(false, $deadline) === null) {
                return Answer::none($this->failure ?? 'no answer in time');
            }
        }

        return Answer::none($this->failure);
    }

    /** Reads whatever has arrived, without waiting. */
    private function read(): void
    {
        while (is_resource($this->socket) && !$this->peerClosed) {
            $data = @fread($this->socket, self::READ_CHUNK);
            if ($data === false) {
                $this->peerClosed = true;

                return;
            }
            if ($data === '') {
                // feof() tells a closed connection from one with nothing to read yet.
                $this->peerClosed = feof($this->socket);

                return;
            }

            $this->received .= $data;
            if (strlen($this->received) > self::MAX_ANSWER_BYTES) {
                $this->failure = 'the answer is too large to be the server\'s';
                $this->received = '';
                $this->close();

                return;
            }
        }
    }

    /**
     * Waits until the socket is readable, or writable if asked, or `$deadline` passes. What it can read is for
     * read() to find out.
     *
     * @return bool|null whether it is writable; null once the deadline passed
     */
    private function wait(bool $forWriting, float $deadline): ?bool
    {
        $remaining = $deadline - self::now();
        if ($remaining <= 0 || !is_resource($this->socket)) {
            return null;
        }

        $read = [$this->socket];
        $write = $forWriting ? [$this->socket] : [];
        $except = null;
        $seconds = (int) $remaining;
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($remaining - $seconds) * 1_000_000));
        if ($ready === false) {
            // A signal interrupted the wait: look again.
            return false;
        }

        return $write !== [];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
