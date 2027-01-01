<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\AnalysisCoverage;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\TypeKind;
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
use Psap\Report\HtmlReporter;
use Psap\Report\ReportData;

/**
 * @phpstan-type HtmlComponent array{
 *     name: string,
 *     classCount: int,
 *     metricsEvaluable: bool,
 *     ca: int|null,
 *     ce: int|null,
 *     instability: float|null,
 *     abstractness: float,
 *     distance: float|null,
 *     zone: string|null,
 *     exposedTypeCount: int|null,
 *     exposedAbstractness: float|int|null,
 *     exposedDistance: float|int|null,
 *     exposedZone: string|null,
 *     classes: list<array{fqcn: string, kind: string}>
 * }
 * @phpstan-type HtmlCycle array{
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
 *         }>
 *     }>,
 *     edges: list<array{from: string, to: string, classDependencyCount: int, reverseCount: int, inRepresentativePath: bool, wiringCount: int}>,
 *     wiringOnly: bool
 * }
 * @phpstan-type HtmlOutOfScope array{
 *     dependencyCount: int,
 *     groupCount: int,
 *     groups: list<array{namespace: string, dependencyCount: int, sourceCount: int, targets: list<string>}>,
 *     components: list<array{
 *         name: string,
 *         dependencyCount: int,
 *         groupCount: int,
 *         groups: list<array{
 *             namespace: string,
 *             dependencyCount: int,
 *             sourceCount: int,
 *             targets: list<string>,
 *             sources: list<string>,
 *             evidence: list<array{sourceFqcn: string, targetFqcn: string, kind: string, file: string, line: int}>
 *         }>
 *     }>
 * }
 * @phpstan-type HtmlPayload array{
 *     summary: array{componentCount: int, meanDistance: float|null, cycleGroupCount: int},
 *     fileCoverage: array{discovered: int, selected: int, analyzed: int, excluded: int, skipped: int, analysisCoverage: float|int|null}|null,
 *     warnings: list<string>,
 *     diagnostics: list<array{code: string, severity: string, file: string|null, line: int|null, context: array<string, bool|float|int|string|null>, actions: list<string>}>,
 *     components: list<HtmlComponent>,
 *     outOfScopeDependencies: HtmlOutOfScope,
 *     cycles: list<HtmlCycle>,
 *     wiring: array{
 *         ignored: bool,
 *         compositionRoots: list<string>,
 *         classCount: int,
 *         classes: list<string>,
 *         ignoredClassDependencyCount: int
 *     }
 * }
 */
final class HtmlReporterTest extends TestCase
{
    public function testRendersSelfContainedInteractiveDocument(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new HtmlReporter())->render($data);

