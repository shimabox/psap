<?php

declare(strict_types=1);

namespace Psap\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Console\AnalyzeCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * AnalyzeCommandのFeatureテスト。
 *
 * @phpstan-type Evidence array{kind: string, file: string, line: int}
 * @phpstan-type ClassDependency array{from: string, to: string, evidence: list<Evidence>}
 * @phpstan-type Dependency array{from: string, to: string, classDependencies: list<ClassDependency>}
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
 *     outOfScopeDependencies: array{
 *         dependencyCount: int,
 *         groupCount: int,
 *         groups: list<array{namespace: string, dependencyCount: int, sourceCount: int, targets: list<string>}>,
 *         components: list<array{
 *             name: string,
 *             dependencyCount: int,
 *             groupCount: int,
 *             groups: list<array{
 *                 namespace: string,
 *                 dependencyCount: int,
 *                 sourceCount: int,
 *                 targets: list<string>,
 *                 sources: list<string>,
 *                 evidence: list<array{sourceFqcn: string, targetFqcn: string, kind: string, file: string, line: int}>,
 *             }>,
 *         }>,
 *     },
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
final class AnalyzeCommandTest extends TestCase
{
    private const SIMPLE_PROJECT = __DIR__ . '/../Fixtures/SimpleProject';
    private const CYCLIC_PROJECT = __DIR__ . '/../Fixtures/CyclicProject';
    private const WEIGHTED_CYCLE_PROJECT = __DIR__ . '/../Fixtures/WeightedCycleProject';
    private const DOCBLOCK_ONLY_PROJECT = __DIR__ . '/../Fixtures/DocblockOnlyProject';
    private const BROKEN_PROJECT = __DIR__ . '/../Fixtures/BrokenProject';
    private const FUNCTION_ONLY_PROJECT = __DIR__ . '/../Fixtures/FunctionOnlyProject';
    private const OUT_OF_SCOPE_PROJECT = __DIR__ . '/../Fixtures/OutOfScopeProject';
    private const WIRING_PROJECT = __DIR__ . '/../Fixtures/WiringProject';
    private const EXPOSED_PROJECT = __DIR__ . '/../Fixtures/ExposedProject';

    private const MARKDOWN_WIRING_NOTE = '- A wiring class registers implementations in a DI container.'
        . ' psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root.'
        . ' This is a label, not a judgement of the dependency. Ca, Ce, I, A and D always include these dependencies.';

    private const HTML_WIRING_HELP = 'data-i18n="wiringHelp">A wiring class registers implementations in a DI container.'
        . ' psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root.'
        . ' This is a label, not a judgement of the dependency.</p>';

    private string $originalMemoryLimit;

    /** @var list<string> テストの後に消すファイル */
    private array $temporaryFiles = [];

