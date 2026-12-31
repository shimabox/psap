<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Component;

use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\TypeKind;
use Psap\Component\Component;
use Psap\Component\DependencyGraph;

// DependencyGraph: Component[] からのノード/エッジ導出のテスト。
// 導出ロジックはもともと PlantUmlReporter の private メソッドにあったものと同一
// （Phase 6 で共有クラスへ抽出。エッジ導出テストもここへ移設した）
final class DependencyGraphTest extends TestCase
{
    public function testNodesAreSortedByComponentName(): void
    {
        $components = [
            new Component('App\\Infra', []),
            new Component('App\\Domain', []),
        ];

        $graph = DependencyGraph::fromComponents($components);

        self::assertSame(['App\\Domain', 'App\\Infra'], $graph->nodes);
    }

    public function testAggregatesMultipleClassDependenciesIntoSingleEdge(): void
    {
        // App\Domain の2クラスがどちらも App\Infra 内のクラスに依存している
        $domain = new Component('App\\Domain', [
            new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', ['App\\Infra\\UserRepository']),
            new ClassInfo('App\\Domain\\Order', TypeKind::ConcreteClass, '/dummy.php', ['App\\Infra\\UserRepository']),
        ]);
        $infra = new Component('App\\Infra', [
            new ClassInfo('App\\Infra\\UserRepository', TypeKind::ConcreteClass, '/dummy.php', []),
        ]);

        $graph = DependencyGraph::fromComponents([$domain, $infra]);

        self::assertSame([['App\\Domain', 'App\\Infra']], $graph->edges);
        self::assertSame(
            [[
                'from' => 'App\\Domain',
                'to' => 'App\\Infra',
                'classDependencies' => [
                    ['from' => 'App\\Domain\\Order', 'to' => 'App\\Infra\\UserRepository', 'evidence' => []],
                    ['from' => 'App\\Domain\\User', 'to' => 'App\\Infra\\UserRepository', 'evidence' => []],
                ],
            ]],
            $graph->edgeDetails,
        );
    }

    public function testIncludesSyntaxAndSourceLocationForClassDependency(): void
    {
        $domain = new Component('App\\Domain', [
            new ClassInfo(
                'App\\Domain\\User',
                TypeKind::ConcreteClass,
                '/project/src/Domain/User.php',
                [],
                [
                    new DependencyEvidence(
                        'App\\Infra\\UserRepository',
                        DependencyKind::New,
                        'Domain/User.php',
                        24,
                    ),
                    new DependencyEvidence(
                        'App\\Infra\\UserRepository',
                        DependencyKind::ParameterType,
                        'Domain/User.php',
                        12,
                    ),
                ],
            ),
        ]);
        $infra = new Component('App\\Infra', [
            new ClassInfo('App\\Infra\\UserRepository', TypeKind::ConcreteClass, '/dummy.php', []),
        ]);

        $graph = DependencyGraph::fromComponents([$domain, $infra]);

        self::assertSame(
            [
                ['kind' => 'parameter_type', 'file' => 'Domain/User.php', 'line' => 12],
                ['kind' => 'new', 'file' => 'Domain/User.php', 'line' => 24],
            ],
            $graph->edgeDetails[0]['classDependencies'][0]['evidence'],
        );
    }

    public function testIgnoresDependenciesOutsideAnalyzedComponents(): void
    {
        $domain = new Component('App\\Domain', [
            new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', ['Vendor\\SomeLib\\Thing']),
        ]);

        $graph = DependencyGraph::fromComponents([$domain]);

        self::assertSame([], $graph->edges);
    }

    public function testIgnoresIntraComponentDependencies(): void
    {
        $domain = new Component('App\\Domain', [
            new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', ['App\\Domain\\Address']),
            new ClassInfo('App\\Domain\\Address', TypeKind::ConcreteClass, '/dummy.php', []),
        ]);

        $graph = DependencyGraph::fromComponents([$domain]);

        self::assertSame([], $graph->edges);
    }

    public function testEdgesAreSortedByFromThenToNameForStability(): void
    {
        $a = new Component('App\\A', [
            new ClassInfo('App\\A\\X', TypeKind::ConcreteClass, '/dummy.php', ['App\\C\\X', 'App\\B\\X']),
        ]);
        $b = new Component('App\\B', [
            new ClassInfo('App\\B\\X', TypeKind::ConcreteClass, '/dummy.php', ['App\\A\\X']),
        ]);
        $c = new Component('App\\C', [
            new ClassInfo('App\\C\\X', TypeKind::ConcreteClass, '/dummy.php', []),
        ]);

        $graph = DependencyGraph::fromComponents([$a, $b, $c]);

        self::assertSame(
            [['App\\A', 'App\\B'], ['App\\A', 'App\\C'], ['App\\B', 'App\\A']],
            $graph->edges,
        );
    }

