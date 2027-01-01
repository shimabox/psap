<?php

declare(strict_types=1);

namespace Psap\Report;

use Psap\Analyzer\AnalysisCoverage;
use Psap\Baseline\CycleBaselineComparison;
use Psap\Component\Component;
use Psap\Component\CycleDetector;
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
 *
 * @phpstan-type CycleEdge array{
 *     from: string,
 *     to: string,
 *     classDependencyCount: int,
 *     reverseCount: int,
 *     inRepresentativePath: bool,
 *     wiringCount: int,
 * }
 * @phpstan-type WiringSummary array{
 *     ignored: bool,
 *     compositionRoots: list<string>,
 *     classCount: int,
 *     classes: list<string>,
 *     ignoredClassDependencyCount: int,
 * }
 */
final readonly class ReportData
{
    /** 解析した依存の全体 */
    public DependencyGraph $dependencyGraph;

    /** 循環の検出に使ったグラフ。循環の経路、依存、根拠はすべてここから作る */
    public DependencyGraph $cycleGraph;

    /** @var list<list<string>> 始点を末尾にも含む代表循環経路 */
    public array $cyclePaths;

    /**
     * DIコンテナへの登録を担うクラスからの依存を除くと、循環が残らないか。
     *
     * @var list<bool> cycles と同じ添字
     */
    public array $wiringOnlyByCycle;

    /** 解析対象外依存の集計（未指定なら空の集計。メトリクスには影響しない） */
    public OutOfScopeDependencyReport $outOfScopeDependencies;

    /**
     * @param list<ComponentMetrics> $componentMetrics
     * @param list<string> $warnings Analyzer が発したパース警告等
     * @param list<list<string>> $cycles 循環依存（ADP違反）。各要素は循環しているコンポーネント名のリスト。$cycleGraph から検出したものを渡す
     * @param list<string> $sourcePaths 解析対象として指定されたパス
     * @param list<string> $excludePatterns 解析から除外したパターン
     * @param list<Diagnostic> $diagnostics 機械可読な構造化診断
     * @param DependencyGraph|null $cycleGraph 循環の検出に使ったグラフ（未指定なら依存の全体と同じ）
     * @param list<string> $wiringClasses DIコンテナへの登録を担うクラスの FQCN
     * @param bool $ignoreWiring 循環の検出と、利用元から見える抽象度から、$wiringClasses からの依存を除いたか
     * @param list<string> $compositionRoots DIコンテナへの登録を担うクラスとして名指しされた型の FQCN
     * @param list<string> $enumBases クラスで作ったenumの基底クラスとして名指しされた型の FQCN
     * @param list<string> $classEnums クラスで作ったenumの FQCN。参照されていないものも含む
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
        ?DependencyGraph $cycleGraph = null,
        public array $wiringClasses = [],
        public bool $ignoreWiring = false,
        public array $compositionRoots = [],
        public array $enumBases = [],
        public array $classEnums = [],
    ) {
        $components = array_map(
            static fn (ComponentMetrics $metrics): Component => $metrics->component,
            $componentMetrics,
        );
        $this->dependencyGraph = $dependencyGraph ?? DependencyGraph::fromComponents($components);
        $this->cycleGraph = $cycleGraph ?? $this->dependencyGraph;
        $this->outOfScopeDependencies = $outOfScopeDependencies ?? OutOfScopeDependencyReport::empty();
        $this->cyclePaths = (new CyclePathFinder())->find($this->cycleGraph, $cycles);
        $this->wiringOnlyByCycle = self::findWiringOnlyCycles($this->cycleGraph, $cycles, $wiringClasses);
    }

    /**
     * DIコンテナへの登録を担うクラスとは何かを、レポートで説明する必要があるか。
     *
     * 循環の中の依存にラベルが付くか、オプションで扱いが指定されていれば真。
     */
    public function needsWiringNote(): bool
    {
        if ($this->ignoreWiring || $this->compositionRoots !== []) {
            return true;
        }

        foreach ($this->edgesByCycle() as $edges) {
            if (self::totalWiringCount($edges) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * 循環の中の依存のうち、DIコンテナへの登録を担うクラスからのクラス依存の合計。
     *
     * @param list<CycleEdge> $edges
     */
    public static function totalWiringCount(array $edges): int
    {
        return array_sum(array_column($edges, 'wiringCount'));
    }

    /**
     * DIコンテナへの登録を担うクラスについての集計。
     *
     * ignoredClassDependencyCount は循環の検出から除いたクラス依存の数で、循環の外の依存も含む。
     *
     * @return WiringSummary
     */
    public function wiringSummary(): array
    {
        return [
            'ignored' => $this->ignoreWiring,
            'compositionRoots' => $this->compositionRoots,
            'classCount' => count($this->wiringClasses),
            'classes' => $this->wiringClasses,
            'ignoredClassDependencyCount' => self::countClassDependencies($this->dependencyGraph)
                - self::countClassDependencies($this->cycleGraph),
        ];
    }

    /**
     * @param list<string> $cycle
     * @return list<array{0: string, 1: string}>
     */
    public function edgesInCycle(array $cycle): array
    {
        return array_values(array_filter(
            $this->cycleGraph->edges,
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
     *     edges: list<CycleEdge>,
     *     wiringOnly: bool,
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
                'wiringOnly' => $this->wiringOnlyByCycle[$index],
            ];
        }

        return $groups;
    }

    /**
     * 循環の検出に使ったグラフから引く、コンポーネント間の依存1本分の根拠。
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
        foreach ($this->cycleGraph->edgeDetails as $detail) {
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
     * @return array<int, list<CycleEdge>>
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

        $wiringSources = array_fill_keys(array_map(strtolower(...), $this->wiringClasses), true);
        $countByEdge = [];
        $wiringCountByEdge = [];
        foreach ($this->cycleGraph->edgeDetails as $detail) {
            $key = $detail['from'] . "\0" . $detail['to'];
            $countByEdge[$key] = count($detail['classDependencies']);
            $wiringCountByEdge[$key] = 0;
            foreach ($detail['classDependencies'] as $classDependency) {
                if (isset($wiringSources[strtolower($classDependency['from'])])) {
                    ++$wiringCountByEdge[$key];
                }
            }
        }

        $pathEdges = [];
        foreach ($this->cyclePaths as $path) {
            for ($position = 0; isset($path[$position + 1]); $position++) {
                $pathEdges[$path[$position] . "\0" . $path[$position + 1]] = true;
            }
        }

        $edgesByCycle = [];
        foreach ($this->cycleGraph->edges as [$from, $to]) {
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
                'wiringCount' => $wiringCountByEdge[$from . "\0" . $to] ?? 0,
            ];
        }

        return array_map(self::sortEdges(...), $edgesByCycle);
    }

    /**
     * 依存を減らしても強連結成分は細かくなるだけなので、循環ごとに検出し直さず、全体で1回だけ検出する。
     *
     * @param list<list<string>> $cycles
     * @param list<string> $wiringClasses
     * @return list<bool>
     */
    private static function findWiringOnlyCycles(DependencyGraph $graph, array $cycles, array $wiringClasses): array
    {
        $none = array_map(static fn (array $cycle): bool => false, $cycles);
        if ($cycles === [] || $wiringClasses === []) {
            return $none;
        }

        $reduced = $graph->withoutClassDependenciesFrom($wiringClasses);
        if ($reduced === $graph) {
            return $none;
        }

        $remaining = [];
        foreach ((new CycleDetector())->detect($reduced) as $cycle) {
            foreach ($cycle as $component) {
                $remaining[$component] = true;
            }
        }

        $wiringOnly = [];
        foreach ($cycles as $cycle) {
            $remains = false;
            foreach ($cycle as $component) {
                if (isset($remaining[$component])) {
                    $remains = true;

                    break;
                }
            }
            $wiringOnly[] = !$remains;
        }

        return $wiringOnly;
    }

    private static function countClassDependencies(DependencyGraph $graph): int
    {
        return array_sum(array_map(
            static fn (array $detail): int => count($detail['classDependencies']),
            $graph->edgeDetails,
        ));
    }

    /**
     * @param list<CycleEdge> $edges
     * @return list<CycleEdge>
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
     * @param list<CycleEdge> $edges 1つの循環の中の依存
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
        foreach ($this->cycleGraph->edgeDetails as $detail) {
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
