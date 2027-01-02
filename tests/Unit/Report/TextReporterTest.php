<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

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
use Psap\Report\ReportData;
use Psap\Report\TextReporter;

// TextReporter: 表形式の出力・ゾーン警告・統計行・クラス一覧・verbose のテスト
final class TextReporterTest extends TestCase
{
    public function testRendersHeaderAndTableRows(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('psap - Stable Abstractions Principle metrics', $output);
        self::assertStringContainsString('Component', $output);
        self::assertStringContainsString('Classes', $output);
        self::assertStringContainsString('Ca', $output);
        self::assertStringContainsString('Ce', $output);
        self::assertStringContainsString('App\\Domain', $output);
        // I/A/D は小数2桁
        self::assertStringContainsString('0.20', $output);
        self::assertStringContainsString('0.75', $output);
        self::assertStringContainsString('0.05', $output);
    }

    public function testRendersAnalysisCoverageNearHeader(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(10_715, 8_205, 8_204, 2_510, 1),
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Analysis coverage: 99.99% (8,204/8,205 selected files)', $output);
        self::assertStringContainsString(
            'Files: discovered=10,715, analyzed=8,204, excluded=2,510, skipped=1',
            $output,
        );
    }

    public function testRendersAnalysisCoverageAsNotApplicableWhenNoFilesAreSelected(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(5, 0, 0, 5, 0),
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Analysis coverage: N/A (0/0 selected files)', $output);
    }

    public function testOmitsAnalysisCoverageWhenUnavailable(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $output = (new TextReporter())->render($data);

        self::assertStringNotContainsString('Analysis coverage:', $output);
        self::assertStringNotContainsString('Files: discovered=', $output);
    }

