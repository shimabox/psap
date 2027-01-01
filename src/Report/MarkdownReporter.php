<?php

declare(strict_types=1);

namespace Psap\Report;

use Psap\Component\OutOfScopeDependencyGroup;
use Psap\Component\OutOfScopeDependencyReport;
use Psap\Diagnostic\DiagnosticFormatter;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\Zone;

/**
 * 生成AIと人間のレビューに必要な情報を優先度順にまとめるMarkdownレポート。
 *
 * @phpstan-import-type CycleEdge from ReportData
 */
final class MarkdownReporter implements ReporterInterface
{
    private const int HOTSPOT_LIMIT = 10;
    private const int HOTSPOT_EXAMPLE_LIMIT = 3;
    private const int CYCLE_CLASS_DEPENDENCY_LIMIT = 10;
    private const int CYCLE_EVIDENCE_LIMIT = 5;

    /** 循環の中の依存の表に出す本数の上限（全件は JSON に入る） */
    private const int CYCLE_EDGE_LIMIT = 20;

    /** 代表経路の外から、根拠まで出す依存の本数の上限 */
    private const int CYCLE_EDGE_EVIDENCE_LIMIT = 3;

    /** 解析対象外依存で名前空間グループごとに表示する代表証拠の上限 */
    private const int OUT_OF_SCOPE_EVIDENCE_LIMIT = 3;

    /** 解析対象外依存の要約で表示する名前空間とコンポーネントそれぞれの上限（verbose では全件） */
    private const int OUT_OF_SCOPE_SUMMARY_LIMIT = 10;

    public function __construct(
        private readonly bool $verbose = false,
    ) {
    }

    public function render(ReportData $data): string
    {
        return implode("\n", [
            ...$this->summary($data),
            ...$this->priorities($data),
            ...$this->baselineChanges($data),
            ...$this->cycles($data),
            ...$this->dependencyHotspots($data),
            ...$this->outOfScopeDependencies($data),
            ...$this->metrics($data),
            ...$this->exposedAbstractness($data),
            ...$this->diagnostics($data),
            ...$this->warnings($data),
            ...$this->interpretationNotes($data),
        ]);
    }

    /** @return list<string> */
    private function summary(ReportData $data): array
    {
        $typeCount = array_sum(array_map(
            static fn (ComponentMetrics $metrics): int => count($metrics->component->classInfos),
            $data->componentMetrics,
        ));

        $lines = [
            '# psap Architecture Analysis',
            '',
            '## Analysis Summary',
            '',
            '| Item | Value |',
            '|---|---:|',
            sprintf('| Components | %d |', count($data->componentMetrics)),
            sprintf('| Types | %d |', $typeCount),
            sprintf('| Component dependencies | %d |', count($data->dependencyGraph->edges)),
            sprintf('| Cycle groups | %d |', count($data->cycles)),
            sprintf('| Namespace depth | %s |', $data->namespaceDepth === null ? 'N/A' : (string) $data->namespaceDepth),
            sprintf('| Dependency metrics evaluable | %s |', $data->summary->meanDistance === null ? 'No' : 'Yes'),
            ...$this->coverageSummary($data),
            '',
            '### Analysis Context',
            '',
            '- Source paths ' . $this->codeList($data->sourcePaths),
            '- Docblock dependencies ' . ($data->docblockEnabled ? 'enabled' : 'disabled'),
            '- Exclude patterns ' . $this->codeList($data->excludePatterns),
            ...$this->wiringContext($data),
            '',
        ];

        return $lines;
    }

    /** @return list<string> */
    private function wiringContext(ReportData $data): array
    {
        $lines = [];
        if ($data->compositionRoots !== []) {
            $lines[] = '- Composition roots ' . $this->codeList($data->compositionRoots);
        }
        if ($data->ignoreWiring) {
            $wiring = $data->wiringSummary();
            $lines[] = sprintf(
                '- Cycle detection ignored %s from %d wiring class%s (--ignore-wiring)',
                $this->classDependencies($wiring['ignoredClassDependencyCount']),
                $wiring['classCount'],
                $wiring['classCount'] === 1 ? '' : 'es',
            );
        }

        return $lines;
    }

