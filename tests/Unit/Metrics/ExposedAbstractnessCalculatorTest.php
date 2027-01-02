<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Metrics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\InheritanceMap;
use Psap\Analyzer\TypeKind;
use Psap\Component\Component;
use Psap\Component\ComponentClassifier;
use Psap\Metrics\ClassEnumClassifier;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\ExposedAbstractnessCalculator;
use Psap\Metrics\MetricsCalculator;
use Psap\Metrics\Zone;

/**
 * `App\Target` を、ほかのコンポーネントから参照される側として計算するテスト。
 */
final class ExposedAbstractnessCalculatorTest extends TestCase
{
    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $enumBases
     * @param list<string> $ignoredSources
     */
    #[DataProvider('caseProvider')]
    public function testCountsOnlyTypesReferencedFromOtherComponents(
        array $classInfos,
        int $exposedTypeCount,
        ?float $exposedAbstractness,
        ?float $exposedDistance,
        ?Zone $exposedZone,
        array $enumBases = [],
        array $ignoredSources = [],
    ): void {
        $target = $this->find('App\\Target', $this->calculate($classInfos, $enumBases, $ignoredSources));

        self::assertSame($exposedTypeCount, $target->exposedTypeCount);
        $this->assertNullableFloat($exposedAbstractness, $target->exposedAbstractness);
        $this->assertNullableFloat($exposedDistance, $target->exposedDistance);
        self::assertSame($exposedZone, $target->exposedZone);
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $enumBases
     * @param list<string> $ignoredSources
     */
    #[DataProvider('caseProvider')]
    public function testKeepsInvariants(
        array $classInfos,
        int $exposedTypeCount,
        ?float $exposedAbstractness,
        ?float $exposedDistance,
        ?Zone $exposedZone,
        array $enumBases = [],
        array $ignoredSources = [],
    ): void {
        $before = $this->baseMetrics($classInfos);
        $after = $this->calculator($classInfos, $enumBases, $ignoredSources)->calculate($before);

        self::assertCount(count($before), $after);
        foreach ($after as $index => $metrics) {
            // I1
            self::assertGreaterThanOrEqual(0, $metrics->exposedTypeCount);
            self::assertLessThanOrEqual(count($metrics->component->classInfos), $metrics->exposedTypeCount);
            // I2
            $isNull = $metrics->exposedTypeCount === 0;
            self::assertSame($isNull, $metrics->exposedAbstractness === null);
            self::assertSame($isNull, $metrics->exposedDistance === null);
            self::assertSame($isNull, $metrics->exposedZone === null);
            // I3
            if ($metrics->exposedTypeCount > 0) {
                self::assertGreaterThan(0, $metrics->ca);
            }
            if ($ignoredSources === []) {
                self::assertSame($metrics->ca > 0, $metrics->exposedTypeCount > 0);
            }
            // I4
            if ($metrics->exposedAbstractness !== null) {
                self::assertGreaterThanOrEqual(0.0, $metrics->exposedAbstractness);
                self::assertLessThanOrEqual(1.0, $metrics->exposedAbstractness);
            }
            // I5
            self::assertSame($this->existingValues($before[$index]), $this->existingValues($metrics));
        }

        // I6
        $reversedClassInfos = array_reverse($classInfos);
        $reversed = $this->calculator($reversedClassInfos, $enumBases, $ignoredSources)
            ->calculate(array_reverse($this->baseMetrics($reversedClassInfos)));
        self::assertEquals($this->exposedValuesByName($after), $this->exposedValuesByName($reversed));
    }

    /**
     * @return iterable<string, array{
     *     classInfos: list<ClassInfo>,
     *     exposedTypeCount: int,
     *     exposedAbstractness: float|null,
     *     exposedDistance: float|null,
     *     exposedZone: Zone|null,
     *     enumBases?: list<string>,
     *     ignoredSources?: list<string>,
     * }>
     */
    public static function caseProvider(): iterable
    {
        $gateway = self::type('App\\Target\\Gateway', TypeKind::Interface_);
        $first = self::type('App\\Target\\First');
        $second = self::type('App\\Target\\Second');

        yield '1: only the interface in front of ten concrete classes' => [
            'classInfos' => [
                ...self::concreteClasses(10),
                $gateway,
                self::type('App\\User\\Checkout', references: ['App\\Target\\Gateway']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
        ];

        yield '2: no type is referenced from outside' => [
            // Second からの参照は同じコンポーネントの中、Vendor\Lib への参照は解析対象外なので数えない
            'classInfos' => [
                $first,
                self::type('App\\Target\\Second', references: ['App\\Target\\First', 'App\\User\\Checkout']),
                self::type('App\\User\\Checkout', references: ['Vendor\\Lib']),
            ],
            'exposedTypeCount' => 0,
            'exposedAbstractness' => null,
            'exposedDistance' => null,
            'exposedZone' => null,
        ];

        yield '3: only one component' => [
            'classInfos' => [$gateway, self::type('App\\Target\\Service', references: ['App\\Target\\Gateway'])],
            'exposedTypeCount' => 0,
            'exposedAbstractness' => null,
            'exposedDistance' => null,
            'exposedZone' => null,
        ];

        yield '4: only concrete classes' => [
            'classInfos' => [
                $gateway,
                $first,
                $second,
                self::type('App\\User\\Checkout', references: ['App\\Target\\First', 'App\\Target\\Second']),
            ],
            'exposedTypeCount' => 2,
            'exposedAbstractness' => 0.0,
            'exposedDistance' => 1.0,
            'exposedZone' => Zone::Pain,
        ];

        yield '5: only a trait' => [
            'classInfos' => [
                self::type('App\\Target\\Loggable', TypeKind::Trait_),
                self::type('App\\User\\Checkout', references: ['App\\Target\\Loggable']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 0.0,
            'exposedDistance' => 1.0,
            'exposedZone' => Zone::Pain,
        ];

        yield '6: only an enum' => [
            'classInfos' => [
                self::type('App\\Target\\Status', TypeKind::Enum_),
                self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
        ];

        yield '6: only an enum in an unstable component' => [
            // Ca=1、Ce=3 なので I=0.75
            'classInfos' => [
                self::type('App\\Target\\Status', TypeKind::Enum_),
                self::type('App\\Target\\First', references: ['App\\User\\Checkout']),
                self::type('App\\Target\\Second', references: ['App\\User\\Checkout']),
                self::type('App\\Target\\Third', references: ['App\\User\\Checkout']),
                self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.75,
            'exposedZone' => Zone::Useless,
        ];

        yield '7: only a class extending a known base class' => [
            'classInfos' => [
                self::type('App\\Target\\Status', parent: 'MyCLabs\\Enum\\Enum'),
                self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
        ];

        yield '8: only a class extending a known base class through its own base class' => [
            'classInfos' => [
                self::type('App\\Target\\BaseEnum', TypeKind::AbstractClass, parent: 'MyCLabs\\Enum\\Enum'),
                self::type('App\\Target\\Status', parent: 'App\\Target\\BaseEnum'),
                self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
        ];

        $ownBase = [
            self::type('App\\Target\\ConstList'),
            self::type('App\\Target\\Status', parent: 'App\\Target\\ConstList'),
            self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
        ];

        yield '9: only a class extending an unknown base class' => [
            'classInfos' => $ownBase,
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 0.0,
            'exposedDistance' => 1.0,
            'exposedZone' => Zone::Pain,
        ];

        yield '9: only a class extending a named base class' => [
            'classInfos' => $ownBase,
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
            'enumBases' => ['App\\Target\\ConstList'],
        ];

        foreach (['Spatie\\Enum\\Laravel\\Enum', 'BenSampo\\Enum\\FlaggedEnum'] as $base) {
            yield '10: only a class extending ' . $base => [
                'classInfos' => [
                    self::type('App\\Target\\Status', parent: $base),
                    self::type('App\\User\\Checkout', references: ['App\\Target\\Status']),
                ],
                'exposedTypeCount' => 1,
                'exposedAbstractness' => 1.0,
                'exposedDistance' => 0.0,
                'exposedZone' => Zone::None,
            ];
        }

        yield '11: one interface and one concrete class' => [
            'classInfos' => [
                $gateway,
                $first,
                $second,
                self::type('App\\User\\Checkout', references: ['App\\Target\\Gateway', 'App\\Target\\First']),
            ],
            'exposedTypeCount' => 2,
            'exposedAbstractness' => 0.5,
            'exposedDistance' => 0.5,
            'exposedZone' => Zone::None,
        ];

        yield '12: one interface and two concrete classes' => [
            'classInfos' => [
                $gateway,
                $first,
                $second,
                self::type('App\\User\\Checkout', references: ['App\\Target\\Gateway', 'App\\Target\\First']),
                self::type('App\\User\\Refund', references: ['App\\Target\\Second']),
            ],
            'exposedTypeCount' => 3,
            'exposedAbstractness' => 1 / 3,
            'exposedDistance' => 2 / 3,
            'exposedZone' => Zone::Pain,
        ];

        $referencedOnlyByProvider = [
            $first,
            self::type('App\\User\\UserServiceProvider', references: ['App\\Target\\First']),
        ];

        yield '13: a class referenced only by a source to be counted' => [
            'classInfos' => $referencedOnlyByProvider,
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 0.0,
            'exposedDistance' => 1.0,
            'exposedZone' => Zone::Pain,
        ];

        yield '13: a class referenced only by an ignored source' => [
            'classInfos' => $referencedOnlyByProvider,
            'exposedTypeCount' => 0,
            'exposedAbstractness' => null,
            'exposedDistance' => null,
            'exposedZone' => null,
            'ignoredSources' => ['app\\USER\\userserviceprovider'],
        ];

        yield '14: only the named concrete class itself' => [
            'classInfos' => [
                self::type('App\\Target\\ConstList'),
                self::type('App\\User\\Checkout', references: ['App\\Target\\ConstList']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
            'enumBases' => ['App\\Target\\ConstList'],
        ];

        yield '15: only concrete classes on the zone boundary' => [
            // Ca=1、Ce=1 なので I=0.5
            'classInfos' => [
                self::type('App\\Target\\First', references: ['App\\User\\Checkout']),
                self::type('App\\User\\Checkout', references: ['App\\Target\\First']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 0.0,
            'exposedDistance' => 0.5,
            'exposedZone' => Zone::None,
        ];

        yield '16: the same type referenced from three classes' => [
            'classInfos' => [
                $gateway,
                $first,
                self::type('App\\User\\Checkout', references: ['App\\Target\\Gateway']),
                self::type('App\\User\\Refund', references: ['app\\TARGET\\gateway']),
                self::type('App\\Shop\\Cart', references: ['App\\Target\\Gateway', 'APP\\Target\\Gateway']),
            ],
            'exposedTypeCount' => 1,
            'exposedAbstractness' => 1.0,
            'exposedDistance' => 0.0,
            'exposedZone' => Zone::None,
        ];
    }

    public function testKeepsAbstractnessOfAllTypesSeparate(): void
    {
        $target = $this->find('App\\Target', $this->calculate([
            ...self::concreteClasses(10),
            self::type('App\\Target\\Gateway', TypeKind::Interface_),
            self::type('App\\User\\Checkout', references: ['App\\Target\\Gateway']),
        ]));

        self::assertSame(0.0, $target->instability);
        self::assertSame(1 / 11, $target->abstractness);
        self::assertSame(Zone::Pain, $target->zone);
        self::assertSame(1.0, $target->exposedAbstractness);
        self::assertSame(Zone::None, $target->exposedZone);
    }

    public function testReturnsNothingForNoComponents(): void
    {
        self::assertSame([], $this->calculate([]));
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $enumBases
     * @param list<string> $ignoredSources
     * @return list<ComponentMetrics>
     */
    private function calculate(array $classInfos, array $enumBases = [], array $ignoredSources = []): array
    {
        return $this->calculator($classInfos, $enumBases, $ignoredSources)->calculate($this->baseMetrics($classInfos));
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $enumBases
     * @param list<string> $ignoredSources
     */
    private function calculator(array $classInfos, array $enumBases, array $ignoredSources): ExposedAbstractnessCalculator
    {
        return new ExposedAbstractnessCalculator(
            new ClassEnumClassifier(InheritanceMap::fromClassInfos($classInfos), $enumBases),
            $ignoredSources,
        );
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @return list<ComponentMetrics>
     */
    private function baseMetrics(array $classInfos): array
    {
        return (new MetricsCalculator())->calculate((new ComponentClassifier())->classify($classInfos, 2));
    }

    /**
     * @param list<ComponentMetrics> $componentMetrics
     */
    private function find(string $name, array $componentMetrics): ComponentMetrics
    {
        foreach ($componentMetrics as $metrics) {
            if ($metrics->component->name === $name) {
                return $metrics;
            }
        }

        self::fail('コンポーネントがありません: ' . $name);
    }

    /**
     * @return array{Component, int, int, float, float, float, Zone, bool}
     */
    private function existingValues(ComponentMetrics $metrics): array
    {
        return [
            $metrics->component,
            $metrics->ca,
            $metrics->ce,
            $metrics->instability,
            $metrics->abstractness,
            $metrics->distance,
            $metrics->zone,
            $metrics->dependencyMetricsEvaluable,
        ];
    }

    /**
     * @param list<ComponentMetrics> $componentMetrics
     * @return array<string, array{int, float|null, float|null, Zone|null}>
     */
    private function exposedValuesByName(array $componentMetrics): array
    {
        $values = [];
        foreach ($componentMetrics as $metrics) {
            $values[$metrics->component->name] = [
                $metrics->exposedTypeCount,
                $metrics->exposedAbstractness,
                $metrics->exposedDistance,
                $metrics->exposedZone,
            ];
        }
        ksort($values);

        return $values;
    }

    private function assertNullableFloat(?float $expected, ?float $actual): void
    {
        if ($expected === null || $actual === null) {
            self::assertSame($expected, $actual);

            return;
        }

        self::assertEqualsWithDelta($expected, $actual, 1e-12);
    }

    /**
     * @return list<ClassInfo>
     */
    private static function concreteClasses(int $count): array
    {
        return array_map(
            static fn (int $number): ClassInfo => self::type('App\\Target\\Concrete' . $number),
            range(1, $count),
        );
    }

    /**
     * @param list<string> $references
     */
    private static function type(
        string $fqcn,
        TypeKind $kind = TypeKind::ConcreteClass,
        array $references = [],
        ?string $parent = null,
    ): ClassInfo {
        return new ClassInfo($fqcn, $kind, '/dummy.php', $references, $parent === null ? [] : [
            new DependencyEvidence($parent, DependencyKind::Extends, 'dummy.php', 1),
        ]);
    }
}
