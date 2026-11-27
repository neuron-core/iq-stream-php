<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Exceptions\InvalidArgumentException;
use IQStream\StreamId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;

final class StreamIdTest extends TestCase
{
    public function testARandomIdIs128BitsOfBase64Url(): void
    {
        $id = StreamId::random();

        $this->assertSame(22, strlen($id->value));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', (string) $id);
        $this->assertFalse($id->equals(StreamId::random()));
    }

    public function testKeepsAValidId(): void
    {
        $id = new StreamId('Q2hhdC1zdHJlYW0tMDAwMQ');

        $this->assertSame('Q2hhdC1zdHJlYW0tMDAwMQ', $id->value);
        $this->assertTrue($id->equals(new StreamId('Q2hhdC1zdHJlYW0tMDAwMQ')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIds(): iterable
    {
        yield 'too short' => [str_repeat('a', 15)];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'slash' => ['aaaaaaaaaaaaaaa/b'];
        yield 'trailing newline' => [str_repeat('a', 16) . "\n"];
    }

    #[DataProvider('invalidIds')]
    public function testRefusesAnIdOutsideTheAlphabetOrLength(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StreamId($value);
    }
}
