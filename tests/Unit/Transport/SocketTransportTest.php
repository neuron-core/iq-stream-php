<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit\Transport;

use IQStream\Credentials;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\IQClient;
use IQStream\Outcome;
use IQStream\PublisherOptions;
use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Tests\Support\FakeClock;
use IQStream\Tests\Support\FakeServer;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\SocketTransport;
use PHPUnit\Framework\TestCase;

use function explode;
use function fclose;
use function hrtime;
use function str_repeat;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function substr_count;
use function usleep;

final class SocketTransportTest extends TestCase
{
    private const TOKEN = 'eyJzdHJlYW0iOiJ0ZXN0In0.c2lnbmF0dXJl';

    private const HELLO = "{\"data\":\"Hello\"}\n";

    private const WORLD = "{\"event\":\"token\",\"data\":\" world\"}\n";

    public function testWritesEachLineAsOneChunkAndReadsTheAnswer(): void
    {
        $server = FakeServer::start('answer');
        $stream = new StreamId('Q2hhdC1zdHJlYW0tMDAwMQ');

        $request = (new SocketTransport($server->url()))->open($stream, self::TOKEN, 7);
        $this->assertTrue($request->write(self::HELLO));
        $this->assertTrue($request->write(self::WORLD));
        $request->end();
        $answer = $request->answer(5);

        $this->assertSame(200, $answer->status);
        $this->assertSame(2, $answer->lastEventId());
        $this->assertTrue($answer->closed());
        $this->assertSame(Outcome::End, $answer->outcome());

        [$head, $body] = explode("\r\n\r\n", $server->received(), 2);
        $lines = explode("\r\n", $head);
        $this->assertSame('POST /Q2hhdC1zdHJlYW0tMDAwMQ HTTP/1.1', $lines[0]);
        $this->assertContains("Host: 127.0.0.1:{$server->port}", $lines);
        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $lines);
        $this->assertContains('Content-Type: application/x-ndjson', $lines);
        $this->assertContains('Transfer-Encoding: chunked', $lines);
        $this->assertContains('Connection: close', $lines);
        $this->assertContains('Last-Event-ID: 7', $lines);
        $this->assertMatchesRegularExpression('#\r\nUser-Agent: iq-stream-php/\S+\r\n#', "{$head}\r\n");
        $this->assertSame("11\r\n" . self::HELLO . "\r\n22\r\n" . self::WORLD . "\r\n0\r\n\r\n", $body);
    }

    public function testReadsAChunkedAnswer(): void
    {
        $server = FakeServer::start('answer-chunked');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $request->write(self::HELLO);
        $request->end();

        $this->assertSame(2, $request->answer(5)->lastEventId());
    }

    public function testARequestThatMayOpenTheStreamSendsNoLastEventId(): void
    {
        $server = FakeServer::start('answer');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $request->end();
        $request->answer(5);

        $this->assertStringNotContainsString('Last-Event-ID', $server->received());
    }

    public function testAnEmptyWriteSendsNothingAndAWriteAfterTheEndIsRefused(): void
    {
        $server = FakeServer::start('answer');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $this->assertTrue($request->write(''));
        $this->assertTrue($request->write("\n"));
        $request->end();
        $this->assertFalse($request->write(self::HELLO));
        $request->answer(5);

        [, $body] = explode("\r\n\r\n", $server->received(), 2);
        $this->assertSame("1\r\n\n\r\n0\r\n\r\n", $body);
    }

    public function testSeesAnAnswerThatCameBeforeTheEndAndWritesNothingMore(): void
    {
        $server = FakeServer::start('early');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $this->waitUntilSettled($request);

        $this->assertFalse($request->write(self::HELLO));
        $answer = $request->answer(5);
        $this->assertSame(408, $answer->status);
        $this->assertSame('read_timeout', $answer->error());
        $this->assertSame(0, $answer->lastEventId());
        $this->assertFalse($answer->closed());

        // The server held the connection open for a second after it answered: the line never left.
        [, $body] = explode("\r\n\r\n", $server->received(), 2);
        $this->assertSame('', $body);
    }

    public function testAConnectionClosedWithoutAnAnswerGivesNone(): void
    {
        $server = FakeServer::start('silent-close');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $this->waitUntilSettled($request);

        $this->assertFalse($request->write(self::HELLO));
        $answer = $request->answer(5);
        $this->assertFalse($answer->received());
        $this->assertSame('the connection closed without an answer', $answer->failure);
        $server->received();
    }

    public function testGivesUpWaitingForAnAnswerAtTheTimeout(): void
    {
        $server = FakeServer::start('mute');

        $request = (new SocketTransport($server->url()))->open(StreamId::random(), self::TOKEN);
        $request->end();
        $started = hrtime(true);
        $answer = $request->answer(0.3);
        $waited = (hrtime(true) - $started) / 1e9;

        $this->assertFalse($answer->received());
        $this->assertSame('no answer in time', $answer->failure);
        $this->assertGreaterThanOrEqual(0.29, $waited);
        $this->assertLessThan(1.5, $waited);
    }

    public function testAWriteToAServerThatStoppedReadingTimesOut(): void
    {
        $server = FakeServer::start('stall');

        $request = (new SocketTransport($server->url(), writeTimeout: 0.3))->open(StreamId::random(), self::TOKEN);
        $line = '{"data":"' . str_repeat('x', 65536) . "\"}\n";
        $writes = 0;
        while ($request->write($line)) {
            // Loopback buffers hold a few megabytes at most.
            $this->assertLessThan(2000, ++$writes);
        }

        $this->assertTrue($request->settled());
        $this->assertSame('write timed out: the server stopped reading', $request->answer(0.1)->failure);
    }

    public function testAServerThatCannotBeReachedGivesASettledRequestAndNoAnswer(): void
    {
        $url = ServerUrl::parse('http://127.0.0.1:' . $this->closedPort());

        $request = (new SocketTransport($url))->open(StreamId::random(), self::TOKEN);

        $this->assertTrue($request->settled());
        $this->assertFalse($request->write(self::HELLO));
        $answer = $request->answer(1);
        $this->assertFalse($answer->received());
        $this->assertStringStartsWith("cannot connect to {$url}", (string) $answer->failure);
    }

    public function testPostsAWholeBodyWithItsLength(): void
    {
        $server = FakeServer::start('answer');
        $body = self::HELLO . "{\"close\":\"end\"}\n";

        $answer = (new SocketTransport($server->url()))->post(StreamId::random(), self::TOKEN, $body, 5, 3);

        $this->assertSame(200, $answer->status);
        [$head, $sent] = explode("\r\n\r\n", $server->received(), 2);
        $this->assertStringContainsString("\r\nContent-Length: " . strlen($body) . "\r\n", $head);
        $this->assertStringContainsString("\r\nLast-Event-ID: 3", $head);
        $this->assertStringNotContainsString('Transfer-Encoding', $head);
        $this->assertSame($body, $sent);
    }

    public function testAPostReadsAnAnswerThatCameBeforeItsBody(): void
    {
        $server = FakeServer::start('early');

        $answer = (new SocketTransport($server->url()))->post(StreamId::random(), self::TOKEN, self::HELLO, 5);

        $this->assertSame(408, $answer->status);
        $server->received();
    }

    public function testAReservationAnswered503IsRetriedOnANewConnection(): void
    {
        $server = FakeServer::start('unavailable-then-answer');
        $clock = new FakeClock();

        $result = $this->client($server, $clock)->reserve(StreamId::random());

        $this->assertSame(200, $result->status);
        $this->assertSame([0.1], $clock->sleeps);
        // The 503 said Connection: close, and its connection was held open: nothing more was written to it.
        [$first, $second] = $server->connections();
        $this->assertSame(1, substr_count($first, 'POST /'));
        $this->assertStringEndsWith("\r\n\r\n", $first);
        $this->assertSame(1, substr_count($second, 'POST /'));
        $this->assertStringNotContainsString('Last-Event-ID', $first . $second);
    }

    public function testAPublisherContinuesOnANewConnectionAfterAnAnswer(): void
    {
        $server = FakeServer::start('answer-then-continue');

        $publisher = $this->client($server, new FakeClock())->publisher(StreamId::random());
        $publisher->send('Hello');
        $result = $publisher->close();

        $this->assertTrue($result->closed);
        $this->assertSame(1, $result->lastEventId);
        $this->assertSame(2, $publisher->requests());
        [$first, $second] = $server->connections();
        $this->assertSame(1, substr_count($first, 'POST /'));
        // The continuation: a request of its own on a new connection, with the lastEventId of the 408, and the frame
        // the 408 said the stream did not hold.
        [$head, $body] = explode("\r\n\r\n", $second, 2);
        $this->assertStringStartsWith('POST /', $head);
        $this->assertStringContainsString("\r\nLast-Event-ID: 0", $head);
        $this->assertStringContainsString("{\"data\":\"Hello\"}\n{\"close\":\"end\"}\n", $body);
    }

    public function testATokenThatWouldBreakItsHeaderIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SocketTransport(ServerUrl::parse('http://127.0.0.1:1')))->open(StreamId::random(), "token\r\nX-Evil: 1");
    }

    public function testANegativeLastEventIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SocketTransport(ServerUrl::parse('http://127.0.0.1:1')))->open(StreamId::random(), self::TOKEN, -1);
    }

    private function waitUntilSettled(OpenRequest $request): void
    {
        $deadline = hrtime(true) + 3_000_000_000;
        while (!$request->settled()) {
            $this->assertLessThan($deadline, hrtime(true), 'The request never settled.');
            usleep(10_000);
        }
    }

    private function client(FakeServer $server, FakeClock $clock): IQClient
    {
        return new IQClient(
            $server->url(),
            new Credentials('demo-app', 'test-app-secret-0123456789abcdef0123'),
            options: new PublisherOptions(minOpen: 0),
            clock: $clock,
        );
    }

    private function closedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
