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
use Psap\Report\JsonReporter;
use Psap\Report\ReportData;

/**
 * JsonReporter のJSONスキーマを固定するテスト。
 *
 * @phpstan-type Evidence array{kind: string, file: string, line: int}
 * @phpstan-type ClassDependency array{from: string, to: string, evidence: list<Evidence>}
 * @phpstan-type Dependency array{from: string, to: string, classDependencies: list<ClassDependency>}
 * @phpstan-type OutOfScopeEvidence array{sourceFqcn: string, targetFqcn: string, kind: string, file: string, line: int}
 * @phpstan-type OutOfScopeSummaryGroup array{namespace: string, dependencyCount: int, sourceCount: int, targets: list<string>}
 * @phpstan-type OutOfScopeGroup array{
 *     namespace: string,
 *     dependencyCount: int,
 *     sourceCount: int,
 *     targets: list<string>,
 *     sources: list<string>,
 *     evidence: list<OutOfScopeEvidence>,
 * }
 * @phpstan-type OutOfScopeDependencies array{
 *     dependencyCount: int,
 *     groupCount: int,
 *     groups: list<OutOfScopeSummaryGroup>,
 *     components: list<array{name: string, dependencyCount: int, groupCount: int, groups: list<OutOfScopeGroup>}>,
 * }
 * @phpstan-type CycleGroup array{
 *     components: list<string>,
 *     componentCount: int,
 *     namespaceRelation: 'hierarchical'|'peer',
 *     representativePath: list<string>,
 *     omittedComponents: list<string>,
 *     dependencies: list<Dependency>,
 *     edges: list<array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool, wiringCount: int}>,
 *     wiringOnly: bool,
 * }
 * @phpstan-type JsonReport array{
 *     summary: array{componentCount: int, namespaceDepth: int|null, metricsEvaluable: bool, meanDistance: float|null, varianceDistance: float|null},
 *     components: list<array{
 *         name: string,
 *         classCount: int,
 *         metricsEvaluable: bool,
 *         ca: int|null,
 *         ce: int|null,
 *         instability: float|null,
 *         abstractness: float,
 *         distance: float|null,
 *         zone: string|null,
 *         exposedTypeCount: int|null,
 *         exposedAbstractness: float|int|null,
 *         exposedDistance: float|int|null,
 *         exposedZone: string|null,
 *         classes: list<array{fqcn: string, kind: string}>,
 *     }>,
 *     dependencies: list<Dependency>,
 *     outOfScopeDependencies: OutOfScopeDependencies,
 *     cycles: list<list<string>>,
 *     cyclePaths: list<array{path: list<string>, dependencies: list<Dependency>}>,
 *     cycleGroups: list<CycleGroup>,
 *     cycleBaselineComparison: array{hasChanges: bool, newCycles: list<list<string>>, resolvedCycles: list<list<string>>}|null,
 *     wiring: array{
 *         ignored: bool,
 *         compositionRoots: list<string>,
 *         classCount: int,
 *         classes: list<string>,
 *         ignoredClassDependencyCount: int,
 *     },
 *     classEnums: array{enumBases: list<string>, classCount: int, classes: list<string>},
 *     fileCoverage: array{discovered: int, selected: int, analyzed: int, excluded: int, skipped: int, analysisCoverage: float|int|null}|null,
 *     diagnostics: list<array{
 *         code: string,
 *         severity: string,
 *         file: string|null,
 *         line: int|null,
 *         message: string,
 *         context: array<string, bool|float|int|string|null>,
 *         actions: list<array{code: string, option?: string}>,
 *     }>,
 *     warnings: list<string>,
 * }
 */
final class JsonReporterTest extends TestCase
{
    public function testEncodesSummary(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
            $this->metrics('App\\Infra', ca: 1, ce: 9, instability: 0.9, abstractness: 0.1, distance: 0.0, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame(2, $decoded['summary']['componentCount']);
        self::assertTrue($decoded['summary']['metricsEvaluable']);
        self::assertEqualsWithDelta(0.025, $decoded['summary']['meanDistance'], 0.0001);
        self::assertArrayHasKey('varianceDistance', $decoded['summary']);
    }

    public function testEncodesComponentFieldsAndZoneAsNullWhenNoZone(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));
        $component = $decoded['components'][0];