    /** @return list<string> */
    private function coverageSummary(ReportData $data): array
    {
        if ($data->analysisCoverage === null) {
            return [];
        }

        $ratio = $data->analysisCoverage->ratio();

        return [
            sprintf('| Analysis coverage | %s |', $ratio === null ? 'N/A' : sprintf('%.2f%%', $ratio * 100)),
            sprintf('| Discovered PHP files | %s |', number_format($data->analysisCoverage->discovered)),
            sprintf('| Selected PHP files | %s |', number_format($data->analysisCoverage->selected)),
            sprintf('| Analyzed PHP files | %s |', number_format($data->analysisCoverage->analyzed)),
            sprintf('| Excluded PHP files | %s |', number_format($data->analysisCoverage->excluded)),
            sprintf('| Skipped PHP files | %s |', number_format($data->analysisCoverage->skipped)),
        ];
    }

    /** @return list<string> */
    private function priorities(ReportData $data): array
    {
        $lines = ['## Review Priorities', ''];
        $priorityCount = 0;

        if ($data->cycleBaselineComparison !== null && $data->cycleBaselineComparison->newCycles !== []) {
            foreach ($data->cycleBaselineComparison->newCycles as $cycle) {
                $lines[] = sprintf(
                    '%d. New cycle not present in the baseline involving %s.',
                    ++$priorityCount,
                    $this->codeList($cycle),
                );
            }
        } elseif ($data->cycles !== []) {
            $wiringOnlyCount = count(array_filter($data->wiringOnlyByCycle));
            $lines[] = sprintf(
                '%d. Review %d circular dependency group%s. Concrete paths and source locations are listed below.%s',
                ++$priorityCount,
                count($data->cycles),
                count($data->cycles) === 1 ? '' : 's',
                $wiringOnlyCount > 0
                    ? sprintf(
                        ' %d of them %s no cycle left without dependencies from wiring classes.',
                        $wiringOnlyCount,
                        $wiringOnlyCount === 1 ? 'has' : 'have',
                    )
                    : '',
            );
        }

        foreach ($this->zoneMetrics($data) as $metrics) {
            $lines[] = sprintf(
                '%d. Review %s in the %s with D=%s.',
                ++$priorityCount,
                $this->code($metrics->component->name),
                $metrics->zone === Zone::Pain ? 'pain zone' : 'uselessness zone',
                $this->decimal($metrics->distance),
            );
        }

        if ($priorityCount === 0) {
            $lines[] = 'No circular dependencies or SAP zone matches were detected.';
        }

        $lines[] = '';

        return $lines;
    }

    /** @return list<ComponentMetrics> */
    private function zoneMetrics(ReportData $data): array
    {
        $metrics = array_values(array_filter(
            $data->componentMetrics,
            static fn (ComponentMetrics $item): bool => $item->zone !== Zone::None,
        ));
        usort($metrics, static fn (ComponentMetrics $a, ComponentMetrics $b): int => $b->distance <=> $a->distance);

        return $metrics;
    }

