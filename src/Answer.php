<?php

declare(strict_types=1);

namespace IQStream;

use JsonException;

use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function ltrim;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/**
 * The server's answer to one request. `status` is 0 when the connection gave none, and `failure` then says
 * why when the transport knows: refused connection, failed TLS handshake, timeout, garbled answer.
 */
final class Answer
{
    /**
     * @param array<array-key, mixed> $body the JSON object the server answered with, members it may add included
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body = [],
        public readonly ?string $failure = null,
    ) {
    }

    public static function none(?string $failure = null): self
    {
        return new self(0, [], $failure);
    }

    /** An answer whose body is not a JSON object keeps its status, with an empty body. */
    public static function fromResponse(int $status, string $content): self
    {
        // A JSON array would decode to a PHP array too: only an object is an answer's body.
        if (!str_starts_with(ltrim($content), '{')) {
            return new self($status);
        }

        try {
            $body = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = [];
        }

        return new self($status, is_array($body) ? $body : []);
    }

    /** False when the request ended without an answer. */
    public function received(): bool
    {
        return $this->status !== 0;
    }

    /** How many data frames the stream holds. */
    public function lastEventId(): ?int
    {
        $value = $this->body['lastEventId'] ?? null;

        return is_int($value) ? $value : null;
    }

    public function closed(): bool
    {
        return ($this->body['closed'] ?? null) === true || $this->error() === 'stream_closed';
    }

    public function outcome(): ?Outcome
    {
        $value = $this->body['outcome'] ?? null;

        return is_string($value) ? Outcome::tryFrom($value) : null;
    }

    /** Why the stream failed, when its outcome is `Fail`. */
    public function reason(): ?string
    {
        $value = $this->body['reason'] ?? null;

        return is_string($value) ? $value : null;
    }

    /** The server's error code: `read_timeout`, `stream_closed`, `publisher_active`, `frame_too_large`... */
    public function error(): ?string
    {
        $value = $this->body['error'] ?? null;

        return is_string($value) ? $value : null;
    }

    /** No answer, or one that says "not now": the stream may still be there, so ask again. */
    public function retryable(): bool
    {
        return in_array($this->status, [0, 502, 503, 504], true)
            || ($this->status === 409 && $this->error() === 'publisher_active');
    }

    /** A 200 or 408 that does not say how many frames the stream holds cannot be acted on: it counts as none. */
    public function usable(): self
    {
        if (($this->status === 200 || $this->status === 408) && !$this->closed() && $this->lastEventId() === null) {
            return self::none('the answer does not say what the stream holds');
        }

        return $this;
    }
}
