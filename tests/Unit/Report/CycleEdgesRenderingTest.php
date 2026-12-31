<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Baseline\CycleBaselineComparison;
use Psap\Component\Component;
use Psap\Component\DependencyGraph;
use Psap\Metrics\ComponentMetrics;
use Psap\Metrics\MetricsSummary;
use Psap\Metrics\Zone;
use Psap\Report\HtmlReporter;
use Psap\Report\MarkdownReporter;
use Psap\Report\PortalReporter;
use Psap\Report\ReportData;
use Psap\Report\TextReporter;

/**
 * 循環の中の依存の一覧が、各形式でどう出るかのテスト。
 */
final class CycleEdgesRenderingTest extends TestCase
{
    public function testMarkdownListsEdgesOutsideTheRepresentativePath(): void
    {
        $output = (new MarkdownReporter())->render($this->hub(3));

        self::assertStringContainsString('#### Edges in this cycle (6)', $output);
        self::assertStringContainsString('| From | To | Class dependencies | Opposite direction | In representative path |', $output);
        self::assertStringContainsString('| `S01` | `Hub` | 1 | 2 | yes |', $output);
        self::assertStringContainsString('| `S03` | `Hub` | 1 | 2 |  |', $output);
    }

    public function testMarkdownAddsEvidenceForAtMostThreeEdgesOutsideTheRepresentativePath(): void
    {
        $output = (new MarkdownReporter())->render($this->hub(6));

        // 代表経路（Hub と S01）の根拠は1回だけ
        self::assertSame(1, substr_count($output, '#### `S01` to `Hub`'));
        self::assertStringContainsString('#### `S02` to `Hub`', $output);
        self::assertStringContainsString('#### `S04` to `Hub`', $output);
        self::assertStringNotContainsString('#### `S05` to `Hub`', $output);
        self::assertStringContainsString('`new` at `S02.php:1`', $output);
    }

    public function testMarkdownDoesNotAddEvidenceForEdgesWithoutOppositeDirection(): void
    {
        $data = $this->data([['A', 'B', 1], ['B', 'A', 1], ['B', 'C', 1], ['C', 'A', 1]], [['A', 'B', 'C']]);

        $output = (new MarkdownReporter())->render($data);

        self::assertStringContainsString('| `B` | `C` | 1 | 0 |  |', $output);
        self::assertStringNotContainsString('#### `B` to `C`', $output);
    }

    public function testMarkdownLimitsTheTableToTwentyEdges(): void
    {
        $twenty = (new MarkdownReporter())->render($this->hub(10));
        self::assertStringNotContainsString('omitted.', $this->cycleSection($twenty));

        $twentyTwo = (new MarkdownReporter())->render($this->hub(11));
        self::assertStringContainsString('#### Edges in this cycle (22)', $twentyTwo);
        self::assertStringContainsString('2 additional edges omitted.', $twentyTwo);
        $rows = $this->edgeRows($twentyTwo);
        self::assertCount(20, $rows);
        self::assertSame('| `Hub` | `S09` | 2 | 1 |  |', $rows[19]);
        self::assertNotContains('| `Hub` | `S10` | 2 | 1 |  |', $rows); // 21番目

        // 奇数本にして単数形も確かめる
        $twentyOne = (new MarkdownReporter())->render($this->hub(9, [['S01', 'S02', 1], ['S02', 'S03', 1], ['S03', 'S04', 1]]));
        self::assertStringContainsString('1 additional edge omitted.', $twentyOne);
        $rows = $this->edgeRows($twentyOne);
        self::assertCount(20, $rows);
        self::assertSame('| `S02` | `S03` | 1 | 0 |  |', $rows[19]);
        self::assertNotContains('| `S03` | `S04` | 1 | 0 |  |', $rows); // 21番目
    }

    public function testMarkdownStatesCountsWithoutJudgingTheDirection(): void
    {
        $section = $this->cycleSection((new MarkdownReporter())->render($this->hub(3)));

        self::assertDoesNotMatchRegularExpression('/violation|wrong|should be/i', $section);
    }

