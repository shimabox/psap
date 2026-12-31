<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use JsonException;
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
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\MetricsSummary;
use Psap\Metrics\Zone;
use Psap\Report\HtmlReporter;
use Psap\Report\PortalReporter;
use Psap\Report\ReportData;

/**
 * @phpstan-type PortalPayload array{
 *     summary: array{componentCount: int, plottedCount: int, meanDistance: float|null, cycleGroupCount: int},
 *     flowchart: array{edgeCount: int, maxEdges: int, renderable: bool}
 * }
 */
final class PortalReporterTest extends TestCase
{
    private const string WORST_DISTANCE_HEADING_AND_NOTE =
        '<h3 class="panel-title" data-i18n="worstDistanceHeading">Highest distance from the main sequence</h3>'
        . '<p class="scope-note" data-i18n="worstDistanceNote">'
        . 'D is a position relative to the main sequence, not a score.</p>';

    public function testRendersSelfContainedPortalDocument(): void
    {
        $data = $this->simpleData();

        $output = (new PortalReporter())->render($data);

        self::assertStringStartsWith('<!doctype html>', $output);
        self::assertStringContainsString('<title>psap — SAP Analysis Report</title>', $output);
        self::assertStringContainsString('<h1 data-i18n="headline">SAP Analysis Report</h1>', $output);
        // タイトル・見出しの固有名は翻訳しない（ja 辞書でも英語のまま）
        self::assertStringContainsString("documentTitle: 'psap — SAP Analysis Report'", $output);
        self::assertSame(2, substr_count($output, "headline: 'SAP Analysis Report'"));
        self::assertStringContainsString('Content-Security-Policy', $output);
        // タブ / 各セクションが揃っている
        self::assertStringContainsString('id="panel-overview"', $output);
        self::assertStringContainsString('id="panel-interactive"', $output);
        self::assertStringContainsString('id="panel-diagrams"', $output);
        self::assertStringContainsString('id="panel-cycles"', $output);
        self::assertStringContainsString('id="panel-sources"', $output);
        // 日本語切替の辞書が同梱されている
        self::assertStringContainsString('<option value="ja">日本語</option>', $output);
        self::assertStringContainsString("tabDiagrams: '図'", $output);
        // mermaid 本体がインラインされ、strict で初期化される
        self::assertStringContainsString('globalThis["mermaid"]', $output);
        self::assertStringContainsString("securityLevel: 'strict'", $output);
        // ライセンス: バージョン表記に加え、MIT ライセンス全文を埋め込む
        // （単一ファイルで共有されるため、パス案内では MIT の要件を満たせない）
        self::assertStringContainsString('Bundled Mermaid v11.16.0 is distributed under the MIT License', $output);
        self::assertStringNotContainsString('Full license text: resources/js/mermaid.LICENSE', $output);
        $license = (string) file_get_contents(__DIR__ . '/../../../resources/js/mermaid.LICENSE');
        self::assertStringContainsString(rtrim($license, "\n"), $output);
        self::assertStringContainsString('Copyright (c) 2014 - 2022 Knut Sveidqvist', $output);
        self::assertStringContainsString('The above copyright notice and this permission notice shall be included in all', $output);
        self::assertStringContainsString('THE SOFTWARE IS PROVIDED "AS IS"', $output);
    }

    public function testCopyReportsSuccessOnlyWhenClipboardActuallyWorks(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // フォールバック時は選択後に execCommand を試し、成功した場合だけ成功表示する
        self::assertStringContainsString('copied = selectAndCopy(button.dataset.copy)', $output);
        self::assertStringContainsString("document.execCommand('copy') === true", $output);
        self::assertStringContainsString("button.textContent = copied ? t('copied') : t('copyManual')", $output);
        // 復帰ラベルは復帰時点の locale で解決する（言語切替中に旧言語で固定しない）
        self::assertStringContainsString("setTimeout(() => { button.textContent = t('copy'); }", $output);
        // コピーできなかった場合の i18n 文言が両言語にある
        self::assertStringContainsString("copyManual: 'Selected — press Ctrl/Cmd+C'", $output);
        self::assertStringContainsString("copyManual: '選択しました。Ctrl/Cmd+C でコピー'", $output);
    }

