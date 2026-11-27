<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Support\Base64Url;
use Stringable;

use function preg_match;
use function random_bytes;

/**
 * A stream's id: 16 to 128 characters of the base64url alphabet. Never reuse an id for a second answer.
 */
final class StreamId implements Stringable
{
    private const PATTERN = '/^[A-Za-z0-9_-]{16,128}$/D';

    public readonly string $value;

    public function __construct(string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('Invalid stream id: 16 to 128 characters of A-Z a-z 0-9 _ -.');
        }

        $this->value = $value;
    }

    /** 128 random bits as base64url: 22 characters. */
    public static function random(): self
    {
        return new self(Base64Url::encode(random_bytes(16)));
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
