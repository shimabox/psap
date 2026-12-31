<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\TypeKind;
use Psap\Component\Component;
use Psap\Component\DependencyGraph;
use Psap\Metrics\MetricsSummary;
use Psap\Report\ReportData;

/**
 * DIコンテナへの登録を担うクラスからの依存を、循環の中でどう数えるかのテスト。
 */
final class ReportDataWiringTest extends TestCase
{
    public function testCyclesUseTheSameGraphInstanceByDefault(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Provider']]]);
        $data = $this->data($graph, [['A', 'B']], ['B\\Provider']);

        self::assertSame($graph, $data->dependencyGraph);
        self::assertSame($graph, $data->cycleGraph);

        $withoutGraph = new ReportData([], MetricsSummary::from([]), []);
        self::assertSame($withoutGraph->dependencyGraph, $withoutGraph->cycleGraph);
    }

    public function testDirectionMadeOnlyOfWiringClassesLeavesNoCycle(): void
    {
        $data = $this->data(
            $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Provider']]]),
            [['A', 'B']],
            ['B\\Provider'],
        );

        self::assertTrue($data->cycleGroups()[0]['wiringOnly']);
        self::assertSame(['A>B' => 0, 'B>A' => 1], $this->wiringCounts($data));
    }

    public function testCountsWiringClassDependenciesNextToOrdinaryOnes(): void
    {
        $data = $this->data(
            $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Provider', 'B\\Service']]]),
            [['A', 'B']],
            ['B\\Provider'],
        );
        $group = $data->cycleGroups()[0];

        self::assertFalse($group['wiringOnly']);
        self::assertSame(['A>B' => 0, 'B>A' => 1], $this->wiringCounts($data));
        self::assertSame(['A>B' => 1, 'B>A' => 2], array_column(array_map(
            static fn (array $edge): array => [$edge['from'] . '>' . $edge['to'], $edge['classDependencyCount']],
            $group['edges'],
        ), 1, 0));
    }

    public function testOrdinaryDependencyInOneDirectionDoesNotKeepTheCycle(): void
    {
        $data = $this->data(
            $this->graph([['A', 'B', ['A\\Provider', 'A\\Service']], ['B', 'A', ['B\\Provider']]]),
            [['A', 'B']],
            ['A\\Provider', 'B\\Provider'],
        );

        self::assertTrue($data->cycleGroups()[0]['wiringOnly']);
        self::assertSame(['A>B' => 1, 'B>A' => 1], $this->wiringCounts($data));
    }

    public function testCountsClassDependenciesNotEvidence(): void
    {
        $graph = new DependencyGraph(['A', 'B'], [['A', 'B'], ['B', 'A']], [
            ['from' => 'A', 'to' => 'B', 'classDependencies' => [['from' => 'A\\Service', 'to' => 'B\\Target', 'evidence' => []]]],
            ['from' => 'B', 'to' => 'A', 'classDependencies' => [[
                'from' => 'B\\Provider',
                'to' => 'A\\Target',
                'evidence' => [
                    ['kind' => 'new', 'file' => 'B.php', 'line' => 1],
                    ['kind' => 'class_constant', 'file' => 'B.php', 'line' => 2],
                ],
            ]]],
        ]);

        self::assertSame(['A>B' => 0, 'B>A' => 1], $this->wiringCounts($this->data($graph, [['A', 'B']], ['B\\Provider'])));
    }

    public function testIgnoresLetterCaseOfWiringClasses(): void
    {
        $data = $this->data(
            $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Provider']]]),
            [['A', 'B']],
            ['b\\PROVIDER'],
        );

        self::assertSame(['A>B' => 0, 'B>A' => 1], $this->wiringCounts($data));
        self::assertTrue($data->cycleGroups()[0]['wiringOnly']);
    }