    public function testDiagramFallbackRemembersMessageKeyForRetranslation(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // フォールバック要素はメッセージキーを data-fallback-key に記録する
        self::assertStringContainsString('notice.dataset.fallbackKey = key', $output);
        self::assertStringContainsString("setFallback(container, 'diagramError')", $output);
        self::assertStringContainsString("setFallback(flowchartContainer, 'flowchartSkipped'", $output);
        // applyLanguage は quadrant / flowchart 両方の fallback をキーに応じて再翻訳する
        self::assertStringContainsString('.fallback[data-fallback-key]', $output);
        self::assertStringContainsString('t(element.dataset.fallbackKey, fallbackParams(element))', $output);
    }

    public function testDiagramsProvideZoomAndPanControls(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // 描画成功時のみズーム/パンを有効化する（フォールバックには適用しない）
        self::assertStringContainsString('initZoomPan(container)', $output);
        self::assertStringContainsString('function initZoomPan(container)', $output);
        // +/-/Reset ボタンと操作系
        self::assertStringContainsString("controls.className = 'zoom-controls'", $output);
        self::assertStringContainsString('.zoom-controls {', $output);
        self::assertStringContainsString('.zoom-btn {', $output);
        self::assertStringContainsString("zoomButton('+', 'zoomIn'", $output);
        self::assertStringContainsString("zoomButton('−', 'zoomOut'", $output);
        self::assertStringContainsString("zoomButton(t('zoomReset'), 'zoomReset', reset, 'zoomResetTitle')", $output);
        // 全画面トグル（狭い帯状のコンテナでも大画面で確認できる）
        self::assertStringContainsString("zoomButton('⛶', 'zoomFullscreen'", $output);
        self::assertStringContainsString('.diagram.zoomable:fullscreen', $output);
        self::assertStringContainsString("zoomFullscreen: 'Toggle fullscreen'", $output);
        self::assertStringContainsString("zoomFullscreen: '全画面表示を切り替え'", $output);
        // WebKit接頭辞環境でも要求・終了・検出・CSSを一貫させる
        self::assertStringContainsString('container.requestFullscreen ?? container.webkitRequestFullscreen', $output);
        self::assertStringContainsString('document.fullscreenElement ?? document.webkitFullscreenElement', $output);
        self::assertStringContainsString('document.exitFullscreen ?? document.webkitExitFullscreen', $output);
        self::assertStringContainsString('.diagram.zoomable:-webkit-full-screen', $output);
        // Fullscreen API 非対応環境（iPhone Safari 等）でもボタンは常時表示し、CSS の
        // position: fixed による疑似フルスクリーンへフォールバックする（同時に1つだけアクティブ、Escで閉じる）
        self::assertStringContainsString("zoomButton('⛶', 'zoomFullscreen', toggleFullscreen)", $output);
        self::assertStringContainsString('.diagram.zoomable.fullscreen-fallback', $output);
        self::assertStringContainsString('body.fullscreen-fallback-open { overflow: hidden; }', $output);
        self::assertStringContainsString('let activeFullscreenFallback = null', $output);
        self::assertStringContainsString("event.key === 'Escape' && activeFullscreenFallback", $output);
        self::assertStringContainsString('const enterFullscreenFallback = ()', $output);
        self::assertStringContainsString('const exitFullscreenFallback = ()', $output);
        self::assertStringContainsString("container.classList.add('fullscreen-fallback')", $output);
        self::assertStringContainsString("document.body.classList.add('fullscreen-fallback-open')", $output);
        // 記号ボタンにも aria-label を付ける（言語切替にも追従）
        self::assertStringContainsString("button.setAttribute('aria-label', t(labelKey))", $output);
        self::assertStringContainsString('button.dataset.i18nAriaLabel = labelKey', $output);
        // Ctrl/Cmd+ホイールでのみズーム、それ以外はページスクロールを妨げない
        self::assertStringContainsString('if (!(event.ctrlKey || event.metaKey)) return;', $output);
        // ズーム/パン用の文言が en/ja に追加されている
        self::assertStringContainsString("zoomReset: 'Reset'", $output);
        self::assertStringContainsString("zoomReset: 'リセット'", $output);
        self::assertStringContainsString("zoomHint: 'Ctrl/Cmd+scroll to zoom, drag to pan'", $output);
        self::assertStringContainsString("zoomHint: 'Ctrl/Cmd+スクロールで拡縮、ドラッグで移動'", $output);
        // 拡縮対象は SVG の transform（ソース/テキストは変更しない）
        self::assertStringContainsString("svg.style.transformOrigin = '0 0'", $output);
        // quadrant は素のサイズで描画（コンテナ幅いっぱいに引き伸ばさない）
        self::assertStringContainsString('quadrantChart: { useMaxWidth: false }', $output);
    }

