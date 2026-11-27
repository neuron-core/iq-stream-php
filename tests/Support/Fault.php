<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\Answer;

/**
 * What goes wrong with one request to the FakeStreamServer.
 */
final class Fault
{
    private function __construct(
        /** The request is answered with this at once, before any of its body. */
        public readonly ?Answer $answer = null,
        /** The request takes this many writes, then the server answers it with 408, as after a silence. */
        public readonly ?int $timeoutAfterWrites = null,
        /** The request takes this many writes; in the next one, the connection is lost after $linesTaken lines. */
        public readonly ?int $dropInWrite = null,
        public readonly int $linesTaken = 0,
        /** The request takes this many writes, then the server answers it with $answer. */
        public readonly ?int $answerAfterWrites = null,
        /** The request is taken whole, and its answer lost. */
        public readonly bool $loseAnswer = false,
        /** After this many writes the connection is lost; only the first $takenWrites of them reached the server. */
        public readonly ?int $lostAfterWrites = null,
        public readonly ?int $takenWrites = null,
    ) {
    }

    public static function answer(Answer $answer): self
    {
        return new self(answer: $answer);
    }

    public static function status(int $status, ?string $error = null): self
    {
        return new self(answer: new Answer($status, $error === null ? [] : ['error' => $error]));
    }

    public static function unreachable(): self
    {
        return new self(answer: Answer::none('cannot connect: Connection refused'));
    }

    public static function timeoutAfter(int $writes): self
    {
        return new self(timeoutAfterWrites: $writes);
    }

    public static function dropInWrite(int $writesBefore, int $linesTaken): self
    {
        return new self(dropInWrite: $writesBefore, linesTaken: $linesTaken);
    }

    public static function answerAfter(int $writes, Answer $answer): self
    {
        return new self(answer: $answer, answerAfterWrites: $writes);
    }

    /** Bytes handed to a connection that breaks can vanish in its buffers: the server never takes them. */
    public static function lostAfter(int $writes, int $taken): self
    {
        return new self(lostAfterWrites: $writes, takenWrites: $taken);
    }

    public static function loseAnswer(): self
    {
        return new self(loseAnswer: true);
    }
}