    public function testAppendsNewKeysToTheEndWithEmptyValuesByDefault(): void
    {
        $group = $this->data(
            $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Service']]]),
            [['A', 'B']],
        )->cycleGroups()[0];

        self::assertSame([
            'components',
            'componentCount',
            'namespaceRelation',
            'representativePath',
            'omittedComponents',
            'dependencies',
            'edges',
            'wiringOnly',
        ], array_keys($group));
        self::assertSame(
            ['from', 'to', 'classDependencyCount', 'reverseCount', 'inRepresentativePath', 'wiringCount'],
            array_keys($group['edges'][0]),
        );
        self::assertFalse($group['wiringOnly']);
        self::assertSame([0, 0], array_column($group['edges'], 'wiringCount'));
    }

    public function testWiringDependenciesOutsideTheCycleDoNotAffectIt(): void
    {
        $data = $this->data(
            $this->graph([['A', 'B', ['A\\Service']], ['B', 'A', ['B\\Service']], ['B', 'X', ['B\\Provider']]]),
            [['A', 'B']],
            ['B\\Provider'],
        );

        self::assertSame(['A>B' => 0, 'B>A' => 0], $this->wiringCounts($data));
        self::assertSame([false], $data->wiringOnlyByCycle);
        self::assertFalse($data->cycleGroups()[0]['wiringOnly']);
    }

    public function testJudgesEachCycleSeparately(): void
    {
        $graph = $this->graph([
            ['A', 'B', ['A\\Service']],
            ['B', 'A', ['B\\Provider']],
            ['C', 'D', ['C\\Service']],
            ['D', 'C', ['D\\Provider']],
        ]);
        $cycles = [['A', 'B'], ['C', 'D']];

        $first = $this->data($graph, $cycles, ['B\\Provider']);
        self::assertSame([true, false], $first->wiringOnlyByCycle);
        self::assertSame([true, false], array_column($first->cycleGroups(), 'wiringOnly'));

        $second = $this->data($graph, $cycles, ['D\\Provider']);
        self::assertSame([false, true], $second->wiringOnlyByCycle);
        self::assertSame([false, true], array_column($second->cycleGroups(), 'wiringOnly'));
    }

    public function testJudgesCyclesOfNumericComponentNames(): void
    {
        $graph = $this->graph([
            ['1', '2', ['A\\Service']],
            ['2', '1', ['B\\Provider']],
            ['3', '4', ['C\\Service']],
            ['4', '3', ['D\\Service']],
        ]);

        self::assertSame([true, false], $this->data($graph, [['1', '2'], ['3', '4']], ['B\\Provider'])->wiringOnlyByCycle);
    }

    public function testSmallerRemainingCycleIsNotWiringOnly(): void
    {
        $data = $this->data(
            $this->graph([
                ['A', 'B', ['A\\Service']],
                ['B', 'A', ['B\\Service']],
                ['B', 'C', ['B\\Provider']],
                ['C', 'A', ['C\\Service']],
            ]),
            [['A', 'B', 'C']],
            ['B\\Provider'],
        );

        self::assertFalse($data->cycleGroups()[0]['wiringOnly']);
    }

    public function testRemainingCycleWithoutTheFirstComponentIsNotWiringOnly(): void
    {
        $data = $this->data(
            $this->graph([
                ['A', 'B', ['A\\Service']],
                ['B', 'C', ['B\\Service']],
                ['C', 'B', ['C\\Service']],
                ['C', 'A', ['C\\Provider']],
            ]),
            [['A', 'B', 'C']],
            ['C\\Provider'],
        );

        self::assertFalse($data->cycleGroups()[0]['wiringOnly']);
    }

    public function testHasNoJudgementWithoutCycles(): void
    {
        $data = $this->data($this->graph([['A', 'B', ['A\\Provider']]]), [], ['A\\Provider']);

        self::assertSame([], $data->wiringOnlyByCycle);
        self::assertSame([], $data->cycleGroups());
    }

