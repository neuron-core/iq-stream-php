<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;

use function json_encode;
use function preg_match;
use function strlen;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_LINE_TERMINATORS;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * One frame: the data subscribers receive as one SSE event, and its optional event name.
 */
final class Frame
{
    /** A colon is impossible, which keeps the `iq:` names the server's own. */
    private const EVENT = '/^[A-Za-z0-9_.-]{1,64}$/D';

    /**
     * Non-ASCII text, slashes and line terminators stay unescaped, as JSON.stringify writes them: lines stay small
     * and the server takes its fast path for data without escapes. Bytes that are not UTF-8 become U+FFFD.
     */
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * @param string $data usually JSON, which arrives in the browser as the event's text
     */
    public function __construct(
        public readonly string $data,
        public readonly ?string $event = null,
    ) {
        if ($event !== null && preg_match(self::EVENT, $event) !== 1) {
            throw new InvalidArgumentException('Invalid event name: 1 to 64 characters of A-Z a-z 0-9 _ . -');
        }
    }

    /** The frame as one NDJSON line, newline included. */
    public function line(): string
    {
        $members = $this->event === null ? ['data' => $this->data] : ['event' => $this->event, 'data' => $this->data];

        return json_encode($members, self::JSON) . "\n";
    }

    /** The size the server measures against its limit: the line in bytes, without its newline. */
    public function size(): int
    {
        return strlen($this->line()) - 1;
    }

    /** The line that closes a stream. It carries no data, so no memory limit refuses it. */
    public static function closeLine(Outcome $outcome): string
    {
        return "{\"close\":\"{$outcome->value}\"}\n";
    }
}
