<?php

declare(strict_types=1);

namespace Psap\Console;

use InvalidArgumentException;

/**
 * 解析時に設定する memory_limit を決める。
 */
final class MemoryLimit
{
    private const string UNLIMITED = '-1';
    // 32ビット版の PHP では 2G が整数に収まらないため、収まる最大の値にする
    private const string DEFAULT_LIMIT = PHP_INT_SIZE === 4 ? '2147483647' : '2G';
    private const int DEFAULT_LIMIT_BYTES = PHP_INT_SIZE === 4 ? 2147483647 : 2147483648;

    /**
     * 設定する memory_limit を返す。今の値を変えないときは null を返す。
     *
     * @param string $current 今の memory_limit
     * @param string|null $option 利用者が指定した値（指定がなければ null）
     * @throws InvalidArgumentException 指定された値が不正なとき
     */
    public static function decide(string $current, ?string $option): ?string
    {
        if ($option === null) {
            return self::needsDefaultLimit($current) ? self::DEFAULT_LIMIT : null;
        }

        if ($option !== self::UNLIMITED && !self::isValidQuantity($option)) {
            throw new InvalidArgumentException(sprintf('memory_limit に設定できない値です: %s', $option));
        }

        return $option;
    }

    private static function needsDefaultLimit(string $current): bool
    {
        // php.ini の値は形が崩れていることもあるため、警告を出力に混ぜない
        $bytes = @ini_parse_quantity($current);

        return $bytes >= 0 && $bytes < self::DEFAULT_LIMIT_BYTES;
    }

    /**
     * 「1〜9で始まる数字＋任意の K / M / G」で、PHP の整数に収まる量かどうか。
     *
     * 桁あふれした量は正の小さな値に戻ることがあり、計算結果からは見分けられない。
     * そのため、単位を掛ける前に上限と比べる。
     */
    private static function isValidQuantity(string $value): bool
    {
        if (preg_match('/\A([1-9][0-9]*)([KMG]?)\z/i', $value, $matches) !== 1) {
            return false;
        }

        $multiplier = match (strtoupper($matches[2])) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
        $number = filter_var($matches[1], FILTER_VALIDATE_INT);

        return $number !== false && $number <= intdiv(PHP_INT_MAX, $multiplier);
    }
}
