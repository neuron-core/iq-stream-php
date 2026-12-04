<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Exceptions\IQError;
use IQStream\Support\Channel;
use IQStream\Support\Clock;
use IQStream\Support\SystemClock;
use IQStream\Transport\SocketTransport;
use IQStream\Transport\TlsOptions;
use IQStream\Transport\Transport;
use Throwable;

use function get_debug_type;
use function getenv;
use function is_string;
use function min;
use function time;

/**
 * The backend's client of an IQ-Stream server: it mints tokens, hands out tickets and publishes streams.
 *
 * It is given the app secret, so it belongs to the backend and never to a browser. It holds no connection until a
 * publisher or a request needs one.
 */
final class IQClient
{
    /** The furthest a token may expire that the server accepts by default (MAX_TOKEN_TTL_S). */
    public const DEFAULT_TOKEN_TTL = 3600;

    /**
     * How long reserve() retries a server that cannot take it now: a cluster whose Redis blinked, a server still
     * starting, a slow registry call. Short, since an app often reserves in the request its UI waits on.
     */
    private const RESERVE_RETRY = 3.0;

    /** How this backend reaches the server. */
    public readonly ServerUrl $url;

    /** The address in tickets: how browsers reach the server. */
    public readonly ServerUrl $publicUrl;

    private readonly Transport $transport;

    /**
     * @param ServerUrl|string $url how this backend reaches the server: `http://iq.internal:8080`
     * @param ServerUrl|string|null $publicUrl how browsers reach it, when that is another address
     * @param TlsOptions $tls how an `https://` server's certificate is checked
     * @param Transport|null $transport how requests are sent; SocketTransport unless given
     * @param Clock $clock what budgets and pauses are measured with, for tests
     */
    public function __construct(
        ServerUrl|string $url,
        private readonly Credentials $credentials,
        ServerUrl|string|null $publicUrl = null,
        private readonly PublisherOptions $options = new PublisherOptions(),
        TlsOptions $tls = new TlsOptions(),
        ?Transport $transport = null,
        private readonly Clock $clock = new SystemClock(),
    ) {
        $this->url = $url instanceof ServerUrl ? $url : ServerUrl::parse($url);
        $this->publicUrl = match (true) {
            $publicUrl instanceof ServerUrl => $publicUrl,
            is_string($publicUrl) => ServerUrl::parse($publicUrl),
            default => $this->url,
        };
        $this->transport = $transport ?? new SocketTransport($this->url, $tls);
    }

    /**
     * A client configured by the environment: IQ_STREAM_URL, IQ_STREAM_APP_KEY, IQ_STREAM_APP_SECRET, and
     * IQ_STREAM_PUBLIC_URL when browsers reach the server elsewhere.
     */
    public static function fromEnvironment(
        PublisherOptions $options = new PublisherOptions(),
        TlsOptions $tls = new TlsOptions(),
    ): self {
        $url = self::env('IQ_STREAM_URL');
        if ($url === null) {
            throw new InvalidArgumentException('Set IQ_STREAM_URL to the address this backend reaches the server on.');
        }

        return new self(
            $url,
            new Credentials(self::env('IQ_STREAM_APP_KEY') ?? '', self::env('IQ_STREAM_APP_SECRET') ?? ''),
            self::env('IQ_STREAM_PUBLIC_URL'),
            $options,
            $tls,
        );
    }

    /** The publisher of one stream. Its request to the server opens at once. */
    public function publisher(StreamId $stream): Publisher
    {
        return new Publisher($this->channel($stream), $this->options, $this->clock);
    }

    /**
     * Publishes a whole stream: each item of `$frames` is a frame, a string or a Frame with an event name. The
     * stream closes with `end` once they are all sent, or with `fail` when `$frames` throws, which goes on.
     *
     * @param iterable<string|Frame> $frames
     *
     * @throws IQError when publishing fails: the server refused the stream, or could not be reached
     */
    public function publish(StreamId $stream, iterable $frames): PublishResult
    {
        $publisher = $this->publisher($stream);
        try {
            foreach ($frames as $frame) {
                match (true) {
                    $frame instanceof Frame => $publisher->send($frame->data, $frame->event),
                    is_string($frame) => $publisher->send($frame),
                    default => throw new InvalidArgumentException('A frame is a string or a Frame, not ' . get_debug_type($frame) . '.'),
                };
            }
        } catch (Throwable $thrown) {
            try {
                $publisher->close(Outcome::Fail);
            } catch (IQError) {
                // What was thrown first is the error to see: from $frames, or the publisher's own.
            }

            throw $thrown;
        }

        return $publisher->close();
    }

