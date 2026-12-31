<?php

declare(strict_types=1);

namespace Psap\Baseline;

use InvalidArgumentException;
use JsonException;

final readonly class CycleBaseline
{
    private const int SCHEMA_VERSION = 1;

    /**
     * @param list<string> $excludePatterns
     * @param list<list<string>> $cycles
     * @param list<string> $compositionRoots
     */
    private function __construct(
        public int $namespaceDepth,
        public bool $docblockEnabled,
        public array $excludePatterns,
        public array $cycles,
        public bool $ignoreWiring,
        public array $compositionRoots,
    ) {
    }

    /**
     * $compositionRoots が循環の結果に影響するのは $ignoreWiring が真のときだけなので、偽なら保存も比較もしない。
     *
     * @param list<string> $excludePatterns
     * @param list<list<string>> $cycles
     * @param list<string> $compositionRoots
     */
    public static function create(
        int $namespaceDepth,
        bool $docblockEnabled,
        array $excludePatterns,
        array $cycles,
        bool $ignoreWiring = false,
        array $compositionRoots = [],
    ): self {
        sort($excludePatterns);

        return new self(
            $namespaceDepth,
            $docblockEnabled,
            array_values(array_unique($excludePatterns)),
            self::normalizeCycles($cycles),
            $ignoreWiring,
            $ignoreWiring ? array_values(self::normalizeCompositionRoots($compositionRoots)) : [],
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('循環ベースラインが不正なJSONです。', previous: $e);
        }

        if (!is_array($payload) || ($payload['schemaVersion'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException(sprintf('未対応の循環ベースライン形式です。schemaVersionは%dである必要があります。', self::SCHEMA_VERSION));
        }

        $namespaceDepth = $payload['namespaceDepth'] ?? null;
        $docblockEnabled = $payload['docblockEnabled'] ?? null;
        $excludePatterns = $payload['excludePatterns'] ?? null;
        $cycles = $payload['cycles'] ?? null;
        // この2つは省略できるが、null は省略ではなく不正な値として扱う
        $ignoreWiring = array_key_exists('ignoreWiring', $payload) ? $payload['ignoreWiring'] : false;
        $compositionRoots = array_key_exists('compositionRoots', $payload) ? $payload['compositionRoots'] : [];
        if (!is_int($namespaceDepth) || $namespaceDepth < 1
            || !is_bool($docblockEnabled)
            || !self::isStringList($excludePatterns)
            || !self::isCycleList($cycles)
            || !is_bool($ignoreWiring)
            || !self::isStringList($compositionRoots)
            || array_key_exists('', self::normalizeCompositionRoots($compositionRoots))) {
            throw new InvalidArgumentException('循環ベースラインの内容が不正です。');
        }

        /** @var list<list<string>> $cycles */
        return self::create($namespaceDepth, $docblockEnabled, $excludePatterns, $cycles, $ignoreWiring, $compositionRoots);
    }

    public function toJson(): string
    {
        try {
            return json_encode(
                [
                    'schemaVersion' => self::SCHEMA_VERSION,
                    'namespaceDepth' => $this->namespaceDepth,
                    'docblockEnabled' => $this->docblockEnabled,
                    'excludePatterns' => $this->excludePatterns,
                    ...($this->ignoreWiring ? ['ignoreWiring' => true] : []),
                    ...($this->compositionRoots !== [] ? ['compositionRoots' => $this->compositionRoots] : []),
                    'cycles' => $this->cycles,
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $e) {
            throw new \RuntimeException('循環ベースラインをJSONへ変換できませんでした。', previous: $e);
        }
    }

    /**
     * @param list<string> $excludePatterns
     * @param list<string> $compositionRoots
     */
    public function assertCompatible(
        int $namespaceDepth,
        bool $docblockEnabled,
        array $excludePatterns,
        bool $ignoreWiring = false,
        array $compositionRoots = [],
    ): void {
        sort($excludePatterns);
        $excludePatterns = array_values(array_unique($excludePatterns));

        if ($this->namespaceDepth !== $namespaceDepth) {
            throw new InvalidArgumentException(sprintf(
                '循環ベースラインの名前空間深度が一致しません。baseline=%d current=%d',
                $this->namespaceDepth,
                $namespaceDepth,
            ));
        }
        if ($this->docblockEnabled !== $docblockEnabled) {
            throw new InvalidArgumentException('循環ベースラインのdocblock設定が一致しません。');
        }
        if ($this->excludePatterns !== $excludePatterns) {
            throw new InvalidArgumentException('循環ベースラインの除外パターンが一致しません。');
        }
        if ($this->ignoreWiring !== $ignoreWiring) {
            throw new InvalidArgumentException('循環ベースラインの --ignore-wiring の設定が一致しません。');
        }
        if ($ignoreWiring
            && array_keys(self::normalizeCompositionRoots($this->compositionRoots)) !== array_keys(self::normalizeCompositionRoots($compositionRoots))) {
            throw new InvalidArgumentException('循環ベースラインの --composition-root の指定が一致しません。');
        }
    }

    /**
     * @param list<list<string>> $currentCycles
     */
    public function compare(array $currentCycles): CycleBaselineComparison
    {
        $currentCycles = self::normalizeCycles($currentCycles);
        $baselineBySignature = self::bySignature($this->cycles);
        $currentBySignature = self::bySignature($currentCycles);

        return new CycleBaselineComparison(
            newCycles: array_values(array_diff_key($currentBySignature, $baselineBySignature)),
            resolvedCycles: array_values(array_diff_key($baselineBySignature, $currentBySignature)),
        );
    }

    /**
     * @param list<list<string>> $cycles
     * @return list<list<string>>
     */
    private static function normalizeCycles(array $cycles): array
    {
        foreach ($cycles as &$cycle) {
            sort($cycle);
            $cycle = array_values(array_unique($cycle));
        }
        unset($cycle);
        usort($cycles, static fn (array $left, array $right): int => $left <=> $right);

        return $cycles;
    }

    /**
     * 先頭の `\` を除き、大文字小文字だけが違う重複は最初の表記を残す。
     *
     * @param list<string> $compositionRoots
     * @return array<string, string> 小文字にした名前 => 表記（キーの昇順）
     */
    private static function normalizeCompositionRoots(array $compositionRoots): array
    {
        $result = [];
        foreach ($compositionRoots as $root) {
            $root = ltrim($root, '\\');
            $result[strtolower($root)] ??= $root;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param list<list<string>> $cycles
     * @return array<string, list<string>>
     */
    private static function bySignature(array $cycles): array
    {
        $result = [];
        foreach ($cycles as $cycle) {
            $result[implode("\0", $cycle)] = $cycle;
        }

        return $result;
    }

    /**
     * @phpstan-assert-if-true list<string> $value
     */
    private static function isStringList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private static function isCycleList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $cycle) {
            if (!self::isCycle($cycle)) {
                return false;
            }
        }

        return true;
    }

    private static function isCycle(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        $members = [];
        foreach ($value as $member) {
            if (!is_string($member)) {
                return false;
            }
            $members[$member] = true;
        }

        return count($members) >= 2;
    }
}
