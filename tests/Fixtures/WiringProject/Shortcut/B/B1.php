<?php

declare(strict_types=1);

namespace Fixture\Wiring\Shortcut\B;

use Fixture\Wiring\Shortcut\C\C1;

// A→B→C→A がふつうの依存で、B→A だけがDIコンテナへの登録を担うクラスからの循環を作るためのフィクスチャ
final class B1
{
    public function useC(C1 $c1): void
    {
    }
}
