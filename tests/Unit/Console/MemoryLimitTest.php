<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Console;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Console\MemoryLimit;

final class MemoryLimitTest extends TestCase
{
    #[DataProvider('raisedLimitProvider')]
    public function testRaisesLimitBelowDefaultWhenOptionIsOmitted(string $current): void
    {
        self::assertSame('2G', MemoryLimit::decide($current, null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function raisedLimitProvider(): iterable
    {
        yield 'megabytes' => ['128M'];
        yield 'kilobytes' => ['1024K'];
        yield 'one byte below the default' => ['2147483647'];
        yield 'one megabyte below the default' => ['2047M'];
        yield 'one kilobyte below the default' => ['2097151K'];
        yield 'zero is not unlimited' => ['0'];
    }

    #[DataProvider('keptLimitProvider')]
    public function testKeepsLimitAtOrAboveDefaultWhenOptionIsOmitted(string $current): void
    {
        self::assertNull(MemoryLimit::decide($current, null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keptLimitProvider(): iterable
    {
        yield 'default in bytes' => ['2147483648'];
        yield 'default in gigabytes' => ['2G'];
        yield 'default in lowercase gigabytes' => ['2g'];
        yield 'default in megabytes' => ['2048M'];
        yield 'default in lowercase megabytes' => ['2048m'];
        yield 'default in kilobytes' => ['2097152K'];
        yield 'default in lowercase kilobytes' => ['2097152k'];
        yield 'one byte above the default' => ['2147483649'];
        yield 'one megabyte above the default' => ['2049M'];
        yield 'above the default in lowercase megabytes' => ['4096m'];
        yield 'above the default in gigabytes' => ['4G'];
        yield 'unlimited' => ['-1'];
        yield 'any negative quantity is unlimited' => ['-2'];
    }

    #[DataProvider('validOptionProvider')]
    public function testReturnsValidOptionAsIs(string $current, string $option, string $expected): void
    {
        self::assertSame($expected, MemoryLimit::decide($current, $option));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function validOptionProvider(): iterable
    {
        yield 'raises the current limit' => ['128M', '512M', '512M'];
        yield 'lowers the current limit' => ['4G', '1G', '1G'];
        yield 'removes the limit' => ['128M', '-1', '-1'];
        yield 'limits an unlimited process' => ['-1', '512M', '512M'];
        yield 'largest gigabytes' => ['128M', '8589934591G', '8589934591G'];
        yield 'largest megabytes' => ['128M', '8796093022207M', '8796093022207M'];
        yield 'largest kilobytes' => ['128M', '9007199254740991K', '9007199254740991K'];
        yield 'largest bytes' => ['128M', '9223372036854775807', '9223372036854775807'];
        yield 'lowercase megabytes' => ['128M', '512m', '512m'];
        yield 'lowercase gigabytes' => ['128M', '2g', '2g'];
        yield 'lowercase kilobytes' => ['128M', '1024k', '1024k'];
        yield 'single digit without a unit' => ['128M', '1', '1'];
        yield 'bytes without a unit' => ['128M', '536870912', '536870912'];
    }

    #[DataProvider('invalidOptionProvider')]
    public function testRejectsInvalidOption(string $option): void
    {
        $this->expectException(InvalidArgumentException::class);

        MemoryLimit::decide('128M', $option);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidOptionProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'not a number' => ['abc'];
        yield 'decimal' => ['1.5G'];
        yield 'empty' => [''];
        yield 'negative other than -1' => ['-2'];
        yield 'far out of range' => ['99999999999G'];
        yield 'leading zero' => ['010M'];
        yield 'two-letter unit' => ['512MB'];
        yield 'unknown unit' => ['512T'];
        yield 'leading space' => [' 512M'];
        yield 'trailing space' => ['512M '];
        yield 'trailing newline' => ["512M\n"];
        yield 'plus sign' => ['+512M'];
        yield '-1 with a unit' => ['-1M'];
        yield '-1 with a leading zero' => ['-01'];
        yield '-1 as a decimal' => ['-1.0'];
        yield '-1 with a trailing space' => ['-1 '];
        yield 'smallest out of range gigabytes' => ['8589934592G'];
        yield 'smallest out of range megabytes' => ['8796093022208M'];
        yield 'smallest out of range kilobytes' => ['9007199254740992K'];
        yield 'smallest out of range bytes' => ['9223372036854775808'];
        yield 'smallest out of range lowercase gigabytes' => ['8589934592g'];
        yield 'smallest out of range lowercase megabytes' => ['8796093022208m'];
        yield 'smallest out of range lowercase kilobytes' => ['9007199254740992k'];
        yield 'overflows back to a positive quantity' => ['17179869185G'];
    }
}
