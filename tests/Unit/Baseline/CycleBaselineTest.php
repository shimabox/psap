<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Baseline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Baseline\CycleBaseline;

final class CycleBaselineTest extends TestCase
{
    public function testNormalizesAndRoundTripsJson(): void
    {
        $baseline = CycleBaseline::create(
            namespaceDepth: 3,
            docblockEnabled: true,
            excludePatterns: ['Tests/*', 'Generated/*', 'Tests/*'],
            cycles: [['App\\B', 'App\\A'], ['App\\D', 'App\\C']],
        );

        $decoded = CycleBaseline::fromJson($baseline->toJson());

        self::assertSame(3, $decoded->namespaceDepth);
        self::assertTrue($decoded->docblockEnabled);
        self::assertSame(['Generated/*', 'Tests/*'], $decoded->excludePatterns);
        self::assertSame([['App\\A', 'App\\B'], ['App\\C', 'App\\D']], $decoded->cycles);
    }

    public function testComparesNewAndResolvedCycles(): void
    {
        $baseline = CycleBaseline::create(2, true, [], [
            ['App\\A', 'App\\B'],
            ['App\\C', 'App\\D'],
        ]);

        $comparison = $baseline->compare([
            ['App\\B', 'App\\A'],
            ['App\\E', 'App\\F'],
        ]);

        self::assertSame([['App\\E', 'App\\F']], $comparison->newCycles);
        self::assertSame([['App\\C', 'App\\D']], $comparison->resolvedCycles);
        self::assertTrue($comparison->hasChanges());
    }

    public function testReportsNoChangesForEquivalentCyclesInDifferentOrder(): void
    {
        $baseline = CycleBaseline::create(2, true, [], [['App\\A', 'App\\B']]);

        $comparison = $baseline->compare([['App\\B', 'App\\A']]);

        self::assertSame([], $comparison->newCycles);
        self::assertSame([], $comparison->resolvedCycles);
        self::assertFalse($comparison->hasChanges());
    }