        self::assertStringStartsWith('<!doctype html>', $output);
        self::assertStringContainsString('<title>psap — Interactive I/A report</title>', $output);
        self::assertStringContainsString('<h1 data-i18n="headline">Instability / Abstractness Analysis</h1>', $output);
        self::assertStringNotContainsString('Instability meets abstraction.', $output);
        self::assertStringContainsString('id="ia-chart"', $output);
        self::assertStringContainsString('aria-label="SAP instability and abstractness graph"', $output);
        self::assertStringContainsString('aria-describedby="chart-description"', $output);
        self::assertStringNotContainsString('<title id="chart-title"', $output);
        self::assertStringContainsString('id="tooltip"', $output);
        self::assertStringContainsString('id="inspector"', $output);
        self::assertStringContainsString('id="cycle-panel"', $output);
        self::assertStringContainsString('id="coverage-panel"', $output);
        self::assertStringContainsString('id="warning-panel"', $output);
        self::assertStringContainsString('id="summary-cycles"', $output);
        self::assertStringContainsString('id="out-of-scope-panel"', $output);
        // セクション順序: コンポーネント一覧 → 解析対象外依存 → Cycles
        // （チャートとコンポーネント表はどちらも絞り込みに連動するため隣接させ、
        //   常に全体を出す解析対象外依存はその下に置く）
        $tablePosition = strpos($output, '<section class="table-panel"');
        $outOfScopePosition = strpos($output, '<section id="out-of-scope-panel"');
        $cyclePosition = strpos($output, '<section id="cycle-panel"');
        self::assertNotFalse($tablePosition);
        self::assertNotFalse($outOfScopePosition);
        self::assertNotFalse($cyclePosition);
        self::assertGreaterThan($tablePosition, $outOfScopePosition);
        self::assertGreaterThan($outOfScopePosition, $cyclePosition);
        self::assertStringNotContainsString('details.open = index === 0', $output);
        self::assertStringContainsString('<html lang="en">', $output);
        self::assertStringContainsString('<select id="language">', $output);
        self::assertStringContainsString('<option value="ja">日本語</option>', $output);
        self::assertStringContainsString("let locale = 'en'", $output);
        self::assertStringContainsString("language.addEventListener('change'", $output);
        self::assertStringNotContainsString('psap / アーキテクチャ検査ボード', $output);
        self::assertStringNotContainsString('不安定度と抽象度の交点。', $output);
        self::assertStringContainsString("containedClasses: '含まれるクラス'", $output);
        self::assertStringContainsString("cycleHeading: '循環依存が検出されました'", $output);
        self::assertStringContainsString("analysisCoverage: '解析カバレッジ'", $output);
        self::assertStringContainsString("analysisDiagnostics: '解析上の注意'", $output);
        self::assertStringContainsString("diagnosticAction: '推奨する次の対応'", $output);
        self::assertStringContainsString("noMatches: '絞り込みに一致するコンポーネントがありません。", $output);
        self::assertStringContainsString("metricIName: 'Instability (I)'", $output);
        self::assertStringContainsString("metricIHelp: 'Ce / (Ca + Ce).", $output);
        self::assertStringContainsString("metricCaName: '求心性結合度 (Ca)'", $output);
        self::assertStringContainsString("metricDHelp: '|A + I - 1|。", $output);
        self::assertStringContainsString("tooltip.setAttribute('role', 'tooltip')", $output);
        self::assertStringContainsString("wrapper.setAttribute('aria-describedby', tooltipId)", $output);
        self::assertStringContainsString('wrapper.tabIndex = 0', $output);
        self::assertStringContainsString('.metric-grid > div:hover .metric-definition', $output);
        self::assertStringNotContainsString('className = \'metric-help\'', $output);
        self::assertStringNotContainsString('cursor: help', $output);
        self::assertStringContainsString('this HTML report draws the radius-based boundaries used by psap', $output);
        self::assertStringContainsString('Point metrics and coordinates come from the same analysis.', $output);
        self::assertStringContainsString('tabindex: \'0\'', $output);
        self::assertStringContainsString("element.addEventListener('focus', show)", $output);
        self::assertStringContainsString("element.addEventListener('click'", $output);
        self::assertStringNotContainsString('src="https://', $output);
        self::assertStringNotContainsString('href="https://', $output);
        self::assertStringNotContainsString('fetch(', $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsAndRendersAnalysisCoverage(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $coverage = new AnalysisCoverage(10715, 8205, 8204, 2510, 1);
        $data = new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            analysisCoverage: $coverage,
        );

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame([
            'discovered' => 10715,
            'selected' => 8205,
            'analyzed' => 8204,
            'excluded' => 2510,
            'skipped' => 1,
            'analysisCoverage' => 0.9999,
        ], $payload['fileCoverage']);
        self::assertStringContainsString('coveragePanel.hidden = coverage === null', $output);
        self::assertStringContainsString("coveragePanel.classList.toggle('has-skips'", $output);
        self::assertStringContainsString('Number(coverage[key]).toLocaleString(locale)', $output);
        self::assertStringContainsString("coverageMeterLabel: '解析カバレッジ: {ratio}'", $output);
        self::assertStringContainsString('動的参照や設定ファイルだけに書かれた依存は含まれません', $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsAndRendersAnalysisWarnings(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $warning = 'UTF-8として解釈できないためスキップしました: /project/Latin1.php:18';
        $data = new ReportData($metrics, MetricsSummary::from($metrics), [$warning]);

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame([$warning], $payload['warnings']);
        self::assertSame([], $payload['diagnostics']);
        self::assertStringContainsString('id="warning-count"', $output);
        self::assertStringContainsString('id="diagnostic-list"', $output);
        self::assertStringContainsString('id="warning-list"', $output);
        self::assertStringContainsString('function renderDiagnostics()', $output);
        self::assertStringContainsString('warningPanel.hidden = diagnostics.length === 0 && warnings.length === 0', $output);
        self::assertStringContainsString("warnings.forEach((warning) => appendTextElement(warningList, 'li', warning))", $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsLanguageNeutralDiagnosticsAndRendersAuditRows(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $diagnostic = new Diagnostic(
            code: DiagnosticCode::SourceInvalidUtf8,
            severity: DiagnosticSeverity::Warning,
            file: 'Component/Cache/ValueWrapper.php',
            line: 19,
            context: ['encoding' => 'ISO-8859-1'],
            actions: [DiagnosticAction::ConvertToUtf8, DiagnosticAction::ExcludeFile],
        );
        $data = new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            diagnostics: [$diagnostic],
        );

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame([[
            'code' => 'source.invalid_utf8',
            'severity' => 'warning',
            'file' => 'Component/Cache/ValueWrapper.php',
            'line' => 19,
            'context' => ['encoding' => 'ISO-8859-1'],
            'actions' => ['convert_to_utf8', 'exclude_file'],
        ]], $payload['diagnostics']);
        self::assertStringContainsString("'source.invalid_utf8': 'diagnosticSourceInvalidUtf8'", $output);
        self::assertStringContainsString("diagnosticSourceInvalidUtf8: 'UTF-8として解釈できないためスキップしました。'", $output);
        self::assertStringContainsString("actionConvertToUtf8: 'ファイルをUTF-8へ変換してください。'", $output);
        self::assertStringContainsString('const location = diagnostic.line === null ? diagnostic.file : `${diagnostic.file}:${diagnostic.line}`', $output);
        self::assertStringContainsString("messageKey ? t(messageKey, diagnostic.context || {}) : t('diagnosticUnknown'", $output);
        self::assertStringContainsString('.diagnostic-item {', $output);
        self::assertStringNotContainsString('cursor: help', $output);
    }

    /**
     * @throws JsonException
     */
    public function testProvidesSafeDisplayMappingsForEveryDiagnosticCodeAndAction(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $output = (new HtmlReporter())->render(new ReportData($metrics, MetricsSummary::from($metrics), []));

        foreach (DiagnosticCode::cases() as $code) {
            self::assertStringContainsString("'{$code->value}': 'diagnostic", $output);
        }
        foreach (DiagnosticAction::cases() as $action) {
            self::assertStringContainsString("{$action->value}: 'action", $output);
        }

        self::assertStringContainsString("diagnosticUnknown: 'The analyzer reported an unrecognized diagnostic: {code}.'", $output);
        self::assertStringContainsString("const display = typeof value === 'string' ? value : JSON.stringify(value)", $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsAndRendersCycleDetailsWithClassEvidence(): void
    {
        $metrics = [
            $this->metrics('App\\Domain', 0.5, 0.0, 0.5),
            $this->metrics('App\\Infra', 0.5, 0.0, 0.5),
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
                            'file' => 'src/Domain/Order.php',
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
        $data = new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            [['App\\Domain', 'App\\Infra']],
            $graph,
        );

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame(1, $payload['summary']['cycleGroupCount']);
        self::assertSame(['App\\Domain', 'App\\Infra'], $payload['cycles'][0]['components']);
        self::assertSame(
            ['App\\Domain', 'App\\Infra', 'App\\Domain'],
            $payload['cycles'][0]['representativePath'],
        );
        self::assertSame(
            [[
                'kind' => 'parameter_type',
                'file' => 'src/Domain/Order.php',
                'line' => 12,
            ]],
            $payload['cycles'][0]['dependencies'][0]['classDependencies'][0]['evidence'],
        );
        self::assertStringContainsString('function renderCycles()', $output);
        self::assertStringContainsString('function focusCycle(index)', $output);
        self::assertStringContainsString("componentInCycle: 'Part of 1 cycle group'", $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsFullOutOfScopeDependenciesAndRendersTheirSection(): void
    {
        $metrics = [$this->metrics('App\\Http', 0.9, 0.0, 0.1)];
        $data = new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            outOfScopeDependencies: $this->outOfScopeReport(),
        );

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);
        $outOfScope = $payload['outOfScopeDependencies'];

        // payload は JSON レポートと同形（値オブジェクトの jsonSerialize() を共有）
        self::assertSame(2, $outOfScope['dependencyCount']);
        self::assertSame(1, $outOfScope['groupCount']);
        self::assertSame([
            'namespace' => 'Vendor\\Support\\Facades',
            'dependencyCount' => 2,
            'sourceCount' => 1,
            'targets' => ['Vendor\\Support\\Facades\\Cache', 'Vendor\\Support\\Facades\\DB'],
        ], $outOfScope['groups'][0]);
        // 全コンポーネント・全証拠を渡し、上位10件表示や展開はクライアント側で出し分ける
        self::assertSame('App\\Http', $outOfScope['components'][0]['name']);
        self::assertSame([[
            'sourceFqcn' => 'App\\Http\\Controller',
            'targetFqcn' => 'Vendor\\Support\\Facades\\DB',
            'kind' => 'static_call',
            'file' => 'Http/Controller.php',
            'line' => 12,
        ], [
            'sourceFqcn' => 'App\\Http\\Controller',
            'targetFqcn' => 'Vendor\\Support\\Facades\\Cache',
            'kind' => 'class_constant',
            'file' => 'Http/Controller.php',
            'line' => 30,
        ]], $outOfScope['components'][0]['groups'][0]['evidence']);

        // セクションと描画関数
        self::assertStringContainsString('id="out-of-scope-summary"', $output);
        self::assertStringContainsString('id="out-of-scope-groups"', $output);
        self::assertStringContainsString('id="out-of-scope-components"', $output);
        self::assertStringContainsString('function renderOutOfScope()', $output);
        self::assertStringContainsString('function renderOutOfScopeGroups(groups)', $output);
        self::assertStringContainsString('function renderOutOfScopeComponents(components)', $output);
        // 初期表示は上位10件、残りは「すべて表示」で展開する
        self::assertStringContainsString('const OUT_OF_SCOPE_PREVIEW_LIMIT = 10', $output);
        self::assertStringContainsString('outOfScopeExpanded ? groups : groups.slice(0, OUT_OF_SCOPE_PREVIEW_LIMIT)', $output);
        self::assertStringContainsString("toggle.setAttribute('aria-expanded'", $output);
        // 言語切替でも再描画される
        self::assertMatchesRegularExpression(
            '/function applyLanguage\(\).*?renderOutOfScope\(\);.*?\n      \}/s',
            $output,
        );
        // en / ja 双方の文言
        self::assertStringContainsString("outOfScopeHeading: 'Dependencies outside analysis scope'", $output);
        self::assertStringContainsString("outOfScopeHeading: '解析対象外依存'", $output);
        self::assertStringContainsString("outOfScopeEvidence: '{source} → {target} · {kind} at {file}:{line}'", $output);
        self::assertStringContainsString('これらの参照はCa、Ce、I、A、Dに算入されません。PHP組み込みの型は集計から除外しています。', $output);
    }

    /**
     * @throws JsonException
     */
    public function testKeepsOutOfScopeSectionVisibleWhenNothingIsOutOfScope(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame([
            'dependencyCount' => 0,
            'groupCount' => 0,
            'groups' => [],
            'components' => [],
        ], $payload['outOfScopeDependencies']);
        // 0件でもセクションは残す（cycle-panel のように hidden にしない）
        self::assertStringNotContainsString('outOfScopePanel.hidden', $output);
        self::assertStringContainsString('<section id="out-of-scope-panel" class="out-of-scope-panel"', $output);
        self::assertStringNotContainsString('<section id="out-of-scope-panel" class="out-of-scope-panel" hidden', $output);
        self::assertStringContainsString("outOfScopePanel.classList.toggle('is-empty', empty)", $output);
        self::assertStringContainsString("outOfScopeNone: 'None (0)'", $output);
        self::assertStringContainsString("outOfScopeNone: '該当なし (0)'", $output);
    }

    public function testSupportsEmbeddedModeInsideAnotherPage(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new HtmlReporter())->render($data);

        // iframe 内では body.embedded を立て、見出しブロックと言語セレクターを隠す（統計タイルは残す）
        self::assertStringContainsString('if (window.self !== window.top)', $output);
        self::assertStringContainsString("document.body.classList.add('embedded')", $output);
        self::assertStringContainsString('body.embedded .masthead > div:first-child', $output);
        self::assertStringContainsString('body.embedded .language-field { display: none; }', $output);
        // ホスト（ポータル）からの postMessage で言語に追従する（未知の locale は無視）
        self::assertStringContainsString("data.type === 'psap:set-locale'", $output);
        self::assertStringContainsString('Object.hasOwn(messages, data.locale)', $output);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsComponentMetricsAndContainedClasses(): void
    {
        $classInfo = new ClassInfo('App\\Domain\\Order', TypeKind::ConcreteClass, '/private/project/Order.php', []);
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05, ca: 8, ce: 2, classInfos: [$classInfo])];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $payload = $this->payload((new HtmlReporter())->render($data));
        $component = $payload['components'][0];

        self::assertSame('App\\Domain', $component['name']);
        self::assertSame(8, $component['ca']);
        self::assertSame(2, $component['ce']);
        self::assertSame(0.2, $component['instability']);
        self::assertSame(0.75, $component['abstractness']);
        self::assertSame(0.05, $component['distance']);
        self::assertSame([['fqcn' => 'App\\Domain\\Order', 'kind' => 'concrete']], $component['classes']);
        self::assertArrayNotHasKey('filePath', $component['classes'][0]);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsExposedAbstractnessBetweenZoneAndClasses(): void
    {
        $metrics = [
            $this->metrics(
                'App\\Pain',
                0.0,
                0.5,
                0.5,
                ca: 2,
                exposedTypeCount: 3,
                exposedAbstractness: 1 / 3,
                exposedDistance: 2 / 3,
                exposedZone: Zone::Pain,
            ),
            $this->metrics(
                'App\\Useless',
                0.9,
                0.0,
                0.1,
                ca: 1,
                ce: 9,
                exposedTypeCount: 1,
                exposedAbstractness: 1.0,
                exposedDistance: 0.9,
                exposedZone: Zone::Useless,
            ),
            $this->metrics(
                'App\\NoZone',
                0.0,
                0.0,
                1.0,
                ca: 1,
                exposedTypeCount: 1,
                exposedAbstractness: 1.0,
                exposedDistance: 0.0,
                exposedZone: Zone::None,
            ),
            $this->metrics('App\\Unreferenced', 1.0, 0.0, 0.0, ce: 1),
            $this->metrics('App\\Single', 0.0, 0.25, 0.75, evaluable: false),
        ];

        $payload = $this->payload((new HtmlReporter())->render(new ReportData($metrics, MetricsSummary::from($metrics), [])));

        self::assertSame([
            'name', 'classCount', 'metricsEvaluable', 'ca', 'ce', 'instability', 'abstractness', 'distance', 'zone',
            'exposedTypeCount', 'exposedAbstractness', 'exposedDistance', 'exposedZone', 'classes',
        ], array_keys($payload['components'][0]));
        self::assertEquals([
            [3, 0.3333, 0.6667, 'pain'],
            [1, 1.0, 0.9, 'useless'],
            [1, 1.0, 0.0, null],
            [0, null, null, null],
            [null, null, null, null],
        ], array_map(static fn (array $component): array => [
            $component['exposedTypeCount'],
            $component['exposedAbstractness'],
            $component['exposedDistance'],
            $component['exposedZone'],
        ], $payload['components']));
        // assertEquals は 0 と null を区別しないので、件数だけは型まで確かめる
        self::assertSame([3, 1, 1, 0, null], array_column($payload['components'], 'exposedTypeCount'));
        self::assertNull($payload['components'][3]['exposedAbstractness']);
        self::assertNull($payload['components'][3]['exposedDistance']);
        self::assertNotNull($payload['components'][2]['exposedDistance']);
    }

    #[DataProvider('exposedMessageProvider')]
    public function testHasExposedAbstractnessMessagesInBothLanguages(string $key, string $en, string $ja): void
    {
        $output = (new HtmlReporter())->render(new ReportData([], MetricsSummary::from([]), []));
        $start = strpos($output, "\n      const messages = {\n");
        self::assertNotFalse($start);
        $end = strpos($output, "\n      };\n", $start);
        self::assertNotFalse($end);
        $blocks = explode("\n        ja: {\n", substr($output, $start, $end - $start));
        self::assertCount(2, $blocks);

        self::assertStringContainsString(sprintf("\n          %s: '%s',\n", $key, $en), $blocks[0]);
        self::assertStringContainsString(sprintf("\n          %s: '%s',\n", $key, $ja), $blocks[1]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function exposedMessageProvider(): iterable
    {
        $messages = [
            ['exposedTypes', 'Exposed types', '見える型'],
            ['exposedA', 'Exposed A', '見える型のA'],
            ['exposedD', 'Exposed D', '見える型のD'],
            ['metricExposedTypesName', 'Exposed types', '利用元から見える型'],
            [
                'metricExposedTypesHelp',
                'Types referenced from other components / all types in this component.',
                'ほかのコンポーネントから参照されている型の数 / このコンポーネントの総型数です。',
            ],
            ['metricExposedAName', 'Exposed abstractness', '利用元から見える抽象度'],
            [
                'metricExposedAHelp',
                'Interfaces, abstract classes and enums / exposed types. This value is separate from abstractness (A).'
                    . ' N/A when no type is referenced from other components.',
                '利用元から見える型のうち、インターフェース、抽象クラス、enumの割合です。抽象度 (A) とは別の値です。'
                    . 'ほかのコンポーネントから参照されている型がなければN/Aです。',
            ],
            ['metricExposedDName', 'Distance by exposed abstractness', '利用元から見える抽象度での主系列からの距離'],
            [
                'metricExposedDHelp',
                '|Exposed A + I - 1|. Exposed A is separate from abstractness (A).'
                    . ' N/A when no type is referenced from other components.',
                '|利用元から見える抽象度 + I - 1|。利用元から見える抽象度は、抽象度 (A) とは別の値です。'
                    . 'ほかのコンポーネントから参照されている型がなければN/Aです。',
            ],
            ['exposedZone', 'Zone by exposed types: {zone}', '利用元から見える型での判定: {zone}'],
            [
                'exposedWiringIgnored',
                'References from wiring classes are not counted (--ignore-wiring).',
                'DIコンテナへの登録を担うクラスからの参照は数えていません（--ignore-wiring）。',
            ],
        ];
        foreach ($messages as $message) {
            yield $message[0] => $message;
        }
    }

    /**
     * @throws JsonException
     */
    public function testKeepsOverlappingAndBoundaryPointsWithoutClamping(): void
    {
        $metrics = [
            $this->metrics('App\\One', 0.0, 1.0, 0.0),
            $this->metrics('App\\Two', 0.0, 1.0, 0.0),
        ];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $payload = $this->payload((new HtmlReporter())->render($data));

        self::assertCount(2, $payload['components']);
        self::assertEquals(0.0, $payload['components'][0]['instability']);
        self::assertEquals(1.0, $payload['components'][0]['abstractness']);
        self::assertEquals(0.0, $payload['components'][1]['instability']);
        self::assertStringContainsString('groupAtSameCoordinate', (new HtmlReporter())->render($data));
    }

    /**
     * @throws JsonException
     */
    public function testKeepsUnevaluableComponentInPayloadButDoesNotPlotIt(): void
    {
        $metrics = [$this->metrics('App', 0.0, 0.25, 0.75, evaluable: false)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new HtmlReporter())->render($data);
        $component = $this->payload($output)['components'][0];

        self::assertFalse($component['metricsEvaluable']);
        self::assertNull($component['instability']);
        self::assertNull($component['distance']);
        self::assertStringContainsString('component.metricsEvaluable', $output);
    }

    /**
     * @throws JsonException
     */
    public function testEscapesScriptBreakingPayloadAndRecoversOriginalValue(): void
    {
        $attack = '</script><script>alert("psap")</script>&\'';
        $classInfo = new ClassInfo($attack, TypeKind::ConcreteClass, '/dummy.php', []);
        $metrics = [$this->metrics($attack, 0.2, 0.75, 0.05, classInfos: [$classInfo])];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new HtmlReporter())->render($data);
        $payload = $this->payload($output);

        self::assertSame(2, substr_count($output, '<script'));
        self::assertStringNotContainsString($attack, $output);
        self::assertSame($attack, $payload['components'][0]['name']);
        self::assertSame($attack, $payload['components'][0]['classes'][0]['fqcn']);
    }

    /**
     * @return HtmlPayload
     * @throws JsonException
     */
    private function payload(string $output): array
    {
        $matched = preg_match(
            '/<script id="psap-data" type="application\/json">(.*?)<\/script>/s',
            $output,
            $matches,
        );
        if ($matched !== 1) {
            self::fail('Embedded psap JSON payload was not found.');
        }

        /** @var HtmlPayload $payload */
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    /** 1コンポーネントが facade 2クラスを参照している最小の解析対象外依存。 */
    private function outOfScopeReport(): OutOfScopeDependencyReport
    {
        $group = new OutOfScopeDependencyGroup(
            'Vendor\\Support\\Facades',
            ['Vendor\\Support\\Facades\\Cache', 'Vendor\\Support\\Facades\\DB'],
            ['App\\Http\\Controller'],
            [
                new OutOfScopeDependencyEvidence(
                    'App\\Http\\Controller',
                    'Vendor\\Support\\Facades\\DB',
                    DependencyKind::StaticCall,
                    'Http/Controller.php',
                    12,
                ),
                new OutOfScopeDependencyEvidence(
                    'App\\Http\\Controller',
                    'Vendor\\Support\\Facades\\Cache',
                    DependencyKind::ClassConstant,
                    'Http/Controller.php',
                    30,
                ),
            ],
        );

        return new OutOfScopeDependencyReport(
            groups: [$group],
            components: [new OutOfScopeDependencyComponent('App\\Http', [$group])],
        );
    }

    /**
     * @param list<ClassInfo> $classInfos
     */
    private function metrics(
        string $name,
        float $instability,
        float $abstractness,
        float $distance,
        int $ca = 0,
        int $ce = 0,
        array $classInfos = [],
        bool $evaluable = true,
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
            zone: Zone::determine($instability, $abstractness),
            dependencyMetricsEvaluable: $evaluable,
            exposedTypeCount: $exposedTypeCount,
            exposedAbstractness: $exposedAbstractness,
            exposedDistance: $exposedDistance,
            exposedZone: $exposedZone,
        );
    }
}