    /**
     * What a browser needs to subscribe. Without a stream id, a new one is made.
     *
     * @param int $ttl seconds the subscribe token lives; the server refuses more than its MAX_TOKEN_TTL_S
     */
    public function ticket(?StreamId $stream = null, int $ttl = self::DEFAULT_TOKEN_TTL): Ticket
    {
        $stream ??= StreamId::random();
        $expiresAt = $this->expiry($ttl);
        $token = $this->credentials->token(Scope::Subscribe, $stream, $expiresAt);

        return new Ticket($stream, $token, "{$this->publicUrl}/{$stream}?token={$token}", $expiresAt);
    }

    /**
     * A token of either scope. The Subscribe one is what a browser subscribes with.
     *
     * @param int $ttl seconds the token lives; the server refuses more than its MAX_TOKEN_TTL_S
     */
    public function token(Scope $scope, StreamId $stream, int $ttl = self::DEFAULT_TOKEN_TTL): string
    {
        return $this->credentials->token($scope, $stream, $this->expiry($ttl));
    }

    /**
     * Takes a stream out of `pending` with one empty request, for a run that waits in a queue: from then on the
     * stream waits the server's idle timeout for its publisher, not its pending timeout. A server that cannot take
     * it now, or a lost connection, is retried for up to three seconds.
     *
     * @throws IQError when the server refuses it, or cannot take it within three seconds
     */
    public function reserve(StreamId $stream): PublishResult
    {
        $channel = $this->channel($stream);
        $until = $this->clock->now() + self::RESERVE_RETRY;
        for ($tries = 0; ; $tries++) {
            // Without Last-Event-ID, each try may open the stream: one whose answer was lost is found by the next.
            $answer = $channel->post('', Channel::POST_TIMEOUT, null);
            $left = $until - $this->clock->now();
            // publisher_active is an answer here, not a "not now": the run has started.
            if (!$answer->retryable() || $answer->status === 409 || $left <= 0) {
                break;
            }
            // The last try goes out as the time is up.
            $this->clock->sleep(min(Channel::backoff($tries), $left));
        }

        // publisher_active: the run has started already, which is as good as reserved.
        return $this->accept($stream, $answer, 'publisher_active');
    }

    /**
     * Closes a stream from a process that never had its publisher, such as a queued job's failure handler, so that
     * subscribers hear of it at once. A stream that is closed already is left as it is.
     *
     * @throws IQError when the server refuses it
     */
    public function closeStream(StreamId $stream, Outcome $outcome = Outcome::Fail): PublishResult
    {
        $answer = $this->channel($stream)->postWithin(Frame::closeLine($outcome), $this->options->retryBudget);

        return $this->accept($stream, $answer, 'stream_closed');
    }

    /** Keeps the secret out of var_dump() and print_r(). */
    public function __debugInfo(): array
    {
        return ['url' => (string) $this->url, 'publicUrl' => (string) $this->publicUrl, 'appKey' => $this->credentials->appKey];
    }

    private function channel(StreamId $stream): Channel
    {
        return new Channel($stream, $this->credentials, $this->transport, $this->clock);
    }

    private function accept(StreamId $stream, Answer $answer, string $harmless): PublishResult
    {
        if ($answer->status === 200 || ($answer->status === 409 && $answer->error() === $harmless)) {
            return PublishResult::fromAnswer($answer);
        }

        throw IQError::refusal($stream, 'the server refused the request', $answer);
    }

    private function expiry(int $ttl): int
    {
        if ($ttl <= 0) {
            throw new InvalidArgumentException('A token lives a positive number of seconds.');
        }

        return time() + $ttl;
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
