<?php

declare(strict_types=1);

namespace IQStream\Support;

use IQStream\Answer;
use IQStream\Credentials;
use IQStream\Scope;
use IQStream\StreamId;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\Transport;

use function max;
use function min;
use function time;

use const INF;

/**
 * The requests of one stream: each with a publish token of its own, minted as it goes out.
 *
 * @internal
 */
final class Channel
{
    /** The time a short request (a probe, a close line, a reservation) may take. */
    public const POST_TIMEOUT = 10.0;

    /** Seconds a publish token lives: one is minted for each request. */
    private const TOKEN_TTL = 300;

    public function __construct(
        public readonly StreamId $stream,
        private readonly Credentials $credentials,
        private readonly Transport $transport,
        private readonly Clock $clock,
    ) {
    }

    /** The pause before a retry, after `$tries` of them. */
    public static function backoff(int $tries): float
    {
        return min(0.1 * 2 ** $tries, 2.0);
    }

    public function open(?int $continues): OpenRequest
    {
        return $this->transport->open($this->stream, $this->token(), $continues);
    }

    public function post(string $body, float $timeout, ?int $continues): Answer
    {
        return $this->transport->post($this->stream, $this->token(), $body, $timeout, $continues);
    }

    /**
     * A short request, retried while the server says "not now" and `$retry` lasts. `$retry` bounds the retries
     * only; `$within` bounds the whole of it, the requests included.
     */
    public function postWithin(string $body, float $retry, float $within = INF, ?int $continues = null): Answer
    {
        $started = $this->clock->now();
        $deadline = $started + $within;
        $retryUntil = min($started + $retry, $deadline);
        for ($tries = 0; ; $tries++) {
            $answer = $this->post($body, max(0.001, min(self::POST_TIMEOUT, $deadline - $this->clock->now())), $continues);
            if (!$answer->retryable() || $this->clock->now() + self::backoff($tries) >= $retryUntil) {
                return $answer;
            }
            $this->clock->sleep(self::backoff($tries));
        }
    }

    private function token(): string
    {
        return $this->credentials->token(Scope::Publish, $this->stream, time() + self::TOKEN_TTL);
    }
}