    public function testEmbeddedReportFollowsPortalLanguage(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // ポータルの言語切替を iframe 内の I/A レポートへ postMessage で伝える
        self::assertStringContainsString("frame.contentWindow.postMessage({ type: 'psap:set-locale', locale }, '*')", $output);
        // iframe 読み込み完了前の切替が失われないよう、load 時にも再送する
        self::assertStringContainsString("document.querySelector('iframe.report')?.addEventListener('load', syncReportLocale)", $output);
        // 案内文は「独自のセレクター」ではなく「上のセレクターに追従」
        self::assertStringContainsString('It follows the language selector above.', $output);
        self::assertStringContainsString('言語は上のセレクターに追従します。', $output);
    }

    public function testZoomUpperBoundScalesWithDiagramNaturalSize(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // 上限は固定倍率ではなく、実寸(viewBox)とフィット表示幅の比から図ごとに算出する
        self::assertStringContainsString('const ZOOM_NATURAL_HEADROOM = 2', $output);
        self::assertStringContainsString('const naturalWidth = svg.viewBox.baseVal ? svg.viewBox.baseVal.width : 0', $output);
        self::assertStringContainsString('const fittedWidth = svg.getBoundingClientRect().width / state.scale', $output);
        // 実寸の2倍まで拡大でき、小さい図では ZOOM_MAX(10倍)がフロアとして残る
        self::assertStringContainsString('Math.max(ZOOM_MAX, (naturalWidth / fittedWidth) * ZOOM_NATURAL_HEADROOM)', $output);
        // 実寸やフィット幅が取れない場合は固定上限にフォールバック
        self::assertStringContainsString('if (naturalWidth <= 0 || fittedWidth <= 0) return ZOOM_MAX', $output);
        // ズーム操作は動的上限でクランプされる
        self::assertStringContainsString('Math.min(maxZoom(), Math.max(ZOOM_MIN, state.scale * factor))', $output);
    }

    public function testSourcesTabIncludesMarkdownReport(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // Markdown 用の Sources ブロック（既存の .mmd / .puml と同じ UI）
        self::assertStringContainsString('data-i18n="markdownSource"', $output);
        self::assertStringContainsString('<pre class="source" id="source-markdown">', $output);
        self::assertStringContainsString('data-copy="markdown"', $output);
        self::assertStringContainsString('data-download="markdown" data-file="psap-report.md"', $output);
        // JS で textContent 代入する（プレースホルダは JSON 文字列に置換済み）
        self::assertStringContainsString("document.getElementById('source-markdown').textContent = sources.markdown;", $output);
        // Markdown レポート本文（英語のまま）が sources JSON に入る
        self::assertStringContainsString('# psap Architecture Analysis', $output);
        // 見出し文言が en/ja に追加されている
        self::assertStringContainsString("markdownSource: 'Markdown report (.md)'", $output);
        self::assertStringContainsString("markdownSource: 'Markdown レポート（.md）'", $output);
    }

    public function testSourcesTabMarkdownIncludesOutOfScopeDependencySection(): void
    {
        // Portal は内部で MarkdownReporter を呼んで Sources タブへ埋め込むため、
        // Markdown 側に追加したセクションはそのまま埋め込み Markdown にも現れる
        $output = (new PortalReporter())->render($this->simpleData());

        self::assertStringContainsString('## Dependencies outside analysis scope', $output);
    }

    public function testSourcesTabMarkdownSummarizesOutOfScopeDependencies(): void
    {
        $data = $this->outOfScopeData(groupCount: 1, componentCount: 1, evidenceCount: 1);

        $output = (new PortalReporter())->render($data);

        self::assertStringContainsString('for the full list and source locations.', $output);
    }

    public function testAllPlaceholdersAreSubstituted(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        self::assertStringNotContainsString('__PSAP_', $output);
    }

