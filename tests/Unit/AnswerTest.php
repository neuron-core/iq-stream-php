<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Answer;
use IQStream\Outcome;
use PHPUnit\Framework\TestCase;

final class AnswerTest extends TestCase
{
    public function testReadsAClosedStream(): void
    {
        $answer = Answer::fromResponse(200, '{"stream":"s","lastEventId":42,"closed":true,"outcome":"fail","reason":"max_duration"}');

        $this->assertTrue($answer->received());
        $this->assertSame(42, $answer->lastEventId());
        $this->assertTrue($answer->closed());
        $this->assertSame(Outcome::Fail, $answer->outcome());
        $this->assertSame('max_duration', $answer->reason());
        $this->assertNull($answer->error());
    }

    public function testARefusalOfAClosedStreamSaysItIsClosed(): void
    {
        $answer = Answer::fromResponse(409, '{"error":"stream_closed","outcome":"end"}');

        $this->assertTrue($answer->closed());
        $this->assertSame('stream_closed', $answer->error());
        $this->assertSame(Outcome::End, $answer->outcome());
        $this->assertNull($answer->lastEventId());
    }

    public function testABodyThatIsNotAJsonObjectKeepsItsStatus(): void
    {
        foreach (['<html>Bad Gateway</html>', '[1,2]', '"text"', ''] as $content) {
            $answer = Answer::fromResponse(502, $content);

            $this->assertSame(502, $answer->status);
            $this->assertSame([], $answer->body);
        }
    }

    public function testMembersOfTheWrongTypeAreIgnored(): void
    {
        $answer = Answer::fromResponse(200, '{"lastEventId":"3","closed":"yes","outcome":"maybe","reason":1,"error":false}');

        $this->assertNull($answer->lastEventId());
        $this->assertFalse($answer->closed());
        $this->assertNull($answer->outcome());
        $this->assertNull($answer->reason());
        $this->assertNull($answer->error());
    }

    public function testNoAnswerSaysWhy(): void
    {
        $answer = Answer::none('no answer in time');

        $this->assertFalse($answer->received());
        $this->assertSame(0, $answer->status);
        $this->assertSame('no answer in time', $answer->failure);
    }
}
