<?php

declare(strict_types=1);

namespace IQStream\Transport;

use IQStream\Answer;
use IQStream\StreamId;
use SensitiveParameter;

/**
 * What a publisher needs from HTTP. A publisher is written once against this interface; SocketTransport is the
 * implementation that talks to a server, and tests can script their own.
 *
 * `$continues` is the `lastEventId` of the server's last answer for the stream, sent as `Last-Event-ID` by a
 * request that continues it: a server that does not hold that stream refuses it with `409 stream_unknown`,
 * where without the header it would open a new one. Null for a request that may open the stream.
 *
 * Neither method throws for the network: a request that could not reach the server ends in Answer::none().
 */
interface Transport
{
    /** Opens a chunked `POST /<stream>` and sends its head at once. */
    public function open(StreamId $stream, #[SensitiveParameter] string $token, ?int $continues = null): OpenRequest;

    /** A short `POST` with its whole body: a probe, a close line, a batch of lines. */
    public function post(
        StreamId $stream,
        #[SensitiveParameter]
        string $token,
        string $body,
        float $timeout,
        ?int $continues = null,
    ): Answer;
}