    public function testRejectsIncompatibleAnalysisSettings(): void
    {
        $baseline = CycleBaseline::create(2, true, ['Tests/*'], []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('名前空間深度が一致しません');

        $baseline->assertCompatible(3, true, ['Tests/*']);
    }

    public function testRejectsIncompatibleDocblockSetting(): void
    {
        $baseline = CycleBaseline::create(2, true, [], []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('docblock設定が一致しません');

        $baseline->assertCompatible(2, false, []);
    }

    public function testRejectsIncompatibleExcludePatterns(): void
    {
        $baseline = CycleBaseline::create(2, true, ['Tests/*'], []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('除外パターンが一致しません');

        $baseline->assertCompatible(2, true, []);
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('不正なJSON');

        CycleBaseline::fromJson('{');
    }

    public function testRejectsCycleWithoutTwoDistinctMembers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('内容が不正です');

        CycleBaseline::fromJson(json_encode([
            'schemaVersion' => 1,
            'namespaceDepth' => 2,
            'docblockEnabled' => true,
            'excludePatterns' => [],
            'cycles' => [['App\\A', 'App\\A']],
        ], JSON_THROW_ON_ERROR));
    }

    public function testDoesNotWriteWiringSettingsUnlessIgnoringWiring(): void
    {
        $expected = <<<'JSON'
            {
                "schemaVersion": 1,
                "namespaceDepth": 3,
                "docblockEnabled": true,
                "excludePatterns": [
                    "Tests/*"
                ],
                "cycles": [
                    [
                        "App\\A",
                        "App\\B"
                    ]
                ]
            }
            JSON;

        $baseline = CycleBaseline::create(3, true, ['Tests/*'], [['App\\B', 'App\\A']]);
        self::assertSame($expected, $baseline->toJson());

        $withRoots = CycleBaseline::create(3, true, ['Tests/*'], [['App\\B', 'App\\A']], false, ['App\\Provider']);
        self::assertSame($expected, $withRoots->toJson());
        self::assertFalse($withRoots->ignoreWiring);
        self::assertSame([], $withRoots->compositionRoots);
    }

    public function testWritesIgnoreWiringWithoutEmptyCompositionRoots(): void
    {
        $baseline = CycleBaseline::create(3, true, ['Tests/*'], [['App\\B', 'App\\A']], true);

        self::assertSame(<<<'JSON'
            {
                "schemaVersion": 1,
                "namespaceDepth": 3,
                "docblockEnabled": true,
                "excludePatterns": [
                    "Tests/*"
                ],
                "ignoreWiring": true,
                "cycles": [
                    [
                        "App\\A",
                        "App\\B"
                    ]
                ]
            }
            JSON, $baseline->toJson());

        $decoded = CycleBaseline::fromJson($baseline->toJson());
        self::assertTrue($decoded->ignoreWiring);
        self::assertSame([], $decoded->compositionRoots);
    }

    public function testNormalizesCompositionRoots(): void
    {
        $baseline = CycleBaseline::create(
            3,
            true,
            ['Tests/*'],
            [['App\\B', 'App\\A']],
            true,
            ['\\Vendor\\Zeta', 'app\\beta', 'App\\Beta', 'App\\Alpha'],
        );

        self::assertSame(<<<'JSON'
            {
                "schemaVersion": 1,
                "namespaceDepth": 3,
                "docblockEnabled": true,
                "excludePatterns": [
                    "Tests/*"
                ],
                "ignoreWiring": true,
                "compositionRoots": [
                    "App\\Alpha",
                    "app\\beta",
                    "Vendor\\Zeta"
                ],
                "cycles": [
                    [
                        "App\\A",
                        "App\\B"
                    ]
                ]
            }
            JSON, $baseline->toJson());

        $decoded = CycleBaseline::fromJson($baseline->toJson());
        self::assertTrue($decoded->ignoreWiring);
        self::assertSame(['App\\Alpha', 'app\\beta', 'Vendor\\Zeta'], $decoded->compositionRoots);
    }

    public function testReadsBaselineWithoutWiringSettings(): void
    {
        $baseline = CycleBaseline::fromJson($this->json(''));

        self::assertFalse($baseline->ignoreWiring);
        self::assertSame([], $baseline->compositionRoots);
    }

    public function testReadsDisabledIgnoreWiring(): void
    {
        self::assertFalse(CycleBaseline::fromJson($this->json('"ignoreWiring": false,'))->ignoreWiring);
    }

    #[DataProvider('invalidWiringSettingsProvider')]
    public function testRejectsInvalidWiringSettings(string $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('循環ベースラインの内容が不正です。');

        CycleBaseline::fromJson($this->json($settings));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidWiringSettingsProvider(): iterable
    {
        yield 'ignoreWiring が文字列' => ['"ignoreWiring": "yes",'];
        yield 'ignoreWiring が数値' => ['"ignoreWiring": 1,'];
        yield 'ignoreWiring が null' => ['"ignoreWiring": null,'];

        $invalidRoots = [
            '文字列' => '"App\\\\Provider"',
            '連想配列' => '{"root": "App\\\\Provider"}',
            '文字列でない値を含む' => '["App\\\\Provider", 1]',
            'null' => 'null',
            '空文字を含む' => '["App\\\\Provider", ""]',
            '\\ だけの値を含む' => '["App\\\\Provider", "\\\\"]',
        ];
        foreach ($invalidRoots as $name => $roots) {
            yield 'compositionRoots が' . $name => ['"ignoreWiring": true, "compositionRoots": ' . $roots . ','];
            yield 'compositionRoots が' . $name . '（ignoreWiring が false）' => ['"ignoreWiring": false, "compositionRoots": ' . $roots . ','];
            yield 'compositionRoots が' . $name . '（ignoreWiring なし）' => ['"compositionRoots": ' . $roots . ','];
        }
    }

    #[DataProvider('disabledIgnoreWiringProvider')]
    public function testDiscardsCompositionRootsUnlessIgnoringWiring(string $ignoreWiring): void
    {
        $baseline = CycleBaseline::fromJson($this->json($ignoreWiring . '"compositionRoots": ["App\\\\Provider"],'));

        self::assertFalse($baseline->ignoreWiring);
        self::assertSame([], $baseline->compositionRoots);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disabledIgnoreWiringProvider(): iterable
    {
        yield 'なし' => [''];
        yield 'false' => ['"ignoreWiring": false,'];
    }

    #[DataProvider('booleanProvider')]
    public function testRejectsDifferentIgnoreWiring(bool $saved): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('循環ベースラインの --ignore-wiring の設定が一致しません。');

        CycleBaseline::create(2, true, [], [], $saved)->assertCompatible(2, true, [], !$saved);
    }

    #[DataProvider('booleanProvider')]
    public function testAcceptsTheSameIgnoreWiring(bool $saved): void
    {
        $this->expectNotToPerformAssertions();

        CycleBaseline::create(2, true, [], [], $saved)->assertCompatible(2, true, [], $saved);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function booleanProvider(): iterable
    {
        yield 'false で保存' => [false];
        yield 'true で保存' => [true];
    }

    public function testReportsIgnoreWiringBeforeCompositionRoots(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('循環ベースラインの --ignore-wiring の設定が一致しません。');

        CycleBaseline::create(2, true, [], [], true, ['App\\A'])->assertCompatible(2, true, [], false, ['App\\B']);
    }

    /**
     * @param list<string> $current
     */
    #[DataProvider('sameCompositionRootsProvider')]
    public function testComparesCompositionRootsAsCaseInsensitiveSet(array $current): void
    {
        $this->expectNotToPerformAssertions();

        CycleBaseline::create(2, true, [], [], true, ['App\\A', 'App\\B'])->assertCompatible(2, true, [], true, $current);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function sameCompositionRootsProvider(): iterable
    {
        yield '同じ' => [['App\\A', 'App\\B']];
        yield '大文字小文字だけ違う' => [['app\\a', 'APP\\B']];
        yield '順序だけ違う' => [['App\\B', 'App\\A']];
        yield '重複だけ違う' => [['App\\A', 'App\\B', 'App\\A']];
        yield '先頭の \\ だけ違う' => [['\\App\\A', '\\App\\B']];
    }

    /**
     * @param list<string> $current
     */
    #[DataProvider('differentCompositionRootsProvider')]
    public function testRejectsDifferentCompositionRoots(array $current): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('循環ベースラインの --composition-root の指定が一致しません。');

        CycleBaseline::create(2, true, [], [], true, ['App\\A', 'App\\B'])->assertCompatible(2, true, [], true, $current);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function differentCompositionRootsProvider(): iterable
    {
        yield '1つ多い' => [['App\\A', 'App\\B', 'App\\C']];
        yield '1つ少ない' => [['App\\A']];
        yield '数は同じで名前が違う' => [['App\\A', 'App\\C']];
    }

    public function testDoesNotCompareCompositionRootsUnlessIgnoringWiring(): void
    {
        $this->expectNotToPerformAssertions();

        CycleBaseline::create(2, true, [], [], false, ['App\\A'])->assertCompatible(2, true, [], false, ['App\\B']);
    }

    /**
     * @param string $settings cycles の前に差し込む、JSON のキーと値
     */
    private function json(string $settings): string
    {
        return sprintf(
            '{"schemaVersion": 1, "namespaceDepth": 2, "docblockEnabled": true, "excludePatterns": [], %s "cycles": []}',
            $settings,
        );
    }
}
