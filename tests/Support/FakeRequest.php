<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\Answer;
use IQStream\Transport\OpenRequest;

/**
 * A held request to the FakeStreamServer, with the fault it was given.
 */
final class FakeRequest implements OpenRequest
{
    private int $writes = 0;

    private bool $ended = false;

    public function __construct(
        private readonly FakeStreamServer $server,
        private readonly ?Fault $fault,
        private ?Answer $early = null,
    ) {
    }

    public function write(string $bytes): bool
    {
        if ($this->settled() || $this->ended) {
            return false;
        }
        if ($this->fault?->dropInWrite === $this->writes) {
            $this->server->take($bytes, $this->fault->linesTaken);
            $this->early = Answer::none('the connection was lost while writing');

            return false;
        }
        $this->writes++;
        if ($this->fault?->takenWrites === null || $this->writes <= $this->fault->takenWrites) {
            $this->server->take($bytes);
        }

        return true;
    }

    public function settled(): bool
    {
        if (!$this->early instanceof Answer && $this->fault?->timeoutAfterWrites !== null && $this->writes >= $this->fault->timeoutAfterWrites) {
            $this->early = $this->server->state(408, 'read_timeout');
        }
        if (!$this->early instanceof Answer && $this->fault?->lostAfterWrites !== null && $this->writes >= $this->fault->lostAfterWrites) {
            $this->early = Answer::none('the connection was lost');
        }
        if (!$this->early instanceof Answer && $this->fault?->answerAfterWrites !== null && $this->writes >= $this->fault->answerAfterWrites) {
            $this->early = $this->fault->answer;
        }

        return $this->early instanceof Answer;
    }

    public function end(): void
    {
        $this->ended = true;
    }

    public function answer(float $timeout): Answer
    {
        if ($this->settled()) {
            return $this->early ?? Answer::none();
        }
        if ($this->fault?->loseAnswer || !$this->ended) {
            return Answer::none('no answer in time');
        }

        return $this->server->state(200);
    }

    public function destroy(): void
    {
        $this->early ??= Answer::none('dropped');
    }
}
