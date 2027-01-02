<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\AnalysisCoverage;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\TypeKind;
use Psap\Baseline\CycleBaselineComparison;
use Psap\Component\Component;
use Psap\Component\DependencyGraph;
use Psap\Component\OutOfScopeDependencyComponent;
use Psap\Component\OutOfScopeDependencyEvidence;
use Psap\Component\OutOfScopeDependencyGroup;
use Psap\Component\OutOfScopeDependencyReport;
use Psap\Diagnostic\Diagnostic;
use Psap\Diagnostic\DiagnosticAction;
use Psap\Diagnostic\DiagnosticCode;
use Psap\Diagnostic\DiagnosticSeverity;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\MetricsSummary;
use Psap\Metrics\Zone;
use Psap\Report\MarkdownReporter;
use Psap\Report\ReportData;

final class MarkdownReporterTest extends TestCase
{
    private const array FIRST_TEN_NAMESPACE_ROWS = [
        '| `Vendor\\Ns01` | 1 | 1 |',
        '| `Vendor\\Ns02` | 1 | 1 |',
        '| `Vendor\\Ns03` | 1 | 1 |',
        '| `Vendor\\Ns04` | 1 | 1 |',
        '| `Vendor\\Ns05` | 1 | 1 |',
        '| `Vendor\\Ns06` | 1 | 1 |',
        '| `Vendor\\Ns07` | 1 | 1 |',
        '| `Vendor\\Ns08` | 1 | 1 |',
        '| `Vendor\\Ns09` | 1 | 1 |',
        '| `Vendor\\Ns10` | 1 | 1 |',
    ];

    private const array FIRST_TEN_COMPONENT_ROWS = [
        '| `App\\Comp01` | 1 |',
        '| `App\\Comp02` | 1 |',
        '| `App\\Comp03` | 1 |',
        '| `App\\Comp04` | 1 |',
        '| `App\\Comp05` | 1 |',
        '| `App\\Comp06` | 1 |',
        '| `App\\Comp07` | 1 |',
        '| `App\\Comp08` | 1 |',
        '| `App\\Comp09` | 1 |',
        '| `App\\Comp10` | 1 |',
    ];

