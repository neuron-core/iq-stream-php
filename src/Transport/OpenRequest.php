<?php

declare(strict_types=1);

namespace IQStream\Transport;

use IQStream\Answer;

/**
 * A `POST /<stream>` whose body is still open: the publisher writes each line as the model produces it.
 *
 * The server may answer before the body ends: `408 read_timeout` after a silence, or a refusal such as
 * `409 publisher_active` before it reads any of the body. Every write looks for that answer first, so a line
 * is never written to a request the server has finished with.
 */
interface OpenRequest
{
    /**
     * Writes bytes of the body: one or more whole lines, each ending in "\n". True once they are handed to the
     * connection; false when the request is over, because the server answered, the connection was lost, the
     * write timed out or the body was ended. Nothing of a write that returns false reached the server.
     */
    public function write(string $bytes): bool;

    /**
     * True as soon as the server has started to answer or the connection is lost: nothing more can be written.
     * It looks without waiting.
     */
    public function settled(): bool;

    /** Ends the body. The server answers once it has read the end. */
    public function end(): void;

    /**
     * Waits up to `$timeout` seconds for the server's answer, then closes the connection. Call it once the body
     * ended or the request settled; a request whose body is still open gets no answer until the server's own
     * read timeout. Answer::none() when no complete answer came.
     */
    public function answer(float $timeout): Answer;

    /** Drops the connection. */
    public function destroy(): void;
}
