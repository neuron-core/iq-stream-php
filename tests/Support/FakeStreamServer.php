<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\Answer;
use IQStream\Outcome;
use IQStream\StreamId;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\Transport;

use function array_shift;
use function explode;
use function json_decode;
use function str_ends_with;
use function array_slice;
use function count;

/**
 * One stream as the server holds it, behind the Transport interface: the frames it took, whether it is closed,
 * and the rules of Last-Event-ID. Faults queued with will() go to the next requests, one each, in order.
 */
final class FakeStreamServer implements Transport
{
    /** Whether a request opened the stream. */
    public bool $exists = false;

    /** @var list<string> the data lines the stream took, in order */
    public array $frames = [];

    public ?Outcome $closedWith = null;

    public ?string $closeReason = null;

    /** @var list<array{kind: string, continues: ?int, body: string}> every request, as it came */
    public array $requests = [];

    /** @var list<?Fault> */
    private array $faults = [];

    public function will(?Fault ...$faults): void
    {
        foreach ($faults as $fault) {
            $this->faults[] = $fault;
        }
    }

    /** Forgets the stream, as a restart does. */
    public function restart(): void
    {
        $this->exists = false;
        $this->frames = [];
        $this->closedWith = null;
    }

    /** Closes the stream on its own, as the server does at max_duration or after an idle publisher. */
    public function closeItself(string $reason): void
    {
        $this->closedWith = Outcome::Fail;
        $this->closeReason = $reason;
    }

    public function open(StreamId $stream, string $token, ?int $continues = null): OpenRequest
    {
        $this->requests[] = ['kind' => 'open', 'continues' => $continues, 'body' => ''];
        $fault = array_shift($this->faults);
        if ($fault?->answer !== null && $fault->answerAfterWrites === null) {
            return new FakeRequest($this, null, $fault->answer);
        }

        $refusal = $this->admit($continues);

        return new FakeRequest($this, $fault, $refusal);
    }

    public function post(StreamId $stream, string $token, string $body, float $timeout, ?int $continues = null): Answer
    {
        $this->requests[] = ['kind' => 'post', 'continues' => $continues, 'body' => $body];
        $fault = array_shift($this->faults);
        if ($fault?->answer !== null) {
            return $fault->answer;
        }
        $refusal = $this->admit($continues);
        if ($refusal instanceof Answer) {
            return $refusal;
        }
        $this->take($body);

        return $fault?->loseAnswer ? Answer::none('the answer was lost') : $this->state(200);
    }

    /** The requests of a kind, by their Last-Event-ID. @return list<?int> */
    public function continued(string $kind): array
    {
        $continues = [];
        foreach ($this->requests as $request) {
            if ($request['kind'] === $kind) {
                $continues[] = $request['continues'];
            }
        }

        return $continues;
    }

    /** The data of every frame the stream took. @return list<string> */
    public function data(): array
    {
        $data = [];
        foreach ($this->frames as $line) {
            /** @var array{data: string} $frame */
            $frame = json_decode($line, true);
            $data[] = $frame['data'];
        }

        return $data;
    }

    /**
     * Takes whole lines of a body, as the server does: frames until a close line, nothing after it.
     *
     * @internal
     */
    public function take(string $bytes, ?int $maxLines = null): void
    {
        $lines = explode("\n", $bytes);
        if (str_ends_with($bytes, "\n")) {
            $lines = array_slice($lines, 0, -1);
        }
        foreach ($lines as $index => $line) {
            if ($maxLines !== null && $index >= $maxLines) {
                return;
            }
            if ($line === '' || $this->closedWith instanceof Outcome) {
                continue;
            }
            /** @var array{close?: string, data?: string} $member */
            $member = json_decode($line, true);
            if (isset($member['close'])) {
                $this->closedWith = Outcome::from($member['close']);
                $this->closeReason = null;

                continue;
            }
            $this->frames[] = $line;
        }
    }

    /** @internal */
    public function state(int $status, ?string $error = null): Answer
    {
        $body = ['stream' => 'fake', 'lastEventId' => count($this->frames), 'closed' => $this->closedWith instanceof Outcome];
        if ($this->closedWith instanceof Outcome) {
            $body['outcome'] = $this->closedWith->value;
            if ($this->closedWith === Outcome::Fail && $this->closeReason !== null) {
                $body['reason'] = $this->closeReason;
            }
        }
        if ($error !== null) {
            $body['error'] = $error;
        }

        return new Answer($status, $body);
    }

    /** The refusal a request gets before any of its body, as the server answers one, or null. */
    private function admit(?int $continues): ?Answer
    {
        if ($this->closedWith instanceof Outcome) {
            $body = ['error' => 'stream_closed', 'outcome' => $this->closedWith->value];
            if ($this->closeReason !== null) {
                $body['reason'] = $this->closeReason;
            }

            return new Answer(409, $body);
        }
        if ($continues !== null && (!$this->exists || count($this->frames) < $continues)) {
            return new Answer(409, ['error' => 'stream_unknown']);
        }
        $this->exists = true;

        return null;
    }
}
