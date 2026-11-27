<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\Support\Clock;

/** A clock whose pauses take no time: they move it forward, and are recorded. */
final class FakeClock implements Clock
{
    private float $now = 1000.0;

    /** @var list<float> */
    public array $sleeps = [];

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            $this->sleeps[] = $seconds;
            $this->now += $seconds;
        }
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
