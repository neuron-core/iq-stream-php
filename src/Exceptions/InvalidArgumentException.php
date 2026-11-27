<?php

declare(strict_types=1);

namespace IQStream\Exceptions;

/**
 * A value the protocol cannot carry: a malformed stream id, app key, token or server URL.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements IQStreamException
{
}