    /**
     * 出力に外部 URL 参照が含まれないことを検証する。
     *
     * 除外方法: 同梱した mermaid.min.js の <script> ブロック（ライブラリ本体および
     * その中のライセンス文字列 URL を含む）と、HTML コメント（mermaid ライセンス表記）を
     * 取り除いた「PortalReporter が生成するテンプレート部分」だけを検査対象にする。
     */
    public function testDoesNotReferenceExternalOrigins(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        $inspectable = $this->withoutBundledMermaidAndComments($output);

        self::assertStringNotContainsString('http://', $inspectable);
        self::assertStringNotContainsString('https://', $inspectable);
    }

    public function testIframeSrcdocIsReversibleToHtmlReporterOutput(): void
    {
        $data = $this->simpleData();

        $output = (new PortalReporter())->render($data);

        $matched = preg_match('/srcdoc="(.*?)"/s', $output, $matches);
        self::assertSame(1, $matched, 'iframe srcdoc attribute was not found.');

        $decoded = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
        self::assertSame((new HtmlReporter())->render($data), $decoded);
    }

    /**
     * @throws JsonException
     */
    public function testEmbedsFlowchartMetadataAndAllowsRenderingWhenSmall(): void
    {
        $payload = $this->payload((new PortalReporter())->render($this->simpleData()));

        self::assertTrue($payload['flowchart']['renderable']);
        self::assertSame(500, $payload['flowchart']['maxEdges']);
        self::assertSame(1, $payload['summary']['cycleGroupCount']);
        self::assertSame(2, $payload['summary']['componentCount']);
    }

    /**
     * @throws JsonException
     */
    public function testFlagsFlowchartAsNotRenderableWhenEdgesExceedThreshold(): void
    {
        $metrics = [
            $this->metrics('App\\A', 0.5, 0.0, 0.5),
            $this->metrics('App\\B', 0.5, 0.0, 0.5),
        ];
        // 501 本のエッジを持つグラフ（重複を許して DependencyGraph に直接渡す）。
        $graph = new DependencyGraph(
            ['App\\A', 'App\\B'],
            array_fill(0, 501, ['App\\A', 'App\\B']),
        );
        $data = new ReportData($metrics, MetricsSummary::from($metrics), [], [], $graph);

        $payload = $this->payload((new PortalReporter())->render($data));

        self::assertFalse($payload['flowchart']['renderable']);
        self::assertSame(501, $payload['flowchart']['edgeCount']);
    }

    public function testOverviewListsWorstDistanceComponentAndCoverage(): void
    {
        $data = $this->simpleData();

        $output = (new PortalReporter())->render($data);

        // Overview の D 値ワースト表にコンポーネント名と D 値が出る
        self::assertStringContainsString('App\\Infra', $output);
        self::assertStringContainsString('data-i18n="worstDistanceHeading"', $output);
    }

    public function testOverviewRendersOutOfScopeStatCardAndSectionWithinFixedLimits(): void
    {
        $data = $this->outOfScopeData(groupCount: 13, componentCount: 12, evidenceCount: 5);

        $output = (new PortalReporter())->render($data);
        $overview = $this->overview($output);

        // 統計カード（4枚目）。summaryは既定の4列
        self::assertStringContainsString('<dl class="stat-grid summary">', $output);
        self::assertStringContainsString('<dt data-i18n="outOfScopeDependencies">', $overview);
        self::assertStringContainsString(
            "\n    .stat-grid.ledger { grid-template-columns: repeat(5, minmax(0, 1fr)); }\n",
            $output,
        );
        self::assertStringNotContainsString('.stat-grid.summary { grid-template-columns: repeat(5', $output);

        // 全体サマリと Interactive I/A タブへの案内
        self::assertStringContainsString('data-i18n="outOfScopeHeading"', $overview);
        self::assertStringContainsString('data-i18n="outOfScopeInteractiveHint"', $overview);
        self::assertStringContainsString('See the Interactive I/A tab for every namespace, component and source location.', $output);
        self::assertStringContainsString('全名前空間・全コンポーネント・全コード位置は「対話型 I/A」タブで確認できます。', $output);

        // 名前空間グループは10件まで＋残件数
        self::assertSame(10, substr_count($overview, '<td>Vendor\\Ns'));
        self::assertStringContainsString('+3 <span data-i18n="outOfScopeMoreNamespaces">', $overview);
        // コンポーネントは10件まで＋残件数
        self::assertSame(10, substr_count($overview, '<details class="scope-group">'));
        self::assertStringContainsString('+2 <span data-i18n="outOfScopeMoreComponents">', $overview);
        // 証拠は各グループ3件まで＋省略件数
        self::assertStringContainsString('Http/Controller.php:3</li>', $overview);
        self::assertStringNotContainsString('Http/Controller.php:4</li>', $overview);
        self::assertStringContainsString('+2 <span data-i18n="outOfScopeMoreEvidence">', $overview);
    }

