<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\ServerUrl;
use IQStream\StreamId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerUrlTest extends TestCase
{
    public function testAPlainServerOnItsOwnPort(): void
    {
        $url = ServerUrl::parse('http://127.0.0.1:8080');

        $this->assertFalse($url->secure);
        $this->assertSame('tcp://127.0.0.1:8080', $url->socketAddress());
        $this->assertSame('127.0.0.1:8080', $url->authority());
        $this->assertSame('/Q2hhdC1zdHJlYW0tMDAwMQ', $url->streamPath(new StreamId('Q2hhdC1zdHJlYW0tMDAwMQ')));
        $this->assertSame('http://127.0.0.1:8080', (string) $url);
    }

    public function testAnHttpsServerOnTheDefaultPortUnderAPathPrefix(): void
    {
        $url = ServerUrl::parse('HTTPS://IQ.Example.com/stream/');

        $this->assertTrue($url->secure);
        $this->assertSame(443, $url->port);
        $this->assertSame('tls://iq.example.com:443', $url->socketAddress());
        $this->assertSame('iq.example.com', $url->authority());
        $this->assertSame('iq.example.com', $url->peerName());
        $this->assertSame('/stream/Q2hhdC1zdHJlYW0tMDAwMQ', $url->streamPath(new StreamId('Q2hhdC1zdHJlYW0tMDAwMQ')));
        $this->assertSame('https://iq.example.com/stream', (string) $url);
    }

    public function testAnIpv6Literal(): void
    {
        $url = ServerUrl::parse('https://[::1]:8443');

        $this->assertSame('tls://[::1]:8443', $url->socketAddress());
        $this->assertSame('[::1]:8443', $url->authority());
        $this->assertSame('::1', $url->peerName());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUrls(): iterable
    {
        yield 'no scheme' => ['127.0.0.1:8080'];
        yield 'other scheme' => ['ws://127.0.0.1:8080'];
        yield 'no host' => ['http://'];
        yield 'credentials' => ['https://user:pass@iq.example.com'];
        yield 'query' => ['https://iq.example.com/?a=1'];
        yield 'fragment' => ['https://iq.example.com/#a'];
        yield 'port zero' => ['http://127.0.0.1:0'];
    }

    #[DataProvider('invalidUrls')]
    public function testRefusesAUrlARequestCannotGoTo(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        ServerUrl::parse($url);
    }
}
