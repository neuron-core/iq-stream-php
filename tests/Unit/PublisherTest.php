<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Answer;
use IQStream\Credentials;
use IQStream\Exceptions\FrameTooLarge;
use IQStream\Exceptions\IQError;
use IQStream\Frame;
use IQStream\IQClient;
use IQStream\Outcome;
use IQStream\Publisher;
use IQStream\PublisherOptions;
use IQStream\PublishResult;
use IQStream\StreamId;
use IQStream\Tests\Support\FakeClock;
use IQStream\Tests\Support\FakeStreamServer;
use IQStream\Tests\Support\Fault;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_fill;
use function str_repeat;

final class PublisherTest extends TestCase
{
    private const STREAM = 'Q2hhdC1zdHJlYW0tMDAwMQ';

    private FakeStreamServer $server;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->server = new FakeStreamServer();
        $this->clock = new FakeClock();
    }

    public function testPublishesEveryFrameOverOneRequest(): void
    {
        $publisher = $this->publisher();

        $this->assertTrue($publisher->send('Hello'));
        $this->assertTrue($publisher->send(' world', 'token'));
        $result = $publisher->close();

        $this->assertSame(['Hello', ' world'], $this->server->data());
        $this->assertSame(Outcome::End, $this->server->closedWith);
        $this->assertSame(1, $publisher->requests());
        $this->assertSame([null], $this->server->continued('open'));
        $this->assertSame([], $this->server->continued('post'));
        $this->assertSame(200, $result->status);
        $this->assertSame(2, $result->lastEventId);
        $this->assertTrue($result->closed);
        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertNull($result->error);
        $this->assertSame(2, $publisher->framesSent());
    }

    public function testACloseIsFinalAndReturnsTheSameResultAgain(): void
    {
        $publisher = $this->publisher();
        $publisher->send('Hello');
        $result = $publisher->close();

        $this->assertFalse($publisher->alive());
        $this->assertFalse($publisher->send('late'));
        $this->assertSame($result, $publisher->close(Outcome::Fail));
        $this->assertSame(['Hello'], $this->server->data());
    }

    public function testHoldsTheCloseLineUntilTheStreamIsMinOpenOld(): void
    {
        $publisher = $this->publisher(new PublisherOptions(minOpen: 3.0));
        $this->clock->advance(1.0);
        $publisher->send('Hello');

        $publisher->close();

        $this->assertSame([2.0], $this->clock->sleeps);
    }

    public function testContinuesAfterTheServerLetGoOfASilentRequest(): void
    {
        $this->server->will(Fault::timeoutAfter(2));
        $publisher = $this->publisher();

        $publisher->send('a');
        $publisher->send('b');
        // A tool call longer than the read timeout: the 408 is waiting when the next frame is ready.
        $this->assertTrue($publisher->send('c'));
        $publisher->close();

        $this->assertSame(['a', 'b', 'c'], $this->server->data());
        $this->assertSame(2, $publisher->requests());
        $this->assertSame([null, 2], $this->server->continued('open'));
        $this->assertSame([], $this->server->continued('post'));
        $this->assertSame([], $this->clock->sleeps);
    }

    public function testResendsExactlyTheFramesALostConnectionDidNotDeliver(): void
    {
        // b and c vanish in the buffers of a connection that breaks; the question that follows is answered; then the
        // resend of b, c and d breaks after b.
        $this->server->will(Fault::lostAfter(3, 1), null, Fault::dropInWrite(0, 1));
        $publisher = $this->publisher();

        foreach (['a', 'b', 'c', 'd'] as $data) {
            $this->assertTrue($publisher->send($data));
        }
        $result = $publisher->close();

        $this->assertSame(['a', 'b', 'c', 'd'], $this->server->data());
        $this->assertSame(4, $result->lastEventId);
        $this->assertSame([null, 1, 2], $this->server->continued('open'));
        // A lost connection is asked about with an empty POST, which the server answers with the stream's state: at
        // once the first time, and after a pause when the request that followed was lost straight away too, as part of
        // the same outage.
        $this->assertSame(['', ''], $this->postBodies());
        $this->assertSame([0.2], $this->clock->sleeps);
    }

    public function testWaitsOutAServerThatSaysNotNow(): void
    {
        $this->server->will(Fault::status(503), Fault::status(503));
        $publisher = $this->publisher();

        $this->assertTrue($publisher->send('a'));
        $publisher->close();

        $this->assertSame(['a'], $this->server->data());
        $this->assertSame([0.1, 0.2], $this->clock->sleeps);
    }

    public function testGivesUpOnAnUnreachableServerAfterItsRetryBudget(): void
    {
        $this->server->will(...array_fill(0, 60, Fault::unreachable()));
        $publisher = $this->publisher();
        $started = $this->clock->now();

        $error = $this->thrown(static fn (): bool => $publisher->send('a'));

        $this->assertFalse($publisher->alive());
        $this->assertSame($error, $publisher->error());
        $this->assertSame('unreachable', $error->errorCode);
        $this->assertNull($error->status);
        $this->assertStringContainsString('Connection refused', $error->getMessage());
        // 10 s of retries, then 3 s at most to tell subscribers.
        $this->assertLessThanOrEqual(13.0, $this->clock->now() - $started);
        $this->assertGreaterThan(9.0, $this->clock->now() - $started);
    }

    public function testEverySendAndCloseAfterGivingUpThrowsTheSameErrorAndSendsNothing(): void
    {
        $this->server->will(Fault::status(403, 'forbidden'));
        $publisher = $this->publisher();
        $error = $this->thrown(static fn (): bool => $publisher->send('a'));
        $requests = $this->server->requests;

        $this->assertSame($error, $this->thrown(static fn (): bool => $publisher->send('b')));
        $this->assertSame($error, $this->thrown(static fn (): bool => $publisher->keepalive()));
        $this->assertSame($error, $this->thrown(static fn (): PublishResult => $publisher->close()));
        $this->assertSame($requests, $this->server->requests);
        $this->assertSame(403, $error->status);
        $this->assertSame('forbidden', $error->errorCode);
        $this->assertSame(self::STREAM, (string) $error->streamId);
        $this->assertSame('IQ stream ' . self::STREAM . ': the server refused the request (HTTP 403, forbidden)', $error->getMessage());
    }

    public function testWaitsForTheServerToLetGoOfALostRequestWithinItsOwnBudget(): void
    {
        $this->server->will(...array_fill(0, 80, Fault::status(409, 'publisher_active')));
        $publisher = $this->publisher();
        $started = $this->clock->now();

        $error = $this->thrown(static fn (): bool => $publisher->send('a'));

        $elapsed = $this->clock->now() - $started;
        $this->assertGreaterThan(60.0, $elapsed);
        $this->assertLessThanOrEqual(68.0, $elapsed);
        $this->assertSame(409, $error->status);
        $this->assertSame('publisher_active', $error->errorCode);
    }

    public function testAStreamTheServerNoLongerHoldsEndsThePublisherWithoutAClose(): void
    {
        $this->server->will(Fault::answerAfter(1, new Answer(408, ['lastEventId' => 1, 'closed' => false, 'error' => 'read_timeout'])));
        $publisher = $this->publisher();
        $publisher->send('a');
        $this->server->restart();

        $error = $this->thrown(static fn (): bool => $publisher->send('b'));

        $this->assertSame('stream_unknown', $error->errorCode);
        $this->assertSame(409, $error->status);
        $this->assertSame([null, 1], $this->server->continued('open'));
        // Nothing to close: the server does not hold the stream.
        $this->assertSame([], $this->server->continued('post'));
    }

    public function testAStreamLostWithItsServerIsReportedAndNeverOpenedAgain(): void
    {
        // The server that ran the stream crashed: its requests get 503 until the others remove it, then the stream
        // is unknown.
        $this->server->will(
            Fault::answerAfter(1, new Answer(408, ['lastEventId' => 1, 'closed' => false, 'error' => 'read_timeout'])),
            ...array_fill(0, 4, Fault::status(503, 'unavailable')),
        );
        $publisher = $this->publisher();
        $publisher->send('a');
        $this->server->restart();

        $error = $this->thrown(static fn (): bool => $publisher->send('b'));

        $this->assertSame(409, $error->status);
        $this->assertSame('stream_unknown', $error->errorCode);
        $this->assertFalse($this->server->exists);
        // Only the first request may open the stream: the continuation and every question after it carry the
        // lastEventId of the 408.
        $this->assertSame([null, 1, 1, 1, 1, 1], array_column($this->server->requests, 'continues'));
    }

    public function testGivesUpWhenTheReplayBufferCannotBridgeTheGap(): void
    {
        $this->server->will(Fault::lostAfter(3, 1));
        $publisher = $this->publisher(new PublisherOptions(minOpen: 0, replayFrames: 1));

        foreach (['a', 'b', 'c'] as $data) {
            $publisher->send($data);
        }
        $error = $this->thrown(static fn (): bool => $publisher->send('d'));

        $this->assertSame('gap', $error->errorCode);
        // The stream is closed with fail, so that no browser gets an answer with a hole in it.
        $this->assertSame(Outcome::Fail, $this->server->closedWith);
        $this->assertSame(['a'], $this->server->data());
    }

    public function testARefusalEndsThePublisherWithoutAClose(): void
    {
        $this->server->will(Fault::status(403, 'forbidden'));
        $publisher = $this->publisher();

        $error = $this->thrown(static fn (): bool => $publisher->send('a'));

        $this->assertSame(403, $error->status);
        // Bad credentials leave nothing to close.
        $this->assertSame([], $this->server->continued('post'));
        $this->assertNull($this->server->closedWith);
    }

    public function testALineTheServerRefusesClosesTheStreamWithFail(): void
    {
        $this->server->will(Fault::answerAfter(1, new Answer(413, ['lastEventId' => 1, 'closed' => false, 'error' => 'frame_too_large'])));
        $publisher = $this->publisher();
        $publisher->send('a');

        $error = $this->thrown(static fn (): bool => $publisher->send('b'));

        $this->assertSame(413, $error->status);
        $this->assertSame('frame_too_large', $error->errorCode);
        // A refused line leaves the stream open: it is closed with fail before the error is thrown.
        $this->assertSame(["{\"close\":\"fail\"}\n"], $this->postBodies());
        $this->assertSame(Outcome::Fail, $this->server->closedWith);
    }

    public function testAFrameOverTheLimitIsThrownAndThePublisherGoesOn(): void
    {
        $publisher = $this->publisher(new PublisherOptions(minOpen: 0, maxFrameBytes: 64));

        try {
            $publisher->send(str_repeat('x', 100));
            $this->fail('FrameTooLarge was not thrown.');
        } catch (FrameTooLarge $tooLarge) {
            $this->assertSame(111, $tooLarge->size);
            $this->assertSame(64, $tooLarge->limit);
        }

        $this->assertTrue($publisher->alive());
        $this->assertSame(111, $publisher->frameSize(str_repeat('x', 100)));
        $this->assertTrue($publisher->send('ok'));
        $this->assertSame(['ok'], $this->server->data());
    }

    public function testACloseWhoseAnswerWasLostIsFoundClosedByTheQuestionAfterIt(): void
    {
        $this->server->will(Fault::loseAnswer());
        $publisher = $this->publisher();
        $publisher->send('a');

        $result = $publisher->close();

        $this->assertTrue($result->closed);
        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertNull($result->error);
    }

    public function testAStreamTheServerClosedOnItsOwnEndsThePublisher(): void
    {
        $this->server->will(Fault::answerAfter(1, new Answer(408, ['lastEventId' => 1, 'closed' => false, 'error' => 'read_timeout'])));
        $publisher = $this->publisher();
        $publisher->send('a');
        // Silent past the idle timeout too.
        $this->server->closeItself('publisher_idle');

        $error = $this->thrown(static fn (): bool => $publisher->send('b'));

        $this->assertSame(409, $error->status);
        $this->assertSame('stream_closed', $error->errorCode);
        $this->assertSame(Outcome::Fail, $this->server->closedWith);
    }

    public function testAKeepaliveContinuesARequestTheServerLetGoOf(): void
    {
        $this->server->will(Fault::timeoutAfter(1));
        $publisher = $this->publisher();
        $publisher->send('a');

        $this->assertTrue($publisher->keepalive());

        $this->assertSame(2, $publisher->requests());
        $publisher->send('b');
        $publisher->close();
        $this->assertSame(['a', 'b'], $this->server->data());
    }

    public function testAbortLeavesTheStreamOpen(): void
    {
        $publisher = $this->publisher();
        $publisher->send('a');

        $publisher->abort();
        unset($publisher);

        $this->assertNull($this->server->closedWith);
        $this->assertSame([], $this->server->continued('post'));
    }

    public function testAPublisherDroppedWithoutCloseClosesItsStreamWithFail(): void
    {
        $publisher = $this->publisher();
        $publisher->send('a');

        unset($publisher);

        $this->assertSame(Outcome::Fail, $this->server->closedWith);
    }

    public function testPublishSendsEveryFrameAndClosesWithEnd(): void
    {
        $frames = (static function (): iterable {
            yield 'a';
            yield new Frame('b', 'token');
        })();

        $result = $this->client()->publish(new StreamId(self::STREAM), $frames);

        $this->assertSame(Outcome::End, $result->outcome);
        $this->assertSame(['{"data":"a"}', '{"event":"token","data":"b"}'], $this->server->frames);
    }

    public function testPublishClosesWithFailWhenTheFramesThrow(): void
    {
        $frames = (static function (): iterable {
            yield 'a';

            throw new RuntimeException('The model failed.');
        })();

        try {
            $this->client()->publish(new StreamId(self::STREAM), $frames);
            $this->fail('The exception was not rethrown.');
        } catch (RuntimeException $thrown) {
            $this->assertSame('The model failed.', $thrown->getMessage());
        }

        $this->assertSame(Outcome::Fail, $this->server->closedWith);
        $this->assertSame(['a'], $this->server->data());
    }

    public function testPublishThrowsTheErrorThePublisherGaveUpOn(): void
    {
        $this->server->will(Fault::status(403, 'forbidden'));

        $error = $this->thrown(fn (): PublishResult => $this->client()->publish(new StreamId(self::STREAM), ['a', 'b']));

        $this->assertSame(403, $error->status);
    }

    private function client(?PublisherOptions $options = null): IQClient
    {
        return new IQClient(
            'http://iq.test:8080',
            new Credentials('demo-app', 'test-app-secret-0123456789abcdef0123'),
            options: $options ?? new PublisherOptions(minOpen: 0),
            transport: $this->server,
            clock: $this->clock,
        );
    }

    private function publisher(?PublisherOptions $options = null): Publisher
    {
        return $this->client($options)->publisher(new StreamId(self::STREAM));
    }

    /** The error a call throws, which fails the test when it throws none. */
    private function thrown(callable $call): IQError
    {
        try {
            $call();
        } catch (IQError $error) {
            return $error;
        }

        $this->fail('No IQError was thrown.');
    }

    /** @return list<string> */
    private function postBodies(): array
    {
        $bodies = [];
        foreach ($this->server->requests as $request) {
            if ($request['kind'] === 'post') {
                $bodies[] = $request['body'];
            }
        }

        return $bodies;
    }
}