    public function testOverviewKeepsOutOfScopeSectionWhenNothingIsOutOfScope(): void
    {
        $overview = $this->overview((new PortalReporter())->render($this->simpleData()));

        self::assertStringContainsString('data-i18n="outOfScopeHeading"', $overview);
        self::assertStringContainsString('data-i18n="outOfScopeNone"', $overview);
        self::assertStringContainsString('<dt data-i18n="outOfScopeDependencies">', $overview);
        // 0件のときはグループ表もコンポーネント別も出さない
        self::assertStringNotContainsString('data-i18n="outOfScopeNamespace"', $overview);
        self::assertStringNotContainsString('data-i18n="outOfScopeComponentsHeading"', $overview);
    }

    public function testOverviewSummaryShowsFourCardsInOrder(): void
    {
        $overview = $this->overview((new PortalReporter())->render($this->distinctCardData()));

        self::assertStringContainsString(
            '<dl class="stat-grid summary">'
            . '<div><dt data-i18n="components">components</dt><dd>4</dd></div>'
            . '<div><dt data-i18n="plotted">plotted</dt><dd>3</dd></div>'
            . '<div><dt data-i18n="cycleGroups">cycleGroups</dt><dd class="alert">1</dd></div>'
            . '<div><dt data-i18n="outOfScopeDependencies">outOfScopeDependencies</dt><dd>5</dd></div>'
            . '</dl>',
            $overview,
        );
        self::assertStringNotContainsString('data-i18n="meanDistance"', $overview);
    }

    public function testOverviewCoverageLedgerKeepsFiveCards(): void
    {
        $overview = $this->overview((new PortalReporter())->render($this->distinctCardData()));

        self::assertStringContainsString(
            '<dl class="stat-grid ledger">'
            . '<div><dt data-i18n="discoveredFiles">discoveredFiles</dt><dd>10</dd></div>'
            . '<div><dt data-i18n="selectedFiles">selectedFiles</dt><dd>8</dd></div>'
            . '<div><dt data-i18n="analyzedFiles">analyzedFiles</dt><dd>7</dd></div>'
            . '<div><dt data-i18n="excludedFiles">excludedFiles</dt><dd>2</dd></div>'
            . '<div><dt data-i18n="skippedFiles">skippedFiles</dt><dd class="alert">1</dd></div>'
            . '</dl>',
            $overview,
        );
    }

    public function testOverviewSummaryShowsFourCardsWhenMetricsAreNotEvaluable(): void
    {
        $overview = $this->overview((new PortalReporter())->render($this->notEvaluableData()));

        self::assertStringContainsString(
            '<dl class="stat-grid summary">'
            . '<div><dt data-i18n="components">components</dt><dd>1</dd></div>'
            . '<div><dt data-i18n="plotted">plotted</dt><dd>0</dd></div>'
            . '<div><dt data-i18n="cycleGroups">cycleGroups</dt><dd>0</dd></div>'
            . '<div><dt data-i18n="outOfScopeDependencies">outOfScopeDependencies</dt><dd>0</dd></div>'
            . '</dl>',
            $overview,
        );
        self::assertStringNotContainsString('N/A', $overview);
    }

    public function testStatGridUsesFiveColumnsOnlyForLedgerAndTwoOnNarrowScreens(): void
    {
        $output = (new PortalReporter())->render($this->simpleData());

        // 次の行まで含めて、5列の指定がメディアクエリより前にあることも確かめる
        self::assertStringContainsString(
            "\n    .stat-grid.ledger { grid-template-columns: repeat(5, minmax(0, 1fr)); }\n"
            . "    .stat-grid div { padding: 14px 16px; }\n",
            $output,
        );
        self::assertStringContainsString(
            "\n    .stat-grid {\n"
            . "      display: grid;\n"
            . "      grid-template-columns: repeat(4, minmax(0, 1fr));\n",
            $output,
        );
        self::assertStringContainsString(
            "\n    @media (max-width: 820px) {\n"
            . "      .masthead { grid-template-columns: 1fr; }\n"
            . '      .stat-grid, .stat-grid.ledger, .stat-grid.summary'
            . " { grid-template-columns: repeat(2, minmax(0, 1fr)); }\n",
            $output,
        );
        self::assertSame(1, substr_count($output, '.stat-grid.summary'));
    }

