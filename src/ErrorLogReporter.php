<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\IQError;

use function error_log;

/**
 * The reporter of OnError::Report when none is given: PHP's error log, as error_log() writes it.
 */
final class ErrorLogReporter implements ErrorReporter
{
    public function report(IQError $error): void
    {
        error_log($error->getMessage());
    }
}
