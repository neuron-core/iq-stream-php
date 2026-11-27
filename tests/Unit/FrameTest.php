<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Frame;
use IQStream\Outcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class FrameTest extends TestCase
{
    public function testAFrameIsOneNdjsonLine(): void
    {
        $this->assertSame("{\"data\":\"Hello\"}\n", (new Frame('Hello'))->line());
        $this->assertSame("{\"event\":\"token\",\"data\":\"Hello\"}\n", (new Frame('Hello', 'token'))->line());
    }

    public function testTextStaysUnescapedAsJsonStringifyWritesIt(): void
    {
        $frame = new Frame("{\"path\":\"a/b\",\"text\":\"Ciao 😀\u{2028}\"}\n\"");

        $this->assertSame(
            "{\"data\":\"{\\\"path\\\":\\\"a/b\\\",\\\"text\\\":\\\"Ciao 😀\u{2028}\\\"}\\n\\\"\"}\n",
            $frame->line(),
        );
    }

    public function testBytesThatAreNotUtf8BecomeTheReplacementCharacter(): void
    {
        $this->assertSame("{\"data\":\"a\u{FFFD}b\"}\n", (new Frame("a\xC3b"))->line());
    }

    public function testItsSizeIsTheLineWithoutItsNewline(): void
    {
        $this->assertSame(111, (new Frame(str_repeat('x', 100)))->size());
        $this->assertSame(13, (new Frame('é'))->size());
    }

    public function testCloseLines(): void
    {
        $this->assertSame("{\"close\":\"end\"}\n", Frame::closeLine(Outcome::End));
        $this->assertSame("{\"close\":\"fail\"}\n", Frame::closeLine(Outcome::Fail));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEvents(): iterable
    {
        yield 'empty' => [''];
        yield 'colon' => ['iq:end'];
        yield 'space' => ['a b'];
        yield 'too long' => [str_repeat('e', 65)];
    }

    #[DataProvider('invalidEvents')]
    public function testRefusesAnEventNameSubscribersCouldNotTellApart(string $event): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Frame('data', $event);
    }
}