    /**
     * 解析を動かすと memory_limit が変わるため、テストごとに元へ戻す。
     */
    protected function setUp(): void
    {
        $this->originalMemoryLimit = ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->originalMemoryLimit);
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
    }

    public function testTextFormatRendersTableAndExitsSuccessfully(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT]]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('psap - Stable Abstractions Principle metrics', $tester->getDisplay());
        self::assertStringContainsString('Statistics: mean(D)=', $tester->getDisplay());
    }

    public function testJsonFormatRendersValidJson(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'json']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $decoded = $this->decodeJson($tester->getDisplay());
        self::assertArrayHasKey('summary', $decoded);
        self::assertArrayHasKey('components', $decoded);
        self::assertArrayHasKey('dependencies', $decoded);
        self::assertArrayHasKey('fileCoverage', $decoded);
        self::assertArrayHasKey('diagnostics', $decoded);
        self::assertArrayHasKey('warnings', $decoded);
        self::assertGreaterThan(0, $decoded['summary']['componentCount']);
    }

    public function testJsonFormatReportsCompleteFileCoverage(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'json']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $coverage = $this->decodeJson($tester->getDisplay())['fileCoverage'];
        self::assertNotNull($coverage);
        self::assertSame(12, $coverage['discovered']);
        self::assertSame(12, $coverage['selected']);
        self::assertSame(12, $coverage['analyzed']);
        self::assertSame(0, $coverage['excluded']);
        self::assertSame(0, $coverage['skipped']);
        self::assertEquals(1.0, $coverage['analysisCoverage']);
    }

    public function testMarkdownFormatRendersPromptReadyReport(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::CYCLIC_PROJECT], '--depth' => '3', '--format' => 'markdown']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('# psap Architecture Analysis', $display);
        self::assertStringContainsString('## Review Priorities', $display);
        self::assertStringContainsString('## Circular Dependencies', $display);
        self::assertStringContainsString('`parameter_type` at `A/Foo.php:', $display);
        self::assertStringContainsString('- Source paths `' . self::CYCLIC_PROJECT . '`', $display);
    }

    public function testMermaidFormatRendersQuadrantChart(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'mermaid']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('quadrantChart', $display);
        self::assertStringContainsString('quadrant-1 Useless Zone', $display);
        self::assertStringContainsString('quadrant-3 Pain Zone', $display);
        self::assertStringContainsString('"Fixture\\App\\Domain (D=', $display);
    }

    public function testHtmlFormatRendersInteractiveGraph(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'html']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringStartsWith('<!doctype html>', $display);
        self::assertStringContainsString('id="ia-chart"', $display);
        self::assertStringContainsString('Fixture\\\\App\\\\Domain', $display);
    }

    public function testPortalFormatRendersRawHtmlToStdout(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'portal']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringStartsWith('<!doctype html>', $display);
        self::assertStringContainsString('Content-Security-Policy', $display);
        self::assertStringContainsString('id="panel-diagrams"', $display);
        self::assertStringContainsString('srcdoc="', $display);
        // 図ソースにフィクスチャのコンポーネント名（HTML エスケープ済み）が現れる
        self::assertStringContainsString('Fixture\\\\App\\\\Domain', $display);
    }

    public function testPortalFormatWritesSelfContainedFile(): void
    {
        $outputPath = sys_get_temp_dir() . '/psap-portal-' . uniqid() . '.html';

        try {
            $tester = $this->commandTester();
            $exitCode = $tester->execute([
                'paths' => [self::CYCLIC_PROJECT],
                '--depth' => '3',
                '--format' => 'portal',
                '--output' => $outputPath,
            ]);

            self::assertSame(Command::SUCCESS, $exitCode);
            self::assertFileExists($outputPath);
            $report = (string) file_get_contents($outputPath);
            self::assertStringStartsWith('<!doctype html>', $report);
            self::assertStringContainsString('globalThis["mermaid"]', $report);
            self::assertStringContainsString('id="panel-cycles"', $report);
            self::assertStringNotContainsString('__PSAP_', $report);
            // 自己完結の担保: mermaid 本体（3.5MB）と iframe srcdoc を strpos で切り出して
            // 除いた「PortalReporter が生成する部分」に外部 URL 参照がないことを確認する。
            // `.*?` の正規表現は PCRE のバックトラック上限に達するため使わない。
            $inspectable = $this->removeBetween($report, '<script>"use strict";var __esbuild_esm_mermaid_nm', '</script>');
            $inspectable = $this->removeBetween($inspectable, 'srcdoc="', '"');
            self::assertStringNotContainsString('https://', $inspectable);
            self::assertStringNotContainsString('http://', $inspectable);
        } finally {
            @unlink($outputPath);
        }
    }

    public function testStructuredFormatsReportInvalidUtf8FileAndContinue(): void
    {
        $directory = sys_get_temp_dir() . '/psap-invalid-utf8-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/Valid.php', "<?php\nnamespace Fixture\\Encoding;\nclass Valid {}\n");
        file_put_contents($directory . '/Latin1.php', "<?php\nnamespace Fixture\\Encoding;\nclass " . chr(0xA9) . " {}\n");

        try {
            foreach (['html', 'json'] as $format) {
                $outputPath = sprintf('%s/report.%s', $directory, $format);
                $tester = $this->commandTester();
                $exitCode = $tester->execute(
                    ['paths' => [$directory], '--format' => $format, '--output' => $outputPath],
                    ['capture_stderr_separately' => true],
                );

                self::assertSame(Command::SUCCESS, $exitCode);
                self::assertFileExists($outputPath);
                $report = (string) file_get_contents($outputPath);
                if ($format === 'html') {
                    self::assertStringStartsWith('<!doctype html>', $report);
                    self::assertStringContainsString('source.invalid_utf8', $report);
                    self::assertStringContainsString('Latin1.php', $report);
                } else {
                    $decoded = $this->decodeJson($report);
                    self::assertStringContainsString('Latin1.php:3', implode("\n", $decoded['warnings']));
                    self::assertSame('source.invalid_utf8', $decoded['diagnostics'][0]['code']);
                    self::assertSame('warning', $decoded['diagnostics'][0]['severity']);
                    self::assertSame('Latin1.php', $decoded['diagnostics'][0]['file']);
                    self::assertSame(3, $decoded['diagnostics'][0]['line']);
                    self::assertContains(['code' => 'exclude_file', 'option' => '--exclude'], $decoded['diagnostics'][0]['actions']);
                    self::assertStringContainsString('"context": {}', $report);
                    self::assertSame([
                        'discovered' => 2,
                        'selected' => 2,
                        'analyzed' => 1,
                        'excluded' => 0,
                        'skipped' => 1,
                        'analysisCoverage' => 0.5,
                    ], $decoded['fileCoverage']);
                }
                self::assertStringContainsString('source.invalid_utf8', $tester->getErrorOutput());
                self::assertStringContainsString('Latin1.php:3', $tester->getErrorOutput());
                self::assertStringContainsString('UTF-8', $tester->getErrorOutput());
                self::assertStringContainsString('--exclude', $tester->getErrorOutput());
                @unlink($outputPath);
            }
        } finally {
            @unlink($directory . '/report.html');
            @unlink($directory . '/report.json');
            @unlink($directory . '/Valid.php');
            @unlink($directory . '/Latin1.php');
            @rmdir($directory);
        }
    }

    public function testPlantUmlFormatRendersDependencyGraph(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'plantuml']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('@startuml', $display);
        self::assertStringContainsString('@enduml', $display);
        self::assertStringContainsString('rectangle "Fixture\\\\App\\\\Domain\\n', $display);
        self::assertStringContainsString('legend right', $display);
    }

    public function testUnknownFormatExitsWithInputErrorCode(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'yaml'], ['capture_stderr_separately' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('未知の出力形式です', $tester->getErrorOutput());
    }

    public function testNonExistentPathExitsWithInputErrorCode(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::SIMPLE_PROJECT . '/DoesNotExist']], ['capture_stderr_separately' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('指定されたパスが存在しません', $tester->getErrorOutput());
    }

    public function testThresholdExceededExitsWithFailureCode(): void
    {
        $tester = $this->commandTester();

        // depth=3 にすると Domain / Infra が分かれ、D 値に差が出る。
        // 極端に低い閾値（0.0 以上はほぼ必ず超える）で確実に超過させる。
        $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT], '--depth' => '3', '--threshold' => '0.0'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('D 値が閾値', $tester->getErrorOutput());
    }

    public function testThresholdNotExceededExitsSuccessfully(): void
    {
        $tester = $this->commandTester();

        // 閾値 1.0 は D の理論上の最大値なので、超過（>）することはない
        $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--threshold' => '1.0']);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testInvalidDepthExitsWithInputErrorCode(): void
    {
        $tester = $this->commandTester();
        $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT], '--depth' => 'not-a-number'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--depth', $tester->getErrorOutput());
    }

    public function testAutoDepthUsesTheLevelBelowTheCommonNamespace(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::DOCBLOCK_ONLY_PROJECT], '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertSame(3, $decoded['summary']['namespaceDepth']);
        self::assertCount(2, $decoded['components']);
    }

    public function testInvalidThresholdExitsWithInputErrorCode(): void
    {
        $tester = $this->commandTester();
        $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT], '--threshold' => '1.1'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--threshold', $tester->getErrorOutput());
    }

    public function testFailOnCycleExitsWithFailureCodeWhenCyclesExist(): void
    {
        $tester = $this->commandTester();

        // depth=3 で A/B/C/D/E が分かれる（depth=2 だと Fixture\Cyclic に統合され、
        // コンポーネント内依存として無視されてしまうため循環が消える）
        $tester->execute(
            ['paths' => [self::CYCLIC_PROJECT], '--depth' => '3', '--fail-on-cycle' => true],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('循環依存', $tester->getErrorOutput());
        self::assertStringContainsString('Components: Fixture\\Cyclic\\A, Fixture\\Cyclic\\B', $tester->getErrorOutput());
        self::assertStringContainsString(
            'Representative shortest path: Fixture\\Cyclic\\A -> Fixture\\Cyclic\\B -> Fixture\\Cyclic\\A',
            $tester->getErrorOutput(),
        );
    }

    public function testFailOnCycleExitsSuccessfullyWhenNoCyclesExist(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT], '--fail-on-cycle' => true],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testGeneratedCycleBaselineAllowsExistingCycles(): void
    {
        $baselinePath = $this->temporaryBaselinePath();

        try {
            $generator = $this->commandTester();
            $generateExitCode = $generator->execute([
                'paths' => [self::CYCLIC_PROJECT],
                '--depth' => '3',
                '--generate-cycle-baseline' => $baselinePath,
            ]);

            self::assertSame(Command::SUCCESS, $generateExitCode);
            self::assertFileExists($baselinePath);
            /** @var array{schemaVersion: int, namespaceDepth: int, cycles: list<list<string>>} $baseline */
            $baseline = json_decode((string) file_get_contents($baselinePath), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $baseline['schemaVersion']);
            self::assertSame(3, $baseline['namespaceDepth']);
            self::assertCount(2, $baseline['cycles']);

            $tester = $this->commandTester();
            $exitCode = $tester->execute([
                'paths' => [self::CYCLIC_PROJECT],
                '--depth' => '3',
                '--cycle-baseline' => $baselinePath,
                '--fail-on-cycle' => true,
            ]);

            self::assertSame(Command::SUCCESS, $exitCode);
            self::assertStringContainsString('New cycles: 0', $tester->getDisplay());
        } finally {
            @unlink($baselinePath);
        }
    }

    public function testCycleBaselineFailsOnlyForNewCycles(): void
    {
        $baselinePath = $this->temporaryBaselinePath();

        try {
            $generator = $this->commandTester();
            $generator->execute([
                'paths' => [self::SIMPLE_PROJECT],
                '--depth' => '3',
                '--generate-cycle-baseline' => $baselinePath,
            ]);

            $tester = $this->commandTester();
            $tester->execute(
                [
                    'paths' => [self::CYCLIC_PROJECT],
                    '--depth' => '3',
                    '--cycle-baseline' => $baselinePath,
                    '--fail-on-cycle' => true,
                ],
                ['capture_stderr_separately' => true],
            );

            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            self::assertStringContainsString('Representative shortest path', $tester->getErrorOutput());
        } finally {
            @unlink($baselinePath);
        }
    }

    public function testCycleBaselineReportsResolvedCyclesInJson(): void
    {
        $baselinePath = $this->temporaryBaselinePath();

        try {
            $generator = $this->commandTester();
            $generator->execute([
                'paths' => [self::CYCLIC_PROJECT],
                '--depth' => '3',
                '--generate-cycle-baseline' => $baselinePath,
            ]);

            $tester = $this->commandTester();
            $tester->execute([
                'paths' => [self::SIMPLE_PROJECT],
                '--depth' => '3',
                '--cycle-baseline' => $baselinePath,
                '--format' => 'json',
            ]);
            $decoded = $this->decodeJson($tester->getDisplay());
            $comparison = $decoded['cycleBaselineComparison'];
            if ($comparison === null) {
                self::fail('循環ベースラインの比較結果がありません。');
            }

            self::assertTrue($comparison['hasChanges']);
            self::assertSame([], $comparison['newCycles']);
            self::assertCount(2, $comparison['resolvedCycles']);
        } finally {
            @unlink($baselinePath);
        }
    }

    public function testCycleBaselineRejectsDifferentDepth(): void
    {
        $baselinePath = $this->temporaryBaselinePath();

        try {
            $generator = $this->commandTester();
            $generator->execute([
                'paths' => [self::CYCLIC_PROJECT],
                '--depth' => '3',
                '--generate-cycle-baseline' => $baselinePath,
            ]);

            $tester = $this->commandTester();
            $tester->execute(
                [
                    'paths' => [self::CYCLIC_PROJECT],
                    '--depth' => '2',
                    '--cycle-baseline' => $baselinePath,
                ],
                ['capture_stderr_separately' => true],
            );

            self::assertSame(Command::INVALID, $tester->getStatusCode());
            self::assertStringContainsString('名前空間深度が一致しません', $tester->getErrorOutput());
        } finally {
            @unlink($baselinePath);
        }
    }

    public function testJsonFormatIncludesCyclesForCyclicFixture(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['paths' => [self::CYCLIC_PROJECT], '--depth' => '3', '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertNotEmpty($decoded['cycles']);
        self::assertNotEmpty($decoded['cyclePaths']);
        self::assertNotEmpty($decoded['cycleGroups']);
        self::assertGreaterThanOrEqual(2, $decoded['cycleGroups'][0]['componentCount']);
        self::assertSame('peer', $decoded['cycleGroups'][0]['namespaceRelation']);
        $path = $decoded['cyclePaths'][0]['path'];
        if ($path === []) {
            self::fail('循環経路が空です。');
        }
        self::assertSame($path[0], $path[array_key_last($path)]);
        self::assertNotEmpty($decoded['dependencies']);
        self::assertNotEmpty($decoded['dependencies'][0]['classDependencies']);
        $evidence = $decoded['dependencies'][0]['classDependencies'][0]['evidence'];
        self::assertNotEmpty($evidence);
        self::assertContains($evidence[0]['kind'], ['parameter_type', 'return_type']);
        self::assertStringNotContainsString(self::CYCLIC_PROJECT, $evidence[0]['file']);
        self::assertGreaterThan(0, $evidence[0]['line']);
    }

    public function testJsonFormatListsEveryEdgeInTheCycleFromTheSmallerDirection(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['paths' => [self::WEIGHTED_CYCLE_PROJECT], '--depth' => '3', '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());
        self::assertCount(1, $decoded['cycleGroups']);
        self::assertSame([
            ['Fixture\\WeightedCycle\\B', 'Fixture\\WeightedCycle\\A', 1, 3, true, 0],
            ['Fixture\\WeightedCycle\\A', 'Fixture\\WeightedCycle\\B', 3, 1, true, 0],
            ['Fixture\\WeightedCycle\\B', 'Fixture\\WeightedCycle\\C', 1, 0, false, 0],
            ['Fixture\\WeightedCycle\\C', 'Fixture\\WeightedCycle\\A', 1, 0, false, 0],
        ], array_map(static fn (array $edge): array => array_values($edge), $decoded['cycleGroups'][0]['edges']));
    }

    public function testWarnsWhenDepthCollapsesDeeperNamespacesIntoOneComponent(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::DOCBLOCK_ONLY_PROJECT], '--depth' => '1', '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertCount(1, $decoded['components']);
        self::assertSame('analysis.single_component_depth', $decoded['diagnostics'][0]['code']);
        self::assertSame('info', $decoded['diagnostics'][0]['severity']);
        self::assertStringContainsString('--depth を増やしてください', $decoded['warnings'][0]);
    }

    public function testWarnsWhenProjectHasOnlyOneIndivisibleComponent(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::BROKEN_PROJECT], '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertCount(1, $decoded['components']);
        self::assertSame('analysis.single_component_unevaluable', $decoded['diagnostics'][1]['code']);
        self::assertSame('info', $decoded['diagnostics'][1]['severity']);
        self::assertStringContainsString(
            'コンポーネント間のCa、Ce、I、D、循環依存は評価できません',
            implode("\n", $decoded['warnings']),
        );
        self::assertFalse($decoded['summary']['metricsEvaluable']);
        self::assertNull($decoded['summary']['meanDistance']);
        self::assertNull($decoded['components'][0]['ca']);
        self::assertNull($decoded['components'][0]['distance']);
    }

    public function testWarnsWhenNoClassLikeDeclarationsAreFound(): void
    {
        $tester = $this->commandTester();
        $tester->execute(['paths' => [self::FUNCTION_ONLY_PROJECT], '--format' => 'json']);

        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertSame(0, $decoded['summary']['componentCount']);
        self::assertSame('analysis.no_types', $decoded['diagnostics'][0]['code']);
        self::assertSame('warning', $decoded['diagnostics'][0]['severity']);
        self::assertFalse($decoded['summary']['metricsEvaluable']);
        self::assertNull($decoded['summary']['meanDistance']);
        self::assertStringContainsString('解析可能なクラス', implode("\n", $decoded['warnings']));
    }

    public function testThresholdIgnoresUnavailableSingleComponentMetrics(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['paths' => [self::BROKEN_PROJECT], '--threshold' => '0']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('N/A', $tester->getDisplay());
    }

    public function testOutputOptionWritesToFileInsteadOfStdout(): void
    {
        $outputPath = sys_get_temp_dir() . '/psap-analyze-command-test-' . uniqid() . '.txt';

        try {
            $tester = $this->commandTester();
            $exitCode = $tester->execute(['paths' => [self::SIMPLE_PROJECT], '--output' => $outputPath]);

            self::assertSame(Command::SUCCESS, $exitCode);
            self::assertSame('', $tester->getDisplay());
            self::assertFileExists($outputPath);
            self::assertStringContainsString('psap - Stable Abstractions Principle metrics', (string) file_get_contents($outputPath));
        } finally {
            if (file_exists($outputPath)) {
                unlink($outputPath);
            }
        }
    }

    public function testUnwritableOutputPathExitsWithFailureCode(): void
    {
        $tester = $this->commandTester();
        $outputPath = sys_get_temp_dir() . '/psap-missing-' . uniqid() . '/report.txt';

        $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT], '--output' => $outputPath],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('出力ファイルに書き込めませんでした', $tester->getErrorOutput());
    }

    public function testExcludeOptionRemovesMatchingClassesFromOutput(): void
    {
        $tester = $this->commandTester();

        $tester->execute([
            'paths' => [self::SIMPLE_PROJECT],
            '--format' => 'json',
            '--exclude' => ['Generated/*'],
        ]);

        $decoded = $this->decodeJson($tester->getDisplay());
        $allFqcns = array_merge(...array_map(
            static fn (array $component): array => array_column($component['classes'], 'fqcn'),
            $decoded['components'],
        ));

        self::assertNotContains('Fixture\\App\\Generated\\Ignored', $allFqcns);
        self::assertNotNull($decoded['fileCoverage']);
        self::assertSame(12, $decoded['fileCoverage']['discovered']);
        self::assertSame(11, $decoded['fileCoverage']['selected']);
        self::assertSame(11, $decoded['fileCoverage']['analyzed']);
        self::assertSame(1, $decoded['fileCoverage']['excluded']);
        self::assertSame(0, $decoded['fileCoverage']['skipped']);
    }

    public function testVerboseFlagShowsAllComponentClassLists(): void
    {
        $tester = $this->commandTester();

        // -v は symfony/console が提供する冗長度オプション。CommandTester では verbosity で指定する
        $tester->execute(
            ['paths' => [self::SIMPLE_PROJECT]],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE],
        );

        // ゾーン非該当のコンポーネントでもクラス一覧が出ることを確認する
        self::assertStringContainsString('Classes in', $tester->getDisplay());
    }

    // docblock（@var）だけで Domain -> Catalog に依存するフィクスチャ。
    // デフォルト（docblock 解析あり）ではコンポーネント間依存として Ce/Ca にカウントされ、
    // --no-docblock を指定するとカウントされなくなることを確認する。
    public function testNoDocblockOptionDisablesDocblockDependencyCollection(): void
    {
        $withDocblock = $this->commandTester();
        $withDocblock->execute([
            'paths' => [self::DOCBLOCK_ONLY_PROJECT],
            '--format' => 'json',
            '--depth' => '3',
        ]);
        $decodedWithDocblock = $this->decodeJson($withDocblock->getDisplay());
        $domainWithDocblock = $this->findComponent($decodedWithDocblock, 'Fixture\\DocblockOnlyProject\\Domain');

        self::assertSame(1, $domainWithDocblock['ce']);

        $withoutDocblock = $this->commandTester();
        $withoutDocblock->execute([
            'paths' => [self::DOCBLOCK_ONLY_PROJECT],
            '--format' => 'json',
            '--depth' => '3',
            '--no-docblock' => true,
        ]);
        $decodedWithoutDocblock = $this->decodeJson($withoutDocblock->getDisplay());
        $domainWithoutDocblock = $this->findComponent($decodedWithoutDocblock, 'Fixture\\DocblockOnlyProject\\Domain');

        self::assertSame(0, $domainWithoutDocblock['ce']);
    }

    public function testReportsOutOfScopeDependenciesIdenticallyInTextMarkdownAndJson(): void
    {
        $decoded = $this->decodeJson($this->render(['--format' => 'json']));
        $outOfScope = $decoded['outOfScopeDependencies'];

        // 全体は distinct な FQCN 数（DB / Cache / Logger / GlobalFacade）で、
        // コンポーネント別の単純合計（4 + 1）とは一致しない
        self::assertSame(4, $outOfScope['dependencyCount']);
        self::assertSame(3, $outOfScope['groupCount']);
        self::assertSame(
            ['Fixture\\Vendor\\Support\\Facades', '(global)', 'Fixture\\Vendor\\Log'],
            array_column($outOfScope['groups'], 'namespace'),
        );
        self::assertSame(
            ['Fixture\\OutOfScope\\Http', 'Fixture\\OutOfScope\\Domain'],
            array_column($outOfScope['components'], 'name'),
        );
        self::assertSame(4, $outOfScope['components'][0]['dependencyCount']);
        self::assertSame(1, $outOfScope['components'][1]['dependencyCount']);
        self::assertSame([
            'sourceFqcn' => 'Fixture\\OutOfScope\\Domain\\Report',
            'targetFqcn' => 'Fixture\\Vendor\\Support\\Facades\\DB',
            'kind' => 'static_call',
            'file' => 'Domain/Report.php',
            'line' => 21,
        ], $outOfScope['components'][1]['groups'][0]['evidence'][0]);

        $text = $this->render([], verbosity: OutputInterface::VERBOSITY_VERBOSE);
        self::assertStringContainsString('Dependencies outside analysis scope: 4 classes in 3 namespaces', $text);
        self::assertStringContainsString('  - Fixture\\Vendor\\Support\\Facades: 2 classes referenced by 2 classes', $text);
        self::assertStringContainsString('  - (global): 1 class referenced by 1 class', $text);
        self::assertStringContainsString('  Fixture\\OutOfScope\\Http (4 classes):', $text);
        self::assertStringContainsString('  Fixture\\OutOfScope\\Domain (1 class):', $text);
        self::assertStringContainsString(
            'Fixture\\OutOfScope\\Domain\\Report -> Fixture\\Vendor\\Support\\Facades\\DB (static_call) at Domain/Report.php:21',
            $text,
        );

        $markdown = $this->render(['--format' => 'markdown'], verbosity: OutputInterface::VERBOSITY_VERBOSE);
        self::assertStringContainsString('## Dependencies outside analysis scope', $markdown);
        self::assertStringContainsString('Distinct classes outside the analysis scope 4 in 3 namespaces.', $markdown);
        self::assertStringContainsString('| `Fixture\\Vendor\\Support\\Facades` | 2 | 2 |', $markdown);
        self::assertStringContainsString('| `(global)` | 1 | 1 |', $markdown);
        self::assertStringContainsString('### `Fixture\\OutOfScope\\Domain`', $markdown);
        self::assertStringContainsString(
            '`Fixture\\OutOfScope\\Domain\\Report` to `Fixture\\Vendor\\Support\\Facades\\DB` using `static_call` at `Domain/Report.php:21`',
            $markdown,
        );
    }

    public function testTextFormatShowsOnlyOutOfScopeSummaryWithoutVerbose(): void
    {
        $text = $this->render([]);

        self::assertStringContainsString('Dependencies outside analysis scope: 4 classes in 3 namespaces', $text);
        self::assertStringNotContainsString('Fixture\\OutOfScope\\Http (4 classes):', $text);
        self::assertStringNotContainsString('Domain/Report.php:21', $text);
    }

    public function testMarkdownFormatShowsOnlyOutOfScopeSummaryWithoutVerbose(): void
    {
        $markdown = $this->render(['--format' => 'markdown']);

        self::assertStringContainsString(
            "\nRun with `-v` or `--format json` for the full list and source locations.\n",
            $markdown,
        );
        self::assertStringNotContainsString('### `Fixture\\OutOfScope\\Domain`', $markdown);
    }

    public function testDoesNotReportPhpBuiltInTypesAsOutOfScopeDependencies(): void
    {
        // OutOfScopeProject は DateTimeImmutable / Countable / RuntimeException も参照しているが、
        // いずれも PHP 組み込みなので集計に出ない
        $outOfScope = $this->decodeJson($this->render(['--format' => 'json']))['outOfScopeDependencies'];

        self::assertSame([
            'Fixture\\Vendor\\Support\\Facades\\Cache',
            'Fixture\\Vendor\\Support\\Facades\\DB',
            'GlobalFacade',
            'Fixture\\Vendor\\Log\\Logger',
        ], array_merge(...array_column($outOfScope['groups'], 'targets')));

        // SimpleProject は Exception / RuntimeException / Countable / ArrayAccess /
        // DateTimeImmutable / Attribute を参照しているが、解析対象外依存は0件になる
        $simple = $this->commandTester();
        $simple->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'json']);
        $simpleOutOfScope = $this->decodeJson($simple->getDisplay())['outOfScopeDependencies'];

        self::assertSame(0, $simpleOutOfScope['dependencyCount']);
        self::assertSame([], $simpleOutOfScope['groups']);
        self::assertSame([], $simpleOutOfScope['components']);
    }

    public function testDoesNotTriggerAutoloadForOutOfScopeFqcns(): void
    {
        // 解析に必要なクラスを先に読み込ませ、検知対象を解析対象外 FQCN の解決だけにする
        $this->render(['--format' => 'json']);

        $requested = [];
        $spy = static function (string $class) use (&$requested): void {
            $requested[] = $class;
        };
        spl_autoload_register($spy);

        try {
            $this->render(['--format' => 'json']);
        } finally {
            spl_autoload_unregister($spy);
        }

        self::assertSame([], $requested);
    }

    public function testOutOfScopeDependencyOrderIsDeterministic(): void
    {
        $first = $this->render(['--format' => 'json']);
        $second = $this->render(['--format' => 'json']);
        $firstText = $this->render([], verbosity: OutputInterface::VERBOSITY_VERBOSE);
        $secondText = $this->render([], verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame($first, $second);
        self::assertSame($firstText, $secondText);
    }

    public function testHtmlEmbedsTheSameOutOfScopeDependenciesAsTheJsonReport(): void
    {
        $expected = $this->decodeJson($this->render(['--format' => 'json']))['outOfScopeDependencies'];

        $html = $this->render(['--format' => 'html']);
        $payload = $this->htmlPayload($html);

        // html の埋め込み payload は json 出力と同形（同じ値オブジェクトのシリアライズ）
        self::assertSame($expected, $payload['outOfScopeDependencies']);
        // 全量を渡す: 全コンポーネント・全証拠が含まれる（上位10件の出し分けは JS 側）
        self::assertSame(
            ['Fixture\\OutOfScope\\Http', 'Fixture\\OutOfScope\\Domain'],
            array_column($payload['outOfScopeDependencies']['components'], 'name'),
        );
        // 依存種別とコード位置が payload に入り、payload は <script> を割れない形で埋め込まれる
        self::assertStringContainsString('static_call', $html);
        self::assertStringContainsString('Http\\/ReportController.php', $html);
        self::assertSame(2, substr_count($html, '<script'));

        // セクションのDOM順序: コンポーネント一覧 → 解析対象外依存 → Cycles
        $tablePosition = strpos($html, '<section class="table-panel"');
        $outOfScopePosition = strpos($html, '<section id="out-of-scope-panel"');
        $cyclePosition = strpos($html, '<section id="cycle-panel"');
        self::assertNotFalse($tablePosition);
        self::assertNotFalse($outOfScopePosition);
        self::assertNotFalse($cyclePosition);
        self::assertGreaterThan($tablePosition, $outOfScopePosition);
        self::assertGreaterThan($outOfScopePosition, $cyclePosition);
    }

    public function testPortalRendersOutOfScopeSectionWithEvidenceAndInteractiveTabHint(): void
    {
        $portal = $this->render(['--format' => 'portal']);

        // Overview の統計カードとセクション
        self::assertStringContainsString('<dt data-i18n="outOfScopeDependencies">', $portal);
        self::assertStringContainsString('data-i18n="outOfScopeHeading"', $portal);
        // 依存種別とコード位置は HTML エスケープを通して出力する
        self::assertStringContainsString(
            '<code>Fixture\\OutOfScope\\Domain\\Report &rarr; Fixture\\Vendor\\Support\\Facades\\DB</code>'
            . ' · <code>static_call</code> · Domain/Report.php:21',
            $portal,
        );
        // 全量は Interactive I/A タブへ誘導する
        self::assertStringContainsString('data-i18n="outOfScopeInteractiveHint"', $portal);

        // iframe に埋め込んだ I/A レポートは、ポータルの言語切替に追従して
        // 動的セクション（解析対象外依存）を再描画する
        $matched = preg_match('/srcdoc="(.*?)"/s', $portal, $matches);
        self::assertSame(1, $matched, 'iframe srcdoc attribute was not found.');
        $embedded = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
        self::assertStringContainsString("data.type === 'psap:set-locale'", $embedded);
        self::assertMatchesRegularExpression(
            '/function applyLanguage\(\).*?renderOutOfScope\(\);.*?\n      \}/s',
            $embedded,
        );
        self::assertStringContainsString(
            "frame.contentWindow.postMessage({ type: 'psap:set-locale', locale }, '*')",
            $portal,
        );
    }

    public function testHtmlAndPortalKeepTheOutOfScopeSectionWhenNothingIsOutOfScope(): void
    {
        // SimpleProject の解析対象外依存は0件（PHP組み込み型しか参照していない）
        $html = $this->commandTester();
        $html->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'html']);
        $htmlDisplay = $html->getDisplay();

        self::assertStringContainsString('<section id="out-of-scope-panel" class="out-of-scope-panel"', $htmlDisplay);
        self::assertStringNotContainsString('<section id="out-of-scope-panel" class="out-of-scope-panel" hidden', $htmlDisplay);
        self::assertStringNotContainsString('outOfScopePanel.hidden', $htmlDisplay);
        self::assertSame(
            ['dependencyCount' => 0, 'groupCount' => 0, 'groups' => [], 'components' => []],
            $this->htmlPayload($htmlDisplay)['outOfScopeDependencies'],
        );

        $portal = $this->commandTester();
        $portal->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'portal']);
        $portalDisplay = $portal->getDisplay();

        self::assertStringContainsString('data-i18n="outOfScopeHeading"', $portalDisplay);
        self::assertStringContainsString('data-i18n="outOfScopeNone"', $portalDisplay);
    }

    public function testHtmlAndPortalTranslateEveryMessageKeyInBothLanguages(): void
    {
        // srcdoc に埋め込んだ I/A レポートの辞書とポータル自身の辞書を取り違えないよう、
        // ポータル側は srcdoc を取り除いてから辞書を取り出す
        $portal = $this->render(['--format' => 'portal']);

        foreach ([$this->render(['--format' => 'html']), $this->removeBetween($portal, 'srcdoc="', '"')] as $document) {
            [$en, $ja] = $this->translationKeys($document);

            self::assertNotSame([], $en);
            self::assertSame($en, $ja);
            self::assertContains('outOfScopeHeading', $en);
        }
    }

    public function testMetricsAndCycleDetectionAreUnaffectedByOutOfScopeCollection(): void
    {
        $simple = $this->commandTester();
        $simpleExitCode = $simple->execute(['paths' => [self::SIMPLE_PROJECT], '--format' => 'json']);
        $simpleDecoded = $this->decodeJson($simple->getDisplay());

        self::assertSame(Command::SUCCESS, $simpleExitCode);
        self::assertSame([
            ['(global)', 0, 0],
            ['Fixture\\App\\Domain', 1, 0],
            ['Fixture\\App\\Generated', 0, 0],
            ['Fixture\\App\\Infra', 0, 1],
        ], array_map(
            static fn (array $component): array => [$component['name'], $component['ca'], $component['ce']],
            $simpleDecoded['components'],
        ));
        self::assertSame([], $simpleDecoded['cycles']);

        $cyclic = $this->commandTester();
        $cyclicExitCode = $cyclic->execute([
            'paths' => [self::CYCLIC_PROJECT],
            '--depth' => '3',
            '--format' => 'json',
        ]);
        $cyclicDecoded = $this->decodeJson($cyclic->getDisplay());

        self::assertSame(Command::SUCCESS, $cyclicExitCode);
        self::assertSame([
            ['Fixture\\Cyclic\\A', 1, 1, 0.5],
            ['Fixture\\Cyclic\\B', 1, 1, 0.5],
            ['Fixture\\Cyclic\\C', 1, 1, 0.5],
            ['Fixture\\Cyclic\\D', 1, 1, 0.5],
            ['Fixture\\Cyclic\\E', 1, 1, 0.5],
        ], array_map(
            static fn (array $component): array => [
                $component['name'],
                $component['ca'],
                $component['ce'],
                $component['distance'],
            ],
            $cyclicDecoded['components'],
        ));
        self::assertSame([
            ['Fixture\\Cyclic\\A', 'Fixture\\Cyclic\\B'],
            ['Fixture\\Cyclic\\C', 'Fixture\\Cyclic\\D', 'Fixture\\Cyclic\\E'],
        ], $cyclicDecoded['cycles']);
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('appliedMemoryLimitProvider')]
    public function testAppliesMemoryLimitAndContinuesAnalysis(string $startLimit, array $options, string $expectedLimit): void
    {
        $tester = $this->analyzeFromMemoryLimit($startLimit, $options);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Files: discovered=12, analyzed=12, excluded=0, skipped=0', $tester->getDisplay());
        self::assertStringContainsString('Statistics: mean(D)=', $tester->getDisplay());
        self::assertSame($expectedLimit, ini_get('memory_limit'));
        self::assertStringNotContainsString('--memory-limit', $tester->getDisplay());
        self::assertStringNotContainsString('--memory-limit', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function appliedMemoryLimitProvider(): iterable
    {
        yield 'raises to the default when omitted' => ['1G', [], '2G'];
        yield 'keeps a larger limit when omitted' => ['4G', [], '4G'];
        yield 'keeps unlimited when omitted' => ['-1', [], '-1'];
        yield 'lowers the limit' => ['4G', ['--memory-limit' => '1G'], '1G'];
        yield 'removes the limit' => ['1G', ['--memory-limit' => '-1'], '-1'];
        yield 'accepts a lowercase unit' => ['1G', ['--memory-limit' => '512m'], '512m'];
        yield 'limits an unlimited process' => ['-1', ['--memory-limit' => '512M'], '512M'];
        yield 'raises above the default' => ['1G', ['--memory-limit' => '4G'], '4G'];
    }

    #[DataProvider('invalidMemoryLimitProvider')]
    public function testInvalidMemoryLimitExitsWithInputErrorCode(string $startLimit, string $value): void
    {
        $tester = $this->analyzeFromMemoryLimit($startLimit, ['--memory-limit' => $value]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertStringContainsString('512M', $tester->getErrorOutput());
        self::assertStringContainsString('2G', $tester->getErrorOutput());
        self::assertStringContainsString('-1', $tester->getErrorOutput());
        self::assertStringEndsWith(': ' . $value . PHP_EOL, $tester->getErrorOutput());
        self::assertSame($startLimit, ini_get('memory_limit'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidMemoryLimitProvider(): iterable
    {
        yield 'not a number' => ['1G', 'abc'];
        yield 'empty' => ['1G', ''];
        yield 'out of range' => ['1G', '17179869185G'];
        yield 'console formatting tag' => ['1G', '</info>'];
        yield 'trailing space' => ['1G', '-1 '];
        yield 'leading space' => ['1G', ' 512M'];
        yield 'not a number in an unlimited process' => ['-1', 'abc'];
    }

    public function testMemoryLimitBelowCurrentUsageExitsWithInputErrorCode(): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', ['--memory-limit' => '1M']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertStringContainsString('1M', $tester->getErrorOutput());
        self::assertSame('1G', ini_get('memory_limit'));
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('otherInputErrorProvider')]
    public function testOtherInputErrorsTakePrecedenceOverMemoryLimit(string $path, array $options, string $expectedError): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', $options, $path);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString($expectedError, $tester->getErrorOutput());
        self::assertStringNotContainsString('--memory-limit', $tester->getDisplay());
        self::assertStringNotContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertSame('1G', ini_get('memory_limit'));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function otherInputErrorProvider(): iterable
    {
        $missingPath = __DIR__ . '/does-not-exist';
        $missingBaseline = ['--cycle-baseline' => __DIR__ . '/does-not-exist.json'];

        $missingPathError = '指定されたパスが存在しません';
        yield 'missing path' => [$missingPath, [], $missingPathError];
        yield 'missing path with a valid limit' => [$missingPath, ['--memory-limit' => '512M'], $missingPathError];
        yield 'missing path with an invalid limit' => [$missingPath, ['--memory-limit' => 'abc'], $missingPathError];

        $missingBaselineError = '循環ベースラインを読み込めませんでした';
        yield 'missing baseline' => [self::SIMPLE_PROJECT, $missingBaseline, $missingBaselineError];
        yield 'missing baseline with a valid limit' => [
            self::SIMPLE_PROJECT,
            [...$missingBaseline, '--memory-limit' => '512M'],
            $missingBaselineError,
        ];
        yield 'missing baseline with an invalid limit' => [
            self::SIMPLE_PROJECT,
            [...$missingBaseline, '--memory-limit' => 'abc'],
            $missingBaselineError,
        ];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('memoryLimitBeforeDiscoveryProvider')]
    public function testAppliesMemoryLimitBeforeDiscoveringFiles(array $options, string $expectedLimit): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', $options, 'file://' . self::SIMPLE_PROJECT);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('ディレクトリを読み取れません', $tester->getErrorOutput());
        self::assertSame($expectedLimit, ini_get('memory_limit'));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function memoryLimitBeforeDiscoveryProvider(): iterable
    {
        yield 'omitted' => [[], '2G'];
        yield 'specified' => [['--memory-limit' => '512M'], '512M'];
    }

    public function testRejectsInvalidMemoryLimitBeforeDiscoveringFiles(): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', ['--memory-limit' => 'abc'], 'file://' . self::SIMPLE_PROJECT);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertStringContainsString('abc', $tester->getErrorOutput());
        self::assertStringNotContainsString('ディレクトリを読み取れません', $tester->getErrorOutput());
        self::assertSame('1G', ini_get('memory_limit'));
    }

    public function testMemoryLimitOptionRequiresValue(): void
    {
        self::assertTrue((new AnalyzeCommand())->getDefinition()->getOption('memory-limit')->isValueRequired());
    }

    public function testIgnoreWiringRemovesCycleMadeOnlyOfWiringClasses(): void
    {
        $default = $this->analyzeWiring('Only', ['--format' => 'json', '--fail-on-cycle' => true]);
        $decoded = $this->decodeJson($default->getDisplay());

        self::assertSame(Command::FAILURE, $default->getStatusCode());
        self::assertSame([['Fixture\\Wiring\\Only\\Billing', 'Fixture\\Wiring\\Only\\Infra']], $decoded['cycles']);
        self::assertTrue($decoded['cycleGroups'][0]['wiringOnly']);
        self::assertSame(1, $this->cycleEdge($decoded, 'Billing', 'Infra')['wiringCount']);
        self::assertSame(0, $this->cycleEdge($decoded, 'Infra', 'Billing')['wiringCount']);
        self::assertSame([
            'ignored' => false,
            'compositionRoots' => [],
            'classCount' => 1,
            'classes' => ['Fixture\\Wiring\\Only\\Billing\\BillingServiceProvider'],
            'ignoredClassDependencyCount' => 0,
        ], $decoded['wiring']);

        $ignoring = $this->analyzeWiring('Only', ['--format' => 'json', '--fail-on-cycle' => true, '--ignore-wiring' => true]);
        $decoded = $this->decodeJson($ignoring->getDisplay());

        self::assertSame(Command::SUCCESS, $ignoring->getStatusCode());
        self::assertSame([], $decoded['cycles']);
        self::assertSame([], $decoded['cyclePaths']);
        self::assertSame([], $decoded['cycleGroups']);
        self::assertTrue($decoded['wiring']['ignored']);
        self::assertSame(1, $decoded['wiring']['ignoredClassDependencyCount']);
    }

    /**
     * @param list<array<string, bool|list<string>>> $optionSets
     */
    #[DataProvider('wiringOptionSetsProvider')]
    public function testWiringOptionsDoNotChangeMetricsAndDependencies(string $fixture, array $optionSets): void
    {
        $expected = $this->wiringReport($fixture);

        foreach ($optionSets as $options) {
            $actual = $this->wiringReport($fixture, $options);

            // 利用元から見える抽象度だけは、--ignore-wiring で変わる
            self::assertSame(
                array_map($this->withoutExposedValues(...), $expected['components']),
                array_map($this->withoutExposedValues(...), $actual['components']),
            );
            self::assertSame($expected['summary'], $actual['summary']);
            self::assertSame($expected['dependencies'], $actual['dependencies']);
            self::assertSame($expected['outOfScopeDependencies'], $actual['outOfScopeDependencies']);
        }
    }

    /**
     * @return iterable<string, array{string, list<array<string, bool|list<string>>>}>
     */
    public static function wiringOptionSetsProvider(): iterable
    {
        $root = ['--composition-root' => ['Fixture\\Vendor\\PackageServiceProvider']];

        yield 'Only' => ['Only', [['--ignore-wiring' => true]]];
        yield 'VendorBase' => ['VendorBase', [$root, ['--ignore-wiring' => true], ['--ignore-wiring' => true, ...$root]]];
    }

    public function testIgnoreWiringKeepsCycleWithOrdinaryDependencies(): void
    {
        $decoded = $this->wiringReport('Mixed');

        self::assertSame(2, $this->cycleEdge($decoded, 'Billing', 'Infra')['classDependencyCount']);
        self::assertSame(1, $this->cycleEdge($decoded, 'Billing', 'Infra')['wiringCount']);
        self::assertSame(2, $this->cycleEdge($decoded, 'Infra', 'Billing')['reverseCount']);
        self::assertFalse($decoded['cycleGroups'][0]['wiringOnly']);

        $tester = $this->analyzeWiring('Mixed', ['--format' => 'json', '--fail-on-cycle' => true, '--ignore-wiring' => true]);
        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(1, $this->cycleEdge($decoded, 'Billing', 'Infra')['classDependencyCount']);
        self::assertSame(0, $this->cycleEdge($decoded, 'Billing', 'Infra')['wiringCount']);
        self::assertSame(1, $this->cycleEdge($decoded, 'Infra', 'Billing')['reverseCount']);
        self::assertSame(0, $this->cycleEdge($decoded, 'Infra', 'Billing')['wiringCount']);
        self::assertFalse($decoded['cycleGroups'][0]['wiringOnly']);
    }

    public function testIgnoreWiringRemovesOnlyTheEvidenceOfCycles(): void
    {
        $decoded = $this->wiringReport('Mixed', ['--ignore-wiring' => true]);
        $fromProvider = [
            'from' => 'Fixture\\Wiring\\Mixed\\Billing\\BillingServiceProvider',
            'to' => 'Fixture\\Wiring\\Mixed\\Infra\\SqlInvoiceRepository',
            'evidence' => [['kind' => 'class_constant', 'file' => 'Billing/BillingServiceProvider.php', 'line' => 15]],
        ];
        $fromExporter = [
            'from' => 'Fixture\\Wiring\\Mixed\\Billing\\InvoiceExporter',
            'to' => 'Fixture\\Wiring\\Mixed\\Infra\\SqlInvoiceRepository',
            'evidence' => [['kind' => 'parameter_type', 'file' => 'Billing/InvoiceExporter.php', 'line' => 12]],
        ];
        $remaining = [
            'from' => 'Fixture\\Wiring\\Mixed\\Billing',
            'to' => 'Fixture\\Wiring\\Mixed\\Infra',
            'classDependencies' => [$fromExporter],
        ];

        self::assertSame($remaining, $decoded['cycleGroups'][0]['dependencies'][0]);
        self::assertSame($remaining, $decoded['cyclePaths'][0]['dependencies'][0]);
        self::assertSame(
            [...$remaining, 'classDependencies' => [$fromProvider, $fromExporter]],
            $decoded['dependencies'][0],
        );
    }

    #[DataProvider('verboseCycleSectionProvider')]
    public function testVerboseCycleSectionOmitsIgnoredWiringClasses(string $format, string $start, string $end): void
    {
        $options = ['--format' => $format];
        $verbose = OutputInterface::VERBOSITY_VERBOSE;

        $default = $this->between($this->analyzeWiring('Mixed', $options, $verbose)->getDisplay(), $start, $end);
        self::assertStringContainsString('BillingServiceProvider', $default);

        $ignoring = $this->between(
            $this->analyzeWiring('Mixed', [...$options, '--ignore-wiring' => true], $verbose)->getDisplay(),
            $start,
            $end,
        );
        self::assertStringNotContainsString('BillingServiceProvider', $ignoring);
        self::assertStringContainsString('InvoiceExporter', $ignoring);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function verboseCycleSectionProvider(): iterable
    {
        yield 'text' => ['text', 'Cycles (ADP violation):', 'Dependencies outside analysis scope:'];
        yield 'markdown' => ['markdown', '## Circular Dependencies', '## Dependency Hotspots'];
    }

    public function testCountsEveryClassDependencyFromCompositionRoot(): void
    {
        $options = ['--format' => 'json', '--composition-root' => ['Fixture\\WeightedCycle\\A\\A1']];

        $decoded = $this->decodeJson($this->analyze(self::WEIGHTED_CYCLE_PROJECT, '3', $options)->getDisplay());
        self::assertSame(3, $this->cycleEdge($decoded, 'A', 'B')['wiringCount']);
        self::assertSame(1, $decoded['wiring']['classCount']);

        $decoded = $this->decodeJson(
            $this->analyze(self::WEIGHTED_CYCLE_PROJECT, '3', [...$options, '--ignore-wiring' => true])->getDisplay(),
        );
        self::assertSame(1, $decoded['wiring']['classCount']);
        self::assertSame(3, $decoded['wiring']['ignoredClassDependencyCount']);
    }

    public function testCompositionRootIsAddedToTheKnownBaseClasses(): void
    {
        $decoded = $this->wiringReport('Mixed', ['--composition-root' => ['Fixture\\Wiring\\Mixed\\Billing\\InvoiceExporter']]);

        self::assertSame(2, $this->cycleEdge($decoded, 'Billing', 'Infra')['wiringCount']);
    }

    /**
     * @param list<string> $roots
     */
    #[DataProvider('multipleCompositionRootsProvider')]
    public function testAppliesEveryCompositionRoot(array $roots, int $toA, int $toC): void
    {
        $decoded = $this->decodeJson($this->analyze(
            self::WEIGHTED_CYCLE_PROJECT,
            '3',
            ['--format' => 'json', '--composition-root' => $roots],
        )->getDisplay());

        self::assertSame($toA, $this->cycleEdge($decoded, 'B', 'A')['wiringCount']);
        self::assertSame($toC, $this->cycleEdge($decoded, 'B', 'C')['wiringCount']);
        self::assertSame(count($roots), $decoded['wiring']['classCount']);
        self::assertSame($roots, $decoded['wiring']['compositionRoots']);
    }

    /**
     * @return iterable<string, array{list<string>, int, int}>
     */
    public static function multipleCompositionRootsProvider(): iterable
    {
        yield '両方' => [['Fixture\\WeightedCycle\\B\\B2', 'Fixture\\WeightedCycle\\B\\B1'], 1, 1];
        yield 'B→C のほうだけ' => [['Fixture\\WeightedCycle\\B\\B2'], 0, 1];
        yield 'B→A のほうだけ' => [['Fixture\\WeightedCycle\\B\\B1'], 1, 0];
    }

    public function testDetectsWiringClassesThroughProjectBaseClass(): void
    {
        self::assertTrue($this->wiringReport('BaseProvider')['cycleGroups'][0]['wiringOnly']);

        self::assertSame([
            'ignored' => true,
            'compositionRoots' => [],
            'classCount' => 2,
            'classes' => [
                'Fixture\\Wiring\\BaseProvider\\Billing\\BillingServiceProvider',
                'Fixture\\Wiring\\BaseProvider\\Support\\BaseServiceProvider',
            ],
            'ignoredClassDependencyCount' => 2,
        ], $this->wiringReport('BaseProvider', ['--ignore-wiring' => true])['wiring']);
    }

    public function testDoesNotDetectWiringClassesByName(): void
    {
        $edges = $this->wiringReport('NameOnly')['cycleGroups'][0]['edges'];
        self::assertSame([0, 0], array_column($edges, 'wiringCount'));

        $tester = $this->analyzeWiring('NameOnly', ['--ignore-wiring' => true, '--fail-on-cycle' => true]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * @param array<string, bool|list<string>> $options
     * @param list<string> $expectedRoots
     */
    #[DataProvider('vendorBaseProvider')]
    public function testCompositionRootAcceptsBaseClassOutsideAnalysisScope(
        array $options,
        bool $wiringOnly,
        int $expectedExitCode,
        array $expectedRoots,
    ): void {
        $tester = $this->analyzeWiring('VendorBase', ['--format' => 'json', '--fail-on-cycle' => true, ...$options]);
        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertSame($expectedExitCode, $tester->getStatusCode());
        self::assertSame($wiringOnly, $decoded['cycleGroups'][0]['wiringOnly'] ?? false);
        self::assertSame($expectedRoots, $decoded['wiring']['compositionRoots']);
        self::assertStringNotContainsString('--composition-root', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{array<string, bool|list<string>>, bool, int, list<string>}>
     */
    public static function vendorBaseProvider(): iterable
    {
        $root = ['--composition-root' => ['\\fixture\\vendor\\packageserviceprovider']];
        $expectedRoots = ['fixture\\vendor\\packageserviceprovider'];

        yield '指定なし' => [[], false, Command::FAILURE, []];
        yield '--ignore-wiring だけ' => [['--ignore-wiring' => true], false, Command::FAILURE, []];
        yield '--composition-root だけ' => [$root, true, Command::FAILURE, $expectedRoots];
        yield '両方' => [['--ignore-wiring' => true, ...$root], false, Command::SUCCESS, $expectedRoots];
    }

    public function testIgnoreWiringFindsAnotherRepresentativePath(): void
    {
        $group = $this->wiringReport('Shortcut')['cycleGroups'][0];
        self::assertSame(['A', 'B', 'C'], $this->shortNames($group['components']));
        self::assertSame(['A', 'B', 'A'], $this->shortNames($group['representativePath']));
        self::assertSame(['C'], $this->shortNames($group['omittedComponents']));
        self::assertFalse($group['wiringOnly']);

        $group = $this->wiringReport('Shortcut', ['--ignore-wiring' => true])['cycleGroups'][0];
        self::assertSame(['A', 'B', 'C'], $this->shortNames($group['components']));
        self::assertSame(['A', 'B', 'C', 'A'], $this->shortNames($group['representativePath']));
        self::assertSame([], $group['omittedComponents']);
        self::assertSame(
            [['A', 'B'], ['B', 'C'], ['C', 'A']],
            array_map(fn (array $edge): array => $this->shortNames([$edge['from'], $edge['to']]), $group['edges']),
        );
    }

    public function testIgnoreWiringDetectsTheSmallerRemainingCycle(): void
    {
        self::assertSame(['A', 'B', 'C'], $this->shortNames($this->wiringReport('Residual')['cycles'][0]));

        $tester = $this->analyzeWiring('Residual', ['--format' => 'json', '--ignore-wiring' => true, '--fail-on-cycle' => true]);
        $decoded = $this->decodeJson($tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(1, $decoded['cycles']);
        self::assertSame(['A', 'B'], $this->shortNames($decoded['cycles'][0]));
    }

    public function testIgnoreWiringKeepsCyclesWithoutWiringClasses(): void
    {
        $default = $this->decodeJson($this->analyze(self::CYCLIC_PROJECT, '3', ['--format' => 'json'])->getDisplay());
        $tester = $this->analyze(
            self::CYCLIC_PROJECT,
            '3',
            ['--format' => 'json', '--ignore-wiring' => true, '--fail-on-cycle' => true],
        );
        $decoded = $this->decodeJson($tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(2, $decoded['cycles']);
        self::assertSame($default['cycleGroups'], $decoded['cycleGroups']);
        self::assertSame(0, $decoded['wiring']['classCount']);
        self::assertSame(0, $decoded['wiring']['ignoredClassDependencyCount']);
    }

    public function testFailOnCycleTellsWhenNoCycleRemainsWithoutWiringClasses(): void
    {
        $only = $this->analyzeWiring('Only', ['--fail-on-cycle' => true])->getErrorOutput();
        self::assertStringEndsWith(
            "\n    Without dependencies from wiring classes: no cycle remains among these components" . PHP_EOL,
            $only,
        );

        $mixed = $this->analyzeWiring('Mixed', ['--fail-on-cycle' => true])->getErrorOutput();
        self::assertStringContainsString('Representative shortest path', $mixed);
        self::assertStringNotContainsString('wiring classes', $mixed);
    }

    #[DataProvider('thresholdWithIgnoreWiringProvider')]
    public function testThresholdIsIndependentOfIgnoreWiring(
        string $threshold,
        bool $ignoreWiring,
        int $expectedExitCode,
        bool $distanceError,
    ): void {
        $tester = $this->analyzeWiring('Only', [
            '--fail-on-cycle' => true,
            '--threshold' => $threshold,
            '--ignore-wiring' => $ignoreWiring,
        ]);

        self::assertSame($expectedExitCode, $tester->getStatusCode());
        self::assertSame($distanceError, str_contains($tester->getErrorOutput(), 'D 値が閾値'));
    }

    /**
     * Infra の D は 0.5。
     *
     * @return iterable<string, array{string, bool, int, bool}>
     */
    public static function thresholdWithIgnoreWiringProvider(): iterable
    {
        yield 'D と同じ値、除く' => ['0.5', true, Command::SUCCESS, false];
        yield 'D と同じ値、除かない' => ['0.5', false, Command::FAILURE, false];
        yield 'D より小さい値、除く' => ['0.4', true, Command::FAILURE, true];
        yield 'D より小さい値、除かない' => ['0.4', false, Command::FAILURE, true];
    }

    #[DataProvider('invalidCompositionRootProvider')]
    public function testInvalidCompositionRootExitsWithInputErrorCode(string $value): void
    {
        $tester = $this->analyzeWiring('Only', ['--composition-root' => [$value]]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('--composition-root', $tester->getErrorOutput());
        self::assertStringEndsWith(': ' . $value . PHP_EOL, $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCompositionRootProvider(): iterable
    {
        yield '空' => [''];
        yield '\\ だけ' => ['\\'];
        yield '空白だけ' => [' '];
        yield '\\ で終わる' => ['App\\'];
        yield '区切りが /' => ['App/Foo'];
        yield '\\ が2つ続く' => ['App\\\\Foo'];
        yield '数字で始まる' => ['1App\\Foo'];
        yield '改行で終わる' => ["App\\Foo\n"];
        yield 'タグ' => ['<info>x</info>'];
        yield 'UTF-8 として不正なバイト' => ["Caf\xE9"];
        yield '途中で切れた UTF-8' => ["App\\\xE8\xABProvider"];
    }

    #[DataProvider('validCompositionRootProvider')]
    public function testAcceptsValidCompositionRoot(string $value): void
    {
        self::assertSame(
            Command::SUCCESS,
            $this->analyzeWiring('Only', ['--composition-root' => [$value]])->getStatusCode(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validCompositionRootProvider(): iterable
    {
        yield '名前空間なし' => ['GlobalProvider'];
        yield '先頭の \\' => ['\\App\\Foo'];
        yield '数字と _' => ['App\\Foo_2'];
        yield '日本語' => ['App\\請求Provider'];
    }

    public function testChecksEveryCompositionRoot(): void
    {
        $tester = $this->analyzeWiring('Only', ['--composition-root' => ['App\\Foo', 'App/Foo']]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringEndsWith(': App/Foo' . PHP_EOL, $tester->getErrorOutput());
    }

    public function testRejectsInvalidCompositionRootBeforeApplyingMemoryLimit(): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', ['--composition-root' => ['App/Foo'], '--memory-limit' => 'abc']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--composition-root', $tester->getErrorOutput());
        self::assertStringNotContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertSame('1G', ini_get('memory_limit'));
    }

    public function testMergesCompositionRootsIgnoringLetterCase(): void
    {
        $decoded = $this->wiringReport('Only', ['--composition-root' => ['App\\X', '\\app\\x']]);

        self::assertSame(['App\\X'], $decoded['wiring']['compositionRoots']);
    }

    public function testReportsEachUnmatchedCompositionRoot(): void
    {
        $tester = $this->analyzeWiring('Only', [
            '--format' => 'json',
            '--composition-root' => ['No\\Such', 'Illuminate\\Support\\ServiceProvider', 'App\\Missing'],
        ]);

        self::assertSame(
            '--composition-root に当たる型が見つかりませんでした: No\\Such' . PHP_EOL
            . '--composition-root に当たる型が見つかりませんでした: App\\Missing' . PHP_EOL,
            $tester->getErrorOutput(),
        );
        self::assertSame(1, $this->decodeJson($tester->getDisplay())['wiring']['classCount']);
    }

    public function testReportsUnmatchedCompositionRootOnceForDifferentLetterCases(): void
    {
        $tester = $this->analyzeWiring('Only', ['--composition-root' => ['No\\Such', 'no\\such']]);

        self::assertSame(
            '--composition-root に当たる型が見つかりませんでした: No\\Such' . PHP_EOL,
            $tester->getErrorOutput(),
        );
    }

    public function testUnmatchedCompositionRootDoesNotChangeTheExitCode(): void
    {
        $options = ['--composition-root' => ['No\\Such']];

        self::assertSame(Command::SUCCESS, $this->analyzeWiring('Only', $options)->getStatusCode());
        self::assertSame(
            Command::FAILURE,
            $this->analyzeWiring('Only', [...$options, '--fail-on-cycle' => true])->getStatusCode(),
        );
    }

    #[DataProvider('invalidCompositionRootProvider')]
    public function testInvalidEnumBaseExitsWithInputErrorCode(string $value): void
    {
        $tester = $this->analyzeWiring('Only', ['--enum-base' => ['App\\Foo', $value]]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertSame(
            '--enum-base には型の FQCN（例: App\\Support\\BaseEnum）を指定してください: ' . $value . PHP_EOL,
            $tester->getErrorOutput(),
        );
    }

    public function testKeepsTheErrorMessageOfInvalidCompositionRoot(): void
    {
        $tester = $this->analyzeWiring('Only', ['--composition-root' => ['App/Foo'], '--enum-base' => ['App/Bar']]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame(
            '--composition-root には型の FQCN（例: App\\Support\\BaseProvider）を指定してください: App/Foo' . PHP_EOL,
            $tester->getErrorOutput(),
        );
    }

    public function testRejectsInvalidEnumBaseBeforeApplyingMemoryLimit(): void
    {
        $tester = $this->analyzeFromMemoryLimit('1G', ['--enum-base' => ['App/Foo'], '--memory-limit' => 'abc']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--enum-base', $tester->getErrorOutput());
        self::assertStringNotContainsString('--memory-limit', $tester->getErrorOutput());
        self::assertSame('1G', ini_get('memory_limit'));
    }

    public function testReportsEachUnmatchedEnumBaseAfterUnmatchedCompositionRoots(): void
    {
        $tester = $this->analyzeWiring('Only', [
            '--enum-base' => ['No\\Such', 'Illuminate\\Support\\ServiceProvider', 'no\\such', 'MyCLabs\\Enum\\Enum'],
            '--composition-root' => ['App\\Missing'],
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(
            '--composition-root に当たる型が見つかりませんでした: App\\Missing' . PHP_EOL
            . '--enum-base に当たる型が見つかりませんでした: No\\Such' . PHP_EOL
            . '--enum-base に当たる型が見つかりませんでした: MyCLabs\\Enum\\Enum' . PHP_EOL,
            $tester->getErrorOutput(),
        );
    }

    #[DataProvider('diagramFormatProvider')]
    public function testDiagramFormatsReportUnmatchedEnumBaseOnlyToStderr(string $format): void
    {
        $tester = $this->analyzeWiring('Only', ['--format' => $format, '--enum-base' => ['No\\Such']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(
            '--enum-base に当たる型が見つかりませんでした: No\\Such' . PHP_EOL,
            $tester->getErrorOutput(),
        );
        self::assertSame(
            $this->analyzeWiring('Only', ['--format' => $format])->getDisplay(),
            $tester->getDisplay(),
        );
    }

    public function testCountsOnlyTheInterfaceReferencedFromOtherComponents(): void
    {
        $components = $this->exposedComponents('Port');

        self::assertSame(11, $components['Billing']['classCount']);
        self::assertSame(0.0909, $components['Billing']['abstractness']);
        self::assertSame(0.9091, $components['Billing']['distance']);
        self::assertSame('pain', $components['Billing']['zone']);
        self::assertSame([1, 1.0, 0.0, null], $this->exposedValues($components['Billing']));
    }

    public function testExposedAbstractnessIsNullWithoutReferencesFromOtherComponents(): void
    {
        self::assertSame([0, null, null, null], $this->exposedValues($this->exposedComponents('Port')['Checkout']));
    }

    public function testExposedAbstractnessIsZeroWhenOnlyConcreteClassesAreReferenced(): void
    {
        $style = $this->exposedComponents('Concrete')['Style'];

        self::assertSame(0.6667, $style['abstractness']);
        self::assertNull($style['zone']);
        self::assertSame([1, 0.0, 1.0, 'pain'], $this->exposedValues($style));
    }

    public function testCountsClassesExtendingTheBaseClassOfAnEnumLibraryThroughOwnBaseClass(): void
    {
        $decoded = $this->decodeJson($this->analyzeExposed('Enums', ['--format' => 'json'])->getDisplay());

        self::assertSame([
            'enumBases' => [],
            'classCount' => 1,
            'classes' => ['Fixture\\Exposed\\Enums\\Order\\OrderStatus'],
        ], $decoded['classEnums']);
        $components = $this->exposedComponents('Enums');
        self::assertSame([1, 1.0, 0.0, null], $this->exposedValues($components['Order']));
        self::assertSame([1, 0.0, 1.0, 'pain'], $this->exposedValues($components['Paint']));
    }

    public function testEnumBaseCountsClassesExtendingOwnBaseClass(): void
    {
        $options = ['--enum-base' => [
            '\\Fixture\\Exposed\\Enums\\Paint\\BaseEnum',
            'fixture\\exposed\\enums\\paint\\BASEENUM',
        ]];
        $tester = $this->analyzeExposed('Enums', ['--format' => 'json', ...$options]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('', $tester->getErrorOutput());
        self::assertSame([
            'enumBases' => ['Fixture\\Exposed\\Enums\\Paint\\BaseEnum'],
            'classCount' => 2,
            'classes' => ['Fixture\\Exposed\\Enums\\Order\\OrderStatus', 'Fixture\\Exposed\\Enums\\Paint\\Color'],
        ], $this->decodeJson($tester->getDisplay())['classEnums']);

        $components = $this->exposedComponents('Enums', $options);
        self::assertSame([1, 1.0, 0.0, null], $this->exposedValues($components['Order']));
        self::assertSame([1, 1.0, 0.0, null], $this->exposedValues($components['Paint']));
    }

    public function testListsNamedEnumBaseEvenIfItIsAKnownBaseClass(): void
    {
        $tester = $this->analyzeExposed('Enums', ['--format' => 'json', '--enum-base' => ['MyCLabs\\Enum\\Enum']]);

        self::assertSame('', $tester->getErrorOutput());
        self::assertSame([
            'enumBases' => ['MyCLabs\\Enum\\Enum'],
            'classCount' => 1,
            'classes' => ['Fixture\\Exposed\\Enums\\Order\\OrderStatus'],
        ], $this->decodeJson($tester->getDisplay())['classEnums']);
    }

    #[DataProvider('thresholdWithExposedDistanceProvider')]
    public function testThresholdIsIndependentOfExposedDistance(
        string $fixture,
        string $component,
        bool $distanceExceeds,
        bool $exposedDistanceExceeds,
        int $expectedExitCode,
    ): void {
        $values = $this->exposedComponents($fixture)[$component];
        self::assertSame($distanceExceeds, $values['distance'] > 0.5);
        self::assertSame($exposedDistanceExceeds, $values['exposedDistance'] > 0.5);

        self::assertSame(
            $expectedExitCode,
            $this->analyzeExposed($fixture, ['--threshold' => '0.5'])->getStatusCode(),
        );
    }

    /**
     * @return iterable<string, array{string, string, bool, bool, int}>
     */
    public static function thresholdWithExposedDistanceProvider(): iterable
    {
        yield 'D だけが超える' => ['Port', 'Billing', true, false, Command::FAILURE];
        yield 'exposedDistance だけが超える' => ['Concrete', 'Style', false, true, Command::SUCCESS];
    }

    public function testIgnoreWiringChangesOnlyExposedValues(): void
    {
        $default = $this->decodeJson($this->analyzeExposed('Wiring', ['--format' => 'json'])->getDisplay());
        $ignoring = $this->decodeJson(
            $this->analyzeExposed('Wiring', ['--format' => 'json', '--ignore-wiring' => true])->getDisplay(),
        );

        self::assertSame($default['summary'], $ignoring['summary']);
        self::assertSame(
            array_map($this->withoutExposedValues(...), $default['components']),
            array_map($this->withoutExposedValues(...), $ignoring['components']),
        );
        self::assertSame(2, $ignoring['components'][0]['ca']);
        self::assertSame([3, 0.3333, 0.6667, 'pain'], $this->exposedValues($default['components'][0]));
        self::assertSame([1, 1.0, 0.0, null], $this->exposedValues($ignoring['components'][0]));
    }

    #[DataProvider('exposedSectionProvider')]
    public function testShowsComponentsWhoseZoneDiffers(string $format, string $fixture, string $row): void
    {
        self::assertStringContainsString($row, $this->analyzeExposed($fixture, ['--format' => $format])->getDisplay());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function exposedSectionProvider(): iterable
    {
        yield 'text、外れる向き' => ['text', 'Port', "\nFixture\\Exposed\\Port\\Billing     1/11       1.00       0.00  -\n"];
        yield 'text、入る向き' => ['text', 'Concrete', "\nFixture\\Exposed\\Concrete\\Style      1/3       0.00       1.00  苦痛ゾーン\n"];
        yield 'markdown、外れる向き' => ['markdown', 'Port', "\n| `Fixture\\Exposed\\Port\\Billing` | 1 of 11 | 1.00 | 0.00 | pain |  |\n"];
        yield 'markdown、入る向き' => ['markdown', 'Concrete', "\n| `Fixture\\Exposed\\Concrete\\Style` | 1 of 3 | 0.00 | 1.00 |  | pain |\n"];
    }

    public function testCycleBaselineRemembersIgnoreWiring(): void
    {
        $ignoring = $this->generateWiringBaseline('Only', ['--ignore-wiring' => true]);
        $contents = (string) file_get_contents($ignoring);
        self::assertStringContainsString('"ignoreWiring": true', $contents);
        self::assertStringNotContainsString('compositionRoots', $contents);
        self::assertSame(
            Command::SUCCESS,
            $this->analyzeWiring('Only', ['--ignore-wiring' => true, '--cycle-baseline' => $ignoring])->getStatusCode(),
        );

        $default = $this->generateWiringBaseline('Only');
        foreach ([[$ignoring, false], [$default, true]] as [$baseline, $ignoreWiring]) {
            $tester = $this->analyzeWiring('Only', ['--ignore-wiring' => $ignoreWiring, '--cycle-baseline' => $baseline]);

            self::assertSame(Command::INVALID, $tester->getStatusCode());
            self::assertSame(
                '循環ベースラインの --ignore-wiring の設定が一致しません。' . PHP_EOL,
                $tester->getErrorOutput(),
            );
        }
    }

    public function testCycleBaselineKeepsTheCyclesFoundWithoutWiringClasses(): void
    {
        $baselinePath = $this->generateWiringBaseline('Residual', ['--ignore-wiring' => true]);
        /** @var array{cycles: list<list<string>>} $baseline */
        $baseline = json_decode((string) file_get_contents($baselinePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['Fixture\\Wiring\\Residual\\A', 'Fixture\\Wiring\\Residual\\B']], $baseline['cycles']);

        $tester = $this->analyzeWiring('Residual', [
            '--format' => 'json',
            '--ignore-wiring' => true,
            '--fail-on-cycle' => true,
            '--cycle-baseline' => $baselinePath,
        ]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(
            ['hasChanges' => false, 'newCycles' => [], 'resolvedCycles' => []],
            $this->decodeJson($tester->getDisplay())['cycleBaselineComparison'],
        );
    }

    public function testCycleBaselineReportsOnlyTheCyclesFoundWithoutWiringClasses(): void
    {
        $baselinePath = $this->temporaryFile();
        file_put_contents($baselinePath, <<<'JSON'
            {
                "schemaVersion": 1,
                "namespaceDepth": 4,
                "docblockEnabled": true,
                "excludePatterns": [],
                "ignoreWiring": true,
                "cycles": []
            }
            JSON);

        $tester = $this->analyzeWiring('Residual', [
            '--format' => 'json',
            '--ignore-wiring' => true,
            '--fail-on-cycle' => true,
            '--cycle-baseline' => $baselinePath,
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([
            'hasChanges' => true,
            'newCycles' => [['Fixture\\Wiring\\Residual\\A', 'Fixture\\Wiring\\Residual\\B']],
            'resolvedCycles' => [],
        ], $this->decodeJson($tester->getDisplay())['cycleBaselineComparison']);
    }

    /**
     * @param array<string, bool|list<string>> $options
     */
    #[DataProvider('baselineCompositionRootsProvider')]
    public function testCycleBaselineRemembersCompositionRoots(array $options, int $expectedExitCode, string $expectedError): void
    {
        $baselinePath = $this->generateWiringBaseline('VendorBase', [
            '--ignore-wiring' => true,
            '--composition-root' => ['Fixture\\Vendor\\PackageServiceProvider'],
        ]);

        $tester = $this->analyzeWiring('VendorBase', [...$options, '--cycle-baseline' => $baselinePath]);

        self::assertSame($expectedExitCode, $tester->getStatusCode());
        self::assertSame($expectedError, $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{array<string, bool|list<string>>, int, string}>
     */
    public static function baselineCompositionRootsProvider(): iterable
    {
        $ignoring = ['--ignore-wiring' => true];
        $root = 'Fixture\\Vendor\\PackageServiceProvider';
        $provider = 'Fixture\\Wiring\\VendorBase\\Billing\\BillingServiceProvider';
        $rootsError = '循環ベースラインの --composition-root の指定が一致しません。' . PHP_EOL;

        yield '同じ指定' => [[...$ignoring, '--composition-root' => [$root]], Command::SUCCESS, ''];
        yield '先頭の \\ と小文字' => [
            [...$ignoring, '--composition-root' => ['\\fixture\\vendor\\packageserviceprovider']],
            Command::SUCCESS,
            '',
        ];
        yield '指定なし' => [$ignoring, Command::INVALID, $rootsError];
        yield '別の値' => [[...$ignoring, '--composition-root' => [$provider]], Command::INVALID, $rootsError];
        yield '1つ多い' => [[...$ignoring, '--composition-root' => [$root, $provider]], Command::INVALID, $rootsError];
        yield '2つのオプションなし' => [
            [],
            Command::INVALID,
            '循環ベースラインの --ignore-wiring の設定が一致しません。' . PHP_EOL,
        ];
    }

    public function testCycleBaselineIgnoresCompositionRootsUnlessIgnoringWiring(): void
    {
        $options = ['--composition-root' => ['Fixture\\Vendor\\PackageServiceProvider']];
        $baselinePath = $this->generateWiringBaseline('VendorBase');

        $tester = $this->analyzeWiring('VendorBase', [
            ...$options,
            '--fail-on-cycle' => true,
            '--cycle-baseline' => $baselinePath,
        ]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('New cycles: 0', $tester->getDisplay());

        self::assertFileEquals($baselinePath, $this->generateWiringBaseline('VendorBase', $options));
    }

    public function testIgnoreWiringKeepsEveryEdgeInPlantUml(): void
    {
        foreach (['Only' => [2, 2, 0], 'Shortcut' => [4, 2, 3]] as $fixture => [$edges, $defaultRed, $ignoringRed]) {
            $default = $this->analyzeWiring($fixture, ['--format' => 'plantuml'])->getDisplay();
            $ignoring = $this->analyzeWiring($fixture, ['--format' => 'plantuml', '--ignore-wiring' => true])->getDisplay();

            self::assertSame($edges, preg_match_all('/^C\d+ .*-> C\d+$/m', $default));
            self::assertSame($edges, preg_match_all('/^C\d+ .*-> C\d+$/m', $ignoring));
            self::assertSame($defaultRed, substr_count($default, '-[#red'));
            self::assertSame($ignoringRed, substr_count($ignoring, '-[#red'));
        }
    }

    public function testIgnoreWiringMarksOnlyRemainingCyclesInMermaid(): void
    {
        foreach (['Only' => [2, 0], 'Residual' => [3, 2]] as $fixture => [$default, $ignoring]) {
            $options = ['--format' => 'mermaid'];

            self::assertSame($default, substr_count($this->analyzeWiring($fixture, $options)->getDisplay(), '[cycle]'));
            self::assertSame($ignoring, substr_count(
                $this->analyzeWiring($fixture, [...$options, '--ignore-wiring' => true])->getDisplay(),
                '[cycle]',
            ));
        }
    }

    #[DataProvider('diagramFormatProvider')]
    public function testDiagramFormatsReportIgnoredWiringToStderr(string $format): void
    {
        $projects = [[self::WIRING_PROJECT . '/Only', '4', 1], [self::CYCLIC_PROJECT, '3', 0]];
        foreach ($projects as [$path, $depth, $ignoredCount]) {
            $ignoring = $this->analyze($path, $depth, ['--format' => $format, '--ignore-wiring' => true]);
            self::assertSame(Command::SUCCESS, $ignoring->getStatusCode());
            self::assertSame($this->ignoredWiringNotice($ignoredCount), $ignoring->getErrorOutput());
            self::assertStringNotContainsString('--ignore-wiring', $ignoring->getDisplay());

            $default = $this->analyze($path, $depth, ['--format' => $format]);
            self::assertSame('', $default->getErrorOutput());
        }
    }

    #[DataProvider('diagramFormatProvider')]
    public function testDiagramFormatsReportIgnoredWiringWhenWritingToFile(string $format): void
    {
        $outputPath = $this->temporaryFile();

        $tester = $this->analyze(self::WEIGHTED_CYCLE_PROJECT, '3', [
            '--format' => $format,
            '--composition-root' => ['Fixture\\WeightedCycle\\A\\A1'],
            '--ignore-wiring' => true,
            '--output' => $outputPath,
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame($this->ignoredWiringNotice(3), $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
        $diagram = (string) file_get_contents($outputPath);
        self::assertStringContainsString('WeightedCycle', $diagram);
        self::assertStringNotContainsString('--ignore-wiring', $diagram);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function diagramFormatProvider(): iterable
    {
        yield 'mermaid' => ['mermaid'];
        yield 'plantuml' => ['plantuml'];
    }

    #[DataProvider('reportFormatProvider')]
    public function testReportFormatsDoNotReportIgnoredWiringToStderr(string $format): void
    {
        $tester = $this->analyzeWiring('Only', ['--format' => $format, '--ignore-wiring' => true]);

        self::assertSame('', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reportFormatProvider(): iterable
    {
        foreach (['text', 'json', 'markdown', 'html', 'portal'] as $format) {
            yield $format => [$format];
        }
    }

    public function testTextShowsWiringCountsInCycles(): void
    {
        $only = $this->analyzeWiring('Only')->getDisplay();
        self::assertStringContainsString(
            "\n    Without dependencies from wiring classes: no cycle remains among these components\n"
            . "    Edges in this cycle (2):\n"
            . "      Fixture\\Wiring\\Only\\Billing -> Fixture\\Wiring\\Only\\Infra: 1 class dependency (1 in the opposite direction), 1 from wiring classes\n"
            . "      Fixture\\Wiring\\Only\\Infra -> Fixture\\Wiring\\Only\\Billing: 1 class dependency (1 in the opposite direction)\n",
            $only,
        );
        self::assertStringNotContainsString('Cycle detection:', $only);

        $mixed = $this->analyzeWiring('Mixed')->getDisplay();
        self::assertStringContainsString(
            "\n    Without dependencies from wiring classes: a cycle remains among these components\n",
            $mixed,
        );
        self::assertStringContainsString(
            "\n      Fixture\\Wiring\\Mixed\\Billing -> Fixture\\Wiring\\Mixed\\Infra: 2 class dependencies (1 in the opposite direction), 1 from wiring classes\n",
            $mixed,
        );
    }

    public function testTextShowsIgnoredWiringAfterFileCounts(): void
    {
        $output = $this->analyzeWiring('BaseProvider', ['--ignore-wiring' => true])->getDisplay();
        self::assertMatchesRegularExpression(
            '/^Files: .*\nCycle detection: ignored 2 class dependencies from 2 wiring classes \(--ignore-wiring\)\n\n/m',
            $output,
        );

        self::assertStringContainsString(
            "\nCycle detection: ignored 1 class dependency from 1 wiring class (--ignore-wiring)\n",
            $this->analyzeWiring('Only', ['--ignore-wiring' => true])->getDisplay(),
        );
        self::assertStringContainsString(
            "\nCycle detection: ignored 0 class dependencies from 0 wiring classes (--ignore-wiring)\n",
            $this->analyze(self::CYCLIC_PROJECT, '3', ['--ignore-wiring' => true])->getDisplay(),
        );
    }

    public function testMarkdownShowsWiringCountsInCycles(): void
    {
        $only = $this->analyzeWiring('Only', ['--format' => 'markdown'])->getDisplay();
        self::assertStringContainsString(
            'are listed below. 1 of them has no cycle left without dependencies from wiring classes.' . "\n",
            $only,
        );
        self::assertStringContainsString(
            "\n- Without dependencies from wiring classes no cycle remains among these components\n",
            $only,
        );
        self::assertStringContainsString(
            "\n| From | To | Class dependencies | Opposite direction | In representative path | From wiring classes |\n"
            . "|---|---|---:|---:|---|---:|\n"
            . "| `Fixture\\Wiring\\Only\\Billing` | `Fixture\\Wiring\\Only\\Infra` | 1 | 1 | yes | 1 |\n"
            . "| `Fixture\\Wiring\\Only\\Infra` | `Fixture\\Wiring\\Only\\Billing` | 1 | 1 | yes | 0 |\n",
            $only,
        );
        self::assertStringEndsWith("\n" . self::MARKDOWN_WIRING_NOTE . PHP_EOL, $only);

        $mixed = $this->analyzeWiring('Mixed', ['--format' => 'markdown'])->getDisplay();
        self::assertStringContainsString(
            "\n- Without dependencies from wiring classes a cycle remains among these components\n",
            $mixed,
        );
        self::assertStringNotContainsString('no cycle left', $mixed);
    }

    public function testMarkdownShowsIgnoredWiringWithoutCycles(): void
    {
        $base = $this->analyzeWiring('BaseProvider', ['--format' => 'markdown', '--ignore-wiring' => true])->getDisplay();
        self::assertStringNotContainsString('## Circular Dependencies', $base);
        self::assertStringContainsString(
            "\n- Cycle detection ignored 2 class dependencies from 2 wiring classes (--ignore-wiring)\n",
            $base,
        );
        self::assertStringContainsString(self::MARKDOWN_WIRING_NOTE, $base);

        self::assertStringContainsString(
            "\n- Cycle detection ignored 1 class dependency from 1 wiring class (--ignore-wiring)\n",
            $this->analyzeWiring('Only', ['--format' => 'markdown', '--ignore-wiring' => true])->getDisplay(),
        );
    }

    public function testMarkdownShowsCompositionRootsSeparatelyFromIgnoredWiring(): void
    {
        $root = 'Fixture\\App\\Infra\\UserRepository';

        $roots = $this->analyze(self::SIMPLE_PROJECT, '3', ['--format' => 'markdown', '--composition-root' => [$root]])->getDisplay();
        self::assertStringContainsString("\n- Composition roots `" . $root . "`\n", $roots);
        self::assertStringContainsString(self::MARKDOWN_WIRING_NOTE, $roots);
        self::assertStringNotContainsString('Cycle detection ignored', $roots);

        $ignoring = $this->analyze(self::SIMPLE_PROJECT, '3', ['--format' => 'markdown', '--ignore-wiring' => true])->getDisplay();
        self::assertStringContainsString('Cycle detection ignored', $ignoring);
        self::assertStringNotContainsString('- Composition roots', $ignoring);
    }

    public function testMarkdownKeepsWholeDependenciesOutsideTheCycleSection(): void
    {
        $default = $this->analyzeWiring('Only', ['--format' => 'markdown'])->getDisplay();
        $ignoring = $this->analyzeWiring('Only', ['--format' => 'markdown', '--ignore-wiring' => true])->getDisplay();

        self::assertStringContainsString("\n| Component dependencies | 2 |\n", $default);
        self::assertStringContainsString("\n| Component dependencies | 2 |\n", $ignoring);
        self::assertSame(
            $this->between($default, '## Dependency Hotspots', '## Dependencies outside analysis scope'),
            $this->between($ignoring, '## Dependency Hotspots', '## Dependencies outside analysis scope'),
        );
    }

    public function testPortalShowsWiringInCycles(): void
    {
        $none = '<p class="cycle-wiring" data-i18n="cycleWithoutWiringNone">Without dependencies from wiring classes, no cycle remains among these components.</p>';
        $remains = '<p class="cycle-wiring" data-i18n="cycleWithoutWiringRemains">Without dependencies from wiring classes, a cycle remains among these components.</p>';
        $column = '<th data-i18n="edgeWiring">From wiring classes</th>';

        $only = $this->portalPanel($this->analyzeWiring('Only', ['--format' => 'portal'])->getDisplay(), 'panel-cycles');
        self::assertStringContainsString($column, $only);
        self::assertStringContainsString($none, $only);
        self::assertStringNotContainsString($remains, $only);
        self::assertStringContainsString(self::HTML_WIRING_HELP, $only);
        self::assertStringContainsString(
            '<td>Fixture\\Wiring\\Only\\Billing</td><td>Fixture\\Wiring\\Only\\Infra</td><td>1</td><td>1</td>'
            . '<td><span data-i18n="edgeInRepresentativePathYes">yes</span></td><td>1</td>',
            $only,
        );

        $mixed = $this->portalPanel($this->analyzeWiring('Mixed', ['--format' => 'portal'])->getDisplay(), 'panel-cycles');
        self::assertStringContainsString($column, $mixed);
        self::assertStringContainsString($remains, $mixed);
        self::assertStringNotContainsString($none, $mixed);

        $cyclic = $this->portalPanel($this->analyze(self::CYCLIC_PROJECT, '3', ['--format' => 'portal'])->getDisplay(), 'panel-cycles');
        self::assertStringContainsString('data-i18n="edgesInCycle"', $cyclic);
        self::assertStringNotContainsStringIgnoringCase('wiring', $cyclic);
    }

    public function testPortalShowsIgnoredWiringWithoutCycles(): void
    {
        $default = $this->analyzeWiring('Only', ['--format' => 'portal'])->getDisplay();
        $ignoring = $this->analyzeWiring('Only', ['--format' => 'portal', '--ignore-wiring' => true])->getDisplay();

        self::assertStringContainsString('data-i18n="noCyclesFound"', $this->portalPanel($ignoring, 'panel-cycles'));
        foreach (['panel-cycles', 'panel-overview'] as $panel) {
            self::assertStringContainsString($this->portalWiringNotice(1), $this->portalPanel($ignoring, $panel));
            self::assertStringNotContainsString('wiringIgnoredNotice', $this->portalPanel($default, $panel));
        }
        foreach ([$default, $ignoring] as $portal) {
            self::assertSame(4, substr_count($this->between($portal, '<dl class="stat-grid summary">', '</dl>'), '<dt'));
            self::assertStringContainsString('"flowchart":{"edgeCount":2,', $portal);
        }
    }

    /**
     * @param list<string> $compositionRoots
     */
    #[DataProvider('portalIgnoredWiringProvider')]
    public function testPortalShowsIgnoredClassDependencyCount(
        string $path,
        string $depth,
        array $compositionRoots,
        int $ignoredCount,
        int $cycleCount,
    ): void {
        $portal = $this->analyze($path, $depth, [
            '--format' => 'portal',
            '--ignore-wiring' => true,
            '--composition-root' => $compositionRoots,
        ])->getDisplay();

        foreach (['panel-cycles', 'panel-overview'] as $panel) {
            self::assertStringContainsString($this->portalWiringNotice($ignoredCount), $this->portalPanel($portal, $panel));
        }
        self::assertSame(
            $cycleCount,
            substr_count($this->portalPanel($portal, 'panel-cycles'), '<details class="cycle-group"'),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>, int, int}>
     */
    public static function portalIgnoredWiringProvider(): iterable
    {
        yield 'CyclicProject' => [self::CYCLIC_PROJECT, '3', [], 0, 2];
        yield 'WeightedCycleProject' => [self::WEIGHTED_CYCLE_PROJECT, '3', ['Fixture\\WeightedCycle\\A\\A1'], 3, 0];
        yield 'Mixed' => [self::WIRING_PROJECT . '/Mixed', '4', [], 1, 1];
    }

    public function testPortalExplainsCompositionRootsWithoutCycles(): void
    {
        $cycles = $this->portalPanel($this->analyze(self::SIMPLE_PROJECT, '3', [
            '--format' => 'portal',
            '--composition-root' => ['Fixture\\App\\Infra\\UserRepository'],
        ])->getDisplay(), 'panel-cycles');

        self::assertStringContainsString('data-i18n="noCyclesFound"', $cycles);
        self::assertStringContainsString(self::HTML_WIRING_HELP, $cycles);
        self::assertStringNotContainsString('wiringIgnoredNotice', $cycles);
    }

    public function testHtmlPlacesWiringNoticeOutsideTheCyclePanel(): void
    {
        $html = $this->analyzeWiring('Only', ['--format' => 'html', '--ignore-wiring' => true])->getDisplay();

        self::assertSame(1, substr_count($html, 'id="wiring-notice"'));
        $wiringPanel = $this->between($html, '<div id="wiring-panel"', '<section id="cycle-panel"');
        self::assertStringContainsString('id="wiring-notice"', $wiringPanel);
        self::assertStringContainsString('data-i18n="wiringHelp"', $wiringPanel);
        self::assertStringNotContainsString('wiring-notice', $this->between($html, '<section id="cycle-panel"', '</section>'));
        self::assertSame(2, substr_count($html, '<script'));
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @param list<array{bool, array<string, int>}> $cycles [wiringOnly, 依存ごとの wiringCount]
     * @param JsonReport['wiring'] $wiring
     */
    #[DataProvider('htmlWiringProvider')]
    public function testHtmlEmbedsWiring(string $path, string $depth, array $options, array $cycles, array $wiring): void
    {
        $payload = $this->htmlPayload($this->analyze($path, $depth, ['--format' => 'html', ...$options])->getDisplay());

        $actual = [];
        foreach ($payload['cycles'] as $cycle) {
            $counts = [];
            foreach ($cycle['edges'] as $edge) {
                $counts[implode('>', $this->shortNames([$edge['from'], $edge['to']]))] = $edge['wiringCount'];
            }
            ksort($counts);
            $actual[] = [$cycle['wiringOnly'], $counts];
        }
        self::assertSame($cycles, $actual);
        self::assertSame($wiring, $payload['wiring']);
    }

    /**
     * @return iterable<string, array{string, string, array<string, bool|string|list<string>>, list<array{bool, array<string, int>}>, JsonReport['wiring']}>
     */
    public static function htmlWiringProvider(): iterable
    {
        $only = ['Fixture\\Wiring\\Only\\Billing\\BillingServiceProvider'];
        $mixed = ['Fixture\\Wiring\\Mixed\\Billing\\BillingServiceProvider'];
        $ignoring = ['--ignore-wiring' => true];
        $cyclicCycles = [
            [false, ['A>B' => 0, 'B>A' => 0]],
            [false, ['C>D' => 0, 'D>E' => 0, 'E>C' => 0]],
        ];
        $a1 = 'Fixture\\WeightedCycle\\A\\A1';
        $repository = 'Fixture\\App\\Infra\\UserRepository';

        yield 'Only' => [
            self::WIRING_PROJECT . '/Only',
            '4',
            [],
            [[true, ['Billing>Infra' => 1, 'Infra>Billing' => 0]]],
            self::wiringValues(false, [], 1, $only, 0),
        ];
        yield 'Only、除く' => [
            self::WIRING_PROJECT . '/Only',
            '4',
            $ignoring,
            [],
            self::wiringValues(true, [], 1, $only, 1),
        ];
        yield 'Mixed' => [
            self::WIRING_PROJECT . '/Mixed',
            '4',
            [],
            [[false, ['Billing>Infra' => 1, 'Infra>Billing' => 0]]],
            self::wiringValues(false, [], 1, $mixed, 0),
        ];
        yield 'Mixed、除く' => [
            self::WIRING_PROJECT . '/Mixed',
            '4',
            $ignoring,
            [[false, ['Billing>Infra' => 0, 'Infra>Billing' => 0]]],
            self::wiringValues(true, [], 1, $mixed, 1),
        ];
        yield 'CyclicProject' => [self::CYCLIC_PROJECT, '3', [], $cyclicCycles, self::wiringValues(false, [], 0, [], 0)];
        yield 'CyclicProject、除く' => [
            self::CYCLIC_PROJECT,
            '3',
            $ignoring,
            $cyclicCycles,
            self::wiringValues(true, [], 0, [], 0),
        ];
        yield 'WeightedCycleProject、A1 を除く' => [
            self::WEIGHTED_CYCLE_PROJECT,
            '3',
            [...$ignoring, '--composition-root' => [$a1]],
            [],
            self::wiringValues(true, [$a1], 1, [$a1], 3),
        ];
        yield 'SimpleProject、名指しだけ' => [
            self::SIMPLE_PROJECT,
            '3',
            ['--composition-root' => [$repository]],
            [],
            self::wiringValues(false, [$repository], 1, [$repository], 0),
        ];
    }

    /**
     * @param list<string> $compositionRoots
     * @param list<string> $classes
     * @return JsonReport['wiring']
     */
    private static function wiringValues(
        bool $ignored,
        array $compositionRoots,
        int $classCount,
        array $classes,
        int $ignoredClassDependencyCount,
    ): array {
        return [
            'ignored' => $ignored,
            'compositionRoots' => $compositionRoots,
            'classCount' => $classCount,
            'classes' => $classes,
            'ignoredClassDependencyCount' => $ignoredClassDependencyCount,
        ];
    }

    #[DataProvider('wiringMessageProvider')]
    public function testHtmlAndPortalHaveWiringMessagesInBothLanguages(string $key, string $en, string $ja): void
    {
        $portal = $this->render(['--format' => 'portal']);

        foreach ([$this->render(['--format' => 'html']), $this->removeBetween($portal, 'srcdoc="', '"')] as $document) {
            $dictionary = $this->between($document, "\n      const messages = {\n", "\n      };\n");
            $blocks = explode("\n        ja: {\n", $dictionary);

            self::assertCount(2, $blocks);
            self::assertStringContainsString(sprintf("\n          %s: '%s',\n", $key, $en), $blocks[0]);
            self::assertStringContainsString(sprintf("\n          %s: '%s',\n", $key, $ja), $blocks[1]);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function wiringMessageProvider(): iterable
    {
        yield 'edgeWiring' => ['edgeWiring', 'From wiring classes', 'DIコンテナへの登録を担うクラスから'];
        yield 'edgesOmittedWiring' => [
            'edgesOmittedWiring',
            'Class dependencies from wiring classes in the omitted edges',
            '省略した依存のうち、DIコンテナへの登録を担うクラスからのクラス依存',
        ];
        yield 'cycleWithoutWiringNone' => [
            'cycleWithoutWiringNone',
            'Without dependencies from wiring classes, no cycle remains among these components.',
            'DIコンテナへの登録を担うクラスからの依存を除くと、これらのコンポーネントの間に循環は残りません。',
        ];
        yield 'cycleWithoutWiringRemains' => [
            'cycleWithoutWiringRemains',
            'Without dependencies from wiring classes, a cycle remains among these components.',
            'DIコンテナへの登録を担うクラスからの依存を除いても、これらのコンポーネントの間に循環が残ります。',
        ];
        yield 'wiringIgnoredNotice' => [
            'wiringIgnoredNotice',
            'Cycle detection ignored class dependencies from wiring classes (--ignore-wiring). Ignored class dependencies',
            '循環の検出から、DIコンテナへの登録を担うクラスからの依存を除いています（--ignore-wiring）。除いたクラス依存',
        ];
        yield 'wiringHelp' => [
            'wiringHelp',
            'A wiring class registers implementations in a DI container. psap detects one by a known base class such as a Laravel ServiceProvider, or by --composition-root. This is a label, not a judgement of the dependency.',
            'DIコンテナへの登録を担うクラスとは、「このインターフェイスの中身はこのクラス」とDIコンテナに登録するクラスです。LaravelのServiceProviderなど既知の基底クラスの継承か、--composition-rootの指定で見分けます。ラベルであり、依存の良し悪しは示しません。',
        ];
    }

    private function portalPanel(string $portal, string $id): string
    {
        return $this->between($portal, 'id="' . $id . '"', '</section>');
    }

    private function portalWiringNotice(int $ignoredCount): string
    {
        return '<span data-i18n="wiringIgnoredNotice">Cycle detection ignored class dependencies from wiring classes (--ignore-wiring).'
            . ' Ignored class dependencies</span> ' . $ignoredCount . '</p>';
    }

    private function ignoredWiringNotice(int $ignoredCount): string
    {
        return sprintf(
            '循環の検出から、DIコンテナへの登録を担うクラスからの依存を除いています（--ignore-wiring）。除いたクラス依存: %d' . PHP_EOL,
            $ignoredCount,
        );
    }

    /**
     * WiringProject の下の $fixture を解析する。
     *
     * @param array<string, bool|string|list<string>> $options
     */
    private function analyzeWiring(
        string $fixture,
        array $options = [],
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): CommandTester {
        return $this->analyze(self::WIRING_PROJECT . '/' . $fixture, '4', $options, $verbosity);
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @return JsonReport
     */
    private function wiringReport(string $fixture, array $options = []): array
    {
        return $this->decodeJson($this->analyzeWiring($fixture, ['--format' => 'json', ...$options])->getDisplay());
    }

    /**
     * ExposedProject の下の $fixture を解析する。
     *
     * @param array<string, bool|string|list<string>> $options
     */
    private function analyzeExposed(string $fixture, array $options = []): CommandTester
    {
        return $this->analyze(self::EXPOSED_PROJECT . '/' . $fixture, '4', $options);
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @return array<string, value-of<JsonReport['components']>> コンポーネント名の最後の部分 => 値
     */
    private function exposedComponents(string $fixture, array $options = []): array
    {
        $decoded = $this->decodeJson($this->analyzeExposed($fixture, ['--format' => 'json', ...$options])->getDisplay());

        return array_combine($this->shortNames(array_column($decoded['components'], 'name')), $decoded['components']);
    }

    /**
     * JSON では 1.0 が 1 になるので、件数のほかは float にそろえる。
     *
     * @param value-of<JsonReport['components']> $component
     * @return array{int|null, float|null, float|null, string|null}
     */
    private function exposedValues(array $component): array
    {
        return [
            $component['exposedTypeCount'],
            $component['exposedAbstractness'] === null ? null : (float) $component['exposedAbstractness'],
            $component['exposedDistance'] === null ? null : (float) $component['exposedDistance'],
            $component['exposedZone'],
        ];
    }

    /**
     * @param value-of<JsonReport['components']> $component
     * @return array<string, bool|float|int|string|list<array{fqcn: string, kind: string}>|null>
     */
    private function withoutExposedValues(array $component): array
    {
        unset(
            $component['exposedTypeCount'],
            $component['exposedAbstractness'],
            $component['exposedDistance'],
            $component['exposedZone'],
        );

        return $component;
    }

    /**
     * 標準エラーを分けて解析する。
     *
     * @param array<string, bool|string|list<string>> $options
     */
    private function analyze(
        string $path,
        string $depth,
        array $options = [],
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): CommandTester {
        $tester = $this->commandTester();
        $tester->execute(
            ['paths' => [$path], '--depth' => $depth, ...$options],
            ['verbosity' => $verbosity, 'capture_stderr_separately' => true],
        );

        return $tester;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @return string 作ったベースラインファイルのパス
     */
    private function generateWiringBaseline(string $fixture, array $options = []): string
    {
        $baselinePath = $this->temporaryFile();
        $tester = $this->analyzeWiring($fixture, [...$options, '--generate-cycle-baseline' => $baselinePath]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        return $baselinePath;
    }

    private function temporaryFile(): string
    {
        $path = $this->temporaryBaselinePath();
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * 1つ目の循環の中の依存を、コンポーネント名の最後の部分で探す。
     *
     * @param JsonReport $decoded
     * @return array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool, wiringCount: int}
     */
    private function cycleEdge(array $decoded, string $from, string $to): array
    {
        self::assertNotEmpty($decoded['cycleGroups']);
        foreach ($decoded['cycleGroups'][0]['edges'] as $edge) {
            if ($this->shortNames([$edge['from'], $edge['to']]) === [$from, $to]) {
                return $edge;
            }
        }

        self::fail(sprintf('循環の中に依存 %s -> %s が見つかりませんでした', $from, $to));
    }

    /**
     * @param list<string> $components
     * @return list<string> コンポーネント名の最後の部分
     */
    private function shortNames(array $components): array
    {
        return array_map(
            static fn (string $component): string => substr((string) strrchr($component, '\\'), 1),
            $components,
        );
    }

    /**
     * $start から $end の前までを切り出す。
     */
    private function between(string $subject, string $start, string $end): string
    {
        $from = strpos($subject, $start);
        self::assertNotFalse($from, sprintf('Marker "%s" was not found.', $start));
        $to = strpos($subject, $end, $from);
        self::assertNotFalse($to, sprintf('Marker "%s" was not found.', $end));

        return substr($subject, $from, $to - $from);
    }

    /**
     * memory_limit を $startLimit にそろえてから解析する。
     *
     * @param array<string, string|list<string>> $options
     */
    private function analyzeFromMemoryLimit(string $startLimit, array $options, string $path = self::SIMPLE_PROJECT): CommandTester
    {
        // PHP 8.5 未満では false、8.5 以降の既定（制限なし）では '-1' になる。
        $maxLimit = ini_get('max_memory_limit');
        if ($maxLimit !== false && $maxLimit !== '-1') {
            self::markTestSkipped(sprintf(
                'max_memory_limit が %s に設定されているため、memory_limit の変化を確認できません。',
                $maxLimit,
            ));
        }

        self::assertNotFalse(ini_set('memory_limit', $startLimit));

        $tester = $this->commandTester();
        $tester->execute(['paths' => [$path], ...$options], ['capture_stderr_separately' => true]);

        return $tester;
    }

    /**
     * OutOfScopeProject を解析して標準出力の内容を返す。
     *
     * @param array<string, string> $options
     */
    private function render(array $options, int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
    {
        $tester = $this->commandTester();
        $exitCode = $tester->execute(
            ['paths' => [self::OUT_OF_SCOPE_PROJECT], ...$options],
            ['verbosity' => $verbosity],
        );
        self::assertSame(Command::SUCCESS, $exitCode);

        return $tester->getDisplay();
    }

    /**
     * @param JsonReport $decoded
     * @return array{name: string, ce: int|null, ca: int|null}
     */
    private function findComponent(array $decoded, string $name): array
    {
        foreach ($decoded['components'] as $component) {
            if ($component['name'] === $name) {
                return $component;
            }
        }

        self::fail(sprintf('コンポーネント %s が見つかりませんでした', $name));
    }

    private function commandTester(): CommandTester
    {
        $application = new Application('psap', 'test');
        $application->add(new AnalyzeCommand());
        $command = $application->find('analyze');

        return new CommandTester($command);
    }

    private function temporaryBaselinePath(): string
    {
        return sys_get_temp_dir() . '/psap-cycle-baseline-' . uniqid() . '.json';
    }

    private function removeBetween(string $subject, string $startNeedle, string $endNeedle): string
    {
        $start = strpos($subject, $startNeedle);
        self::assertNotFalse($start, sprintf('Marker "%s" was not found.', $startNeedle));
        $endMarker = strpos($subject, $endNeedle, $start + strlen($startNeedle));
        self::assertNotFalse($endMarker);

        return substr($subject, 0, $start) . substr($subject, $endMarker + strlen($endNeedle));
    }

    /**
     * html レポートに埋め込まれた JSON payload を取り出す。
     *
     * @return array{outOfScopeDependencies: JsonReport['outOfScopeDependencies'], cycles: list<CycleGroup>, wiring: JsonReport['wiring']}
     */
    private function htmlPayload(string $output): array
    {
        $matched = preg_match(
            '/<script id="psap-data" type="application\/json">(.*?)<\/script>/s',
            $output,
            $matches,
        );
        if ($matched !== 1) {
            self::fail('html レポートの埋め込み JSON payload が見つかりませんでした。');
        }

        /** @var array{outOfScopeDependencies: JsonReport['outOfScopeDependencies'], cycles: list<CycleGroup>, wiring: JsonReport['wiring']} $payload */
        $payload = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);

        return $payload;
    }

    /**
     * クライアントJSの i18n 辞書から en / ja のキー一覧を取り出す。
     *
     * 辞書は `const messages = { en: { ... }, ja: { ... } };` の形で、
     * 言語は8スペース、キーは10スペースのインデントで並ぶ。
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function translationKeys(string $document): array
    {
        $matched = preg_match('/\n      const messages = \{\n(.*?)\n      \};\n/s', $document, $matches);
        if ($matched !== 1) {
            self::fail('i18n 辞書が見つかりませんでした。');
        }

        $blocks = preg_split('/\n        ja: \{\n/', $matches[1]);
        self::assertIsArray($blocks);
        self::assertCount(2, $blocks, 'en / ja の辞書に分割できませんでした。');

        return [$this->messageKeys($blocks[0]), $this->messageKeys($blocks[1])];
    }

    /** @return list<string> */
    private function messageKeys(string $block): array
    {
        preg_match_all('/^ {10}(\w+):/m', $block, $matches);

        return $matches[1];
    }

    /** @return JsonReport */
    private function decodeJson(string $json): array
    {
        /** @var JsonReport $decoded */
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
