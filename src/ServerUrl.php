<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;
use Stringable;

use function is_array;
use function parse_url;
use function rtrim;
use function strtolower;
use function trim;

/**
 * Where the server answers: `http://host:port` or `https://host`, optionally with a path prefix when a
 * reverse proxy serves it under one (`https://example.com/iq`).
 */
final class ServerUrl implements Stringable
{
    private function __construct(
        public readonly bool $secure,
        public readonly string $host,
        public readonly int $port,
        public readonly string $pathPrefix,
    ) {
    }

    public static function parse(string $url): self
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            throw self::invalid();
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw self::invalid();
        }

        $host = $parts['host'] ?? '';
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw self::invalid();
        }

        $secure = $scheme === 'https';
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw self::invalid();
        }

        return new self($secure, strtolower($host), $port, rtrim($parts['path'] ?? '', '/'));
    }

    /** The path a request for this stream goes to. */
    public function streamPath(StreamId $stream): string
    {
        return "{$this->pathPrefix}/{$stream->value}";
    }

    /** The value of the Host header: the port is left out when it is the scheme's own. */
    public function authority(): string
    {
        return $this->port === ($this->secure ? 443 : 80) ? $this->host : "{$this->host}:{$this->port}";
    }

    /** The name the server's certificate must carry: the host, without the brackets of an IPv6 literal. */
    public function peerName(): string
    {
        return trim($this->host, '[]');
    }

    /** The address of the connection, for stream_socket_client(). An IPv6 literal keeps its brackets. */
    public function socketAddress(): string
    {
        return ($this->secure ? 'tls' : 'tcp') . "://{$this->host}:{$this->port}";
    }

    public function __toString(): string
    {
        return ($this->secure ? 'https' : 'http') . "://{$this->authority()}{$this->pathPrefix}";
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException(
            'Invalid server URL: http:// or https://, a host, an optional port and path, and no credentials, query or fragment.',
        );
    }
}
