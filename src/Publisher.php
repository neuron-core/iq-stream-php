<?php

declare(strict_types=1);

namespace IQStream;

use IQStream\Exceptions\FrameTooLarge;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Exceptions\IQError;
use IQStream\Support\Channel;
use IQStream\Support\Clock;
use IQStream\Transport\OpenRequest;
use Throwable;

use function count;
use function in_array;
use function max;
use function strlen;

/**
 * One stream's publisher: it holds one request open from its creation to the close line, and writes each frame
 * into it as send() is called.
 *
 * PHP runs it in the caller's own code, with no thread: send() writes the line to the connection and returns, which
 * takes one write to a socket. When it finds the request ended, it acts on the server's answer there and then: after
 * a 408 (a tool call longer than the server's read timeout), a 503 or a lost connection, it asks the server how many
 * frames it holds, resends exactly the missing ones in a new request, and goes on. The server's answer is never
 * written over, and a stream is never started over.
 *
 * Publishing fails open. A publisher that gives up, on a refusal or after its retries, closes the stream with
 * `fail` when the server still holds it, reports the error once, and goes inert: send() returns false, and the
 * run finishes. With OnError::Throw, send() and close() throw the error instead.
 */
final class Publisher
{
    /** How long a request that ended early may take to give its answer. */
    private const ANSWER_TIMEOUT = 10.0;

    /** How long giving up may take: the time allowed to tell subscribers at once that the stream failed. */
    private const OUT_OF_BAND = 3.0;

    /** A request that lived this long was a working one, and its loss starts a new series of retries. */
    private const HEALTHY = 1.0;

    public readonly StreamId $streamId;

    private readonly float $created;

    private ?OpenRequest $request = null;

    private float $requestStarted = 0.0;

    /**
     * The most recent data lines, by frame number: from $oldest to $written. Those after $delivered are not in a
     * request yet; the others are kept to resend after a lost request.
     *
     * @var array<int, string>
     */
    private array $ring = [];

    private int $ringBytes = 0;

    private int $oldest = 1;

    /** Data frames sent: the number of the last one. */
    private int $written = 0;

    /** Data frames handed to a request, or held by the server when a request was continued. */
    private int $delivered = 0;

    /**
     * The lastEventId of the server's last answer for this stream. Every request after it sends it back as
     * Last-Event-ID, so that a server that does not hold the stream (its id now leads elsewhere, or the server
     * restarted) refuses the request rather than open the stream again, counted from 1.
     */
    private ?int $answeredFrames = null;

    private int $bytesSent = 0;

    private int $requests = 0;

    /** When the server started to say "not now", for the retry budgets. */
    private ?float $failingSince = null;

    private int $tries = 0;

    private ?Outcome $closing = null;

    private bool $closeSent = false;

    private bool $stopped = false;

    private ?IQError $error = null;

    private ?PublishResult $result = null;

    /**
     * @internal IQClient::publisher() makes it
     */
    public function __construct(
        private readonly Channel $channel,
        private readonly PublisherOptions $options,
        private readonly Clock $clock,
    ) {
        $this->streamId = $channel->stream;
        $this->created = $clock->now();
        // Opened now, not on the first frame: a subscriber waits only PENDING_TIMEOUT_MS for its publisher.
        $this->open();
    }

    /**
     * Sends one frame and returns whether the publisher is alive. `$data` is usually JSON; `$event` an optional SSE
     * event name.
     *
     * @throws FrameTooLarge for a line over maxFrameBytes, at once: the publisher stays alive
     * @throws InvalidArgumentException for an invalid event name
     * @throws IQError with OnError::Throw, once the publisher gave up
     */
    public function send(string $data, ?string $event = null): bool
    {
        $line = (new Frame($data, $event))->line();
        $size = strlen($line) - 1;
        if ($size > $this->options->maxFrameBytes) {
            throw new FrameTooLarge($size, $this->options->maxFrameBytes);
        }
        $this->throwIfAsked();
        if (!$this->alive()) {
            return false;
        }

        $this->written++;
        $this->ring[$this->written] = $line;
        $this->ringBytes += strlen($line);
        $this->bytesSent += strlen($line);

        $alive = $this->deliver('');
        $this->throwIfAsked();

        return $alive;
    }

    /**
     * Writes an empty line, which tells the server the publisher is still there. For a loop that goes long
     * without frames: past the server's read timeout, the request ends with a 408 and the next send() continues
     * the stream in a new one, but past its idle timeout too, the stream closes.
     */
    public function keepalive(): bool
    {
        $this->throwIfAsked();
        if (!$this->alive()) {
            return false;
        }

        $alive = $this->deliver("\n");
        $this->throwIfAsked();

        return $alive;
    }

    /**
     * Sends the close line and returns the server's answer. The close line waits until the publisher is
     * `minOpen` old; `$timeout` counts from then. The first outcome wins, and every call returns the same result.
     *
     * @throws IQError with OnError::Throw, when the publisher gave up
     */
    public function close(Outcome $outcome = Outcome::End, float $timeout = 10.0): PublishResult
    {
        if ($timeout <= 0) {
            throw new InvalidArgumentException('The timeout is a positive number of seconds.');
        }
        if (!$this->stopped) {
            $this->closing = $outcome;
            $this->clock->sleep($this->created + $this->options->minOpen - $this->clock->now());
            $this->closeWithin($outcome, $this->clock->now() + $timeout);
        }
        $this->throwIfAsked();

        return $this->result ?? new PublishResult(0);
    }