    public function testDeduplicatesEdgesRegardlessOfDependencyOrder(): void
    {
        $a = new Component('App\\A', [
            new ClassInfo('App\\A\\X', TypeKind::ConcreteClass, '/dummy.php', ['App\\B\\X']),
            new ClassInfo('App\\A\\Y', TypeKind::ConcreteClass, '/dummy.php', ['App\\B\\X']),
        ]);
        $b = new Component('App\\B', [
            new ClassInfo('App\\B\\X', TypeKind::ConcreteClass, '/dummy.php', []),
        ]);

        $graph = DependencyGraph::fromComponents([$a, $b]);

        self::assertSame([['App\\A', 'App\\B']], $graph->edges);
    }

    public function testRemovesOnlyClassDependenciesFromTheGivenClasses(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider', 'A\\Service']]]);

        $reduced = $graph->withoutClassDependenciesFrom(['A\\Provider']);

        self::assertSame([['A', 'B']], $reduced->edges);
        self::assertSame([[
            'from' => 'A',
            'to' => 'B',
            'classDependencies' => [['from' => 'A\\Service', 'to' => 'B\\Target', 'evidence' => []]],
        ]], $reduced->edgeDetails);
    }

    public function testRemovesEmptiedEdgeFromEdgesAndDetailsButKeepsNodes(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider', 'A\\Other']]]);

        $reduced = $graph->withoutClassDependenciesFrom(['A\\Provider', 'A\\Other']);

        self::assertSame([], $reduced->edges);
        self::assertSame([], $reduced->edgeDetails);
        self::assertSame(['A', 'B'], $reduced->nodes);
    }

    public function testKeepsOrderOfRemainingEdgesAsList(): void
    {
        // 名前順ではない並びにして、並べ替えていないことも確かめる
        $graph = $this->graph([
            ['C', 'A', ['C\\Service']],
            ['A', 'B', ['A\\Provider']],
            ['B', 'C', ['B\\Service']],
        ]);

        $reduced = $graph->withoutClassDependenciesFrom(['A\\Provider']);

        self::assertSame([['C', 'A'], ['B', 'C']], $reduced->edges);
        self::assertSame(
            [0 => 'C', 1 => 'B'],
            array_map(static fn (array $detail): string => $detail['from'], $reduced->edgeDetails),
        );
    }

    public function testKeepsRemainingClassDependenciesAsList(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\First', 'A\\Provider', 'A\\Last']]]);

        $reduced = $graph->withoutClassDependenciesFrom(['A\\Provider']);

        self::assertSame([
            ['from' => 'A\\First', 'to' => 'B\\Target', 'evidence' => []],
            ['from' => 'A\\Last', 'to' => 'B\\Target', 'evidence' => []],
        ], $reduced->edgeDetails[0]['classDependencies']);
    }

    public function testReturnsSameInstanceWhenNothingIsRemoved(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Service']]]);

        self::assertSame($graph, $graph->withoutClassDependenciesFrom([]));
        self::assertSame($graph, $graph->withoutClassDependenciesFrom(['A\\Unknown']));
    }

    public function testIgnoresLetterCaseOfSourceClasses(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider']]]);

        self::assertSame([], $graph->withoutClassDependenciesFrom(['a\\PROVIDER'])->edges);
    }

    public function testKeepsDependenciesPointingToTheGivenClasses(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Service']]]);

        self::assertSame($graph, $graph->withoutClassDependenciesFrom(['B\\Target']));
    }

    public function testKeepsEdgesWithoutDetails(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider']]]);
        $graph = new DependencyGraph($graph->nodes, [...$graph->edges, ['B', 'A']], $graph->edgeDetails);

        self::assertSame([['B', 'A']], $graph->withoutClassDependenciesFrom(['A\\Provider'])->edges);
    }

    public function testDoesNotModifyTheOriginalGraph(): void
    {
        $graph = $this->graph([['A', 'B', ['A\\Provider', 'A\\Service']], ['B', 'A', ['B\\Provider']]]);

        $graph->withoutClassDependenciesFrom(['A\\Provider', 'B\\Provider']);

        self::assertSame([['A', 'B'], ['B', 'A']], $graph->edges);
        self::assertSame(['A\\Provider', 'A\\Service'], array_column($graph->edgeDetails[0]['classDependencies'], 'from'));
        self::assertSame(['B\\Provider'], array_column($graph->edgeDetails[1]['classDependencies'], 'from'));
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