    public function testMarksPainZoneWithWarning(): void
    {
        $metrics = [
            $this->metrics('App\\Legacy', ca: 6, ce: 1, instability: 0.14, abstractness: 0.0, distance: 0.86, zone: Zone::Pain),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('⚠ 苦痛ゾーン', $output);
    }

    public function testMarksUselessZoneWithWarning(): void
    {
        $metrics = [
            $this->metrics('App\\Infra', ca: 1, ce: 9, instability: 0.9, abstractness: 1.0, distance: 0.9, zone: Zone::Useless),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('⚠ 無駄ゾーン', $output);
    }

    public function testNoZoneMarkerWhenZoneIsNone(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringNotContainsString('⚠', $output);
    }

    public function testRendersStatisticsLine(): void
    {
        $metrics = [
            $this->metrics('App\\A', ca: 0, ce: 0, instability: 0.0, abstractness: 0.0, distance: 0.3, zone: Zone::None),
            $this->metrics('App\\B', ca: 0, ce: 0, instability: 0.0, abstractness: 0.0, distance: 0.3, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Statistics: mean(D)=0.30, variance(D)=0.00', $output);
    }

    public function testShowsClassListOnlyForZoneComponentsByDefault(): void
    {
        $painComponent = $this->metrics(
            'App\\Legacy',
            ca: 6,
            ce: 1,
            instability: 0.14,
            abstractness: 0.0,
            distance: 0.86,
            zone: Zone::Pain,
            classInfos: [new ClassInfo('App\\Legacy\\OrderManager', TypeKind::ConcreteClass, '/dummy.php', [])],
        );
        $healthyComponent = $this->metrics(
            'App\\Domain',
            ca: 8,
            ce: 2,
            instability: 0.2,
            abstractness: 0.75,
            distance: 0.05,
            zone: Zone::None,
            classInfos: [new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', [])],
        );
        $data = new ReportData([$painComponent, $healthyComponent], MetricsSummary::from([$painComponent, $healthyComponent]), []);

        $output = (new TextReporter(verbose: false))->render($data);

        self::assertStringContainsString('Classes in App\\Legacy:', $output);
        self::assertStringContainsString('App\\Legacy\\OrderManager (concrete)', $output);
        self::assertStringNotContainsString('Classes in App\\Domain:', $output);
    }

    public function testShowsAllClassListsWhenVerbose(): void
    {
        $healthyComponent = $this->metrics(
            'App\\Domain',
            ca: 8,
            ce: 2,
            instability: 0.2,
            abstractness: 0.75,
            distance: 0.05,
            zone: Zone::None,
            classInfos: [new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', [])],
        );
        $data = new ReportData([$healthyComponent], MetricsSummary::from([$healthyComponent]), []);

        $output = (new TextReporter(verbose: true))->render($data);

        self::assertStringContainsString('Classes in App\\Domain:', $output);
        self::assertStringContainsString('App\\Domain\\User (concrete)', $output);
    }

    public function testRendersCyclesSectionAfterStatisticsWhenCyclesExist(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 1, ce: 1, instability: 0.5, abstractness: 0.0, distance: 0.5, zone: Zone::None),
            $this->metrics('App\\Infra', ca: 1, ce: 1, instability: 0.5, abstractness: 0.0, distance: 0.5, zone: Zone::None),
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
                            'line' => 12,
                        ]],
                    ]],
                ],
                [
                    'from' => 'App\\Infra',
                    'to' => 'App\\Domain',
                    'classDependencies' => [[
                        'from' => 'App\\Infra\\Repository',
                        'to' => 'App\\Domain\\Order',
                        'evidence' => [],
                    ]],
                ],
            ],
        );
        $data = new ReportData($metrics, MetricsSummary::from($metrics), [], [['App\\Domain', 'App\\Infra']], $graph);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Cycles (ADP violation):', $output);
        self::assertStringContainsString('Representative shortest path: App\\Domain -> App\\Infra -> App\\Domain', $output);
        self::assertStringContainsString('2 components, peer namespaces', $output);
        self::assertStringContainsString('App\\Domain\\Order -> App\\Infra\\Repository', $output);
        self::assertStringContainsString('parameter_type at Domain/Order.php:12', $output);
        self::assertStringContainsString('App\\Infra\\Repository -> App\\Domain\\Order', $output);
        // 統計行の後にセクションが出ること
        $statisticsPosition = strpos($output, 'Statistics: mean(D)=');
        $cyclesPosition = strpos($output, 'Cycles (ADP violation):');
        self::assertNotFalse($statisticsPosition);
        self::assertNotFalse($cyclesPosition);
        self::assertGreaterThan($statisticsPosition, $cyclesPosition);
    }

    public function testRendersShortestRepresentativePathForBranchedCycle(): void
    {
        $metrics = [
            $this->metrics('App\\A', ca: 1, ce: 1, instability: 0.5, abstractness: 0.0, distance: 0.5, zone: Zone::None),
            $this->metrics('App\\B', ca: 1, ce: 1, instability: 0.5, abstractness: 0.0, distance: 0.5, zone: Zone::None),
            $this->metrics('App\\C', ca: 1, ce: 1, instability: 0.5, abstractness: 0.0, distance: 0.5, zone: Zone::None),
        ];
        $graph = new DependencyGraph(
            ['App\\A', 'App\\B', 'App\\C'],
            [['App\\A', 'App\\B'], ['App\\A', 'App\\C'], ['App\\B', 'App\\A'], ['App\\C', 'App\\A']],
        );
        $data = new ReportData($metrics, MetricsSummary::from($metrics), [], [['App\\A', 'App\\B', 'App\\C']], $graph);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Representative shortest path: App\\A -> App\\B -> App\\A', $output);
        self::assertStringContainsString('Omitted from path (1): App\\C', $output);
        // 代表経路にない依存は「循環の中の依存」の一覧にだけ出し、経路と根拠の欄には出さない
        $edgesPosition = strpos($output, '    Edges in this cycle (4):');
        $evidencePosition = strpos($output, '    Dependency evidence:');
        self::assertNotFalse($edgesPosition);
        self::assertNotFalse($evidencePosition);
        $pathAndEvidence = substr($output, 0, $edgesPosition) . substr($output, $evidencePosition);
        self::assertStringNotContainsString('App\\A -> App\\C', $pathAndEvidence);
        self::assertStringNotContainsString('App\\C -> App\\A', $pathAndEvidence);
    }

    public function testOmitsCyclesSectionWhenNoCyclesExist(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertStringNotContainsString('Cycles', $output);
    }

    public function testRendersUnavailableDependencyMetricsAsNotApplicable(): void
    {
        $metrics = [
            $this->metrics('App', 0, 0, 0.0, 0.25, 0.75, Zone::None, dependencyMetricsEvaluable: false),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new TextReporter())->render($data);

        self::assertMatchesRegularExpression('/App\s+0\s+N\/A\s+N\/A\s+N\/A\s+0\.25\s+N\/A/', $output);
        self::assertStringContainsString('Statistics: mean(D)=N/A, variance(D)=N/A', $output);
    }

    public function testAppendsWarningsAtEnd(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), ['パースエラーのためスキップしました: /path/to/Broken.php']);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('パースエラーのためスキップしました: /path/to/Broken.php', $output);
    }

    public function testRendersStructuredDiagnosticsInEnglish(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            diagnostics: [new Diagnostic(
                code: DiagnosticCode::AnalysisSingleComponentDepth,
                severity: DiagnosticSeverity::Info,
                actions: [DiagnosticAction::IncreaseDepth],
            )],
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Diagnostics:', $output);
        self::assertStringContainsString('[info] All types were grouped into one component', $output);
        self::assertStringContainsString('Increase --depth', $output);
    }

    public function testRendersCycleBaselineComparison(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            cycleBaselineComparison: new CycleBaselineComparison(
                newCycles: [['App\\A', 'App\\B']],
                resolvedCycles: [['App\\C', 'App\\D']],
            ),
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Cycle baseline comparison:', $output);
        self::assertStringContainsString('New cycles: 1', $output);
        self::assertStringContainsString('+ App\\A, App\\B', $output);
        self::assertStringContainsString('Resolved cycles: 1', $output);
        self::assertStringContainsString('- App\\C, App\\D', $output);
    }

    public function testColumnsAlignAcrossRowsWithDifferentNameLengths(): void
    {
        // Component 列の幅は最長のコンポーネント名に合わせて広がり、
        // ヘッダ行・各データ行の全体の長さが揃う（= 各列が縦に整列する）ことを確認する
        $short = $this->metrics(
            'App\\A',
            ca: 1,
            ce: 1,
            instability: 0.5,
            abstractness: 0.5,
            distance: 0.0,
            zone: Zone::None,
            classInfos: [new ClassInfo('App\\A\\X', TypeKind::ConcreteClass, '/dummy.php', [])],
        );
        $long = $this->metrics(
            'App\\VeryLongComponentNameHere',
            ca: 1,
            ce: 1,
            instability: 0.5,
            abstractness: 0.5,
            distance: 0.0,
            zone: Zone::None,
            classInfos: [new ClassInfo('App\\VeryLongComponentNameHere\\X', TypeKind::ConcreteClass, '/dummy.php', [])],
        );
        $data = new ReportData([$short, $long], MetricsSummary::from([$short, $long]), []);

        $output = (new TextReporter())->render($data);
        $lines = explode("\n", $output);

        $headerLine = null;
        $rowShort = null;
        $rowLong = null;
        foreach ($lines as $line) {
            if (str_starts_with($line, 'Component')) {
                $headerLine = $line;
            } elseif (str_starts_with($line, 'App\\A ')) {
                $rowShort = $line;
            } elseif (str_starts_with($line, 'App\\VeryLongComponentNameHere')) {
                $rowLong = $line;
            }
        }

        self::assertNotNull($headerLine);
        self::assertNotNull($rowShort);
        self::assertNotNull($rowLong);
        // ゾーンなしの行は Zone 列のテキストを持たないため、ヘッダより「  Zone」の分だけ短い
        self::assertSame(mb_strlen($headerLine), mb_strlen($rowShort) + mb_strlen('  Zone'));
        // データ行同士は、コンポーネント名の長さが違っても列幅が揃っているため同じ長さになる
        self::assertSame(mb_strlen($rowShort), mb_strlen($rowLong));
    }

    public function testRendersOutOfScopeSummaryOnlyWithoutVerbose(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: $this->outOfScopeReport(),
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Dependencies outside analysis scope: 3 classes in 2 namespaces', $output);
        self::assertStringContainsString('  - Vendor\\Support\\Facades: 2 classes referenced by 2 classes', $output);
        self::assertStringContainsString('  - (global): 1 class referenced by 1 class', $output);
        // 通常時はコンポーネント別詳細と証拠を出さない
        self::assertStringNotContainsString('App\\Http (', $output);
        self::assertStringNotContainsString('Http/Controller.php:12', $output);
    }

    public function testRendersOutOfScopeComponentDetailAndEvidenceWhenVerbose(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: $this->outOfScopeReport(),
        );

        $output = (new TextReporter(verbose: true))->render($data);

        self::assertStringContainsString('  App\\Http (2 classes):', $output);
        self::assertStringContainsString('    - Vendor\\Support\\Facades: 1 class referenced by 1 class', $output);
        self::assertStringContainsString(
            '        App\\Http\\Controller -> Vendor\\Support\\Facades\\DB (static_call) at Http/Controller.php:12',
            $output,
        );
    }

    public function testRendersZeroOutOfScopeSummaryWhenNothingIsOutOfScope(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('Dependencies outside analysis scope: 0 classes in 0 namespaces', $output);
    }

    public function testLimitsOutOfScopeGroupsWithoutVerbose(): void
    {
        $groups = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $namespace) {
            $groups[] = new OutOfScopeDependencyGroup(
                'Vendor\\' . $namespace,
                ['Vendor\\' . $namespace . '\\One'],
                ['App\\Http\\Controller'],
                [],
            );
        }
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            outOfScopeDependencies: new OutOfScopeDependencyReport($groups, []),
        );

        $output = (new TextReporter())->render($data);

        self::assertStringContainsString('  - Vendor\\E: 1 class referenced by 1 class', $output);
        self::assertStringNotContainsString('  - Vendor\\F:', $output);
        self::assertStringContainsString('  ... and 1 more namespaces', $output);
    }

    public function testOmitsExposedAbstractnessWhenNoZoneDiffers(): void
    {
        $output = $this->renderCycle([$this->sameZone(), $this->unreferenced()]);

        self::assertStringNotContainsString('Exposed', $output);
        self::assertStringContainsString("variance(D)=0.01\n\nCycles (ADP violation):\n", $output);
    }

    public function testShowsOnlyComponentsWhoseZoneDiffersBetweenStatisticsAndCycles(): void
    {
        $output = $this->renderCycle([
            $this->leavingPainZone(),
            $this->sameZone(),
            $this->enteringPainZone(),
            $this->unreferenced(),
        ]);

        // 苦痛ゾーンから外れる向きと、入る向きの両方を、渡した順に出す
        $expected = <<<'TEXT'

            Exposed abstractness (only types referenced from other components are counted). Components whose zone differs:
            Component    Exposed  Exposed A  Exposed D  Exposed zone
            -----------  -------  ---------  ---------  ------------
            App\Billing     1/11       1.00       0.00  -
            App\Style        1/3       0.00       0.67  苦痛ゾーン

            Cycles (ADP violation):

            TEXT;
        self::assertMatchesRegularExpression(
            '/^Statistics: [^\n]+\n' . preg_quote($expected, '/') . '/m',
            $output,
        );
        // 警告の印は、全部の型で判定したゾーンの表にだけ付ける
        $section = strpos($output, 'Exposed abstractness');
        self::assertNotFalse($section);
        self::assertStringContainsString('⚠', substr($output, 0, $section));
        self::assertStringNotContainsString('⚠', substr($output, $section));
    }

    public function testShowsExposedAbstractnessOfEveryComponentWhenVerbose(): void
    {
        $output = $this->renderCycle([
            $this->leavingPainZone(),
            $this->sameZone(),
            $this->unreferenced(),
        ], verbose: true);

        self::assertStringContainsString(<<<'TEXT'

            Exposed abstractness (only types referenced from other components are counted):
            Component         Exposed  Exposed A  Exposed D  Exposed zone
            ----------------  -------  ---------  ---------  ------------
            App\Billing          1/11       1.00       0.00  -
            App\Legacy            2/2       0.00       1.00  苦痛ゾーン
            App\Unreferenced      0/3        N/A        N/A  N/A

            Cycles (ADP violation):

            TEXT, $output);
    }

    public function testShowsExposedAbstractnessAsNotApplicableWhenUnevaluable(): void
    {
        $metrics = [$this->metrics(
            'App',
            0,
            0,
            0.0,
            0.25,
            0.75,
            Zone::None,
            classInfos: $this->classInfos('App', 4),
            dependencyMetricsEvaluable: false,
        )];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        self::assertStringNotContainsString('Exposed', (new TextReporter())->render($data));
        self::assertStringContainsString(<<<'TEXT'
            Component  Exposed  Exposed A  Exposed D  Exposed zone
            ---------  -------  ---------  ---------  ------------
            App            N/A        N/A        N/A  N/A

            TEXT, (new TextReporter(verbose: true))->render($data));
    }

    public function testOmitsExposedAbstractnessWithoutComponentsEvenWhenVerbose(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), [], ignoreWiring: true);

        $output = (new TextReporter(verbose: true))->render($data);

        self::assertStringNotContainsString('Exposed', $output);
        self::assertStringNotContainsString('References from wiring classes', $output);
        self::assertStringContainsString("variance(D)=N/A\n\nDependencies outside analysis scope:", $output);
    }

    public function testTellsThatReferencesFromWiringClassesAreNotCounted(): void
    {
        $differing = [$this->leavingPainZone()];
        $same = [$this->sameZone()];

        self::assertStringContainsString(
            "Components whose zone differs:\n"
            . "  References from wiring classes are not counted (--ignore-wiring).\n"
            . "Component    Exposed  Exposed A  Exposed D  Exposed zone\n",
            (new TextReporter())->render(new ReportData($differing, MetricsSummary::from($differing), [], ignoreWiring: true)),
        );
        self::assertStringNotContainsString(
            'References from wiring classes',
            (new TextReporter())->render(new ReportData($differing, MetricsSummary::from($differing), [])),
        );
        self::assertStringNotContainsString(
            'References from wiring classes',
            (new TextReporter())->render(new ReportData($same, MetricsSummary::from($same), [], ignoreWiring: true)),
        );
    }

    public function testExposedAbstractnessDoesNotChangeOtherLines(): void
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

        $actual = (new TextReporter())->render(new ReportData($with, MetricsSummary::from($with), []));
        $section = strpos($actual, "\nExposed abstractness");
        $next = strpos($actual, "\nDependencies outside analysis scope:");
        self::assertNotFalse($section);
        self::assertNotFalse($next);

        self::assertSame(
            (new TextReporter())->render(new ReportData($without, MetricsSummary::from($without), [])),
            substr($actual, 0, $section) . substr($actual, $next),
        );
    }

    /**
     * 循環が1つあるレポートを出す。
     *
     * @param list<ComponentMetrics> $metrics
     */
    private function renderCycle(array $metrics, bool $verbose = false): string
    {
        $data = new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            [['App\\A', 'App\\B']],
            new DependencyGraph(['App\\A', 'App\\B'], [['App\\A', 'App\\B'], ['App\\B', 'App\\A']]),
        );

        return (new TextReporter($verbose))->render($data);
    }

    /** 全部の型では苦痛ゾーン、参照されている型だけでは外れる */
    private function leavingPainZone(): ComponentMetrics
    {
        return $this->metrics(
            'App\\Billing',
            ca: 1,
            ce: 0,
            instability: 0.0,
            abstractness: 1 / 11,
            distance: 10 / 11,
            zone: Zone::Pain,
            classInfos: $this->classInfos('App\\Billing', 11),
            exposedTypeCount: 1,
            exposedAbstractness: 1.0,
            exposedDistance: 0.0,
            exposedZone: Zone::None,
        );
    }

    /** 全部の型ではゾーンの外、参照されている型だけでは苦痛ゾーンに入る */
    private function enteringPainZone(): ComponentMetrics
    {
        return $this->metrics(
            'App\\Style',
            ca: 2,
            ce: 1,
            instability: 1 / 3,
            abstractness: 2 / 3,
            distance: 0.0,
            zone: Zone::None,
            classInfos: $this->classInfos('App\\Style', 3),
            exposedTypeCount: 1,
            exposedAbstractness: 0.0,
            exposedDistance: 2 / 3,
            exposedZone: Zone::Pain,
        );
    }

    private function sameZone(): ComponentMetrics
    {
        return $this->metrics(
            'App\\Legacy',
            ca: 2,
            ce: 0,
            instability: 0.0,
            abstractness: 0.0,
            distance: 1.0,
            zone: Zone::Pain,
            classInfos: $this->classInfos('App\\Legacy', 2),
            exposedTypeCount: 2,
            exposedAbstractness: 0.0,
            exposedDistance: 1.0,
            exposedZone: Zone::Pain,
        );
    }

    private function unreferenced(): ComponentMetrics
    {
        return $this->metrics(
            'App\\Unreferenced',
            ca: 0,
            ce: 1,
            instability: 1.0,
            abstractness: 0.8,
            distance: 0.8,
            zone: Zone::Useless,
            classInfos: $this->classInfos('App\\Unreferenced', 3),
        );
    }

    /**
     * @return list<ClassInfo>
     */
    private function classInfos(string $namespace, int $count): array
    {
        return array_map(
            static fn (int $number): ClassInfo => new ClassInfo($namespace . '\\Type' . $number, TypeKind::ConcreteClass, '/dummy.php', []),
            range(1, $count),
        );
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

    /**
     * @param list<ClassInfo> $classInfos
     */
    private function metrics(
        string $name,
        int $ca,
        int $ce,
        float $instability,
        float $abstractness,
        float $distance,
        Zone $zone,
        array $classInfos = [],
        bool $dependencyMetricsEvaluable = true,
        int $exposedTypeCount = 0,
        ?float $exposedAbstractness = null,
        ?float $exposedDistance = null,
        ?Zone $exposedZone = null,
    ): ComponentMetrics {
        return new ComponentMetrics(
            component: new Component($name, $classInfos),
            ca: $ca,
            ce: $ce,
            instability: $instability,
            abstractness: $abstractness,
            distance: $distance,
            zone: $zone,
            dependencyMetricsEvaluable: $dependencyMetricsEvaluable,
            exposedTypeCount: $exposedTypeCount,
            exposedAbstractness: $exposedAbstractness,
            exposedDistance: $exposedDistance,
            exposedZone: $exposedZone,
        );
    }
}
