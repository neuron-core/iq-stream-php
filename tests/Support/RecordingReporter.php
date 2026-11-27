<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\ErrorReporter;
use IQStream\Exceptions\IQError;

final class RecordingReporter implements ErrorReporter
{
    /** @var list<IQError> */
    public array $errors = [];

    public function report(IQError $error): void
    {
        $this->errors[] = $error;
    }
}