    /** @return list<string> */
    private function baselineChanges(ReportData $data): array
    {
        if ($data->cycleBaselineComparison === null) {
            return [];
        }

        $lines = [
            '## Cycle Baseline Changes',
            '',
            sprintf('- New cycle groups %d', count($data->cycleBaselineComparison->newCycles)),
            sprintf('- Resolved cycle groups %d', count($data->cycleBaselineComparison->resolvedCycles)),
        ];
        foreach ($data->cycleBaselineComparison->newCycles as $cycle) {
            $lines[] = '- New ' . $this->codeList($cycle);
        }
        foreach ($data->cycleBaselineComparison->resolvedCycles as $cycle) {
            $lines[] = '- Resolved ' . $this->codeList($cycle);
        }
        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function cycles(ReportData $data): array
    {
        if ($data->cycles === []) {
            return [];
        }

        $lines = ['## Circular Dependencies', ''];
        foreach ($data->cycleGroups() as $index => $cycle) {
            $lines[] = sprintf('### Cycle %d', $index + 1);
            $lines[] = '';
            $lines[] = '- Components ' . $this->codeList($cycle['components']);
            $lines[] = '- Namespace relation ' . $cycle['namespaceRelation'];
            $lines[] = '- Representative shortest path ' . $this->path($cycle['representativePath']);
            if ($cycle['omittedComponents'] !== []) {
                $lines[] = '- Components outside the representative path ' . $this->codeList($cycle['omittedComponents']);
            }
            if (ReportData::totalWiringCount($cycle['edges']) > 0) {
                $lines[] = sprintf(
                    '- Without dependencies from wiring classes %s cycle remains among these components',
                    $cycle['wiringOnly'] ? 'no' : 'a',
                );
            }
            $lines[] = '';

            array_push($lines, ...$this->cycleEdges($cycle['edges']));
            foreach ($cycle['dependencies'] as $dependency) {
                array_push($lines, ...$this->dependencyEvidence($dependency));
            }
            foreach ($this->edgesNeedingEvidence($cycle['edges']) as $edge) {
                $dependency = $data->edgeDetail($edge['from'], $edge['to']);
                if ($dependency !== null) {
                    array_push($lines, ...$this->dependencyEvidence($dependency));
                }
            }
        }

        return $lines;
    }

    /**
     * 循環の中の依存の一覧。どちらの向きが正しいかは書かず、数だけを示す。
     *
     * @param list<CycleEdge> $edges
     * @return list<string>
     */
    private function cycleEdges(array $edges): array
    {
        if ($edges === []) {
            return [];
        }

        // 上限で表に出ない依存にだけ件数があるときも列を出し、省略の行の件数と合わせて読めるようにする
        $showsWiring = ReportData::totalWiringCount($edges) > 0;
        $lines = [
            sprintf('#### Edges in this cycle (%d)', count($edges)),
            '',
            '| From | To | Class dependencies | Opposite direction | In representative path |' . ($showsWiring ? ' From wiring classes |' : ''),
            '|---|---|---:|---:|---|' . ($showsWiring ? '---:|' : ''),
        ];
        $visibleEdges = array_slice($edges, 0, self::CYCLE_EDGE_LIMIT);
        foreach ($visibleEdges as $edge) {
            $lines[] = sprintf(
                '| %s | %s | %d | %d | %s |%s',
                $this->code($edge['from']),
                $this->code($edge['to']),
                $edge['classDependencyCount'],
                $edge['reverseCount'],
                $edge['inRepresentativePath'] ? 'yes' : '',
                $showsWiring ? sprintf(' %d |', $edge['wiringCount']) : '',
            );
        }
        $lines[] = '';

        $omittedEdges = array_slice($edges, count($visibleEdges));
        if ($omittedEdges !== []) {
            $omittedWiringCount = ReportData::totalWiringCount($omittedEdges);
            $lines[] = sprintf(
                '%d additional edge%s omitted%s.',
                count($omittedEdges),
                count($omittedEdges) === 1 ? '' : 's',
                $omittedWiringCount > 0
                    ? sprintf(', including %s from wiring classes', $this->classDependencies($omittedWiringCount))
                    : '',
            );
            $lines[] = '';
        }

        return $lines;
    }

    private function classDependencies(int $count): string
    {
        return sprintf('%d class dependenc%s', $count, $count === 1 ? 'y' : 'ies');
    }

    /**
     * 代表経路とは別に根拠を出す依存。代表経路の分は根拠がもう出ているので選ばない。
     *
     * @param list<CycleEdge> $edges
     * @return list<CycleEdge>
     */
    private function edgesNeedingEvidence(array $edges): array
    {
        $candidates = array_filter(
            $edges,
            static fn (array $edge): bool => $edge['reverseCount'] > 0 && !$edge['inRepresentativePath'],
        );

        return array_slice(array_values($candidates), 0, self::CYCLE_EDGE_EVIDENCE_LIMIT);
    }

    /**
     * @param array{
     *     from: string,
     *     to: string,
     *     classDependencies: list<array{
     *         from: string,
     *         to: string,
     *         evidence: list<array{kind: string, file: string, line: int}>
     *     }>,
     * } $dependency
     * @return list<string>
     */
    private function dependencyEvidence(array $dependency): array
    {
        $lines = [
            sprintf('#### %s to %s', $this->code($dependency['from']), $this->code($dependency['to'])),
            '',
        ];
        $visibleDependencies = array_slice($dependency['classDependencies'], 0, self::CYCLE_CLASS_DEPENDENCY_LIMIT);
        foreach ($visibleDependencies as $classDependency) {
            $lines[] = sprintf(
                '- %s to %s',
                $this->code($classDependency['from']),
                $this->code($classDependency['to']),
            );
            $visibleEvidence = array_slice($classDependency['evidence'], 0, self::CYCLE_EVIDENCE_LIMIT);
            foreach ($visibleEvidence as $evidence) {
                $lines[] = sprintf(
                    '  - `%s` at %s',
                    $evidence['kind'],
                    $this->location($evidence['file'], $evidence['line']),
                );
            }
            $remainingEvidence = count($classDependency['evidence']) - count($visibleEvidence);
            if ($remainingEvidence > 0) {
                $lines[] = sprintf('  - %d additional source location%s omitted', $remainingEvidence, $remainingEvidence === 1 ? '' : 's');
            }
        }
        $remainingDependencies = count($dependency['classDependencies']) - count($visibleDependencies);
        if ($remainingDependencies > 0) {
            $lines[] = sprintf('- %d additional class dependenc%s omitted', $remainingDependencies, $remainingDependencies === 1 ? 'y' : 'ies');
        }
        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function dependencyHotspots(ReportData $data): array
    {
        if ($data->dependencyGraph->edgeDetails === []) {
            return [];
        }

        $dependencies = $data->dependencyGraph->edgeDetails;
        usort($dependencies, static function (array $a, array $b): int {
            $byCount = count($b['classDependencies']) <=> count($a['classDependencies']);

            return $byCount !== 0 ? $byCount : [$a['from'], $a['to']] <=> [$b['from'], $b['to']];
        });
        $visibleDependencies = array_slice($dependencies, 0, self::HOTSPOT_LIMIT);

        $lines = ['## Dependency Hotspots', ''];
        foreach ($visibleDependencies as $dependency) {
            $lines[] = sprintf(
                '### %s to %s',
                $this->code($dependency['from']),
                $this->code($dependency['to']),
            );
            $lines[] = '';
            $lines[] = sprintf('Class dependencies %d', count($dependency['classDependencies']));
            $lines[] = '';
            foreach (array_slice($dependency['classDependencies'], 0, self::HOTSPOT_EXAMPLE_LIMIT) as $classDependency) {
                $locations = array_map(
                    fn (array $evidence): string => sprintf(
                        '`%s` at %s',
                        $evidence['kind'],
                        $this->location($evidence['file'], $evidence['line']),
                    ),
                    array_slice($classDependency['evidence'], 0, 2),
                );
                $suffix = $locations === [] ? '' : ' using ' . implode(', ', $locations);
                $lines[] = sprintf(
                    '- %s to %s%s',
                    $this->code($classDependency['from']),
                    $this->code($classDependency['to']),
                    $suffix,
                );
            }
            $lines[] = '';
        }

        $remaining = count($dependencies) - count($visibleDependencies);
        if ($remaining > 0) {
            $lines[] = sprintf('%d additional component dependencies omitted.', $remaining);
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * 解析対象外依存。通常は要約のみ、verbose ではコンポーネント別詳細と証拠も出す。
     * 0件でも見出しは必ず出す（レポートの構成を安定させるため）。
     *
     * @return list<string>
     */
    private function outOfScopeDependencies(ReportData $data): array
    {
        $report = $data->outOfScopeDependencies;
        $lines = ['## Dependencies outside analysis scope', ''];

        if ($report->isEmpty()) {
            return [...$lines, '0 (None)', ''];
        }

        $lines[] = sprintf(
            'Distinct classes outside the analysis scope %d in %d namespace%s. These are excluded from Ca, Ce, I, A and D.',
            $report->dependencyCount(),
            $report->groupCount(),
            $report->groupCount() === 1 ? '' : 's',
        );
        $lines[] = '';

        if (!$this->verbose) {
            array_push($lines, ...$this->outOfScopeSummary($report));

            return $lines;
        }

        $lines[] = '| Namespace | Classes | Referencing classes |';
        $lines[] = '|---|---:|---:|';
        foreach ($report->groups as $group) {
            $lines[] = sprintf(
                '| %s | %d | %d |',
                $this->code($group->namespace),
                $group->dependencyCount(),
                $group->sourceCount(),
            );
        }
        $lines[] = '';

        foreach ($report->components as $component) {
            $lines[] = sprintf('### %s', $this->code($component->name));
            $lines[] = '';
            $lines[] = '| Namespace | Classes | Referencing classes |';
            $lines[] = '|---|---:|---:|';
            foreach ($component->groups as $group) {
                $lines[] = sprintf(
                    '| %s | %d | %d |',
                    $this->code($group->namespace),
                    $group->dependencyCount(),
                    $group->sourceCount(),
                );
            }
            $lines[] = '';
            foreach ($component->groups as $group) {
                $lines = [...$lines, ...$this->outOfScopeGroupEvidence($group)];
            }
        }

        return $lines;
    }

    /**
     * 解析対象外依存の要約。集計は件数の多い順に並んでいるため、先頭から上限までを出す。
     *
     * @return list<string>
     */
    private function outOfScopeSummary(OutOfScopeDependencyReport $report): array
    {
        $lines = [
            '| Namespace | Classes | Referencing classes |',
            '|---|---:|---:|',
        ];
        $visibleGroups = array_slice($report->groups, 0, self::OUT_OF_SCOPE_SUMMARY_LIMIT);
        foreach ($visibleGroups as $group) {
            $lines[] = sprintf(
                '| %s | %d | %d |',
                $this->code($group->namespace),
                $group->dependencyCount(),
                $group->sourceCount(),
            );
        }
        $lines[] = '';

        $remainingGroups = count($report->groups) - count($visibleGroups);
        if ($remainingGroups > 0) {
            $lines[] = sprintf('%d additional namespace%s omitted.', $remainingGroups, $remainingGroups === 1 ? '' : 's');
            $lines[] = '';
        }

        if ($report->components !== []) {
            $lines[] = '| Component | Classes |';
            $lines[] = '|---|---:|';
            $visibleComponents = array_slice($report->components, 0, self::OUT_OF_SCOPE_SUMMARY_LIMIT);
            foreach ($visibleComponents as $component) {
                $lines[] = sprintf('| %s | %d |', $this->code($component->name), $component->dependencyCount());
            }
            $lines[] = '';

            $remainingComponents = count($report->components) - count($visibleComponents);
            if ($remainingComponents > 0) {
                $lines[] = sprintf('%d additional component%s omitted.', $remainingComponents, $remainingComponents === 1 ? '' : 's');
                $lines[] = '';
            }
        }

        $lines[] = 'Run with `-v` or `--format json` for the full list and source locations.';
        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function outOfScopeGroupEvidence(OutOfScopeDependencyGroup $group): array
    {
        if ($group->evidence === []) {
            return [
                sprintf('- %s no source evidence available', $this->code($group->namespace)),
                '',
            ];
        }

        $lines = [sprintf('- %s', $this->code($group->namespace))];
        $visibleEvidence = array_slice($group->evidence, 0, self::OUT_OF_SCOPE_EVIDENCE_LIMIT);
        foreach ($visibleEvidence as $evidence) {
            $lines[] = sprintf(
                '  - %s to %s using `%s` at %s',
                $this->code($evidence->sourceFqcn),
                $this->code($evidence->targetFqcn),
                $evidence->kind->value,
                $this->location($evidence->file, $evidence->line),
            );
        }
        $remaining = count($group->evidence) - count($visibleEvidence);
        if ($remaining > 0) {
            $lines[] = sprintf('  - %d additional source location%s omitted', $remaining, $remaining === 1 ? '' : 's');
        }
        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function metrics(ReportData $data): array
    {
        $lines = [
            '## Component Metrics',
            '',
            '| Component | Types | Ca | Ce | I | A | D | Zone |',
            '|---|---:|---:|---:|---:|---:|---:|---|',
        ];
        foreach ($data->componentMetrics as $metrics) {
            $evaluable = $metrics->dependencyMetricsEvaluable;
            $lines[] = sprintf(
                '| %s | %d | %s | %s | %s | %s | %s | %s |',
                $this->code($metrics->component->name),
                count($metrics->component->classInfos),
                $evaluable ? (string) $metrics->ca : 'N/A',
                $evaluable ? (string) $metrics->ce : 'N/A',
                $evaluable ? $this->decimal($metrics->instability) : 'N/A',
                $this->decimal($metrics->abstractness),
                $evaluable ? $this->decimal($metrics->distance) : 'N/A',
                $this->zone($metrics->zone),
            );
        }
        $lines[] = '';
        $lines[] = $data->summary->meanDistance === null || $data->summary->varianceDistance === null
            ? 'Mean D and variance D are not evaluable.'
            : sprintf(
                'Mean D %s. Variance D %s.',
                $this->decimal($data->summary->meanDistance),
                $this->decimal($data->summary->varianceDistance),
            );
        $lines[] = '';

        return $lines;
    }

    /**
     * 利用元から見える抽象度。出すコンポーネントがなければ、節ごと出さない。
     *
     * @return list<string>
     */
    private function exposedAbstractness(ReportData $data): array
    {
        $visibleMetrics = $this->exposedMetrics($data);
        if ($visibleMetrics === []) {
            return [];
        }

        $description = 'Only types referenced from other components are counted. Interfaces, abstract classes and enums count as abstract. This value is separate from A.';
        if (!$this->verbose) {
            $description .= ' Listed components are those whose zone differs.';
        }
        if ($data->ignoreWiring) {
            $description .= ' References from wiring classes are not counted (--ignore-wiring).';
        }

        $lines = [
            '## Exposed Abstractness',
            '',
            $description,
            '',
            '| Component | Exposed types | Exposed A | Exposed D | Zone | Exposed zone |',
            '|---|---:|---:|---:|---|---|',
        ];
        foreach ($visibleMetrics as $metrics) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s |',
                $this->code($metrics->component->name),
                $metrics->dependencyMetricsEvaluable
                    ? sprintf('%d of %d', $metrics->exposedTypeCount, count($metrics->component->classInfos))
                    : 'N/A',
                $metrics->exposedAbstractness === null ? 'N/A' : $this->decimal($metrics->exposedAbstractness),
                $metrics->exposedDistance === null ? 'N/A' : $this->decimal($metrics->exposedDistance),
                $this->zone($metrics->zone),
                $metrics->exposedZone === null ? 'N/A' : $this->zone($metrics->exposedZone),
            );
        }
        $lines[] = '';

        return $lines;
    }

    /**
     * 利用元から見える抽象度を出すコンポーネント。通常はゾーンが食い違うもののみ、verbose では全件。
     *
     * @return list<ComponentMetrics>
     */
    private function exposedMetrics(ReportData $data): array
    {
        if ($this->verbose) {
            return $data->componentMetrics;
        }

        return array_values(array_filter(
            $data->componentMetrics,
            static fn (ComponentMetrics $metrics): bool => $metrics->exposedZone !== null
                && $metrics->exposedZone !== $metrics->zone,
        ));
    }

    private function zone(Zone $zone): string
    {
        return match ($zone) {
            Zone::None => '',
            Zone::Pain => 'pain',
            Zone::Useless => 'uselessness',
        };
    }

    /** @return list<string> */
    private function warnings(ReportData $data): array
    {
        if ($data->warnings === []) {
            return [];
        }

        return [
            '## Warnings',
            '',
            ...array_map(static fn (string $warning): string => '- ' . $warning, $data->warnings),
            '',
        ];
    }

    /** @return list<string> */
    private function diagnostics(ReportData $data): array
    {
        if ($data->diagnostics === []) {
            return [];
        }

        $formatter = new DiagnosticFormatter('en');
        $lines = ['## Diagnostics', ''];
        foreach ($data->diagnostics as $diagnostic) {
            $lines[] = sprintf(
                '- **%s** `%s`: %s',
                ucfirst($diagnostic->severity->value),
                $diagnostic->code->value,
                $formatter->format($diagnostic),
            );
        }
        $lines[] = '';

        return $lines;
    }

    /** @return list<string> */
    private function interpretationNotes(ReportData $data): array
    {
        $lines = [
            '## Interpretation Notes',
            '',
            '- Ca measures incoming dependencies and Ce measures outgoing dependencies.',
            '- I is instability, A is abstractness, and D is distance from the main sequence.',
            '- A cycle group is a strongly connected component. The representative path is one shortest concrete loop and may omit other members.',
            '- Source evidence identifies why a class dependency exists. Multiple syntax kinds or locations can support the same dependency.',
            '- Dependencies outside analysis scope are references to classes that are not part of the analyzed set. They do not affect Ca, Ce, I, A or D. PHP built-in types are excluded from that count.',
        ];
        if ($data->needsWiringNote()) {
            $lines[] = '- A wiring class registers implementations in a DI container. psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root. This is a label, not a judgement of the dependency. Ca, Ce, I, A and D always include these dependencies.';
        }
        if ($this->exposedMetrics($data) !== []) {
            $lines[] = '- Exposed abstractness does not see references from code outside the analysis scope. It does not change A, D, zones, --threshold or the exit code.';
        }

        return $lines;
    }

    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function code(string $value): string
    {
        return str_contains($value, '`') ? '`` ' . $value . ' ``' : '`' . $value . '`';
    }

    /** @param list<string> $values */
    private function codeList(array $values): string
    {
        return $values === [] ? 'none' : implode(', ', array_map($this->code(...), $values));
    }

    /** @param list<string> $components */
    private function path(array $components): string
    {
        return $components === [] ? 'unavailable' : implode(' -> ', array_map($this->code(...), $components));
    }

    private function location(string $file, int $line): string
    {
        return $this->code($file . ':' . $line);
    }
}
