<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** TDD-010 §4.4: a forward's password is encrypted while it waits. */
final class PasswordSealerTest extends TestCase
{
    private const string SECRET = 'a-secret-of-the-app-0123456789';

    public function testASealedPasswordOpensWithTheSameSecretOnly(): void
    {
        $sealer = new PasswordSealer(self::SECRET);
        $sealed = $sealer->seal('New-Secret-1');

        self::assertStringStartsWith('v1:', $sealed);
        self::assertStringNotContainsString('New-Secret-1', $sealed);
        self::assertNotSame($sealed, $sealer->seal('New-Secret-1'), 'a new nonce each time');
        self::assertSame('New-Secret-1', $sealer->open($sealed));
        self::assertSame('New-Secret-1', new PasswordSealer(self::SECRET)->open($sealed));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The password forward does not open with this secret.');
        new PasswordSealer(self::SECRET . 'x')->open($sealed);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenProvider(): iterable
    {
        yield 'no prefix' => ['abc', 'Not a sealed password forward.'];
        yield 'not base64' => ['v1:***', 'Not a sealed password forward.'];
        $nonceOnly = sodium_bin2base64(str_repeat('a', 24), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        yield 'too short' => ['v1:' . $nonceOnly, 'The password forward does not open with this secret.'];
    }

    #[DataProvider('brokenProvider')]
    public function testABrokenValueIsRefused(string $value, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($message);
        new PasswordSealer(self::SECRET)->open($value);
    }

    public function testAChangedValueIsRefused(): void
    {
        $sealer = new PasswordSealer(self::SECRET);
        $raw = sodium_base642bin(substr($sealer->seal('New-Secret-1'), 3), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $raw[30] = $raw[30] === 'a' ? 'b' : 'a';

        $this->expectException(RuntimeException::class);
        $sealer->open('v1:' . sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING));
    }

    public function testTheSecretMustBeLongEnough(): void
    {
        $sealer = new PasswordSealer(str_repeat('s', 16));
        self::assertSame('x', $sealer->open($sealer->seal('x')));

        $this->expectException(InvalidArgumentException::class);
        new PasswordSealer(str_repeat('s', 15));
    }
}
