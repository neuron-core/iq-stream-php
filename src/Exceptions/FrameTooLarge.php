<?php

declare(strict_types=1);

namespace IQStream\Exceptions;

/**
 * Thrown by send() for a line over the limit, at once: the caller is the one who knows what to send instead.
 * The publisher does not split frames, since only the protocol on top knows how a client puts them back together.
 */
final class FrameTooLarge extends IQError
{
    /**
     * @param int $size bytes of the line, envelope and escapes included, without its newline
     * @param int $limit the limit it had to fit
     */
    public function __construct(
        public readonly int $size,
        public readonly int $limit,
    ) {
        parent::__construct("The line is {$size} bytes; the limit is {$limit}.", errorCode: 'frame_too_large');
    }
}
