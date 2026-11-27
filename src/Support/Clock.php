<?php

declare(strict_types=1);

namespace IQStream\Support;

/**
 * The time the publisher measures its budgets with, and its pauses. Tests give it a clock of their own, so
 * that retries and `minOpen` take no real time.
 */
interface Clock
{
    /** Seconds on a monotonic clock: only differences mean anything. */
    public function now(): float;

    public function sleep(float $seconds): void;
}
