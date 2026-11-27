<?php

declare(strict_types=1);

namespace IQStream\Tests\Integration;

use IQStream\Outcome;
use IQStream\Scope;
use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Tests\Support\Subscriber;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\SocketTransport;

use function hrtime;
use function str_repeat;
use function time;
use function usleep;

final class PublishTest extends IntegrationTestCase
{
    private const HELLO = "{\"event\":\"token\",\"data\":\"Hello\"}\n";

    private const WORLD = "{\"event\":\"token\",\"data\":\" world\"}\n";

    private const END = "{\"close\":\"end\"}\n";

    public function testPublishesAWholeAnswerOverOneRequest(): void
    {
        $server = $this->server();
        $stream = StreamId::random();
        $subscriber = $this->subscribe($server, $stream);

        $request = (new SocketTransport($server))->open($stream, $this->token($stream));
        $this->assertTrue($request->write(self::HELLO));
        $this->assertTrue($request->write("\n"));
        $this->assertTrue($request->write(self::WORLD . self::END));
        $request->end();
        $answer = $request->answer(5);

        $this->assertSame(200, $answer->status);
        $this->assertSame(2, $answer->lastEventId());
        $this->assertTrue($answer->closed());
        $this->assertSame(Outcome::End, $answer->outcome());
        $this->assertSame([
            ['event' => 'token', 'data' => 'Hello'],
            ['event' => 'token', 'data' => ' world'],
            ['event' => 'iq:end', 'data' => '{"lastEventId":2}'],
        ], $subscriber->events());
    }

    public function testContinuesAStreamAfterTheServerLetGoOfASilentRequest(): void
    {
        $server = $this->shortServer();
        $stream = StreamId::random();
        $subscriber = $this->subscribe($server, $stream);
        $transport = new SocketTransport($server);

        $first = $transport->open($stream, $this->token($stream));
        $this->assertTrue($first->write(self::HELLO));
        // A tool call longer than the server's read timeout: its 408 is waiting when the next line is ready.
        $this->waitUntilSettled($first, 4.0);
        $this->assertFalse($first->write(self::WORLD));
        $timedOut = $first->answer(5);

        $this->assertSame(408, $timedOut->status);
        $this->assertSame('read_timeout', $timedOut->error());
        $this->assertSame(1, $timedOut->lastEventId());
        $this->assertFalse($timedOut->closed());

        $second = $transport->open($stream, $this->token($stream), $timedOut->lastEventId());
        $this->assertTrue($second->write(self::WORLD . self::END));
        $second->end();
        $answer = $second->answer(5);

        $this->assertSame(200, $answer->status);
        $this->assertSame(2, $answer->lastEventId());
        $this->assertSame(Outcome::End, $answer->outcome());
        $this->assertSame([
            ['event' => 'token', 'data' => 'Hello'],
            ['event' => 'token', 'data' => ' world'],
            ['event' => 'iq:end', 'data' => '{"lastEventId":2}'],
        ], $subscriber->events());
    }

    public function testAContinuationOfAStreamTheServerDoesNotHoldIsRefused(): void
    {
        $server = $this->server();
        $stream = StreamId::random();

        $request = (new SocketTransport($server))->open($stream, $this->token($stream), 5);
        $this->waitUntilSettled($request, 2.0);
        $answer = $request->answer(5);

        $this->assertSame(409, $answer->status);
        $this->assertSame('stream_unknown', $answer->error());
    }

    public function testATokenForAnotherStreamIsRefusedBeforeTheBody(): void
    {
        $server = $this->server();

        $request = (new SocketTransport($server))->open(StreamId::random(), $this->token(StreamId::random()));
        $this->waitUntilSettled($request, 2.0);

        $this->assertFalse($request->write(self::HELLO));
        $this->assertSame(403, $request->answer(5)->status);
    }

    public function testAFrameOverTheLimitIsRefusedInTheMiddleOfTheBody(): void
    {
        $server = $this->shortServer();
        $stream = StreamId::random();

        $request = (new SocketTransport($server))->open($stream, $this->token($stream));
        $this->assertTrue($request->write(self::HELLO));
        $this->assertTrue($request->write('{"data":"' . str_repeat('x', 2048) . "\"}\n"));
        $this->waitUntilSettled($request, 2.0);
        $answer = $request->answer(5);

        $this->assertSame(413, $answer->status);
        $this->assertSame('frame_too_large', $answer->error());
    }

    public function testPublishesInBatches(): void
    {
        $server = $this->server();
        $stream = StreamId::random();
        $subscriber = $this->subscribe($server, $stream);
        $transport = new SocketTransport($server);

        $first = $transport->post($stream, $this->token($stream), self::HELLO, 5);
        $this->assertSame(200, $first->status);
        $this->assertSame(1, $first->lastEventId());
        $this->assertFalse($first->closed());

        $second = $transport->post($stream, $this->token($stream), self::WORLD . self::END, 5, $first->lastEventId());
        $this->assertSame(200, $second->status);
        $this->assertSame(2, $second->lastEventId());
        $this->assertTrue($second->closed());

        $this->assertCount(3, $subscriber->events());
    }

    private function token(StreamId $stream, Scope $scope = Scope::Publish): string
    {
        return $this->credentials()->token($scope, $stream, time() + 600);
    }

    private function subscribe(ServerUrl $server, StreamId $stream): Subscriber
    {
        return Subscriber::connect($server, $stream, $this->token($stream, Scope::Subscribe));
    }

    private function waitUntilSettled(OpenRequest $request, float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (!$request->settled()) {
            $this->assertLessThan($deadline, hrtime(true), 'The server never answered.');
            usleep(20_000);
        }
    }
}