    public function testReadsCycleDetailsFromTheCycleGraph(): void
    {
        $graph = $this->graph([
            ['A', 'B', ['A\\Service']],
            ['B', 'C', ['B\\Service']],
            ['C', 'A', ['C\\Service']],
            ['B', 'A', ['B\\Provider']],
        ]);
        $data = $this->ignoring($graph, [['A', 'B', 'C']], ['B\\Provider']);
        $group = $data->cycleGroups()[0];

        self::assertSame(['A', 'B', 'C', 'A'], $group['representativePath']);
        self::assertSame([['A', 'B', 'C', 'A']], $data->cyclePaths);
        self::assertSame([], $group['omittedComponents']);
        self::assertSame(['A>B', 'B>C', 'C>A'], $this->names($group['edges']));
        self::assertSame(['A>B', 'B>C', 'C>A'], $this->names($group['dependencies']));
        self::assertSame([[
            'path' => ['A', 'B', 'C', 'A'],
            'dependencies' => $group['dependencies'],
        ]], $data->cyclePathDetails());
        self::assertNull($data->edgeDetail('B', 'A'));
        self::assertSame([['A', 'B'], ['B', 'C'], ['C', 'A']], $data->edgesInCycle(['A', 'B', 'C']));
        self::assertContains(['B', 'A'], $data->dependencyGraph->edges);
    }

    public function testEdgeDetailExcludesIgnoredClassDependencies(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider', 'A\\Service']], ['B', 'A', ['B\\Service']]]);
        $data = $this->ignoring($graph, [['A', 'B']], ['A\\Provider']);

        self::assertSame([
            'from' => 'A',
            'to' => 'B',
            'classDependencies' => [['from' => 'A\\Service', 'to' => 'B\\Target', 'evidence' => []]],
        ], $data->edgeDetail('A', 'B'));
    }

    public function testNamespaceRelationFollowsTheRemainingDependencies(): void
    {
        $graph = $this->graph([
            ['App', 'Other', ['App\\Service']],
            ['Other', 'App', ['Other\\Service']],
            ['App\\Sub', 'Other', ['App\\Sub\\Service']],
            ['Other', 'App\\Sub', ['Other\\Service']],
            ['App', 'App\\Sub', ['App\\Provider']],
        ]);
        $cycles = [['App', 'App\\Sub', 'Other']];

        self::assertSame('hierarchical', $this->data($graph, $cycles, ['App\\Provider'])->cycleGroups()[0]['namespaceRelation']);

        $ignoring = $this->ignoring($graph, $cycles, ['App\\Provider'])->cycleGroups()[0];
        self::assertSame(['App', 'App\\Sub', 'Other'], $ignoring['components']);
        self::assertSame('peer', $ignoring['namespaceRelation']);
    }

    public function testNothingIsCountedAsWiringWhenIgnored(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider', 'A\\Service']], ['B', 'A', ['B\\Service']]]);
        $data = $this->ignoring($graph, [['A', 'B']], ['A\\Provider']);

        self::assertSame(['A>B' => 0, 'B>A' => 0], $this->wiringCounts($data));
        self::assertSame([false], $data->wiringOnlyByCycle);
    }

    public function testSummarizesWiringClassesAndIgnoredDependencies(): void
    {
        $graph = $this->graph([
            ['A', 'B', ['A\\Provider', 'A\\Service']],
            ['B', 'A', ['B\\Service']],
            ['A', 'X', ['A\\Provider', 'A\\Other']], // 循環の外
        ]);
        $wiringClasses = ['A\\Other', 'A\\Provider', 'Z\\Unused'];

        self::assertSame([
            'ignored' => false,
            'compositionRoots' => ['A\\Other'],
            'classCount' => 3,
            'classes' => ['A\\Other', 'A\\Provider', 'Z\\Unused'],
            'ignoredClassDependencyCount' => 0,
        ], $this->data($graph, [['A', 'B']], $wiringClasses, compositionRoots: ['A\\Other'])->wiringSummary());

        self::assertSame([
            'ignored' => true,
            'compositionRoots' => [],
            'classCount' => 3,
            'classes' => ['A\\Other', 'A\\Provider', 'Z\\Unused'],
            'ignoredClassDependencyCount' => 3,
        ], $this->ignoring($graph, [['A', 'B']], $wiringClasses)->wiringSummary());

        self::assertSame([
            'ignored' => false,
            'compositionRoots' => [],
            'classCount' => 0,
            'classes' => [],
            'ignoredClassDependencyCount' => 0,
        ], $this->data($graph, [['A', 'B']])->wiringSummary());
    }

