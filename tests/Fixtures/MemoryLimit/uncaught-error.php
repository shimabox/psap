<?php

// メモリ不足ではないが、メッセージの途中に同じ文言を含む E_ERROR で落ちる analyze コマンド。

declare(strict_types=1);

namespace Psap\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

require_once __DIR__ . '/../../../vendor/autoload.php';

final class AnalyzeCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('analyze')
            ->addArgument('paths', InputArgument::REQUIRED | InputArgument::IS_ARRAY);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        throw new \Error('処理に失敗しました: Allowed memory size');
    }
}
