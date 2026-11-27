<?php

declare(strict_types=1);

namespace IQStream\Tests\Integration;

use IQStream\Outcome;
use IQStream\Scope;
use IQStream\StreamId;
use IQStream\Tests\Support\Subscriber;
use IQStream\Transport\SocketTransport;
use IQStream\Transport\TlsOptions;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function time;
use function usleep;

/**
 * Publishing to a server that answers HTTPS and HTTP/2 itself, as it runs in production.
 */
#[RequiresPhpExtension('openssl')]
final class TlsTest extends IntegrationTestCase
{
    public function testPublishesToAServerWhoseCaItIsGiven(): void
    {
        $server = $this->tlsServer();
        $caFile = $this->certificate()->certificateFile;
        $stream = StreamId::random();
        $subscriber = Subscriber::connect($server, $stream, $this->token($stream, Scope::Subscribe), $caFile);

        $request = (new SocketTransport($server, new TlsOptions(caFile: $caFile)))->open($stream, $this->token($stream));
        // TLS 1.3 session tickets arrive after the handshake and make the socket readable: they are no answer.
        usleep(200_000);
        $this->assertFalse($request->settled());
        $this->assertTrue($request->write("{\"event\":\"token\",\"data\":\"Hello\"}\n"));
        $this->assertTrue($request->write("{\"event\":\"token\",\"data\":\" world\"}\n{\"close\":\"end\"}\n"));
        $request->end();
        $answer = $request->answer(5);

        $this->assertSame(200, $answer->status);
        $this->assertSame(2, $answer->lastEventId());
        $this->assertSame(Outcome::End, $answer->outcome());
        $this->assertSame([
            ['event' => 'token', 'data' => 'Hello'],
            ['event' => 'token', 'data' => ' world'],
            ['event' => 'iq:end', 'data' => '{"lastEventId":2}'],
        ], $subscriber->events());
    }

    public function testRefusesTheServerWithoutItsCa(): void
    {
        $server = $this->tlsServer();
        $stream = StreamId::random();

        $request = (new SocketTransport($server))->open($stream, $this->token($stream));

        $this->assertTrue($request->settled());
        $answer = $request->answer(1);
        $this->assertFalse($answer->received());
        $this->assertStringContainsString('certificate verify failed', (string) $answer->failure);
    }

    private function token(StreamId $stream, Scope $scope = Scope::Publish): string
    {
        return $this->credentials()->token($scope, $stream, time() + 600);
    }
}
