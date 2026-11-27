<?php

declare(strict_types=1);

namespace IQStream\Transport;

use RuntimeException;

/**
 * Bytes that are not the HTTP/1.1 response the server sends. The transport turns it into Answer::none().
 *
 * @internal
 */
final class MalformedResponse extends RuntimeException
{
}