    /**
     * @throws JsonException
     */
    public function testEmbeddedSummaryKeepsMeanDistance(): void
    {
        $reporter = new PortalReporter();

        self::assertSame(
            ['componentCount' => 4, 'plottedCount' => 3, 'meanDistance' => 0.1667, 'cycleGroupCount' => 1],
            $this->payload($reporter->render($this->distinctCardData()))['summary'],
        );
        self::assertSame(
            ['componentCount' => 1, 'plottedCount' => 0, 'meanDistance' => null, 'cycleGroupCount' => 0],
            $this->payload($reporter->render($this->notEvaluableData()))['summary'],
        );
    }

    public function testWorstDistanceNoteSitsBetweenHeadingAndTable(): void
    {
        $overview = $this->overview((new PortalReporter())->render($this->distinctCardData()));

        self::assertStringContainsString(
            self::WORST_DISTANCE_HEADING_AND_NOTE . '<div class="table-wrap">',
            $overview,
        );
    }

    public function testWorstDistanceNoteIsShownWithoutEvaluableComponents(): void
    {
        $noComponents = new ReportData(componentMetrics: [], summary: MetricsSummary::from([]), warnings: []);

        foreach ([$this->notEvaluableData(), $noComponents] as $data) {
            self::assertStringContainsString(
                self::WORST_DISTANCE_HEADING_AND_NOTE . '<p class="empty" data-i18n="noComponents">',
                $this->overview((new PortalReporter())->render($data)),
            );
        }
    }

    public function testDictionariesHaveWorstDistanceNoteButNoMeanDistance(): void
    {
        [$en, $ja] = $this->dictionaries((new PortalReporter())->render($this->simpleData()));

        self::assertStringContainsString(
            "\n          worstDistanceNote: 'D is a position relative to the main sequence, not a score.',\n",
            $en,
        );
        self::assertStringContainsString(
            "\n          worstDistanceNote: 'Dは点数ではなく、主系列からの位置を表す値です。',\n",
            $ja,
        );
        foreach ([$en, $ja] as $dictionary) {
            self::assertStringContainsString("worstDistanceHeading: '", $dictionary);
            self::assertStringNotContainsString("meanDistance: '", $dictionary);
        }
    }

    public function testOutOfScopeSectionEscapesSourceLocationsAndDependencyKinds(): void
    {
        $data = $this->outOfScopeData(
            groupCount: 1,
            componentCount: 1,
            evidenceCount: 1,
            file: 'Http/<script>.php',
        );

        $overview = $this->overview((new PortalReporter())->render($data));

        self::assertStringContainsString('<code>static_call</code> · Http/&lt;script&gt;.php:1', $overview);
        self::assertStringNotContainsString('Http/<script>.php', $overview);
    }

    public function testCyclesSectionRendersRepresentativePathAndEvidence(): void
    {
        $data = $this->simpleData();

        $output = (new PortalReporter())->render($data);

        self::assertStringContainsString('data-i18n="representativePath"', $output);
        self::assertStringContainsString('<code>App\\Domain</code>', $output);
        self::assertStringContainsString('parameter_type', $output);
        self::assertStringContainsString('src/Domain/Order.php:12', $output);
    }

    public function testCyclesSectionShowsAllClearWhenNoCycles(): void
    {
        $metrics = [$this->metrics('App\\Domain', 0.2, 0.75, 0.05)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new PortalReporter())->render($data);

        self::assertStringContainsString('data-i18n="noCyclesFound"', $output);
    }

    public function testEscapesDynamicValuesInServerRenderedSections(): void
    {
        $attack = 'App\\<script>Evil';
        $metrics = [$this->metrics($attack, 0.9, 0.1, 0.8)];
        $data = new ReportData($metrics, MetricsSummary::from($metrics), []);

        $output = (new PortalReporter())->render($data);

        self::assertStringNotContainsString('<script>Evil', $output);
        self::assertStringContainsString('App\\&lt;script&gt;Evil', $output);
    }

