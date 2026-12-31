<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Report;

use PHPUnit\Framework\TestCase;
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
            ['from' => 'S01', 'to' => 'Hub', 'classDependencyCount' => 1, 'reverseCount' => 2, 'inRepresentativePath' => true],
            ['from' => 'Hub', 'to' => 'S01', 'classDependencyCount' => 2, 'reverseCount' => 1, 'inRepresentativePath' => true],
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

        $metrics = array_map(
            static fn (string $name): ComponentMetrics => new ComponentMetrics(
                component: new Component($name, []),
                ca: 1,
                ce: 1,
                instability: 0.5,
                abstractness: 0.5,
                distance: 0.0,
                zone: Zone::None,
            ),
            array_values($nodes),
        );

        return new ReportData(
            $metrics,
            MetricsSummary::from($metrics),
            [],
            $cycles,
            new DependencyGraph(array_values($nodes), $pairs, $details),
        );
    }
}
