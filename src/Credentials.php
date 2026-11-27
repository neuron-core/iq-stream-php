<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Support\Base64Url;
use SensitiveParameter;

use function hash_hmac;
use function json_encode;
use function preg_match;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * An app's key and secret, and the stream tokens they sign. The secret belongs to the backend and never
 * reaches a browser: the browser gets a subscribe token instead.
 */
final class Credentials
{
    /** The server refuses to start with a shorter secret, so none could ever sign a valid token. */
    public const MIN_SECRET_BYTES = 32;

    /** Printable ASCII from 0x21 to 0x7E, as the server accepts app keys. */
    private const APP_KEY = '/^[!-~]{1,256}$/D';

    public readonly string $appKey;

    private readonly string $secret;

    public function __construct(string $appKey, #[SensitiveParameter] string $secret)
    {
        if (preg_match(self::APP_KEY, $appKey) !== 1) {
            throw new InvalidArgumentException('Invalid app key: 1 to 256 printable ASCII characters without spaces.');
        }

        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException('Invalid app secret: at least ' . self::MIN_SECRET_BYTES . ' bytes.');
        }

        $this->appKey = $appKey;
        $this->secret = $secret;
    }

    /**
     * A token for one scope of one stream, valid until `$expiresAt` (Unix seconds). It is built byte for byte
     * as the server's IQStream\Auth\Auth::mint builds it, and as the JS and Python clients do.
     */
    public function token(Scope $scope, StreamId $stream, int $expiresAt): string
    {
        $claims = json_encode(
            ['app_key' => $this->appKey, 'stream' => $stream->value, 'exp' => $expiresAt],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $body = Base64Url::encode($claims);

        return $body . '.' . Base64Url::encode(hash_hmac('sha256', "{$scope->value}.{$body}", $this->secret, true));
    }

    /**
     * Keeps the secret out of var_dump() and print_r().
     *
     * @return array{appKey: string}
     */
    public function __debugInfo(): array
    {
        return ['appKey' => $this->appKey];
    }
}