    /**
     * Drops the connection and leaves the stream open, without a close line: it ends with the server's idle
     * timeout, or with IQClient::closeStream() from another process.
     */
    public function abort(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->request?->destroy();
        $this->request = null;
        $this->settle(new PublishResult(0));
    }

    /** False once the publisher was closed, aborted, or gave up. */
    public function alive(): bool
    {
        return !$this->stopped && !$this->closing instanceof Outcome;
    }

    /** Why the publisher gave up, when it did. */
    public function error(): ?IQError
    {
        return $this->error;
    }

    /** Data frames sent so far. */
    public function framesSent(): int
    {
        return $this->written;
    }

    /**
     * Bytes of the lines sent so far, newlines included. The server charges a stream more than that for each frame,
     * so it is a lower bound on what counts against MAX_STREAM_BYTES.
     */
    public function bytesSent(): int
    {
        return $this->bytesSent;
    }

    /** Requests opened for this stream: 1 unless one ended early and the stream continued in another. */
    public function requests(): int
    {
        return $this->requests;
    }

    /** The limit one line must fit, envelope and escapes included. */
    public function maxFrameBytes(): int
    {
        return $this->options->maxFrameBytes;
    }

    /** The size a frame would have on the wire, envelope and escapes included, without sending it. */
    public function frameSize(string $data, ?string $event = null): int
    {
        return (new Frame($data, $event))->size();
    }

    /** Whether send() and close() throw the error the publisher gave up on: an adapter reads it with alive(). */
    public function onError(): OnError
    {
        return $this->options->onError;
    }

    /**
     * A publisher dropped without close(), as when the code that held it threw, closes its stream with `fail`, so
     * that its subscribers hear of it now and not after the server's idle timeout.
     */
    public function __destruct()
    {
        if ($this->stopped) {
            return;
        }

        try {
            $this->close(Outcome::Fail);
        } catch (Throwable) {
            // A destructor has no one to tell.
        }
    }

    /**
     * Writes the frames the request does not have yet, then `$tail`. When the request has ended, its answer is
     * acted on and the write goes into the next request. False once the publisher stopped.
     */
    private function deliver(string $tail): bool
    {
        while (!$this->stopped) {
            $request = $this->request ?? $this->open();
            if ($request->write($this->pending() . $tail)) {
                $this->delivered();

                return true;
            }
            $this->recover($this->ended(self::ANSWER_TIMEOUT));
        }

        return false;
    }

    private function closeWithin(Outcome $outcome, float $deadline): void
    {
        while (!$this->stopped) {
            if ($this->clock->now() >= $deadline) {
                $error = IQError::refusal($this->streamId, 'the close was not answered in time', null, 'close_timeout');
                $this->giveUp($error, null, true);

                return;
            }

            $request = $this->request ?? $this->open();
            $this->closeSent = true;
            if ($request->write($this->pending() . Frame::closeLine($outcome))) {
                $this->delivered();
                $request->end();
                $answer = $this->ended(max(0.001, $deadline - $this->clock->now()));
            } else {
                $answer = $this->ended(self::ANSWER_TIMEOUT);
            }
            // A 200 that says the stream closed settles it; anything else is a request that ended early.
            $this->recover($answer);
        }
    }

    /**
     * Acts on the answer that ended the held request: waits out a server that says "not now", asks the stream's
     * state with empty POSTs until an answer says it, then sets the frames to resend in the next request, settles
     * the result of a closed stream, or gives up.
     */
    private function recover(Answer $answer): void
    {
        $lived = $this->clock->now() - $this->requestStarted;
        $answer = $this->heard($answer);
        if (!$answer->retryable() || $lived > self::HEALTHY) {
            $this->failingSince = null;
            $this->tries = 0;
        }

        // After a lost connection the first question goes out at once.
        while ($answer->retryable()) {
            $this->failingSince ??= $this->clock->now();
            if ($answer->received() || $this->tries > 0) {
                // The server counts a dead request of ours as attached until its read timeout passes, which is
                // longer than an outage is worth waiting for: 409 has its own budget.
                $budget = $answer->status === 409 ? $this->options->takeoverBudget : $this->options->retryBudget;
                $pause = Channel::backoff($this->tries);
                if ($this->clock->now() + $pause > $this->failingSince + $budget) {
                    $code = $answer->received() ? null : 'unreachable';
                    $this->giveUp(IQError::refusal($this->streamId, 'gave up retrying', $answer, $code), $answer, true);

                    return;
                }
                $this->clock->sleep($pause);
            }
            $this->tries++;
            $answer = $this->heard($this->channel->post('', Channel::POST_TIMEOUT, $this->answeredFrames));
        }

        if ($answer->closed()) {
            if ($answer->status === 200 || $this->closedHere($answer)) {
                $this->stopped = true;
                $this->settle(PublishResult::fromAnswer($answer)->withError(null));

                return;
            }
            $this->giveUp(IQError::refusal($this->streamId, 'the stream is closed', $answer), $answer, false);

            return;
        }

        if ($answer->status === 409 && $answer->error() === 'stream_unknown') {
            // Its id now leads to another server, or this one lost it in a restart. Its subscribers end where they
            // are, with iq:fail or iq:gone, and there is nothing to close.
            $this->giveUp(IQError::refusal($this->streamId, 'the server does not hold the stream', $answer), $answer, false);

            return;
        }

        $held = $answer->lastEventId();
        if (($answer->status === 200 || $answer->status === 408) && $held !== null) {
            if ($this->resume($held)) {
                return;
            }
            // A stream with a hole in it is worse for a client than one that says it failed. This is also how a
            // restarted server shows: the tail of an answer is not published into a fresh stream.
            $what = "the server holds {$held} frames, {$this->written} were sent, and the replay buffer cannot bridge them";
            $this->giveUp(IQError::refusal($this->streamId, $what, $answer, 'gap'), $answer, true);

            return;
        }

        // A refused line leaves the stream open. Bad credentials or an app at its limit: there is nothing to close.
        $refused = IQError::refusal($this->streamId, 'the server refused the request', $answer);
        $this->giveUp($refused, $answer, $answer->status === 400 || $answer->status === 413);
    }

