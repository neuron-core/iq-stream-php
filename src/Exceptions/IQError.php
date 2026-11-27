<?php

declare(strict_types=1);

namespace IQStream\Exceptions;

use IQStream\Answer;
use IQStream\StreamId;
use RuntimeException;

/**
 * Why a stream could not be published: the server refused it, or could not be reached. It carries the stream id,
 * the HTTP status and the server's error code when there are any, and never a token, the app secret or frame
 * data.
 */
class IQError extends RuntimeException implements IQStreamException
{
    /**
     * @param string|null $errorCode the server's error code (`stream_closed`, `frame_too_large`...) or the publisher's own
     *                               (`gap`, `close_timeout`, `unreachable`)
     */
    public function __construct(
        string $message,
        public readonly ?StreamId $streamId = null,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
    }

    /**
     * An error that says what was refused, with the status and the server's code, or why there was no answer.
     */
    public static function refusal(StreamId $stream, string $what, ?Answer $answer = null, ?string $code = null): self
    {
        $answer ??= Answer::none();
        $code ??= $answer->error();
        if ($answer->received()) {
            $detail = "HTTP {$answer->status}" . ($code === null ? '' : ", {$code}");
        } else {
            $detail = ($code ?? 'no answer') . ($answer->failure === null ? '' : ": {$answer->failure}");
        }

        return new self("IQ stream {$stream}: {$what} ({$detail})", $stream, $answer->received() ? $answer->status : null, $code);
    }
}
