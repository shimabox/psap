<?php

declare(strict_types=1);

namespace Fixture\Wiring\Shortcut\A;

use Fixture\Wiring\Shortcut\B\B1;

// A→B→C→A がふつうの依存で、B→A だけがDIコンテナへの登録を担うクラスからの循環を作るためのフィクスチャ
final class A1
{
    public function useB(B1 $b1): void
    {
    }
}
