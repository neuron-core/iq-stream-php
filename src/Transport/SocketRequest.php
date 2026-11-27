<?php

declare(strict_types=1);

namespace IQStream\Transport;

use IQStream\Answer;

use function dechex;
use function strlen;

/**
 * A chunked request body on one connection: each write leaves as one chunk.
 *
 * @internal SocketTransport::open() makes it
 */
final class SocketRequest implements OpenRequest
{
    private bool $ended = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly float $writeTimeout,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * When the bytes hold several lines, a write cut short may have delivered the first of them: the server's
     * answer says how many data frames it took.
     */
    public function write(string $bytes): bool
    {
        if ($this->ended) {
            return false;
        }
        if ($bytes === '') {
            // An empty chunk would end the body.
            return !$this->connection->settled();
        }

        return $this->connection->send(
            dechex(strlen($bytes)) . "\r\n" . $bytes . "\r\n",
            Connection::deadline($this->writeTimeout),
        );
    }

    public function settled(): bool
    {
        return $this->connection->settled();
    }

    public function end(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        $this->connection->send("0\r\n\r\n", Connection::deadline($this->writeTimeout));
    }

    public function answer(float $timeout): Answer
    {
        $answer = $this->connection->receive(Connection::deadline($timeout));
        $this->connection->close();

        return $answer;
    }

    public function destroy(): void
    {
        $this->connection->close();
    }
}
