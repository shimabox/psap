<?php

declare(strict_types=1);

namespace Fixture\Wiring\Shortcut\C;

use Fixture\Wiring\Shortcut\A\A1;

// A→B→C→A がふつうの依存で、B→A だけがDIコンテナへの登録を担うクラスからの循環を作るためのフィクスチャ
final class C1
{
    public function useA(A1 $a1): void
    {
    }
}
