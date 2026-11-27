<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit\Transport;

use IQStream\Transport\HttpResponse;
use IQStream\Transport\MalformedResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;
use function substr;

final class HttpResponseTest extends TestCase
{
    private const JSON = '{"lastEventId":2}';

    public function testABodyFramedByItsLengthArrivingInPieces(): void
    {
        $bytes = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\ncontent-length: 17\r\n\r\n" . self::JSON;

        for ($cut = 0; $cut < strlen($bytes); $cut++) {
            $this->assertNull(HttpResponse::parse(substr($bytes, 0, $cut), false), "cut at {$cut}");
        }
        $response = HttpResponse::parse($bytes, false);

        $this->assertNotNull($response);
        $this->assertSame(200, $response->status);
        $this->assertSame(self::JSON, $response->body);
    }

    public function testAChunkedBodyWithAnExtensionAndTrailers(): void
    {
        $bytes = "HTTP/1.1 408 Request Timeout\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "8;name=value\r\n{\"lastEv\r\n9\r\nentId\":2}\r\n0\r\nX-Trailer: 1\r\n\r\n";

        $this->assertNull(HttpResponse::parse(substr($bytes, 0, -2), false));
        $response = HttpResponse::parse($bytes, false);

        $this->assertNotNull($response);
        $this->assertSame(408, $response->status);
        $this->assertSame(self::JSON, $response->body);
    }

    public function testAnInterimResponseComesBeforeTheRealOne(): void
    {
        $response = HttpResponse::parse("HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 17\r\n\r\n" . self::JSON, false);

        $this->assertNotNull($response);
        $this->assertSame(200, $response->status);
    }

    public function testABodyWithoutFramingRunsToTheEndOfTheConnection(): void
    {
        $bytes = "HTTP/1.0 503 Service Unavailable\r\n\r\n" . self::JSON;

        $this->assertNull(HttpResponse::parse($bytes, false));
        $this->assertSame(self::JSON, HttpResponse::parse($bytes, true)?->body);
    }

    public function testNoContentHasNoBody(): void
    {
        $this->assertSame('', HttpResponse::parse("HTTP/1.1 204 No Content\r\n\r\n", false)?->body);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function malformed(): iterable
    {
        yield 'not HTTP' => ["SSH-2.0-OpenSSH_9.6\r\n\r\n", false];
        yield 'HTTP/2' => ["HTTP/2 200\r\n\r\n", false];
        yield 'header without colon' => ["HTTP/1.1 200 OK\r\nbroken\r\n\r\n", false];
        yield 'invalid length' => ["HTTP/1.1 200 OK\r\nContent-Length: -1\r\n\r\n", false];
        yield 'conflicting lengths' => ["HTTP/1.1 200 OK\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\nab", false];
        yield 'invalid chunk size' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n", false];
        yield 'head too large' => ['HTTP/1.1 200 OK' . str_repeat('x', 20000), false];
        yield 'closed in the head' => ["HTTP/1.1 200 OK\r\nContent-", true];
        yield 'closed in the body' => ["HTTP/1.1 200 OK\r\nContent-Length: 17\r\n\r\n{\"last", true];
        yield 'closed in a chunk' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n11\r\n{\"last", true];
    }

    #[DataProvider('malformed')]
    public function testRefusesWhatIsNotAnAnswer(string $bytes, bool $closed): void
    {
        $this->expectException(MalformedResponse::class);

        HttpResponse::parse($bytes, $closed);
    }
}
