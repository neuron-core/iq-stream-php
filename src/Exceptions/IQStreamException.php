<?php

declare(strict_types=1);

namespace IQStream\Exceptions;

use Throwable;

/**
 * Marks every exception this package throws. None of them carries a token, the app secret or frame data.
 */
interface IQStreamException extends Throwable
{
}
