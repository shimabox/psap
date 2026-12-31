<?php

declare(strict_types=1);

namespace Psap\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

/**
 * bin/psap を別プロセスで動かし、メモリ上限の適用とメモリ不足の案内を確かめる。
 */
final class MemoryLimitProcessTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';
    private const string PREPEND_DIR = __DIR__ . '/../Fixtures/MemoryLimit';
    private const string SIMPLE_PROJECT = 'tests/Fixtures/SimpleProject';
    private const string GUIDE_FIRST_LINE = 'メモリが足りず、解析を完了できませんでした。';

    private string $finalLimitFile;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'psap-final-limit-');
        self::assertNotFalse($file);
        $this->finalLimitFile = $file;
    }

    protected function tearDown(): void
    {
        unlink($this->finalLimitFile);
    }

    public function testGuidesToRemediesOnceWhenMemoryIsExhausted(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(['analyze', 'src/', '--memory-limit=6M']);

        self::assertSame(255, $exitCode);
        self::assertSame(1, substr_count(
            $stderr,
            "メモリが足りず、解析を完了できませんでした。\n"
            . "--memory-limit で上限を増やすか（例: --memory-limit=4G、無制限は --memory-limit=-1）、--exclude で解析対象を減らしてください。\n",
        ));
        self::assertStringNotContainsString(self::GUIDE_FIRST_LINE, $stdout);
    }

    public function testDoesNotGuideWhenAnalysisSucceeds(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(['analyze', self::SIMPLE_PROJECT]);

        self::assertSame(0, $exitCode);
        self::assertAnalysisCompleted($stdout);
        self::assertNoGuide($stdout, $stderr);
    }

    public function testAcceptsUnlimitedFromCommandLine(): void
    {
        [$exitCode, $stdout] = $this->runPsap(['analyze', self::SIMPLE_PROJECT, '--memory-limit=-1']);

        self::assertSame(0, $exitCode);
        self::assertAnalysisCompleted($stdout);
    }

    #[RequiresPhp('>= 8.5')]
    #[DataProvider('cappedLimitProvider')]
    public function testReportsActualLimitWhenCappedByMaxMemoryLimit(string $limit): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT, '--format', 'json', '--memory-limit=' . $limit],
            ['memory_limit=32M', 'max_memory_limit=768M'],
            'record-final-limit.php',
        );

        self::assertSame(0, $exitCode);
        self::assertSame('768M', file_get_contents($this->finalLimitFile));
        self::assertStringContainsString('768M', $stderr);
        self::assertStringContainsString('--memory-limit', $stderr);
        self::assertJsonAnalysisCompleted($stdout);
        self::assertStringNotContainsString('Failed to set memory_limit', $stdout);
        self::assertStringNotContainsString('Failed to set memory_limit', $stderr);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cappedLimitProvider(): iterable
    {
        yield 'larger unit' => ['2G'];
        yield 'unlimited' => ['-1'];
        yield 'just above the cap' => ['769M'];
        yield 'same number in a larger unit' => ['768G'];
    }

    #[RequiresPhp('>= 8.5')]
    #[DataProvider('limitWithinCapProvider')]
    public function testAppliesLimitWithinMaxMemoryLimitSilently(string $limit, string $expectedFinalLimit): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT, '--memory-limit=' . $limit],
            ['memory_limit=32M', 'max_memory_limit=512M'],
            'record-final-limit.php',
        );

        self::assertSame(0, $exitCode);
        self::assertAnalysisCompleted($stdout);
        self::assertSame($expectedFinalLimit, file_get_contents($this->finalLimitFile));
        self::assertStringNotContainsString('--memory-limit', $stdout);
        self::assertStringNotContainsString('--memory-limit', $stderr);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function limitWithinCapProvider(): iterable
    {
        yield 'same as the cap' => ['512M', '512M'];
        yield 'below the cap' => ['511M', '511M'];
    }

    #[RequiresPhp('>= 8.5')]
    public function testRaisesSilentlyUpToMaxMemoryLimitWhenOptionIsOmitted(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT, '--format', 'json'],
            ['memory_limit=32M', 'max_memory_limit=512M'],
            'record-final-limit.php',
        );

        self::assertSame(0, $exitCode);
        self::assertSame('512M', file_get_contents($this->finalLimitFile));
        self::assertJsonAnalysisCompleted($stdout);
        self::assertStringNotContainsString('Failed to set memory_limit', $stdout);
        self::assertStringNotContainsString('Failed to set memory_limit', $stderr);
        self::assertStringNotContainsString('--memory-limit', $stdout);
        self::assertStringNotContainsString('--memory-limit', $stderr);
    }

    #[DataProvider('unusableLimitProvider')]
    public function testRejectsUnusableLimitWithoutPhpWarnings(string $limit): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(['analyze', self::SIMPLE_PROJECT, '--memory-limit=' . $limit]);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('--memory-limit', $stderr);
        self::assertStringNotContainsString('value is out of range', $stderr);
        self::assertNoGuide($stdout, $stderr);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableLimitProvider(): iterable
    {
        yield 'below the current usage' => ['1M'];
        yield 'out of range' => ['17179869185G'];
        yield 'not a number' => ['abc'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('exitWithoutGuideProvider')]
    public function testDoesNotGuideWhenExitingForOtherReasons(array $arguments, int $expectedExitCode, string $expectedStdout): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap($arguments);

        self::assertSame($expectedExitCode, $exitCode);
        self::assertStringContainsString($expectedStdout, $stdout);
        self::assertNoGuide($stdout, $stderr);
    }

    /**
     * @return iterable<string, array{list<string>, int, string}>
     */
    public static function exitWithoutGuideProvider(): iterable
    {
        yield 'version' => [['--version'], 0, 'psap'];
        yield 'help' => [['analyze', '--help'], 0, '--memory-limit=-1'];
        yield 'cycle found' => [['analyze', 'tests/Fixtures/CyclicProject', '--fail-on-cycle'], 1, ''];
        yield 'missing path' => [['analyze', 'tests/Fixtures/does-not-exist'], 2, ''];
    }

    public function testDoesNotGuideWhenAnotherFatalErrorMentionsMemorySize(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT],
            prependFile: 'uncaught-error.php',
        );

        self::assertSame(255, $exitCode);
        self::assertStringContainsString('Uncaught Error: 処理に失敗しました: Allowed memory size', $stdout);
        self::assertNoGuide($stdout, $stderr);
    }

    public function testDoesNotGuideWhenLastErrorIsNotFatal(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT],
            prependFile: 'similar-warning.php',
        );

        self::assertSame(0, $exitCode);
        self::assertNoGuide($stdout, $stderr);
    }

    public function testKeepsOutputCleanWhenThereIsNoLastError(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runPsap(
            ['analyze', self::SIMPLE_PROJECT, '--format', 'json'],
            prependFile: 'no-last-error.php',
        );

        self::assertSame(0, $exitCode);
        self::assertJsonAnalysisCompleted($stdout);
        self::assertNoGuide($stdout, $stderr);
    }

    /**
     * bin/psap を実行し、終了コード・標準出力・標準エラーを返す。
     *
     * 出力はパイプではなく一時ファイルで受ける。量が多くても子プロセスが書き込みで止まらない。
     *
     * @param list<string> $arguments
     * @param list<string> $iniSettings 既定の設定に足す設定（同じ項目はこちらを優先する）
     * @param string|null $prependFile 先に読ませる tests/Fixtures/MemoryLimit のファイル名
     * @return array{int, string, string}
     */
    private function runPsap(array $arguments, array $iniSettings = [], ?string $prependFile = null): array
    {
        $iniSettings = [
            'memory_limit=128M',
            'max_memory_limit=-1',
            // 小さい値だと、メモリ不足のときに案内を出す前に PHP が強制終了することがあるため、既定に戻す
            'memory_hard_limit_percent=-1',
            'error_reporting=-1',
            'display_errors=1',
            'log_errors=0',
            ...$iniSettings,
        ];
        if ($prependFile !== null) {
            $iniSettings[] = 'auto_prepend_file=' . self::PREPEND_DIR . '/' . $prependFile;
        }

        $command = [PHP_BINARY];
        foreach ($iniSettings as $iniSetting) {
            array_push($command, '-d', $iniSetting);
        }

        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);

        $process = proc_open(
            [...$command, 'bin/psap', ...$arguments],
            [['file', '/dev/null', 'r'], $stdout, $stderr],
            $pipes,
            self::ROOT,
            [...getenv(), 'PSAP_TEST_FINAL_LIMIT_FILE' => $this->finalLimitFile],
        );
        self::assertIsResource($process);
        $exitCode = proc_close($process);

        return [$exitCode, $this->readFromStart($stdout), $this->readFromStart($stderr)];
    }

    /**
     * @param resource $stream
     */
    private function readFromStart($stream): string
    {
        rewind($stream);
        $contents = stream_get_contents($stream);
        self::assertNotFalse($contents);

        return $contents;
    }

    private static function assertAnalysisCompleted(string $stdout): void
    {
        self::assertStringContainsString('Files: discovered=12, analyzed=12, excluded=0, skipped=0', $stdout);
        self::assertStringContainsString('Statistics: mean(D)=', $stdout);
    }

    private static function assertJsonAnalysisCompleted(string $stdout): void
    {
        /** @var array{fileCoverage: array{analyzed: int}} $report */
        $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(12, $report['fileCoverage']['analyzed']);
    }

    private static function assertNoGuide(string $stdout, string $stderr): void
    {
        self::assertStringNotContainsString(self::GUIDE_FIRST_LINE, $stdout);
        self::assertStringNotContainsString(self::GUIDE_FIRST_LINE, $stderr);
    }
}
