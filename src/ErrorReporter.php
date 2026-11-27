<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\IQError;

/**
 * Hears of the error a publisher gave up on, once, after subscribers were told the stream failed. An exception it
 * throws is swallowed: reporting must not break the run either.
 */
interface ErrorReporter
{
    public function report(IQError $error): void;
}
