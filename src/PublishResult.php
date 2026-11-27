<?php

declare(strict_types=1);

namespace IQStream;

/**
 * The server's answer to a stream's publishing, or what the publisher knows when it had none.
 */
final class PublishResult
{
    /**
     * @param int $status the HTTP status; 0 when the publisher gave up without an answer
     * @param int|null $lastEventId how many data frames the stream holds
     * @param string|null $reason why the stream failed, when its outcome is `Fail`
     * @param string|null $error the server's error code, or the publisher's own, when it was refused or gave up
     */
    public function __construct(
        public readonly int $status,
        public readonly ?int $lastEventId = null,
        public readonly bool $closed = false,
        public readonly ?Outcome $outcome = null,
        public readonly ?string $reason = null,
        public readonly ?string $error = null,
    ) {
    }

    public static function fromAnswer(Answer $answer): self
    {
        return new self(
            $answer->status,
            $answer->lastEventId(),
            $answer->closed(),
            $answer->outcome(),
            $answer->reason(),
            $answer->error(),
        );
    }

    public function withError(?string $error): self
    {
        return new self($this->status, $this->lastEventId, $this->closed, $this->outcome, $this->reason, $error);
    }

    /**
     * The same result, for a stream that another request closed: it keeps the status and the code of what went
     * wrong, and says how the stream ended.
     */
    public function closedAs(self $closing): self
    {
        return new self(
            $this->status,
            $closing->lastEventId ?? $this->lastEventId,
            true,
            $closing->outcome ?? $this->outcome,
            $closing->reason ?? $this->reason,
            $this->error,
        );
    }
}