    public function testTextShowsFiveEdgesUnlessVerbose(): void
    {
        $output = (new TextReporter())->render($this->hub(4));

        self::assertStringContainsString('    Edges in this cycle (8):', $output);
        self::assertStringContainsString('      S01 -> Hub: 1 class dependency (2 in the opposite direction)', $output);
        self::assertStringContainsString('      Hub -> S01: 2 class dependencies (1 in the opposite direction)', $output);
        self::assertStringNotContainsString('Hub -> S02: ', $output);
        self::assertStringContainsString('      ... and 3 more edges', $output);

        $verbose = (new TextReporter(verbose: true))->render($this->hub(4));
        self::assertStringContainsString('Hub -> S02: ', $verbose);
        self::assertStringNotContainsString('more edge', $verbose);
    }

    public function testHtmlEmbedsEdgesWithoutEvidenceAndRendersTheTable(): void
    {
        $output = (new HtmlReporter())->render($this->hub(1));

        self::assertStringContainsString('function renderCycleEdges(parent, edges)', $output);
        self::assertStringContainsString('renderCycleEdges(body, cycle.edges);', $output);
        self::assertStringContainsString("edgesInCycle: 'Edges in this cycle'", $output);
        self::assertStringContainsString("edgesInCycle: 'この循環の中の依存'", $output);

        $matched = preg_match('/<script id="psap-data" type="application\/json">(.*?)<\/script>/s', $output, $matches);
        self::assertSame(1, $matched);
        $payload = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['cycles']);
        self::assertIsArray($payload['cycles'][0]);
        self::assertSame([
            ['from' => 'S01', 'to' => 'Hub', 'classDependencyCount' => 1, 'reverseCount' => 2, 'inRepresentativePath' => true, 'wiringCount' => 0],
            ['from' => 'Hub', 'to' => 'S01', 'classDependencyCount' => 2, 'reverseCount' => 1, 'inRepresentativePath' => true, 'wiringCount' => 0],
        ], $payload['cycles'][0]['edges']);
    }

    public function testPortalRendersTheTableWithRemainingCount(): void
    {
        $cycles = $this->portalCycles((new PortalReporter())->render($this->hub(11)));

        self::assertStringContainsString('<span data-i18n="edgesInCycle">Edges in this cycle</span> (22)', $cycles);
        self::assertStringContainsString('<td>S01</td><td>Hub</td><td>1</td><td>2</td>', $cycles);
        self::assertSame(20, substr_count($cycles, '<tr><td>'));
        self::assertStringContainsString('+2 <span data-i18n="edgesMore">more edges</span>', $cycles);
    }

    public function testPortalEscapesComponentNamesInTheTable(): void
    {
        $data = $this->data([['<b>A', 'B', 1], ['B', '<b>A', 1]], [['<b>A', 'B']]);

        $cycles = $this->portalCycles((new PortalReporter())->render($data));

        self::assertStringContainsString('<td>&lt;b&gt;A</td>', $cycles);
        self::assertStringNotContainsString('<b>A', $cycles);
    }

    public function testTextAndMarkdownDoNotMentionWiringOutsideCycles(): void
    {
        $edges = [['A', 'B', 1, 0], ['B', 'A', 1, 0], ['B', 'X', 0, 1]];
        $marked = $this->wiringData($edges, [['A', 'B']]);
        $unmarked = $this->wiringData($edges, [['A', 'B']], wiringClasses: []);

        self::assertSame(['B\\ToXProvider1'], $marked->wiringClasses);
        foreach ([new TextReporter(), new TextReporter(verbose: true), new MarkdownReporter()] as $reporter) {
            $output = $reporter->render($marked);

            self::assertStringNotContainsStringIgnoringCase('wiring', $output);
            self::assertSame($reporter->render($unmarked), $output);
        }
    }

    public function testMarkdownShowsWiringWhenOnlyAnOmittedEdgeHasIt(): void
    {
        $output = (new MarkdownReporter())->render($this->ring(21, [21 => 1]));
        $section = $this->cycleSection($output);

        self::assertStringContainsString('| In representative path | From wiring classes |', $section);
        self::assertStringContainsString("\n- Without dependencies from wiring classes no cycle remains among these components\n", $section);
        self::assertStringContainsString("\n1 additional edge omitted, including 1 class dependency from wiring classes.\n", $section);
        $rows = $this->edgeRows($output);
        self::assertCount(20, $rows);
        self::assertSame('| `C20` | `C21` | 1 | 0 | yes | 0 |', $rows[19]);
    }

    public function testMarkdownDoesNotCountWiringInOmittedEdgesWhenVisibleEdgeHasIt(): void
    {
        $output = (new MarkdownReporter())->render($this->ring(21, [20 => 1]));
        $section = $this->cycleSection($output);

        self::assertStringContainsString("\n- Without dependencies from wiring classes no cycle remains among these components\n", $section);
        self::assertStringContainsString("\n1 additional edge omitted.\n", $section);
        self::assertSame('| `C20` | `C21` | 1 | 0 | yes | 1 |', $this->edgeRows($output)[19]);
    }

    public function testMarkdownCountsClassDependenciesInOmittedEdges(): void
    {
        $two = (new MarkdownReporter())->render($this->ring(22, [21 => 1, 22 => 1]));
        self::assertStringContainsString("\n2 additional edges omitted, including 2 class dependencies from wiring classes.\n", $two);

        $one = (new MarkdownReporter())->render($this->ring(21, [21 => 2]));
        self::assertStringContainsString("\n1 additional edge omitted, including 2 class dependencies from wiring classes.\n", $one);
    }

    public function testPortalShowsWiringWhenOnlyAnOmittedEdgeHasIt(): void
    {
        $cycles = $this->portalCycles((new PortalReporter())->render($this->ring(21, [21 => 1])));

        self::assertStringContainsString('<th data-i18n="edgeWiring">From wiring classes</th>', $cycles);
        self::assertStringContainsString('data-i18n="cycleWithoutWiringNone"', $cycles);
        self::assertStringContainsString($this->portalOmittedWiring(1, 1), $cycles);
    }

    public function testPortalDoesNotCountWiringInOmittedEdgesWhenVisibleEdgeHasIt(): void
    {
        $cycles = $this->portalCycles((new PortalReporter())->render($this->ring(21, [20 => 1])));

        self::assertStringContainsString('<th data-i18n="edgeWiring">From wiring classes</th>', $cycles);
        self::assertStringContainsString('data-i18n="cycleWithoutWiringNone"', $cycles);
        self::assertMatchesRegularExpression('/<tr><td>C20<\/td><td>C21<\/td>(?:(?!<\/tr>).)*<td>1<\/td><\/tr>/', $cycles);
        self::assertStringContainsString('+1 <span data-i18n="edgesMore">more edges</span></p>', $cycles);
        self::assertStringNotContainsString('edgesOmittedWiring', $cycles);
    }

    public function testPortalCountsClassDependenciesInOmittedEdges(): void
    {
        $two = $this->portalCycles((new PortalReporter())->render($this->ring(22, [21 => 1, 22 => 1])));
        self::assertStringContainsString($this->portalOmittedWiring(2, 2), $two);

        $one = $this->portalCycles((new PortalReporter())->render($this->ring(21, [21 => 2])));
        self::assertStringContainsString($this->portalOmittedWiring(1, 2), $one);
    }

    public function testHtmlEmbedsWiringCountOfEveryEdge(): void
    {
        $output = (new HtmlReporter())->render($this->ring(21, [21 => 1]));

        $matched = preg_match('/<script id="psap-data" type="application\/json">(.*?)<\/script>/s', $output, $matches);
        self::assertSame(1, $matched);
        /** @var array{cycles: list<array{edges: list<array{from: string, wiringCount: int}>, wiringOnly: bool}>} $payload */
        $payload = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            [...array_fill(0, 20, 0), 1],
            array_column($payload['cycles'][0]['edges'], 'wiringCount'),
        );
        self::assertSame('C21', $payload['cycles'][0]['edges'][20]['from']);
    }

    /** 省略した本数の表示と、そのすぐ後に続く件数の表示。 */
    private function portalOmittedWiring(int $edgeCount, int $wiringCount): string
    {
        return '+' . $edgeCount . ' <span data-i18n="edgesMore">more edges</span></p>'
            . '<p class="scope-note"><span data-i18n="edgesOmittedWiring">Class dependencies from wiring classes in the omitted edges</span> '
            . $wiringCount . '</p>';
    }

    public function testTextShowsWiringWhenOnlyAnOmittedEdgeHasIt(): void
    {
        $sentence = "\n    Without dependencies from wiring classes: no cycle remains among these components\n    Edges in this cycle (6):\n";

        $output = (new TextReporter())->render($this->ring(6, [6 => 1]));
        self::assertStringContainsString($sentence, $output);
        self::assertStringContainsString("\n      ... and 1 more edge, 1 class dependency from wiring classes\n", $output);
        self::assertStringNotContainsString(', 1 from wiring classes', $output);

        $verbose = (new TextReporter(verbose: true))->render($this->ring(6, [6 => 1]));
        self::assertStringContainsString($sentence, $verbose);
        self::assertStringContainsString(
            "\n      C06 -> C01: 1 class dependency (0 in the opposite direction), 1 from wiring classes\n",
            $verbose,
        );
        self::assertStringNotContainsString('more edge', $verbose);
    }

    public function testTextDoesNotCountWiringInOmittedEdgesWhenVisibleEdgeHasIt(): void
    {
        $output = (new TextReporter())->render($this->ring(6, [5 => 1]));

        self::assertStringContainsString('C05 -> C06: 1 class dependency (0 in the opposite direction), 1 from wiring classes', $output);
        self::assertStringContainsString("\n      ... and 1 more edge\n", $output);
    }

    public function testTextCountsClassDependenciesInOmittedEdges(): void
    {
        $one = (new TextReporter())->render($this->ring(6, [6 => 2]));
        self::assertStringContainsString("\n      ... and 1 more edge, 2 class dependencies from wiring classes\n", $one);

        $two = (new TextReporter())->render($this->ring(7, [7 => 1]));
        self::assertStringContainsString("\n      ... and 2 more edges, 1 class dependency from wiring classes\n", $two);
    }

    public function testMarkdownShowsWiringOnlyForTheCyclesThatHaveIt(): void
    {
        $output = (new MarkdownReporter())->render($this->wiringData(
            [['A', 'B', 1, 0], ['B', 'A', 0, 1], ['C', 'D', 1, 0], ['D', 'C', 1, 0]],
            [['A', 'B'], ['C', 'D']],
        ));

        [$first, $second] = $this->cycleSections($output);
        self::assertStringContainsString('| From wiring classes |', $first);
        self::assertStringContainsString('no cycle remains among these components', $first);
        self::assertStringNotContainsString('wiring classes', $second);
        self::assertStringContainsString('| In representative path |' . "\n", $second);
    }

    public function testMarkdownCountsCyclesWithoutRemainingCycleInPriorities(): void
    {
        $output = (new MarkdownReporter())->render($this->wiringData(
            [
                ['A', 'B', 1, 0], ['B', 'A', 0, 1],
                ['C', 'D', 1, 0], ['D', 'C', 1, 1],
                ['E', 'F', 1, 0], ['F', 'E', 0, 1],
            ],
            [['A', 'B'], ['C', 'D'], ['E', 'F']],
        ));

        self::assertStringContainsString(
            "\n1. Review 3 circular dependency groups. Concrete paths and source locations are listed below."
            . " 2 of them have no cycle left without dependencies from wiring classes.\n",
            $output,
        );
    }

    #[DataProvider('newCycleWithWiringProvider')]
    public function testMarkdownKeepsPrioritiesOfNewCyclesUnchanged(int $newProviders, int $knownProviders): void
    {
        $output = (new MarkdownReporter())->render($this->wiringData(
            [
                ['A', 'B', 1, 0], ['B', 'A', 1 - $newProviders, $newProviders],
                ['C', 'D', 1, 0], ['D', 'C', 1 - $knownProviders, $knownProviders],
            ],
            [['A', 'B'], ['C', 'D']],
            comparison: new CycleBaselineComparison(newCycles: [['A', 'B']], resolvedCycles: []),
        ));

        $start = strpos($output, '## Review Priorities');
        $end = strpos($output, '## Cycle Baseline Changes');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $priorities = substr($output, $start, $end - $start);
        self::assertStringContainsString('New cycle not present in the baseline', $priorities);
        self::assertStringNotContainsString('no cycle left', $priorities);

        [$new, $known] = $this->cycleSections($output);
        self::assertSame($newProviders, substr_count($new, 'no cycle remains'));
        self::assertSame($knownProviders, substr_count($known, 'no cycle remains'));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function newCycleWithWiringProvider(): iterable
    {
        yield '新しい循環だけ' => [1, 0];
        yield '前からある循環だけ' => [0, 1];
    }

    /**
     * @param list<array{string, string}> $dependencies [依存元のクラス, 依存先のクラス]
     * @param list<string> $wiringClasses
     */
    #[DataProvider('ignoredWiringCountsProvider')]
    public function testChoosesSingularAndPluralSeparately(array $dependencies, array $wiringClasses, string $expected): void
    {
        $graph = new DependencyGraph(['A', 'B'], [['A', 'B']], [[
            'from' => 'A',
            'to' => 'B',
            'classDependencies' => array_map(
                static fn (array $dependency): array => ['from' => $dependency[0], 'to' => $dependency[1], 'evidence' => []],
                $dependencies,
            ),
        ]]);
        $data = new ReportData(
            [],
            MetricsSummary::from([]),
            [],
            [],
            $graph,
            cycleGraph: $graph->withoutClassDependenciesFrom($wiringClasses),
            wiringClasses: $wiringClasses,
            ignoreWiring: true,
        );

        self::assertStringContainsString(
            "\nCycle detection: ignored " . $expected . " (--ignore-wiring)\n",
            (new TextReporter())->render($data),
        );
        self::assertStringContainsString(
            "\n- Cycle detection ignored " . $expected . " (--ignore-wiring)\n",
            (new MarkdownReporter())->render($data),
        );
    }

    /**
     * @return iterable<string, array{list<array{string, string}>, list<string>, string}>
     */
    public static function ignoredWiringCountsProvider(): iterable
    {
        yield '1件、2つのクラス' => [
            [['A\\P1', 'B\\T1']],
            ['A\\P1', 'A\\P2'],
            '1 class dependency from 2 wiring classes',
        ];
        yield '2件、1つのクラス' => [
            [['A\\P1', 'B\\T1'], ['A\\P1', 'B\\T2']],
            ['A\\P1'],
            '2 class dependencies from 1 wiring class',
        ];
    }

    /**
     * 循環1と循環2の節。
     *
     * @return array{string, string}
     */
    private function cycleSections(string $markdown): array
    {
        $section = $this->cycleSection($markdown);
        $second = strpos($section, '### Cycle 2');
        self::assertNotFalse($second);

        return [substr($section, 0, $second), substr($section, $second)];
    }

    /**
     * C01→C02→…→C01 の循環。依存は番号の順に並ぶ。
     *
     * @param array<int, int> $wiringCounts 依存の番号（1から）=> DIコンテナへの登録を担うクラスからのクラス依存の数
     */
    private function ring(int $size, array $wiringCounts): ReportData
    {
        $edges = [];
        $components = [];
        for ($number = 1; $number <= $size; $number++) {
            $components[] = sprintf('C%02d', $number);
            $wiringCount = $wiringCounts[$number] ?? 0;
            $edges[] = [
                sprintf('C%02d', $number),
                sprintf('C%02d', $number % $size + 1),
                $wiringCount === 0 ? 1 : 0,
                $wiringCount,
            ];
        }

        return $this->wiringData($edges, [$components]);
    }

    /**
     * 依存ごとに違うクラス名を付ける。$wiringClasses を渡さなければ、名前に Provider の付くクラスをすべて対象にする。
     *
     * @param list<array{string, string, int, int}> $edges [依存元, 依存先, ふつうのクラス依存の数, DIコンテナへの登録を担うクラスからのクラス依存の数]
     * @param list<list<string>> $cycles
     * @param list<string>|null $wiringClasses
     */
    private function wiringData(
        array $edges,
        array $cycles,
        ?array $wiringClasses = null,
        ?CycleBaselineComparison $comparison = null,
    ): ReportData {
        $nodes = [];
        $pairs = [];
        $details = [];
        $providers = [];
        foreach ($edges as [$from, $to, $ordinaryCount, $wiringCount]) {
            $nodes[$from] = $from;
            $nodes[$to] = $to;
            $pairs[] = [$from, $to];
            $sources = [];
            for ($number = 1; $number <= $ordinaryCount; $number++) {
                $sources[] = sprintf('%s\\To%sFrom%d', $from, $to, $number);
            }
            for ($number = 1; $number <= $wiringCount; $number++) {
                $providers[] = $sources[] = sprintf('%s\\To%sProvider%d', $from, $to, $number);
            }
            $details[] = [
                'from' => $from,
                'to' => $to,
                'classDependencies' => array_map(
                    static fn (string $source): array => ['from' => $source, 'to' => $to . '\\Target', 'evidence' => []],
                    $sources,
                ),
            ];
        }

        $metrics = $this->metrics(array_values($nodes));

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            $cycles,
            new DependencyGraph(array_values($nodes), $pairs, $details),
            cycleBaselineComparison: $comparison,
            wiringClasses: $wiringClasses ?? $providers,
        );
    }

    private function cycleSection(string $markdown): string
    {
        $start = strpos($markdown, '## Circular Dependencies');
        self::assertNotFalse($start);
        $end = strpos($markdown, '## Dependency Hotspots', $start);
        self::assertNotFalse($end);

        return substr($markdown, $start, $end - $start);
    }

    /**
     * 循環の中の依存の表から、見出しを除いたデータ行を取り出す。
     *
     * @return list<string>
     */
    private function edgeRows(string $markdown): array
    {
        return array_values(array_filter(
            explode("\n", $this->cycleSection($markdown)),
            static fn (string $line): bool => str_starts_with($line, '| `'),
        ));
    }

    private function portalCycles(string $output): string
    {
        $start = strpos($output, 'id="panel-cycles"');
        self::assertNotFalse($start);
        $end = strpos($output, '</section>', $start);
        self::assertNotFalse($end);

        return substr($output, $start, $end - $start);
    }

    /**
     * Hub と S01..Sn が互いに依存する循環（Hub から2、Hub へ1）。
     *
     * @param list<array{string, string, int}> $extraEdges
     */
    private function hub(int $spokes, array $extraEdges = []): ReportData
    {
        $edges = $extraEdges;
        $components = ['Hub'];
        for ($number = 1; $number <= $spokes; $number++) {
            $name = sprintf('S%02d', $number);
            $components[] = $name;
            $edges[] = ['Hub', $name, 2];
            $edges[] = [$name, 'Hub', 1];
        }

        return $this->data($edges, [$components]);
    }

    /**
     * @param list<array{string, string, int}> $edges [依存元, 依存先, クラス依存の数]
     * @param list<list<string>> $cycles
     */
    private function data(array $edges, array $cycles): ReportData
    {
        $nodes = [];
        $pairs = [];
        $details = [];
        foreach ($edges as [$from, $to, $count]) {
            $nodes[$from] = $from;
            $nodes[$to] = $to;
            $pairs[] = [$from, $to];
            $classDependencies = [];
            for ($number = 1; $number <= $count; $number++) {
                $classDependencies[] = [
                    'from' => sprintf('%s\\From%d', $from, $number),
                    'to' => sprintf('%s\\To%d', $to, $number),
                    'evidence' => [['kind' => 'new', 'file' => $from . '.php', 'line' => $number]],
                ];
            }
            $details[] = ['from' => $from, 'to' => $to, 'classDependencies' => $classDependencies];
        }

        $metrics = $this->metrics(array_values($nodes));

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            $cycles,
            new DependencyGraph(array_values($nodes), $pairs, $details),
        );
    }

    /**
     * @param list<string> $names
     * @return list<ComponentMetrics>
     */
    private function metrics(array $names): array
    {
        return array_map(
            static fn (string $name): ComponentMetrics => new ComponentMetrics(
                component: new Component($name, []),
                ca: 1,
                ce: 1,
                instability: 0.5,
                abstractness: 0.5,
                distance: 0.0,
                zone: Zone::None,
            ),
            $names,
        );
    }
}
