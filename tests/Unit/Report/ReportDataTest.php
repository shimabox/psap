<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use PHPUnit\Framework\TestCase;
use Psap\Component\DependencyGraph;
use Psap\Metrics\MetricsSummary;
use Psap\Report\ReportData;

/**
 * 循環の中の依存（cycleGroups() の edges）のテスト。
 *
 * @phpstan-type Edge array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool, wiringCount: int}
 */
final class ReportDataTest extends TestCase
{
    public function testListsEveryEdgeInCycleFromTheSmallerDirection(): void
    {
        $data = $this->data(
            [['A', 'B', 3], ['B', 'A', 1], ['B', 'C', 1], ['C', 'A', 1]],
            [['A', 'B', 'C']],
        );

        self::assertSame([
            ['from' => 'B', 'to' => 'A', 'classDependencyCount' => 1, 'reverseCount' => 3, 'inRepresentativePath' => true, 'wiringCount' => 0],
            ['from' => 'A', 'to' => 'B', 'classDependencyCount' => 3, 'reverseCount' => 1, 'inRepresentativePath' => true, 'wiringCount' => 0],
            ['from' => 'B', 'to' => 'C', 'classDependencyCount' => 1, 'reverseCount' => 0, 'inRepresentativePath' => false, 'wiringCount' => 0],
            ['from' => 'C', 'to' => 'A', 'classDependencyCount' => 1, 'reverseCount' => 0, 'inRepresentativePath' => false, 'wiringCount' => 0],
        ], $data->cycleGroups()[0]['edges']);
    }

    public function testKeepsRepresentativePathValuesUnchanged(): void
    {
        $group = $this->data(
            [['A', 'B', 3], ['B', 'A', 1], ['B', 'C', 1], ['C', 'A', 1]],
            [['A', 'B', 'C']],
        )->cycleGroups()[0];

        self::assertSame(['A', 'B', 'A'], $group['representativePath']);
        self::assertSame(['C'], $group['omittedComponents']);
        self::assertSame(
            [['A', 'B'], ['B', 'A']],
            array_map(static fn (array $dependency): array => [$dependency['from'], $dependency['to']], $group['dependencies']),
        );
    }

    public function testEdgeOrderDoesNotDependOnInputOrder(): void
    {
        $edges = [['A', 'B', 3], ['B', 'A', 1], ['B', 'C', 1], ['C', 'A', 1], ['A', 'C', 5], ['C', 'B', 2]];

        // 割合は順に 1/6、1/4、1/3、2/3、3/4、5/6。数と名前だけで並べると B>A、B>C、C>A が先頭に来て、この順にならない
        foreach ([$edges, array_reverse($edges)] as $input) {
            self::assertSame(
                ['C>A', 'B>A', 'B>C', 'C>B', 'A>B', 'A>C'],
                $this->names($this->data($input, [['A', 'B', 'C']])->cycleGroups()[0]['edges']),
            );
        }
    }

    public function testBreaksTiesByCountThenName(): void
    {
        // A-B と C-D は割合が同じ（2/6 と 1/3）で、数の多い A-B のほうが名前は先。A-B と A-C は割合も数も同じ
        $edges = [
            ['A', 'B', 2], ['B', 'A', 4],
            ['C', 'D', 1], ['D', 'C', 2],
            ['A', 'C', 2], ['C', 'A', 4],
        ];

        // 入力がもともと名前順だと、名前で比べなくても同じ結果になる。逆順でも確かめる
        foreach ([$edges, array_reverse($edges)] as $input) {
            self::assertSame(
                ['C>D', 'A>B', 'A>C', 'D>C', 'B>A', 'C>A'],
                $this->names($this->data($input, [['A', 'B', 'C', 'D']])->cycleGroups()[0]['edges']),
            );
        }
    }

    public function testDoesNotMixEdgesOfDifferentCycles(): void
    {
        $data = $this->data(
            [
                ['A', 'B', 1], ['B', 'A', 1],
                ['C', 'D', 1], ['D', 'C', 1],
                ['A', 'C', 1], // 循環をまたぐ依存
                ['A', 'X', 1], // 循環の外への依存
            ],
            [['A', 'B'], ['C', 'D']],
        );
        $groups = $data->cycleGroups();

        self::assertSame(['A>B', 'B>A'], $this->names($groups[0]['edges']));
        self::assertSame(['C>D', 'D>C'], $this->names($groups[1]['edges']));
    }

    public function testEdgesInCycleReturnsEdgesBetweenMembersInGraphOrder(): void
    {
        $data = $this->data(
            [['B', 'A', 1], ['A', 'X', 1], ['X', 'B', 1], ['A', 'B', 3]],
            [['A', 'B']],
        );

        self::assertSame([['B', 'A'], ['A', 'B']], $data->edgesInCycle(['A', 'B']));
        self::assertSame([], $data->edgesInCycle([]));
    }

    public function testCountsAreZeroWithoutEdgeDetails(): void
    {
        $graph = new DependencyGraph(['A', 'B'], [['A', 'B'], ['B', 'A']]);
        $data = new ReportData([], MetricsSummary::from([]), [], [['A', 'B']], $graph);

        self::assertSame([
            ['from' => 'A', 'to' => 'B', 'classDependencyCount' => 0, 'reverseCount' => 0, 'inRepresentativePath' => true, 'wiringCount' => 0],
            ['from' => 'B', 'to' => 'A', 'classDependencyCount' => 0, 'reverseCount' => 0, 'inRepresentativePath' => true, 'wiringCount' => 0],
        ], $data->cycleGroups()[0]['edges']);
        self::assertNull($data->edgeDetail('A', 'B'));
    }

    public function testEdgeDetailReturnsEvidenceForTheRequestedDirection(): void
    {
        $data = $this->data([['A', 'B', 2], ['B', 'A', 1]], [['A', 'B']]);

        $detail = $data->edgeDetail('B', 'A');

        self::assertNotNull($detail);
        self::assertSame('B', $detail['from']);
        self::assertCount(1, $detail['classDependencies']);
        self::assertNull($data->edgeDetail('A', 'Unknown'));
    }

    /**
     * @param list<Edge> $edges
     * @return list<string>
     */
    private function names(array $edges): array
    {
        return array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $edges);
    }

    /**
     * @param list<array{string, string, int}> $edges [依存元, 依存先, クラス依存の数]
     * @param list<list<string>> $cycles
     */
    private function data(array $edges, array $cycles): ReportData
    {
        $nodes = [];
        $pairs = [];
        $details = [];
        foreach ($edges as [$from, $to, $count]) {
            $nodes[$from] = $from;
            $nodes[$to] = $to;
            $pairs[] = [$from, $to];
            $classDependencies = [];
            for ($number = 1; $number <= $count; $number++) {
                $classDependencies[] = [
                    'from' => sprintf('%s\\From%d', $from, $number),
                    'to' => sprintf('%s\\To%d', $to, $number),
                    'evidence' => [['kind' => 'new', 'file' => $from . '.php', 'line' => $number]],
                ];
            }
            $details[] = ['from' => $from, 'to' => $to, 'classDependencies' => $classDependencies];
        }

        return new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            $cycles,
            new DependencyGraph(array_values($nodes), $pairs, $details),
        );
    }
}