    /**
     * 外部 URL 検査の対象を「PortalReporter 自身が生成するテンプレート部分」に限定するため、
     * 次を取り除く:
     *   1. 同梱 mermaid.min.js の <script> ブロック（本体 3.5MB とその中のライセンス URL）
     *   2. iframe srcdoc に埋め込んだ HtmlReporter 出力（HtmlReporter 側に独自の外部URL検査が
     *      あり、かつ SVG 名前空間 URI http://www.w3.org/2000/svg のような非オリジン文字列を含む）
     *   3. mermaid ライセンスの HTML コメント
     * mermaid 本体は巨大で `.*?` の正規表現が PCRE のバックトラック上限に達するため、
     * strpos による切り出しで除去する。
     */
    private function withoutBundledMermaidAndComments(string $output): string
    {
        $inspectable = $this->removeBetween(
            $output,
            '<script>"use strict";var __esbuild_esm_mermaid_nm',
            '</script>',
        );
        $inspectable = $this->removeBetween($inspectable, 'srcdoc="', '"');

        $inspectable = preg_replace('/<!--.*?-->/s', '', $inspectable);
        self::assertIsString($inspectable);

        return $inspectable;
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
     * Overview パネルの中身だけを取り出す（iframe に埋め込んだ HTML レポートや
     * Sources タブの Markdown にも同じ文言が出るため、Overview 固有の検証を混ぜない）。
     */
    private function overview(string $output): string
    {
        $matched = preg_match(
            '/<section class="panel" id="panel-overview"[^>]*>(.*?)<section class="panel" id="panel-interactive"/s',
            $output,
            $matches,
        );
        if ($matched !== 1) {
            self::fail('Overview パネルが見つかりませんでした。');
        }

        return $matches[1];
    }

    /**
     * 上限（グループ10・コンポーネント10・証拠3）の検証用に、任意の件数の
     * 解析対象外依存を持つ ReportData を組み立てる。
     */
    private function outOfScopeData(
        int $groupCount,
        int $componentCount,
        int $evidenceCount,
        string $file = 'Http/Controller.php',
    ): ReportData {
        $groups = [];
        for ($index = 1; $index <= $groupCount; $index++) {
            $evidence = [];
            for ($line = 1; $line <= $evidenceCount; $line++) {
                $evidence[] = new OutOfScopeDependencyEvidence(
                    'App\\Http\\Controller',
                    sprintf('Vendor\\Ns%d\\Facade', $index),
                    DependencyKind::StaticCall,
                    $file,
                    $line,
                );
            }
            $groups[] = new OutOfScopeDependencyGroup(
                sprintf('Vendor\\Ns%d', $index),
                [sprintf('Vendor\\Ns%d\\Facade', $index)],
                ['App\\Http\\Controller'],
                $evidence,
            );
        }

        $components = [];
        for ($index = 1; $index <= $componentCount; $index++) {
            $components[] = new OutOfScopeDependencyComponent(sprintf('App\\C%d', $index), $groups);
        }

        $metrics = [$this->metrics('App\\Http', 0.9, 0.0, 0.1)];

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            outOfScopeDependencies: new OutOfScopeDependencyReport($groups, $components),
        );
    }

    /**
     * ポータル自身の英語と日本語の辞書を取り出す（埋め込んだ I/A レポートの辞書は含めない）。
     *
     * @return array{string, string}
     */
    private function dictionaries(string $output): array
    {
        $portal = $this->removeBetween($output, 'srcdoc="', '"');
        $matched = preg_match('/\n      const messages = \{\n(.*?)\n      \};\n/s', $portal, $matches);
        if ($matched !== 1) {
            self::fail('i18n 辞書が見つかりませんでした。');
        }

        $blocks = preg_split('/\n        ja: \{\n/', $matches[1]);
        if ($blocks === false || count($blocks) !== 2) {
            self::fail('en / ja の辞書に分割できませんでした。');
        }

        return [$blocks[0], $blocks[1]];
    }