    /**
     * Fails open: the publisher goes inert, closes the stream with `fail` when the server may still hold it open,
     * so that subscribers get iq:fail now and not after the idle timeout, and reports the error once.
     */
    private function giveUp(IQError $error, ?Answer $answer, bool $closeIt): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->error = $error;
        $this->request?->destroy();
        $this->request = null;

        $result = $answer instanceof Answer && $answer->received() ? PublishResult::fromAnswer($answer) : new PublishResult(0);
        if ($error->errorCode !== null) {
            $result = $result->withError($error->errorCode);
        }
        if ($closeIt) {
            $closed = $this->channel->postWithin(
                Frame::closeLine(Outcome::Fail),
                $this->options->retryBudget,
                self::OUT_OF_BAND,
                $this->answeredFrames,
            );
            if ($closed->closed()) {
                $result = $result->closedAs(PublishResult::fromAnswer($closed));
            }
        }

        $this->settle($result);
        $this->report($error);
    }

    private function open(): OpenRequest
    {
        $this->requests++;
        $this->requestStarted = $this->clock->now();

        return $this->request = $this->channel->open($this->answeredFrames);
    }

    /** Waits for the answer of the held request, and lets go of it. */
    private function ended(float $timeout): Answer
    {
        $answer = $this->request?->answer($timeout) ?? Answer::none();
        $this->request = null;

        return $answer;
    }

    /** The lines of the frames the request does not have yet, as one chunk: lines sent together leave together. */
    private function pending(): string
    {
        $lines = '';
        for ($frame = $this->delivered + 1; $frame <= $this->written; $frame++) {
            $lines .= $this->ring[$frame];
        }

        return $lines;
    }

    /** Every frame is in a request: the oldest are let go of, down to what may be resent. */
    private function delivered(): void
    {
        $this->delivered = $this->written;
        while ($this->ring !== []
            && (count($this->ring) > $this->options->replayFrames || $this->ringBytes > $this->options->replayBytes)) {
            $this->ringBytes -= strlen($this->ring[$this->oldest]);
            unset($this->ring[$this->oldest]);
            $this->oldest++;
        }
    }

    /** Takes the frames the server does not hold to the next request. False when the ring cannot bridge them. */
    private function resume(int $held): bool
    {
        if ($held > $this->written || $held + 1 < $this->oldest) {
            return false;
        }
        $this->delivered = $held;

        return true;
    }

    /** Takes note of what an answer says the stream holds, for the requests that continue it. */
    private function heard(Answer $answer): Answer
    {
        $held = $answer->lastEventId();
        if ($held !== null) {
            $this->answeredFrames = $held;
        }

        return $answer->usable();
    }

    /**
     * A `409 stream_closed` that reports the close line this publisher sent, with its outcome: the line arrived,
     * its answer was lost, and the question that followed heard of it.
     */
    private function closedHere(Answer $answer): bool
    {
        return $answer->status === 409
            && $answer->error() === 'stream_closed'
            && $this->closeSent
            && $answer->outcome() === $this->closing
            && in_array($answer->reason(), [null, 'publisher'], true);
    }

    private function settle(PublishResult $result): void
    {
        $this->result ??= $result;
    }

    private function report(IQError $error): void
    {
        $reporter = $this->options->errorReporter
            ?? ($this->options->onError === OnError::Report ? new ErrorLogReporter() : null);
        try {
            $reporter?->report($error);
        } catch (Throwable) {
            // Reporting must not break the run either.
        }
    }

    private function throwIfAsked(): void
    {
        if ($this->error instanceof IQError && $this->options->onError === OnError::Throw) {
            throw $this->error;
        }
    }
}