        self::assertSame('App\\Domain', $component['name']);
        self::assertSame(0, $component['classCount']);
        self::assertSame(8, $component['ca']);
        self::assertSame(2, $component['ce']);
        self::assertEqualsWithDelta(0.2, $component['instability'], 0.0001);
        self::assertEqualsWithDelta(0.75, $component['abstractness'], 0.0001);
        self::assertEqualsWithDelta(0.05, $component['distance'], 0.0001);
        self::assertNull($component['zone']);
        self::assertTrue($component['metricsEvaluable']);
    }

    public function testEncodesUnavailableDependencyMetricsAsNull(): void
    {
        $metrics = [
            $this->metrics('App', 0, 0, 0.0, 0.25, 0.75, Zone::None, dependencyMetricsEvaluable: false),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertFalse($decoded['summary']['metricsEvaluable']);
        self::assertNull($decoded['summary']['meanDistance']);
        self::assertNull($decoded['summary']['varianceDistance']);
        self::assertFalse($decoded['components'][0]['metricsEvaluable']);
        self::assertNull($decoded['components'][0]['ca']);
        self::assertNull($decoded['components'][0]['ce']);
        self::assertNull($decoded['components'][0]['instability']);
        self::assertSame(0.25, $decoded['components'][0]['abstractness']);
        self::assertNull($decoded['components'][0]['distance']);
    }

    public function testEncodesZoneAsPainOrUseless(): void
    {
        $pain = $this->metrics('App\\Legacy', ca: 6, ce: 1, instability: 0.14, abstractness: 0.0, distance: 0.86, zone: Zone::Pain);
        $useless = $this->metrics('App\\Infra', ca: 1, ce: 9, instability: 0.9, abstractness: 1.0, distance: 0.9, zone: Zone::Useless);
        $data = new ReportData([$pain, $useless], MetricsSummary::from([$pain, $useless]), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame('pain', $decoded['components'][0]['zone']);
        self::assertSame('useless', $decoded['components'][1]['zone']);
    }

    public function testEncodesExposedAbstractnessBetweenZoneAndClasses(): void
    {
        $metrics = [
            $this->metrics(
                'App\\Domain',
                ca: 2,
                ce: 0,
                instability: 0.0,
                abstractness: 0.1,
                distance: 0.9,
                zone: Zone::Pain,
                exposedTypeCount: 3,
                exposedAbstractness: 1 / 3,
                exposedDistance: 2 / 3,
                exposedZone: Zone::Pain,
            ),
            $this->metrics(
                'App\\Port',
                ca: 1,
                ce: 9,
                instability: 0.9,
                abstractness: 0.0,
                distance: 0.1,
                zone: Zone::None,
                exposedTypeCount: 1,
                exposedAbstractness: 1.0,
                exposedDistance: 0.9,
                exposedZone: Zone::Useless,
            ),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'name', 'classCount', 'metricsEvaluable', 'ca', 'ce', 'instability', 'abstractness', 'distance', 'zone',
            'exposedTypeCount', 'exposedAbstractness', 'exposedDistance', 'exposedZone', 'classes',
        ], array_keys($decoded['components'][0]));
        self::assertSame(3, $decoded['components'][0]['exposedTypeCount']);
        self::assertSame(0.3333, $decoded['components'][0]['exposedAbstractness']);
        self::assertSame(0.6667, $decoded['components'][0]['exposedDistance']);
        self::assertSame('pain', $decoded['components'][0]['exposedZone']);
        self::assertSame('useless', $decoded['components'][1]['exposedZone']);
    }

    public function testEncodesThreeKindsOfNullForExposedAbstractness(): void
    {
        $metrics = [
            $this->metrics('App\\Single', 0, 0, 0.0, 0.25, 0.75, Zone::None, dependencyMetricsEvaluable: false),
            $this->metrics('App\\Unreferenced', 0, 1, 1.0, 0.0, 0.0, Zone::None),
            $this->metrics(
                'App\\NoZone',
                ca: 1,
                ce: 0,
                instability: 0.0,
                abstractness: 0.0,
                distance: 1.0,
                zone: Zone::Pain,
                exposedTypeCount: 1,
                exposedAbstractness: 1.0,
                exposedDistance: 0.0,
                exposedZone: Zone::None,
            ),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));
        $exposed = array_map(static fn (array $component): array => [
            $component['exposedTypeCount'],
            $component['exposedAbstractness'],
            $component['exposedDistance'],
            $component['exposedZone'],
        ], $decoded['components']);

        // 評価できない、参照されている型がない、どちらのゾーンでもない
        self::assertSame([[null, null, null, null], [0, null, null, null], [1, 1, 0, null]], $exposed);
    }

    public function testEncodesClassEnumsBetweenWiringAndFileCoverage(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            enumBases: ['App\\Support\\BaseEnum'],
            classEnums: ['App\\Order\\Status', 'App\\Shop\\Color'],
        );

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'summary', 'components', 'dependencies', 'outOfScopeDependencies', 'cycles', 'cyclePaths', 'cycleGroups',
            'cycleBaselineComparison', 'wiring', 'classEnums', 'fileCoverage', 'diagnostics', 'warnings',
        ], array_keys($decoded));
        self::assertSame([
            'enumBases' => ['App\\Support\\BaseEnum'],
            'classCount' => 2,
            'classes' => ['App\\Order\\Status', 'App\\Shop\\Color'],
        ], $decoded['classEnums']);
    }

    public function testEncodesEmptyClassEnumsByDefault(): void
    {
        $decoded = $this->decode((new JsonReporter())->render(new ReportData([], MetricsSummary::from([]), [])));

        self::assertSame(['enumBases' => [], 'classCount' => 0, 'classes' => []], $decoded['classEnums']);
    }

    public function testAlwaysIncludesAllClassesRegardlessOfZone(): void
    {
        $classInfo = new ClassInfo('App\\Domain\\User', TypeKind::Interface_, '/dummy.php', []);
        $metrics = [
            $this->metrics('App\\Domain', ca: 8, ce: 2, instability: 0.2, abstractness: 0.75, distance: 0.05, zone: Zone::None, classInfos: [$classInfo]),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $decoded = $this->decode((new JsonReporter())->render($data));
        $classes = $decoded['components'][0]['classes'];

        self::assertCount(1, $classes);
        self::assertSame('App\\Domain\\User', $classes[0]['fqcn']);
        self::assertSame('interface', $classes[0]['kind']);
        self::assertSame(1, $decoded['components'][0]['classCount']);
    }

    public function testEncodesCycles(): void
    {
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
                        'evidence' => [],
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
        $data = new ReportData([], MetricsSummary::from([]), [], [['App\\Domain', 'App\\Infra']], $graph);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([['App\\Domain', 'App\\Infra']], $decoded['cycles']);
        self::assertSame(['App\\Domain', 'App\\Infra', 'App\\Domain'], $decoded['cyclePaths'][0]['path']);
        self::assertSame($graph->edgeDetails, $decoded['cyclePaths'][0]['dependencies']);
        self::assertSame(['App\\Domain', 'App\\Infra'], $decoded['cycleGroups'][0]['components']);
        self::assertSame(2, $decoded['cycleGroups'][0]['componentCount']);
        self::assertSame('peer', $decoded['cycleGroups'][0]['namespaceRelation']);
        self::assertSame([], $decoded['cycleGroups'][0]['omittedComponents']);
    }

    public function testEncodesHierarchicalCycleAndComponentsOmittedFromRepresentativePath(): void
    {
        $graph = new DependencyGraph(
            ['App', 'App\\Child', 'App\\Other'],
            [
                ['App', 'App\\Child'],
                ['App\\Child', 'App'],
                ['App\\Child', 'App\\Other'],
                ['App\\Other', 'App'],
            ],
        );
        $data = new ReportData([], MetricsSummary::from([]), [], [['App', 'App\\Child', 'App\\Other']], $graph);

        $decoded = $this->decode((new JsonReporter())->render($data));
        $group = $decoded['cycleGroups'][0];

        self::assertSame('hierarchical', $group['namespaceRelation']);
        self::assertSame(['App', 'App\\Child', 'App'], $group['representativePath']);
        self::assertSame(['App\\Other'], $group['omittedComponents']);
    }

    public function testEncodesDependencyEdgesWithClassEvidence(): void
    {
        $graph = new DependencyGraph(
            ['App\\Domain', 'App\\Infra'],
            [['App\\Domain', 'App\\Infra']],
            [[
                'from' => 'App\\Domain',
                'to' => 'App\\Infra',
                'classDependencies' => [[
                    'from' => 'App\\Domain\\User',
                    'to' => 'App\\Infra\\UserRepository',
                    'evidence' => [[
                        'kind' => 'new',
                        'file' => 'Domain/User.php',
                        'line' => 24,
                    ]],
                ]],
            ]],
        );
        $data = new ReportData([], MetricsSummary::from([]), [], [], $graph);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame($graph->edgeDetails, $decoded['dependencies']);
        self::assertSame('new', $decoded['dependencies'][0]['classDependencies'][0]['evidence'][0]['kind']);
    }

    public function testEncodesOutOfScopeDependenciesWithFullEvidence(): void
    {
        $report = new OutOfScopeDependencyReport(
            groups: [
                new OutOfScopeDependencyGroup(
                    'Vendor\\Support\\Facades',
                    ['Vendor\\Support\\Facades\\Cache', 'Vendor\\Support\\Facades\\DB'],
                    ['App\\Domain\\Order', 'App\\Http\\Controller'],
                    [],
                ),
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
                ]),
            ],
        );
        $data = new ReportData([], MetricsSummary::from([]), [], outOfScopeDependencies: $report);

        $decoded = $this->decode((new JsonReporter())->render($data));
        $outOfScope = $decoded['outOfScopeDependencies'];

        self::assertSame(2, $outOfScope['dependencyCount']);
        self::assertSame(1, $outOfScope['groupCount']);
        self::assertSame([
            'namespace' => 'Vendor\\Support\\Facades',
            'dependencyCount' => 2,
            'sourceCount' => 2,
            'targets' => ['Vendor\\Support\\Facades\\Cache', 'Vendor\\Support\\Facades\\DB'],
        ], $outOfScope['groups'][0]);
        self::assertSame('App\\Http', $outOfScope['components'][0]['name']);
        self::assertSame(1, $outOfScope['components'][0]['dependencyCount']);
        self::assertSame(1, $outOfScope['components'][0]['groupCount']);
        self::assertSame([
            'namespace' => 'Vendor\\Support\\Facades',
            'dependencyCount' => 1,
            'sourceCount' => 1,
            'targets' => ['Vendor\\Support\\Facades\\DB'],
            'sources' => ['App\\Http\\Controller'],
            'evidence' => [[
                'sourceFqcn' => 'App\\Http\\Controller',
                'targetFqcn' => 'Vendor\\Support\\Facades\\DB',
                'kind' => 'static_call',
                'file' => 'Http/Controller.php',
                'line' => 12,
            ]],
        ], $outOfScope['components'][0]['groups'][0]);
    }

    public function testEncodesEmptyOutOfScopeDependenciesWithoutOmittingTheKey(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'dependencyCount' => 0,
            'groupCount' => 0,
            'groups' => [],
            'components' => [],
        ], $decoded['outOfScopeDependencies']);
        self::assertStringContainsString('"outOfScopeDependencies"', (new JsonReporter())->render($data));
    }

    public function testEncodesEmptyCyclesArrayWhenNoCyclesExist(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([], $decoded['cycles']);
        self::assertSame([], $decoded['cyclePaths']);
        self::assertSame([], $decoded['cycleGroups']);
    }

    public function testEncodesWarnings(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), ['パースエラーのためスキップしました: /x.php']);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame(['パースエラーのためスキップしました: /x.php'], $decoded['warnings']);
        self::assertSame([], $decoded['diagnostics']);
    }

    public function testEncodesStructuredDiagnosticsAndCompatibilityWarnings(): void
    {
        $diagnostic = new Diagnostic(
            code: DiagnosticCode::SourceInvalidUtf8,
            severity: DiagnosticSeverity::Warning,
            file: 'Component/Cache/ValueWrapper.php',
            line: 19,
            context: ['encoding' => 'Latin-1'],
            actions: [DiagnosticAction::ConvertToUtf8, DiagnosticAction::ExcludeFile],
        );
        $data = new ReportData([], MetricsSummary::from([]), [], diagnostics: [$diagnostic]);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'code' => 'source.invalid_utf8',
            'severity' => 'warning',
            'file' => 'Component/Cache/ValueWrapper.php',
            'line' => 19,
            'message' => 'Source file is not valid UTF-8 and was skipped.',
            'context' => ['encoding' => 'Latin-1'],
            'actions' => [
                ['code' => 'convert_to_utf8'],
                ['code' => 'exclude_file', 'option' => '--exclude'],
            ],
        ], $decoded['diagnostics'][0]);
        self::assertCount(1, $decoded['warnings']);
        self::assertStringContainsString('UTF-8として解釈できない', $decoded['warnings'][0]);
        self::assertStringContainsString('Component/Cache/ValueWrapper.php:19', $decoded['warnings'][0]);
        self::assertStringContainsString('--exclude', $decoded['warnings'][0]);
    }

    public function testEncodesFileCoverage(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(
                discovered: 10_715,
                selected: 8_205,
                analyzed: 8_204,
                excluded: 2_510,
                skipped: 1,
            ),
        );

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'discovered' => 10_715,
            'selected' => 8_205,
            'analyzed' => 8_204,
            'excluded' => 2_510,
            'skipped' => 1,
            'analysisCoverage' => 8_204 / 8_205,
        ], $decoded['fileCoverage']);
    }

    public function testEncodesFileCoverageRatioAsNullWhenNoFilesAreSelected(): void
    {
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            analysisCoverage: new AnalysisCoverage(5, 0, 0, 5, 0),
        );

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertNotNull($decoded['fileCoverage']);
        self::assertNull($decoded['fileCoverage']['analysisCoverage']);
    }

    public function testEncodesFileCoverageAsNullWhenUnavailable(): void
    {
        $data = new ReportData([], MetricsSummary::from([]), []);

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertNull($decoded['fileCoverage']);
    }

    public function testEncodesCycleBaselineComparison(): void
    {
        $comparison = new CycleBaselineComparison(
            newCycles: [['App\\A', 'App\\B']],
            resolvedCycles: [['App\\C', 'App\\D']],
        );
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            cycleBaselineComparison: $comparison,
        );

        $decoded = $this->decode((new JsonReporter())->render($data));

        self::assertSame([
            'hasChanges' => true,
            'newCycles' => [['App\\A', 'App\\B']],
            'resolvedCycles' => [['App\\C', 'App\\D']],
        ], $decoded['cycleBaselineComparison']);
    }

    public function testOutputIsUnescapedForSlashesAndUnicode(): void
    {
        $classInfo = new ClassInfo('App\\Domain\\User', TypeKind::ConcreteClass, '/dummy.php', []);
        $metrics = [
            $this->metrics('App\\Legacy', ca: 6, ce: 1, instability: 0.14, abstractness: 0.0, distance: 0.86, zone: Zone::Pain, classInfos: [$classInfo]),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new JsonReporter())->render($data);

        // JSON_UNESCAPED_SLASHES: FQCN の \ が \\/ にエスケープされない
        self::assertStringNotContainsString('\\/', $output);
        // JSON_PRETTY_PRINT: インデントされている
        self::assertStringContainsString("\n", $output);
    }

    /** @return JsonReport */
    private function decode(string $json): array
    {
        /** @var JsonReport $decoded */
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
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