    /**
     * 取り違えを検出できるよう、統計カードの値がすべて異なるデータ。
     *
     * 解析対象外依存は、重複を除いたクラス数が5、名前空間数が4、
     * コンポーネント別のクラス数の単純合計が7になる。
     */
    private function distinctCardData(): ReportData
    {
        $metrics = [
            $this->metrics('App\\Domain', 0.9, 0.0, 0.1),
            $this->metrics('App\\Infra', 0.8, 0.0, 0.2),
            $this->metrics('App\\Http', 0.2, 1.0, 0.2),
            $this->metrics('App\\Console', 0.1, 0.0, 0.9, evaluable: false),
        ];

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            [['App\\Domain', 'App\\Infra']],
            new DependencyGraph(
                ['App\\Domain', 'App\\Infra', 'App\\Http', 'App\\Console'],
                [['App\\Domain', 'App\\Infra'], ['App\\Infra', 'App\\Domain']],
            ),
            analysisCoverage: new AnalysisCoverage(10, 8, 7, 2, 1),
            outOfScopeDependencies: new OutOfScopeDependencyReport(
                groups: [
                    new OutOfScopeDependencyGroup('Vendor\\Alpha', ['Vendor\\Alpha\\One', 'Vendor\\Alpha\\Two'], ['App\\Domain\\Order', 'App\\Infra\\Repository'], []),
                    new OutOfScopeDependencyGroup('Vendor\\Beta', ['Vendor\\Beta\\One'], ['App\\Domain\\Order'], []),
                    new OutOfScopeDependencyGroup('Vendor\\Delta', ['Vendor\\Delta\\One'], ['App\\Infra\\Repository'], []),
                    new OutOfScopeDependencyGroup('Vendor\\Gamma', ['Vendor\\Gamma\\One'], ['App\\Domain\\Order', 'App\\Infra\\Repository'], []),
                ],
                components: [
                    new OutOfScopeDependencyComponent('App\\Domain', [
                        new OutOfScopeDependencyGroup('Vendor\\Alpha', ['Vendor\\Alpha\\One', 'Vendor\\Alpha\\Two'], ['App\\Domain\\Order'], []),
                        new OutOfScopeDependencyGroup('Vendor\\Beta', ['Vendor\\Beta\\One'], ['App\\Domain\\Order'], []),
                        new OutOfScopeDependencyGroup('Vendor\\Gamma', ['Vendor\\Gamma\\One'], ['App\\Domain\\Order'], []),
                    ]),
                    new OutOfScopeDependencyComponent('App\\Infra', [
                        new OutOfScopeDependencyGroup('Vendor\\Alpha', ['Vendor\\Alpha\\One'], ['App\\Infra\\Repository'], []),
                        new OutOfScopeDependencyGroup('Vendor\\Delta', ['Vendor\\Delta\\One'], ['App\\Infra\\Repository'], []),
                        new OutOfScopeDependencyGroup('Vendor\\Gamma', ['Vendor\\Gamma\\One'], ['App\\Infra\\Repository'], []),
                    ]),
                ],
            ),
        );
    }

    private function notEvaluableData(): ReportData
    {
        $metrics = [$this->metrics('App', 0.0, 0.5, 0.5, evaluable: false)];

        return new ReportData($metrics, MetricsSummary::from($metrics), []);
    }

    private function simpleData(): ReportData
    {
        $orderClass = new ClassInfo('App\\Domain\\Order', TypeKind::ConcreteClass, '/p/Order.php', []);
        $repoClass = new ClassInfo('App\\Infra\\Repository', TypeKind::ConcreteClass, '/p/Repository.php', []);
        $metrics = [
            $this->metrics('App\\Domain', 0.5, 0.0, 0.5, classInfos: [$orderClass]),
            $this->metrics('App\\Infra', 0.5, 0.0, 0.5, classInfos: [$repoClass]),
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

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            [['App\\Domain', 'App\\Infra']],
            $graph,
        );
    }

    /**
     * @return PortalPayload
     * @throws JsonException
     */
    private function payload(string $output): array
    {
        $matched = preg_match(
            '/<script id="psap-portal-data" type="application\/json">(.*?)<\/script>/s',
            $output,
            $matches,
        );
        if ($matched !== 1) {
            self::fail('Embedded psap portal JSON payload was not found.');
        }

        /** @var PortalPayload $payload */
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        return $payload;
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
        );
    }
}