    public function testRendersAnalysisContextPrioritiesCycleEvidenceAndMetrics(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', 1, 1, 0.5, 0.0, 0.5, Zone::None, 'App\\Domain\\Order'),
            $this->metrics('App\\Infra', 1, 1, 0.5, 0.0, 0.5, Zone::Pain, 'App\\Infra\\Repository'),
        ];
        $graph = new DependencyGraph(
            ['App\\Domain', 'App\\Infra'],
            [['App\\Domain', 'App\\Infra'], ['App\\Infra', 'App\\Domain']],
            [
                [
                    'from' => 'App\\Domain',
                    'to' => 'App\\Infra',
                    'classDependencies' => [[
                        'from' => 'App\\Domain\\Order',
                        'to' => 'App\\Infra\\Repository',
                        'evidence' => [[
                            'kind' => 'parameter_type',
                            'file' => 'Domain/Order.php',
                            'line' => 18,
                        ]],
                    ]],
                ],
                [
                    'from' => 'App\\Infra',
                    'to' => 'App\\Domain',
                    'classDependencies' => [[
                        'from' => 'App\\Infra\\Repository',
                        'to' => 'App\\Domain\\Order',
                        'evidence' => [[
                            'kind' => 'return_type',
                            'file' => 'Infra/Repository.php',
                            'line' => 24,
                        ]],
                    ]],
                ],
            ],
        );
        $data = new ReportData(
            componentMetrics: $metrics,
            summary: MetricsSummary::from($metrics),
            warnings: ['One file could not be parsed.'],
            cycles: [['App\\Domain', 'App\\Infra']],
            dependencyGraph: $graph,
            namespaceDepth: 2,
            cycleBaselineComparison: new CycleBaselineComparison(
                [['App\\Domain', 'App\\Infra']],
                [['App\\Legacy', 'App\\Old']],
            ),
            sourcePaths: ['src'],
            docblockEnabled: false,
            excludePatterns: ['*/Generated/*'],
        );

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('# psap Architecture Analysis', $output);
        self::assertStringContainsString('| Components | 2 |', $output);
        self::assertStringContainsString('- Source paths `src`', $output);
        self::assertStringContainsString('- Docblock dependencies disabled', $output);
        self::assertStringContainsString('- Exclude patterns `*/Generated/*`', $output);
        self::assertStringContainsString('New cycle not present in the baseline', $output);
        self::assertStringContainsString('Review `App\\Infra` in the pain zone', $output);
        self::assertStringContainsString('## Cycle Baseline Changes', $output);
        self::assertStringContainsString('Representative shortest path `App\\Domain` -> `App\\Infra` -> `App\\Domain`', $output);
        self::assertStringContainsString('`parameter_type` at `Domain/Order.php:18`', $output);
        self::assertStringContainsString('## Dependency Hotspots', $output);
        self::assertStringContainsString('| `App\\Domain` | 1 | 1 | 1 | 0.50 | 0.00 | 0.50 |  |', $output);
        self::assertStringContainsString('- One file could not be parsed.', $output);
        self::assertStringContainsString('## Interpretation Notes', $output);
    }

    public function testStatesWhenNoPrioritiesExistAndMetricsAreNotEvaluable(): void
    {
        $metrics = [$this->metrics('App', 0, 0, 0.0, 0.5, 0.5, Zone::None, 'App\\Thing', false)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('No circular dependencies or SAP zone matches were detected.', $output);
        self::assertStringContainsString('| `App` | 1 | N/A | N/A | N/A | 0.50 | N/A |  |', $output);
        self::assertStringContainsString('Mean D and variance D are not evaluable.', $output);
        self::assertStringNotContainsString('## Circular Dependencies', $output);
        self::assertStringNotContainsString('## Dependency Hotspots', $output);
    }

    public function testStatesWhenNoPrioritiesExistForEvaluableMetrics(): void
    {
        $output = (new MarkdownReporter())->render($this->priorityData(Zone::None, cyclic: false));

        self::assertStringContainsString(
            "## Review Priorities\n\nNo circular dependencies or SAP zone matches were detected.\n",
            $output,
        );
        self::assertStringNotContainsString('violations', $output);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('priorityProvider')]
    public function testOmitsTheNoPrioritiesStatementWhenAnyPriorityExists(
        Zone $infraZone,
        bool $cyclic,
        array $expected,
    ): void {
        $output = (new MarkdownReporter())->render($this->priorityData($infraZone, $cyclic));

        self::assertStringNotContainsString('No circular dependencies or SAP zone', $output);
        foreach ($expected as $text) {
            self::assertStringContainsString($text, $output);
        }
    }

    /** @return iterable<string, array{Zone, bool, list<string>}> */
    public static function priorityProvider(): iterable
    {
        yield 'cycle only' => [Zone::None, true, ['Review 1 circular dependency group.']];
        yield 'pain zone only' => [Zone::Pain, false, ['in the pain zone']];
        yield 'uselessness zone only' => [Zone::Useless, false, ['in the uselessness zone']];
        yield 'cycle and pain zone' => [
            Zone::Pain,
            true,
            ['Review 1 circular dependency group.', 'in the pain zone'],
        ];
    }

    public function testOmitsTheNoPrioritiesStatementWhenOnlyANewCycleExists(): void
    {
        $output = (new MarkdownReporter())->render($this->priorityData(
            Zone::None,
            cyclic: true,
            comparison: new CycleBaselineComparison([['App\\Domain', 'App\\Infra']], []),
        ));

        self::assertStringNotContainsString('No circular dependencies or SAP zone', $output);
        self::assertStringContainsString('New cycle not present in the baseline', $output);
        // 新しい循環があるときは、循環の件数の項目を出さない
        self::assertStringNotContainsString('Review 1 circular dependency group.', $output);
    }

    public function testRendersStructuredDiagnosticsInEnglish(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            diagnostics: [new Diagnostic(
                code: DiagnosticCode::SourceParseFailed,
                severity: DiagnosticSeverity::Warning,
                file: 'src/Broken.php',
                line: 7,
                context: ['detail' => 'Unexpected token.'],
                actions: [DiagnosticAction::FixSource, DiagnosticAction::ExcludeFile],
            )],
        );

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('## Diagnostics', $output);
        self::assertStringContainsString('**Warning** `source.parse_failed`', $output);
        self::assertStringContainsString('src/Broken.php:7', $output);
        self::assertStringContainsString('Fix the PHP source code.', $output);
    }

    public function testAddsFileCoverageToAnalysisSummary(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(10_715, 8_205, 8_204, 2_510, 1),
        );

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('| Analysis coverage | 99.99% |', $output);
        self::assertStringContainsString('| Discovered PHP files | 10,715 |', $output);
        self::assertStringContainsString('| Selected PHP files | 8,205 |', $output);
        self::assertStringContainsString('| Analyzed PHP files | 8,204 |', $output);
        self::assertStringContainsString('| Excluded PHP files | 2,510 |', $output);
        self::assertStringContainsString('| Skipped PHP files | 1 |', $output);
    }

    public function testRendersFileCoverageAsNotApplicableWhenNoFilesAreSelected(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(5, 0, 0, 5, 0),
        );

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('| Analysis coverage | N/A |', $output);
    }

    public function testOmitsFileCoverageWhenUnavailable(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $output = (new MarkdownReporter())->render($data);

        self::assertStringNotContainsString('| Analysis coverage |', $output);
        self::assertStringNotContainsString('| Discovered PHP files |', $output);
    }

    public function testRendersOutOfScopeDependenciesWithGroupTablesAndEvidence(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: $this->outOfScopeReport(),
        );

        $output = (new MarkdownReporter(verbose: true))->render($data);

        self::assertStringContainsString('## Dependencies outside analysis scope', $output);
        self::assertStringContainsString('Distinct classes outside the analysis scope 3 in 2 namespaces.', $output);
        self::assertStringContainsString('| Namespace | Classes | Referencing classes |', $output);
        self::assertStringContainsString('| `Vendor\\Support\\Facades` | 2 | 2 |', $output);
        self::assertStringContainsString('| `(global)` | 1 | 1 |', $output);
        self::assertStringContainsString('### `App\\Http`', $output);
        self::assertStringContainsString(
            '- `App\\Http\\Controller` to `Vendor\\Support\\Facades\\DB` using `static_call` at `Http/Controller.php:12`',
            $output,
        );
    }

    public function testLimitsOutOfScopeEvidenceToThreePerGroup(): void
    {
        $evidence = [];
        for ($line = 1; $line <= 5; $line++) {
            $evidence[] = new OutOfScopeDependencyEvidence(
                'App\\Http\\Controller',
                'Vendor\\Support\\Facades\\DB',
                DependencyKind::StaticCall,
                'Http/Controller.php',
                $line,
            );
        }
        $group = new OutOfScopeDependencyGroup(
            'Vendor\\Support\\Facades',
            ['Vendor\\Support\\Facades\\DB'],
            ['App\\Http\\Controller'],
            $evidence,
        );
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: new OutOfScopeDependencyReport(
                [$group],
                [new OutOfScopeDependencyComponent('App\\Http', [$group])],
            ),
        );

        $output = (new MarkdownReporter(verbose: true))->render($data);

        self::assertStringContainsString('at `Http/Controller.php:3`', $output);
        self::assertStringNotContainsString('at `Http/Controller.php:4`', $output);
        self::assertStringContainsString('- 2 additional source locations omitted', $output);
    }

    public function testRendersOutOfScopeSectionInFull(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: $this->outOfScopeReport(),
        );

        $output = (new MarkdownReporter(verbose: true))->render($data);

        $expected = <<<'MARKDOWN'
            ## Dependencies outside analysis scope

            Distinct classes outside the analysis scope 3 in 2 namespaces. These are excluded from Ca, Ce, I, A and D.

            | Namespace | Classes | Referencing classes |
            |---|---:|---:|
            | `Vendor\Support\Facades` | 2 | 2 |
            | `(global)` | 1 | 1 |

            ### `App\Http`

            | Namespace | Classes | Referencing classes |
            |---|---:|---:|
            | `Vendor\Support\Facades` | 1 | 1 |
            | `(global)` | 1 | 1 |

            - `Vendor\Support\Facades`
              - `App\Http\Controller` to `Vendor\Support\Facades\DB` using `static_call` at `Http/Controller.php:12`

            - `(global)` no source evidence available


            MARKDOWN;
        self::assertSame($expected, $this->outOfScopeSection($output));
    }

    public function testRendersOutOfScopeSectionWithZeroWhenNothingIsOutOfScope(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString("## Dependencies outside analysis scope\n\n0 (None)", $output);
    }

    public function testSummarizesOutOfScopeDependenciesWithoutVerbose(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->outOfScopeReport());

        $expected = <<<'MARKDOWN'
            ## Dependencies outside analysis scope

            Distinct classes outside the analysis scope 3 in 2 namespaces. These are excluded from Ca, Ce, I, A and D.

            | Namespace | Classes | Referencing classes |
            |---|---:|---:|
            | `Vendor\Support\Facades` | 2 | 2 |
            | `(global)` | 1 | 1 |

            | Component | Classes |
            |---|---:|
            | `App\Http` | 2 |

            Run with `-v` or `--format json` for the full list and source locations.


            MARKDOWN;
        self::assertSame($expected, $section);
    }

    public function testSummaryShowsAllNamespacesUpToTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(10, 1));

        self::assertSame(self::FIRST_TEN_NAMESPACE_ROWS, $this->rowsStartingWith('| `Vendor\\Ns', $section));
        self::assertStringNotContainsString('omitted.', $section);
    }

    public function testSummaryOmitsOneNamespaceBeyondTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(11, 1));

        self::assertSame(self::FIRST_TEN_NAMESPACE_ROWS, $this->rowsStartingWith('| `Vendor\\Ns', $section));
        self::assertStringContainsString("\n\n1 additional namespace omitted.\n\n| Component | Classes |\n", $section);
    }

    public function testSummaryOmitsMultipleNamespacesBeyondTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(12, 1));

        self::assertSame(self::FIRST_TEN_NAMESPACE_ROWS, $this->rowsStartingWith('| `Vendor\\Ns', $section));
        self::assertStringContainsString("\n\n2 additional namespaces omitted.\n\n| Component | Classes |\n", $section);
    }

    public function testSummaryShowsAllComponentsUpToTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(1, 10));

        self::assertSame(self::FIRST_TEN_COMPONENT_ROWS, $this->rowsStartingWith('| `App\\Comp', $section));
        self::assertStringNotContainsString('omitted.', $section);
    }

    public function testSummaryOmitsOneComponentBeyondTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(1, 11));

        self::assertSame(self::FIRST_TEN_COMPONENT_ROWS, $this->rowsStartingWith('| `App\\Comp', $section));
        self::assertStringContainsString("\n\n1 additional component omitted.\n\nRun with ", $section);
    }

    public function testSummaryOmitsMultipleComponentsBeyondTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(1, 12));

        self::assertSame(self::FIRST_TEN_COMPONENT_ROWS, $this->rowsStartingWith('| `App\\Comp', $section));
        self::assertStringContainsString("\n\n2 additional components omitted.\n\nRun with ", $section);
    }

    public function testSummaryKeepsTheGivenOrderWhenBothTablesExceedTheLimit(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->ascendingOutOfScopeReport());

        $expected = <<<'MARKDOWN'
            ## Dependencies outside analysis scope

            Distinct classes outside the analysis scope 66 in 11 namespaces. These are excluded from Ca, Ce, I, A and D.

            | Namespace | Classes | Referencing classes |
            |---|---:|---:|
            | `Vendor\Ns11` | 1 | 2 |
            | `Vendor\Ns10` | 2 | 3 |
            | `Vendor\Ns09` | 3 | 4 |
            | `Vendor\Ns08` | 4 | 5 |
            | `Vendor\Ns07` | 5 | 6 |
            | `Vendor\Ns06` | 6 | 7 |
            | `Vendor\Ns05` | 7 | 8 |
            | `Vendor\Ns04` | 8 | 9 |
            | `Vendor\Ns03` | 9 | 10 |
            | `Vendor\Ns02` | 10 | 11 |

            1 additional namespace omitted.

            | Component | Classes |
            |---|---:|
            | `App\Comp11` | 2 |
            | `App\Comp10` | 3 |
            | `App\Comp09` | 4 |
            | `App\Comp08` | 5 |
            | `App\Comp07` | 6 |
            | `App\Comp06` | 7 |
            | `App\Comp05` | 8 |
            | `App\Comp04` | 9 |
            | `App\Comp03` | 10 |
            | `App\Comp02` | 11 |

            1 additional component omitted.

            Run with `-v` or `--format json` for the full list and source locations.


            MARKDOWN;
        self::assertSame($expected, $section);
    }

    public function testVerboseShowsAllNamespacesAndComponentsBeyondTheSummaryLimit(): void
    {
        $section = $this->renderOutOfScopeSection(
            new MarkdownReporter(verbose: true),
            $this->ascendingOutOfScopeReport(),
        );

        // コンポーネントごとの表にも同じ名前空間が出るため、全体の表は最初の `### ` より前だけを見る
        $overall = strstr($section, "\n### ", true);
        self::assertNotFalse($overall);
        self::assertSame([
            '| `Vendor\\Ns11` | 1 | 2 |',
            '| `Vendor\\Ns10` | 2 | 3 |',
            '| `Vendor\\Ns09` | 3 | 4 |',
            '| `Vendor\\Ns08` | 4 | 5 |',
            '| `Vendor\\Ns07` | 5 | 6 |',
            '| `Vendor\\Ns06` | 6 | 7 |',
            '| `Vendor\\Ns05` | 7 | 8 |',
            '| `Vendor\\Ns04` | 8 | 9 |',
            '| `Vendor\\Ns03` | 9 | 10 |',
            '| `Vendor\\Ns02` | 10 | 11 |',
            '| `Vendor\\Ns01` | 11 | 12 |',
        ], $this->rowsStartingWith('| `Vendor\\Ns', $overall));
        self::assertSame([
            '### `App\\Comp11`',
            '### `App\\Comp10`',
            '### `App\\Comp09`',
            '### `App\\Comp08`',
            '### `App\\Comp07`',
            '### `App\\Comp06`',
            '### `App\\Comp05`',
            '### `App\\Comp04`',
            '### `App\\Comp03`',
            '### `App\\Comp02`',
            '### `App\\Comp01`',
        ], $this->rowsStartingWith('### ', $section));
        self::assertStringNotContainsString('omitted.', $section);
        self::assertStringNotContainsString('Run with', $section);
    }

    public function testRendersTheSameEmptyOutOfScopeSectionRegardlessOfVerbose(): void
    {
        $expected = <<<'MARKDOWN'
            ## Dependencies outside analysis scope

            0 (None)


            MARKDOWN;

        $report = OutOfScopeDependencyReport::empty();
        self::assertSame($expected, $this->renderOutOfScopeSection(new MarkdownReporter(), $report));
        self::assertSame($expected, $this->renderOutOfScopeSection(new MarkdownReporter(verbose: true), $report));
    }

    public function testSummaryLeavesOutTheComponentTableWhenNoComponentsAreGiven(): void
    {
        $section = $this->renderOutOfScopeSection(new MarkdownReporter(), $this->countedOutOfScopeReport(1, 0));

        self::assertStringNotContainsString('| Component | Classes |', $section);
        self::assertStringContainsString("| `Vendor\\Ns01` | 1 | 1 |\n\nRun with ", $section);
    }

    public function testOmitsExposedAbstractnessWhenNoZoneDiffers(): void
    {
        $metrics = [$this->sameZone(), $this->unreferenced()];
        $output = (new MarkdownReporter())->render($this->exposedData($metrics));

        self::assertStringNotContainsString('Exposed', $output);
    }

    public function testShowsOnlyComponentsWhoseZoneDiffersBetweenMetricsAndDiagnostics(): void
    {
        // 苦痛ゾーンから外れる向きと、入る向きの両方を、渡した順に出す
        $metrics = [$this->leavingPainZone(), $this->sameZone(), $this->enteringPainZone(), $this->unreferenced()];
        $output = (new MarkdownReporter())->render($this->exposedData($metrics));

        self::assertSame(
            <<<'MARKDOWN'
                ## Exposed Abstractness

                Only types referenced from other components are counted. Interfaces, abstract classes and enums count as abstract. This value is separate from A. Listed components are those whose zone differs.

                | Component | Exposed types | Exposed A | Exposed D | Zone | Exposed zone |
                |---|---:|---:|---:|---|---|
                | `App\Billing` | 1 of 11 | 1.00 | 0.00 | pain |  |
                | `App\Style` | 1 of 3 | 0.00 | 0.67 |  | pain |


                MARKDOWN,
            $this->exposedSection($output),
        );
        self::assertSame(
            ['Component Metrics', 'Exposed Abstractness', 'Diagnostics', 'Interpretation Notes'],
            array_slice($this->headings($output), -4),
        );
    }

    public function testShowsExposedAbstractnessOfEveryComponentWhenVerbose(): void
    {
        $metrics = [$this->leavingPainZone(), $this->sameZone(), $this->unreferenced()];
        $output = (new MarkdownReporter(verbose: true))->render($this->exposedData($metrics));

        self::assertSame(
            <<<'MARKDOWN'
                ## Exposed Abstractness

                Only types referenced from other components are counted. Interfaces, abstract classes and enums count as abstract. This value is separate from A.

                | Component | Exposed types | Exposed A | Exposed D | Zone | Exposed zone |
                |---|---:|---:|---:|---|---|
                | `App\Billing` | 1 of 11 | 1.00 | 0.00 | pain |  |
                | `App\Legacy` | 2 of 2 | 0.00 | 1.00 | pain | pain |
                | `App\Unreferenced` | 0 of 3 | N/A | N/A | uselessness | N/A |


                MARKDOWN,
            $this->exposedSection($output),
        );
    }

    public function testShowsExposedAbstractnessAsNotApplicableWhenUnevaluable(): void
    {
        $data = $this->exposedData([
            $this->metrics('App', 0, 0, 0.0, 0.25, 0.75, Zone::None, 'App\\User', dependencyMetricsEvaluable: false),
        ]);

        self::assertStringNotContainsString('Exposed', (new MarkdownReporter())->render($data));
        self::assertStringContainsString(
            "\n| `App` | N/A | N/A | N/A |  | N/A |\n",
            $this->exposedSection((new MarkdownReporter(verbose: true))->render($data)),
        );
    }

    public function testOmitsExposedAbstractnessWithoutComponentsEvenWhenVerbose(): void
    {
        $output = (new MarkdownReporter(verbose: true))->render($this->exposedData([], ignoreWiring: true));

        self::assertStringNotContainsString('Exposed', $output);
        self::assertStringNotContainsString('References from wiring classes', $output);
    }

    public function testTellsThatReferencesFromWiringClassesAreNotCounted(): void
    {
        $data = $this->exposedData([$this->leavingPainZone()], ignoreWiring: true);
        $suffix = " References from wiring classes are not counted (--ignore-wiring).\n\n| Component |";

        self::assertStringContainsString(
            'Listed components are those whose zone differs.' . $suffix,
            $this->exposedSection((new MarkdownReporter())->render($data)),
        );
        self::assertStringContainsString(
            'This value is separate from A.' . $suffix,
            $this->exposedSection((new MarkdownReporter(verbose: true))->render($data)),
        );
    }

    public function testEndsInterpretationNotesWithExposedAbstractness(): void
    {
        $note = '- Exposed abstractness does not see references from code outside the analysis scope.'
            . ' It does not change A, D, zones, --threshold or the exit code.';

        $output = (new MarkdownReporter())->render($this->exposedData([$this->leavingPainZone()]));
        self::assertStringEndsWith("PHP built-in types are excluded from that count.\n" . $note, $output);

        $output = (new MarkdownReporter())->render($this->exposedData([$this->leavingPainZone()], ignoreWiring: true));
        self::assertStringEndsWith("A and D always include these dependencies.\n" . $note, $output);

        $output = (new MarkdownReporter(verbose: true))->render($this->exposedData([$this->sameZone()]));
        self::assertStringEndsWith("\n" . $note, $output);
    }

    public function testExposedAbstractnessDoesNotChangeOtherSections(): void
    {
        $with = [$this->leavingPainZone(), $this->enteringPainZone()];
        $without = array_map(static fn (ComponentMetrics $metrics): ComponentMetrics => new ComponentMetrics(
            $metrics->component,
            $metrics->ca,
            $metrics->ce,
            $metrics->instability,
            $metrics->abstractness,
            $metrics->distance,
            $metrics->zone,
        ), $with);

        $actual = (new MarkdownReporter())->render($this->exposedData($with));
        $expected = (new MarkdownReporter())->render($this->exposedData($without));

        self::assertStringContainsString(
            "## Review Priorities\n\n1. Review `App\\Billing` in the pain zone with D=0.91.\n\n",
            $actual,
        );
        $notePosition = strrpos($actual, "\n- Exposed abstractness does not see");
        self::assertNotFalse($notePosition);
        self::assertSame(
            $expected,
            str_replace($this->exposedSection($actual), '', substr($actual, 0, $notePosition)),
        );
    }

    /**
     * 診断が1つあるレポートのデータ。
     *
     * @param list<ComponentMetrics> $metrics
     */
    private function exposedData(array $metrics, bool $ignoreWiring = false): ReportData
    {
        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            diagnostics: [new Diagnostic(
                code: DiagnosticCode::AnalysisNoTypes,
                severity: DiagnosticSeverity::Warning,
                actions: [DiagnosticAction::ReviewSourcePaths],
            )],
            ignoreWiring: $ignoreWiring,
        );
    }

    /**
     * 利用元から見える抽象度の節だけを、次の `## ` 見出しの直前まで切り出す。
     */
    private function exposedSection(string $output): string
    {
        $start = strpos($output, "\n## Exposed Abstractness\n");
        self::assertNotFalse($start);
        $end = strpos($output, "\n## ", $start + 1);
        self::assertNotFalse($end);

        return substr($output, $start + 1, $end - $start);
    }

    /** @return list<string> */
    private function headings(string $output): array
    {
        preg_match_all('/^## (.+)$/m', $output, $matches);

        return $matches[1];
    }

    /** 全部の型では苦痛ゾーン、参照されている型だけでは外れる */
    private function leavingPainZone(): ComponentMetrics
    {
        return $this->exposedComponent('App\\Billing', 11, [1, 0, 0.0, 1 / 11, 10 / 11, Zone::Pain], [1, 1.0, 0.0, Zone::None]);
    }

    /** 全部の型ではゾーンの外、参照されている型だけでは苦痛ゾーンに入る */
    private function enteringPainZone(): ComponentMetrics
    {
        return $this->exposedComponent('App\\Style', 3, [2, 1, 1 / 3, 2 / 3, 0.0, Zone::None], [1, 0.0, 2 / 3, Zone::Pain]);
    }

    private function sameZone(): ComponentMetrics
    {
        return $this->exposedComponent('App\\Legacy', 2, [2, 0, 0.0, 0.0, 1.0, Zone::Pain], [2, 0.0, 1.0, Zone::Pain]);
    }

    private function unreferenced(): ComponentMetrics
    {
        return $this->exposedComponent('App\\Unreferenced', 3, [0, 1, 1.0, 0.8, 0.8, Zone::Useless], [0, null, null, null]);
    }

    /**
     * @param array{int, int, float, float, float, Zone} $existing Ca、Ce、I、A、D、ゾーン
     * @param array{int, float|null, float|null, Zone|null} $exposed 利用元から見える型の数、抽象度、距離、ゾーン
     */
    private function exposedComponent(string $name, int $typeCount, array $existing, array $exposed): ComponentMetrics
    {
        $classInfos = [];
        for ($number = 1; $number <= $typeCount; $number++) {
            $classInfos[] = new ClassInfo($name . '\\Type' . $number, TypeKind::ConcreteClass, '/dummy.php', []);
        }

        return new ComponentMetrics(
            new Component($name, $classInfos),
            ...$existing,
            exposedTypeCount: $exposed[0],
            exposedAbstractness: $exposed[1],
            exposedDistance: $exposed[2],
            exposedZone: $exposed[3],
        );
    }

    private function priorityData(
        Zone $infraZone,
        bool $cyclic,
        ?CycleBaselineComparison $comparison = null,
    ): ReportData {
        $metrics = [
            $this->metrics('App\\Domain', 1, 1, 0.5, 0.0, 0.5, Zone::None, 'App\\Domain\\Order'),
            $this->metrics('App\\Infra', 1, 1, 0.5, 0.0, 0.5, $infraZone, 'App\\Infra\\Repository'),
        ];

        return new ReportData(
            componentMetrics: $metrics,
            summary: MetricsSummary::from($metrics),
            warnings: [],
            cycles: $cyclic ? [['App\\Domain', 'App\\Infra']] : [],
            dependencyGraph: new DependencyGraph(
                ['App\\Domain', 'App\\Infra'],
                $cyclic ? [['App\\Domain', 'App\\Infra'], ['App\\Infra', 'App\\Domain']] : [],
            ),
            cycleBaselineComparison: $comparison,
        );
    }

    private function renderOutOfScopeSection(MarkdownReporter $reporter, OutOfScopeDependencyReport $report): string
    {
        return $this->outOfScopeSection($reporter->render(new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: $report,
        )));
    }

    /** @return list<string> */
    private function rowsStartingWith(string $prefix, string $section): array
    {
        return array_values(array_filter(
            explode("\n", $section),
            static fn (string $line): bool => str_starts_with($line, $prefix),
        ));
    }

    /**
     * 上限の検証用に、どの行も1クラスの集計を指定した件数だけ組み立てる。
     */
    private function countedOutOfScopeReport(int $groupCount, int $componentCount): OutOfScopeDependencyReport
    {
        $groups = [];
        foreach ($this->numbered('Vendor\\Ns', $groupCount) as $namespace) {
            $groups[] = new OutOfScopeDependencyGroup($namespace, [$namespace . '\\C01'], ['App\\Src01'], []);
        }

        $components = [];
        foreach ($this->numbered('App\\Comp', $componentCount) as $name) {
            $components[] = new OutOfScopeDependencyComponent($name, [
                new OutOfScopeDependencyGroup('Vendor\\Ns01', ['Vendor\\Ns01\\C01'], [$name . '\\Source'], []),
            ]);
        }

        return new OutOfScopeDependencyReport($groups, $components);
    }

    /**
     * 並べ替えを検出するため、件数は昇順、名前は降順に並べた11件ずつの集計。
     */
    private function ascendingOutOfScopeReport(): OutOfScopeDependencyReport
    {
        $groups = [];
        $components = [];
        for ($classCount = 1; $classCount <= 11; $classCount++) {
            $number = 12 - $classCount;
            $namespace = sprintf('Vendor\\Ns%02d', $number);
            $groups[] = new OutOfScopeDependencyGroup(
                $namespace,
                $this->numbered($namespace . '\\C', $classCount),
                $this->numbered('App\\Src', $classCount + 1),
                [],
            );

            $name = sprintf('App\\Comp%02d', $number);
            $components[] = new OutOfScopeDependencyComponent($name, [
                new OutOfScopeDependencyGroup(
                    'Vendor\\Ns01',
                    $this->numbered('Vendor\\Ns01\\C', $classCount),
                    [$name . '\\Source'],
                    [],
                ),
                new OutOfScopeDependencyGroup('Vendor\\Ns02', ['Vendor\\Ns02\\C01'], [$name . '\\Source'], []),
            ]);
        }

        return new OutOfScopeDependencyReport($groups, $components);
    }

    /** @return list<string> */
    private function numbered(string $prefix, int $count): array
    {
        $names = [];
        for ($number = 1; $number <= $count; $number++) {
            $names[] = sprintf('%s%02d', $prefix, $number);
        }

        return $names;
    }

    /**
     * 解析対象外依存の節だけを、次の `## ` 見出しの直前まで切り出す。
     */
    private function outOfScopeSection(string $output): string
    {
        $start = strpos($output, "\n## Dependencies outside analysis scope\n");
        self::assertNotFalse($start);
        $end = strpos($output, "\n## ", $start + 1);
        self::assertNotFalse($end);

        return substr($output, $start + 1, $end - $start);
    }

    private function outOfScopeReport(): OutOfScopeDependencyReport
    {
        return new OutOfScopeDependencyReport(
            groups: [
                new OutOfScopeDependencyGroup(
                    'Vendor\\Support\\Facades',
                    ['Vendor\\Support\\Facades\\Cache', 'Vendor\\Support\\Facades\\DB'],
                    ['App\\Domain\\Order', 'App\\Http\\Controller'],
                    [],
                ),
                new OutOfScopeDependencyGroup('(global)', ['GlobalFacade'], ['App\\Http\\Controller'], []),
            ],
            components: [
                new OutOfScopeDependencyComponent('App\\Http', [
                    new OutOfScopeDependencyGroup(
                        'Vendor\\Support\\Facades',
                        ['Vendor\\Support\\Facades\\DB'],
                        ['App\\Http\\Controller'],
                        [new OutOfScopeDependencyEvidence(
                            'App\\Http\\Controller',
                            'Vendor\\Support\\Facades\\DB',
                            DependencyKind::StaticCall,
                            'Http/Controller.php',
                            12,
                        )],
                    ),
                    new OutOfScopeDependencyGroup('(global)', ['GlobalFacade'], ['App\\Http\\Controller'], []),
                ]),
            ],
        );
    }

    private function metrics(
        string $name,
        int $ca,
        int $ce,
        float $instability,
        float $abstractness,
        float $distance,
        Zone $zone,
        string $fqcn,
        bool $dependencyMetricsEvaluable = true,
    ): ComponentMetrics {
        return new ComponentMetrics(
            new Component($name, [new ClassInfo($fqcn, TypeKind::ConcreteClass, '/dummy.php', [])]),
            $ca,
            $ce,
            $instability,
            $abstractness,
            $distance,
            $zone,
            $dependencyMetricsEvaluable,
        );
    }
}
