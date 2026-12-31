<?php

declare(strict_types=1);

namespace Psap\Report;

use Psap\Analyzer\AnalysisCoverage;
use Psap\Baseline\CycleBaselineComparison;
use Psap\Component\Component;
use Psap\Component\CyclePathFinder;
use Psap\Component\DependencyGraph;
use Psap\Component\OutOfScopeDependencyReport;
use Psap\Diagnostic\Diagnostic;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\MetricsSummary;

/**
 * レンダラー（Reporter）共通の入力データ。
 *
 * ComponentMetrics 経由で Component / ClassInfo までたどれるため、
 * Phase 4 の依存グラフ描画（Mermaid / PlantUML）もこの型をそのまま入力にできる。
 */
final readonly class ReportData
{
    public DependencyGraph $dependencyGraph;

    /** @var list<list<string>> 始点を末尾にも含む代表循環経路 */
    public array $cyclePaths;

    /** 解析対象外依存の集計（未指定なら空の集計。メトリクスには影響しない） */
    public OutOfScopeDependencyReport $outOfScopeDependencies;

    /**
     * @param list<ComponentMetrics> $componentMetrics
     * @param list<string> $warnings Analyzer が発したパース警告等
     * @param list<list<string>> $cycles 循環依存（ADP違反）。各要素は循環しているコンポーネント名のリスト
     * @param list<string> $sourcePaths 解析対象として指定されたパス
     * @param list<string> $excludePatterns 解析から除外したパターン
     * @param list<Diagnostic> $diagnostics 機械可読な構造化診断
     */
    public function __construct(
        public array $componentMetrics,
        public MetricsSummary $summary,
        public array $warnings,
        public array $cycles = [],
        ?DependencyGraph $dependencyGraph = null,
        public ?int $namespaceDepth = null,
        public ?CycleBaselineComparison $cycleBaselineComparison = null,
        public array $sourcePaths = [],
        public bool $docblockEnabled = true,
        public array $excludePatterns = [],
        public ?AnalysisCoverage $analysisCoverage = null,
        public array $diagnostics = [],
        ?OutOfScopeDependencyReport $outOfScopeDependencies = null,
    ) {
        $components = array_map(
            static fn (ComponentMetrics $metrics): Component => $metrics->component,
            $componentMetrics,
        );
        $this->dependencyGraph = $dependencyGraph ?? DependencyGraph::fromComponents($components);
        $this->outOfScopeDependencies = $outOfScopeDependencies ?? OutOfScopeDependencyReport::empty();
        $this->cyclePaths = (new CyclePathFinder())->find($this->dependencyGraph, $cycles);
    }

    /**
     * @param list<string> $cycle
     * @return list<array{0: string, 1: string}>
     */
    public function edgesInCycle(array $cycle): array
    {
        return array_values(array_filter(
            $this->dependencyGraph->edges,
            static fn (array $edge): bool => in_array($edge[0], $cycle, true) && in_array($edge[1], $cycle, true),
        ));
    }

    /**
     * @return list<array{
     *     path: list<string>,
     *     dependencies: list<array{
     *         from: string,
     *         to: string,
     *         classDependencies: list<array{
     *             from: string,
     *             to: string,
     *             evidence: list<array{kind: string, file: string, line: int}>
     *         }>,
     *     }>,
     * }>
     */
    public function cyclePathDetails(): array
    {
        return array_map(
            static fn (array $group): array => [
                'path' => $group['representativePath'],
                'dependencies' => $group['dependencies'],
            ],
            $this->cycleGroups(),
        );
    }

    /**
     * @return list<array{
     *     components: list<string>,
     *     componentCount: int,
     *     namespaceRelation: 'hierarchical'|'peer',
     *     representativePath: list<string>,
     *     omittedComponents: list<string>,
     *     dependencies: list<array{
     *         from: string,
     *         to: string,
     *         classDependencies: list<array{
     *             from: string,
     *             to: string,
     *             evidence: list<array{kind: string, file: string, line: int}>
     *         }>,
     *     }>,
     *     edges: list<array{
     *         from: string,
     *         to: string,
     *         classDependencyCount: int,
     *         reverseCount: int,
     *         inRepresentativePath: bool,
     *     }>,
     * }>
     */
    public function cycleGroups(): array
    {
        if ($this->cycles === []) {
            return [];
        }

        $edgesByCycle = $this->edgesByCycle();
        $groups = [];
        foreach ($this->cycles as $index => $components) {
            $edges = $edgesByCycle[$index] ?? [];
            $path = $this->cyclePaths[$index] ?? [];
            $pathComponents = array_values(array_unique($path));
            $groups[] = [
                'components' => $components,
                'componentCount' => count($components),
                'namespaceRelation' => $this->namespaceRelation($edges),
                'representativePath' => $path,
                'omittedComponents' => array_values(array_diff($components, $pathComponents)),
                'dependencies' => $this->dependenciesInPath($path),
                'edges' => $edges,
            ];
        }

        return $groups;
    }

    /**
     * コンポーネント間の依存1本分の根拠。
     *
     * cycleGroups() の edges には、出力が膨らまないよう根拠を入れていない。
     * 必要な分だけここから引く。
     *
     * @return array{
     *     from: string,
     *     to: string,
     *     classDependencies: list<array{
     *         from: string,
     *         to: string,
     *         evidence: list<array{kind: string, file: string, line: int}>
     *     }>,
     * }|null
     */
    public function edgeDetail(string $from, string $to): ?array
    {
        foreach ($this->dependencyGraph->edgeDetails as $detail) {
            if ($detail['from'] === $from && $detail['to'] === $to) {
                return $detail;
            }
        }

        return null;
    }

    /**
     * 循環ごとに、メンバーどうしの依存をすべて集める。
     *
     * 逆向きの依存があるものを先に、その中では逆向きに対して少ないものから並べる。
     *
     * @return array<int, list<array{
     *     from: string,
     *     to: string,
     *     classDependencyCount: int,
     *     reverseCount: int,
     *     inRepresentativePath: bool,
     * }>>
     */
    private function edgesByCycle(): array
    {
        // 強連結成分どうしは重ならないので、1つのコンポーネントが入る循環は1つに決まる
        $cycleByComponent = [];
        foreach ($this->cycles as $index => $components) {
            foreach ($components as $component) {
                $cycleByComponent[$component] = $index;
            }
        }

        $countByEdge = [];
        foreach ($this->dependencyGraph->edgeDetails as $detail) {
            $countByEdge[$detail['from'] . "\0" . $detail['to']] = count($detail['classDependencies']);
        }

        $pathEdges = [];
        foreach ($this->cyclePaths as $path) {
            for ($position = 0; isset($path[$position + 1]); $position++) {
                $pathEdges[$path[$position] . "\0" . $path[$position + 1]] = true;
            }
        }

        $edgesByCycle = [];
        foreach ($this->dependencyGraph->edges as [$from, $to]) {
            $index = $cycleByComponent[$from] ?? null;
            if ($index === null || $index !== ($cycleByComponent[$to] ?? null)) {
                continue;
            }
            $edgesByCycle[$index][] = [
                'from' => $from,
                'to' => $to,
                'classDependencyCount' => $countByEdge[$from . "\0" . $to] ?? 0,
                'reverseCount' => $countByEdge[$to . "\0" . $from] ?? 0,
                'inRepresentativePath' => isset($pathEdges[$from . "\0" . $to]),
            ];
        }

        return array_map(self::sortEdges(...), $edgesByCycle);
    }

    /**
     * @param list<array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool}> $edges
     * @return list<array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool}>
     */
    private static function sortEdges(array $edges): array
    {
        // 比較のたびに割合を計算しないよう、比較キーは依存ごとに1回だけ作る
        $sortKeys = array_map(static fn (array $edge): array => [
            $edge['reverseCount'] === 0,
            self::share($edge['classDependencyCount'], $edge['reverseCount']),
            $edge['classDependencyCount'],
            $edge['from'],
            $edge['to'],
        ], $edges);
        asort($sortKeys);

        $sorted = [];
        foreach (array_keys($sortKeys) as $position) {
            $sorted[] = $edges[$position];
        }

        return $sorted;
    }

    /** 両方向のクラス依存のうち、この向きが占める割合 */
    private static function share(int $count, int $reverseCount): float
    {
        $total = $count + $reverseCount;

        return $total === 0 ? 1.0 : $count / $total;
    }

    /**
     * @param list<array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool}> $edges 1つの循環の中の依存
     * @return 'hierarchical'|'peer'
     */
    private function namespaceRelation(array $edges): string
    {
        foreach ($edges as ['from' => $from, 'to' => $to]) {
            if ($this->isNamespaceParent($from, $to) || $this->isNamespaceParent($to, $from)) {
                return 'hierarchical';
            }
        }

        return 'peer';
    }

    private function isNamespaceParent(string $parent, string $child): bool
    {
        return str_starts_with($child, $parent . '\\');
    }

    /**
     * @param list<string> $path
     * @return list<array{
     *     from: string,
     *     to: string,
     *     classDependencies: list<array{
     *         from: string,
     *         to: string,
     *         evidence: list<array{kind: string, file: string, line: int}>
     *     }>,
     * }>
     */
    private function dependenciesInPath(array $path): array
    {
        $detailsByEdge = [];
        foreach ($this->dependencyGraph->edgeDetails as $detail) {
            $detailsByEdge[$detail['from'] . "\0" . $detail['to']] = $detail;
        }

        $dependencies = [];
        for ($index = 0; isset($path[$index + 1]); $index++) {
            $from = $path[$index];
            $to = $path[$index + 1];
            $dependencies[] = $detailsByEdge[$from . "\0" . $to] ?? [
                'from' => $from,
                'to' => $to,
                'classDependencies' => [],
            ];
        }

        return $dependencies;
    }
}
