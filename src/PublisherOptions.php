<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;

/**
 * How publishers behave. Durations are in seconds.
 */
final class PublisherOptions
{
    /**
     * @param float $minOpen seconds a stream stays open before its close line goes out, so that a browser that
     *                       subscribes just after a short answer still receives it. Frames are never delayed.
     * @param int $maxFrameBytes the limit one line must fit, measured as the server measures it. Lower it to the
     *                           app's own limit, if it has one.
     * @param ErrorReporter|null $errorReporter hears of each error a publisher gives up on. Unset, OnError::Report
     *                                          writes it to PHP's error log
     * @param float $retryBudget seconds spent retrying a 502, 503, 504 or a refused connection
     * @param float $takeoverBudget seconds spent waiting for the server to let go of a lost request of ours
     *                              (`409 publisher_active`), which it does after its read timeout
     * @param int $replayFrames data frames kept to resend after a lost request
     * @param int $replayBytes bytes of them kept
     */
    public function __construct(
        public readonly float $minOpen = 3.0,
        public readonly int $maxFrameBytes = 65_536,
        public readonly OnError $onError = OnError::Report,
        public readonly ?ErrorReporter $errorReporter = null,
        public readonly float $retryBudget = 10.0,
        public readonly float $takeoverBudget = 65.0,
        public readonly int $replayFrames = 512,
        public readonly int $replayBytes = 4 << 20,
    ) {
        if ($minOpen < 0 || $retryBudget < 0 || $takeoverBudget < 0) {
            throw new InvalidArgumentException('minOpen, retryBudget and takeoverBudget are 0 or more seconds.');
        }
        if ($maxFrameBytes < 1 || $replayFrames < 0 || $replayBytes < 0) {
            throw new InvalidArgumentException('maxFrameBytes is 1 or more; replayFrames and replayBytes are 0 or more.');
        }
    }
}
