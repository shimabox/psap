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
 * オプションを付けないときの出力を固定するテスト。
 *
 * 期待値は `tests/Fixtures/DefaultOutput/フィクスチャ名/`。解析したパスは `{PROJECT}` に置き換えてある。
 */
final class DefaultOutputTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures';

    private string $originalMemoryLimit;

    protected function setUp(): void
    {
        $this->originalMemoryLimit = ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->originalMemoryLimit);
    }

    #[DataProvider('byteForByteProvider')]
    public function testRendersTheSameBytes(string $project, string $format, int $verbosity, string $expectedFile): void
    {
        self::assertSame(
            $this->expected($project, $expectedFile),
            $this->analyze($project, ['--format' => $format], $verbosity),
        );
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function byteForByteProvider(): iterable
    {
        $normal = OutputInterface::VERBOSITY_NORMAL;
        $verbose = OutputInterface::VERBOSITY_VERBOSE;

        foreach (['CyclicProject', 'WeightedCycleProject'] as $project) {
            yield $project . ' text' => [$project, 'text', $normal, 'text.txt'];
            yield $project . ' text -v' => [$project, 'text', $verbose, 'text-verbose.txt'];
            // -v で増えるのは、解析対象外依存の詳細と、利用元から見える抽象度の節とその注記。
            // この2つのフィクスチャは解析対象外依存が0件なので、後のほうだけが増える
            yield $project . ' markdown' => [$project, 'markdown', $normal, 'markdown.md'];
            yield $project . ' markdown -v' => [$project, 'markdown', $verbose, 'markdown-verbose.md'];
            yield $project . ' mermaid' => [$project, 'mermaid', $normal, 'mermaid.mmd'];
            yield $project . ' plantuml' => [$project, 'plantuml', $normal, 'plantuml.puml'];
        }
    }

    #[DataProvider('projectProvider')]
    public function testJsonKeepsTheSameValues(string $project): void
    {
        $actual = $this->decode($this->analyze($project, ['--format' => 'json']));

        // 期待値を保存した後に足したキー。ここに並べたもののほかは、増えても変わってもいけない
        unset($actual['wiring'], $actual['classEnums']);
        foreach (array_keys($actual['components']) as $component) {
            unset(
                $actual['components'][$component]['exposedTypeCount'],
                $actual['components'][$component]['exposedAbstractness'],
                $actual['components'][$component]['exposedDistance'],
                $actual['components'][$component]['exposedZone'],
            );
        }
        foreach (array_keys($actual['cycleGroups']) as $group) {
            unset($actual['cycleGroups'][$group]['wiringOnly']);
            foreach (array_keys($actual['cycleGroups'][$group]['edges']) as $edge) {
                unset($actual['cycleGroups'][$group]['edges'][$edge]['wiringCount']);
            }
        }

        self::assertSame($this->decode($this->expected($project, 'report.json')), $actual);
    }

    #[DataProvider('projectProvider')]
    public function testGeneratesTheSameCycleBaselineBytes(string $project): void
    {
        $baselinePath = sys_get_temp_dir() . '/psap-default-output-' . uniqid() . '.json';

        try {
            $this->analyze($project, ['--generate-cycle-baseline' => $baselinePath]);

            self::assertStringEqualsFile($baselinePath, $this->expected($project, 'cycle-baseline.json'));
        } finally {
            @unlink($baselinePath);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function projectProvider(): iterable
    {
        yield 'CyclicProject' => ['CyclicProject'];
        yield 'WeightedCycleProject' => ['WeightedCycleProject'];
    }

    /**
     * @param array<string, string> $options
     */
    private function analyze(string $project, array $options, int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
    {
        $application = new Application('psap', 'test');
        $application->add(new AnalyzeCommand());
        $tester = new CommandTester($application->find('analyze'));
        $path = self::FIXTURES . '/' . $project;

        $exitCode = $tester->execute(
            ['paths' => [$path], '--depth' => '3', ...$options],
            ['verbosity' => $verbosity, 'capture_stderr_separately' => true],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('', $tester->getErrorOutput());

        return str_replace($path, '{PROJECT}', $tester->getDisplay());
    }

    private function expected(string $project, string $file): string
    {
        $expected = file_get_contents(sprintf('%s/DefaultOutput/%s/%s', self::FIXTURES, $project, $file));
        self::assertIsString($expected);

        return $expected;
    }

    /**
     * @return array{
     *     components: array<int, array<string, bool|float|int|string|list<array{fqcn: string, kind: string}>|null>>,
     *     wiring?: array<string, bool|int|list<string>>,
     *     classEnums?: array<string, int|list<string>>,
     *     cycleGroups: array<int, array{wiringOnly?: bool, edges: array<int, array<string, bool|int|string>>}>,
     * }
     */
    private function decode(string $json): array
    {
        /**
         * @var array{
         *     components: array<int, array<string, bool|float|int|string|list<array{fqcn: string, kind: string}>|null>>,
         *     wiring?: array<string, bool|int|list<string>>,
         *     classEnums?: array<string, int|list<string>>,
         *     cycleGroups: array<int, array{wiringOnly?: bool, edges: array<int, array<string, bool|int|string>>}>,
         * } $decoded
         */
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
