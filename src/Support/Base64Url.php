<?php

declare(strict_types=1);

namespace IQStream\Support;

use function base64_encode;
use function rtrim;
use function strtr;

/**
 * @internal
 */
final class Base64Url
{
    /** base64url without padding, as the server's IQStream\Auth\Auth writes it. */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
