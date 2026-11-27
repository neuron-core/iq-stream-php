<?php

declare(strict_types=1);

namespace IQStream\Transport;

use function count;
use function ctype_digit;
use function ctype_xdigit;
use function explode;
use function hexdec;
use function preg_match;
use function str_contains;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * The part of an HTTP/1.1 response a publisher reads: its status and its body. The server's answers are small
 * JSON objects, framed by Content-Length, chunked, or by the end of the connection.
 *
 * @internal
 */
final class HttpResponse
{
    /** A head larger than this is not the server's. */
    private const MAX_HEAD_BYTES = 16384;

    private function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }

    /**
     * The response in `$bytes`, or null while it is incomplete and the connection is still open.
     *
     * @throws MalformedResponse when the bytes are not an HTTP/1.1 response, or the connection closed before
     *                           the end of one
     */
    public static function parse(string $bytes, bool $connectionClosed): ?self
    {
        $offset = 0;
        while (true) {
            $headEnd = strpos($bytes, "\r\n\r\n", $offset);
            if ($headEnd === false) {
                if ($connectionClosed || strlen($bytes) - $offset > self::MAX_HEAD_BYTES) {
                    throw new MalformedResponse('incomplete response head');
                }

                return null;
            }

            $lines = explode("\r\n", substr($bytes, $offset, $headEnd - $offset));
            if (preg_match('#^HTTP/1\.[01] ([1-5][0-9]{2})(?: |$)#', $lines[0], $match) !== 1) {
                throw new MalformedResponse('not an HTTP/1.1 status line');
            }
            $status = (int) $match[1];
            $offset = $headEnd + 4;

            // An interim response, such as 100 Continue, comes before the real one.
            if ($status < 200 && $status !== 101) {
                continue;
            }

            [$contentLength, $chunked] = self::framing($lines);
            $rest = substr($bytes, $offset);

            if ($status === 204 || $status === 304) {
                return new self($status, '');
            }
            if ($chunked) {
                $body = self::dechunk($rest);
                if ($body === null) {
                    if ($connectionClosed) {
                        throw new MalformedResponse('chunked body cut short');
                    }

                    return null;
                }

                return new self($status, $body);
            }
            if ($contentLength !== null) {
                if (strlen($rest) < $contentLength) {
                    if ($connectionClosed) {
                        throw new MalformedResponse('body shorter than its Content-Length');
                    }

                    return null;
                }

                return new self($status, substr($rest, 0, $contentLength));
            }

            // Neither: the body runs to the end of the connection.
            return $connectionClosed ? new self($status, $rest) : null;
        }
    }

    /**
     * @param list<string> $lines the status line, then the header lines
     *
     * @return array{?int, bool} the Content-Length, and whether the body is chunked
     */
    private static function framing(array $lines): array
    {
        $contentLength = null;
        $chunked = false;
        for ($i = 1, $n = count($lines); $i < $n; $i++) {
            $colon = strpos($lines[$i], ':');
            if ($colon === false) {
                throw new MalformedResponse('header line without a colon');
            }
            $name = strtolower(trim(substr($lines[$i], 0, $colon)));
            $value = trim(substr($lines[$i], $colon + 1));

            if ($name === 'transfer-encoding' && str_contains(strtolower($value), 'chunked')) {
                $chunked = true;
            } elseif ($name === 'content-length') {
                if (!ctype_digit($value) || ($contentLength !== null && $contentLength !== (int) $value)) {
                    throw new MalformedResponse('invalid Content-Length');
                }
                $contentLength = (int) $value;
            }
        }

        return [$contentLength, $chunked];
    }

    /** The decoded body, or null while its last chunk has not arrived. */
    private static function dechunk(string $bytes): ?string
    {
        $body = '';
        $offset = 0;
        while (true) {
            $lineEnd = strpos($bytes, "\r\n", $offset);
            if ($lineEnd === false) {
                return null;
            }
            // A chunk extension, after ';', says nothing a publisher needs.
            $size = trim(explode(';', substr($bytes, $offset, $lineEnd - $offset), 2)[0]);
            if ($size === '' || !ctype_xdigit($size) || strlen($size) > 8) {
                throw new MalformedResponse('invalid chunk size');
            }
            $length = (int) hexdec($size);
            $offset = $lineEnd + 2;

            if ($length === 0) {
                // The body ends with an empty line, after the trailers if there are any.
                if (substr($bytes, $offset, 2) === "\r\n") {
                    return $body;
                }

                return strpos($bytes, "\r\n\r\n", $offset) === false ? null : $body;
            }
            if (strlen($bytes) < $offset + $length + 2) {
                return null;
            }
            $body .= substr($bytes, $offset, $length);
            $offset += $length + 2;
        }
    }
}