    public function testCountsTraitUseButNotDependenciesInsideTheTrait(): void
    {
        $graph = DependencyGraph::fromComponents([
            new Component('A', [
                new ClassInfo('A\\Provider', TypeKind::ConcreteClass, '/dummy.php', [], [
                    new DependencyEvidence('B\\Boots', DependencyKind::TraitUse, 'A/Provider.php', 5),
                ]),
                new ClassInfo('A\\Thing', TypeKind::ConcreteClass, '/dummy.php', []),
            ]),
            new Component('B', [
                new ClassInfo('B\\Boots', TypeKind::Trait_, '/dummy.php', [], [
                    new DependencyEvidence('A\\Thing', DependencyKind::New, 'B/Boots.php', 7),
                ]),
            ]),
        ]);
        $data = $this->data($graph, [['A', 'B']], ['A\\Provider']);

        self::assertSame(['A>B' => 1, 'B>A' => 0], $this->wiringCounts($data));
        self::assertTrue($data->cycleGroups()[0]['wiringOnly']);
    }

    /**
     * 1つ目の循環の、依存ごとの wiringCount。
     *
     * @return array<string, int>
     */
    private function wiringCounts(ReportData $data): array
    {
        $counts = [];
        foreach ($data->cycleGroups()[0]['edges'] as $edge) {
            $counts[$edge['from'] . '>' . $edge['to']] = $edge['wiringCount'];
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @param list<array{from: string, to: string, ...}> $dependencies
     * @return list<string>
     */
    private function names(array $dependencies): array
    {
        return array_map(static fn (array $dependency): string => $dependency['from'] . '>' . $dependency['to'], $dependencies);
    }

    /**
     * @param list<list<string>> $cycles
     * @param list<string> $wiringClasses
     * @param list<string> $compositionRoots
     */
    private function data(
        DependencyGraph $graph,
        array $cycles,
        array $wiringClasses = [],
        array $compositionRoots = [],
    ): ReportData {
        return new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            $cycles,
            $graph,
            wiringClasses: $wiringClasses,
            compositionRoots: $compositionRoots,
        );
    }

    /**
     * 循環の検出から $wiringClasses からの依存を除いたときの入力。
     *
     * @param list<list<string>> $cycles
     * @param list<string> $wiringClasses
     */
    private function ignoring(DependencyGraph $graph, array $cycles, array $wiringClasses): ReportData
    {
        return new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            $cycles,
            $graph,
            cycleGraph: $graph->withoutClassDependenciesFrom($wiringClasses),
            wiringClasses: $wiringClasses,
            ignoreWiring: true,
        );
    }

    /**
     * @param list<array{string, string, list<string>}> $edges [依存元, 依存先, 依存元のクラス]
     */
    private function graph(array $edges): DependencyGraph
    {
        $nodes = [];
        $pairs = [];
        $details = [];
        foreach ($edges as [$from, $to, $sources]) {
            $nodes[$from] = $from;
            $nodes[$to] = $to;
            $pairs[] = [$from, $to];
            $details[] = [
                'from' => $from,
                'to' => $to,
                'classDependencies' => array_map(
                    static fn (string $source): array => ['from' => $source, 'to' => $to . '\\Target', 'evidence' => []],
                    $sources,
                ),
            ];
        }

        return new DependencyGraph(array_values($nodes), $pairs, $details);
    }
}
