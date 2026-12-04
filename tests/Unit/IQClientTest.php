<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Credentials;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Exceptions\IQError;
use IQStream\IQClient;
use IQStream\Outcome;
use IQStream\PublisherOptions;
use IQStream\Scope;
use IQStream\StreamId;
use IQStream\Tests\Support\FakeClock;
use IQStream\Tests\Support\FakeStreamServer;
use IQStream\Tests\Support\Fault;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function print_r;
use function time;
use function array_column;
use function array_fill;

final class IQClientTest extends TestCase
{
    private const SECRET = 'test-app-secret-0123456789abcdef0123';

    private const STREAM = 'Q2hhdC1zdHJlYW0tMDAwMQ';

    private FakeStreamServer $server;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->server = new FakeStreamServer();
        $this->clock = new FakeClock();
    }

    public function testATicketHoldsWhatTheBrowserNeedsOnThePublicAddress(): void
    {
        $client = new IQClient('http://iq.internal:8080', $this->credentials(), 'https://stream.example.com/iq');
        $stream = new StreamId(self::STREAM);

        $ticket = $client->ticket($stream, 600);

        $this->assertSame($stream, $ticket->streamId);
        $this->assertSame($this->credentials()->token(Scope::Subscribe, $stream, $ticket->expiresAt), $ticket->token);
        $this->assertSame("https://stream.example.com/iq/{$stream}?token={$ticket->token}", $ticket->url);
        $this->assertEqualsWithDelta(time() + 600, $ticket->expiresAt, 2);
        $this->assertSame(
            json_encode(['streamId' => self::STREAM, 'token' => $ticket->token, 'url' => $ticket->url, 'expiresAt' => $ticket->expiresAt]),
            json_encode($ticket),
        );
    }

    public function testATicketWithoutAStreamIdMakesANewOne(): void
    {
        $client = new IQClient('http://iq.internal:8080', $this->credentials());

        $this->assertNotEquals($client->ticket()->streamId, $client->ticket()->streamId);
        $this->assertStringStartsWith('http://iq.internal:8080/', $client->ticket()->url);
    }

    public function testATokenLivesAPositiveTime(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new IQClient('http://iq.internal:8080', $this->credentials()))->token(Scope::Publish, new StreamId(self::STREAM), 0);
    }

    public function testReserveTakesTheStreamOutOfPending(): void
    {
        $result = $this->client()->reserve(new StreamId(self::STREAM));

        $this->assertSame(200, $result->status);
        $this->assertSame(0, $result->lastEventId);
        $this->assertTrue($this->server->exists);
        $this->assertSame([''], array_column($this->server->requests, 'body'));
    }

    public function testAReservationOfARunThatStartedAlreadyIsAccepted(): void
    {
        $this->server->will(Fault::status(409, 'publisher_active'));

        $this->assertSame(409, $this->client()->reserve(new StreamId(self::STREAM))->status);
    }

    public function testAReservationRetriesAServerThatCannotTakeItNow(): void
    {
        // A cluster whose Redis blinked, or a server still starting; then a connection lost before its answer.
        $this->server->will(Fault::status(503, 'unavailable'), Fault::unreachable());

        $result = $this->client()->reserve(new StreamId(self::STREAM));

        $this->assertSame(200, $result->status);
        $this->assertTrue($this->server->exists);
        // Each try may open the stream: none sends Last-Event-ID.
        $this->assertSame([null, null, null], $this->server->continued('post'));
        $this->assertSame([0.1, 0.2], $this->clock->sleeps);
    }

    public function testAReservationGivesUpAfterThreeSecondsOfUnavailable(): void
    {
        $this->server->will(...array_fill(0, 60, Fault::status(503, 'unavailable')));
        $started = $this->clock->now();

        try {
            $this->client()->reserve(new StreamId(self::STREAM));
            $this->fail('No IQError was thrown.');
        } catch (IQError $error) {
            $this->assertSame(503, $error->status);
            $this->assertSame('unavailable', $error->errorCode);
        }

        // Not the publisher's retry budget: the app often reserves in the request its UI waits on.
        $this->assertSame(3.0, $this->clock->now() - $started);
        $this->assertCount(6, $this->server->requests);
    }

    public function testAReservationTheServerRefusesThrows(): void
    {
        $this->server->will(Fault::status(403, 'forbidden'));

        $this->expectException(IQError::class);
        $this->expectExceptionMessage('IQ stream ' . self::STREAM . ': the server refused the request (HTTP 403, forbidden)');

        $this->client()->reserve(new StreamId(self::STREAM));
    }

    public function testCloseStreamClosesAStreamItNeverPublished(): void
    {
        $this->server->will(Fault::status(503));

        $result = $this->client()->closeStream(new StreamId(self::STREAM));

        $this->assertSame(Outcome::Fail, $this->server->closedWith);
        $this->assertTrue($result->closed);
        $this->assertSame(Outcome::Fail, $result->outcome);
        $this->assertSame([0.1], $this->clock->sleeps);
    }

    public function testCloseStreamLeavesAClosedStreamAsItIs(): void
    {
        $this->server->closeItself('max_duration');

        $result = $this->client()->closeStream(new StreamId(self::STREAM), Outcome::End);

        $this->assertSame(409, $result->status);
        $this->assertSame('max_duration', $result->reason);
    }

    public function testFromEnvironment(): void
    {
        $_ENV['IQ_STREAM_URL'] = 'http://iq.internal:8080';
        $_ENV['IQ_STREAM_APP_KEY'] = 'demo-app';
        $_ENV['IQ_STREAM_APP_SECRET'] = self::SECRET;
        $_ENV['IQ_STREAM_PUBLIC_URL'] = 'https://stream.example.com';
        try {
            $client = IQClient::fromEnvironment();
        } finally {
            unset($_ENV['IQ_STREAM_URL'], $_ENV['IQ_STREAM_APP_KEY'], $_ENV['IQ_STREAM_APP_SECRET'], $_ENV['IQ_STREAM_PUBLIC_URL']);
        }

        $this->assertSame('http://iq.internal:8080', (string) $client->url);
        $this->assertSame('https://stream.example.com', (string) $client->publicUrl);
    }

    public function testFromEnvironmentNeedsTheUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('IQ_STREAM_URL');

        IQClient::fromEnvironment();
    }

    public function testKeepsTheSecretOutOfDumps(): void
    {
        $dump = print_r(new IQClient('http://iq.internal:8080', $this->credentials()), true);

        $this->assertStringContainsString('demo-app', $dump);
        $this->assertStringNotContainsString(self::SECRET, $dump);
    }

    private function credentials(): Credentials
    {
        return new Credentials('demo-app', self::SECRET);
    }

    private function client(): IQClient
    {
        return new IQClient(
            'http://iq.test:8080',
            $this->credentials(),
            options: new PublisherOptions(minOpen: 0),
            transport: $this->server,
            clock: $this->clock,
        );
    }
}
