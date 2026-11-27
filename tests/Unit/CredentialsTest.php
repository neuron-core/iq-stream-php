<?php

declare(strict_types=1);

namespace IQStream\Tests\Unit;

use IQStream\Credentials;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Scope;
use IQStream\StreamId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function print_r;
use function str_repeat;

final class CredentialsTest extends TestCase
{
    // The vector of core-client.md, produced by the server's own IQStream\Auth\Auth::mint, and checked by the
    // JS and Python clients too.
    private const APP_KEY = 'demo-app';
    private const SECRET = 'test-app-secret-0123456789abcdef0123';
    private const STREAM = 'Q2hhdC1zdHJlYW0tMDAwMQ';
    private const EXP = 2_000_000_000;
    private const BODY = 'eyJhcHBfa2V5IjoiZGVtby1hcHAiLCJzdHJlYW0iOiJRMmhoZEMxemRISmxZVzB0TURBd01RIiwiZXhwIjoyMDAwMDAwMDAwfQ';

    public function testMintsTokensByteForByteAsTheServerDoes(): void
    {
        $credentials = new Credentials(self::APP_KEY, self::SECRET);
        $stream = new StreamId(self::STREAM);

        $this->assertSame(
            self::BODY . '.K9667Y9dJdNfJLyDD8CQ1Dtt5Kgjmc5vjreIFPX1ltQ',
            $credentials->token(Scope::Publish, $stream, self::EXP),
        );
        $this->assertSame(
            self::BODY . '.axHyIkb73vpsdXhSCIuvasYjNTZEcVNnVqaCbckYL5U',
            $credentials->token(Scope::Subscribe, $stream, self::EXP),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAppKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['demo app'];
        yield 'non-ASCII' => ['démo'];
        yield 'too long' => [str_repeat('k', 257)];
    }

    #[DataProvider('invalidAppKeys')]
    public function testRefusesAnAppKeyTheServerWouldRefuse(string $appKey): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Credentials($appKey, self::SECRET);
    }

    public function testRefusesASecretShorterThanTheServerAccepts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Credentials(self::APP_KEY, str_repeat('s', 31));
    }

    public function testKeepsTheSecretOutOfDumps(): void
    {
        $dump = print_r(new Credentials(self::APP_KEY, self::SECRET), true);

        $this->assertStringContainsString(self::APP_KEY, $dump);
        $this->assertStringNotContainsString(self::SECRET, $dump);
    }
}
