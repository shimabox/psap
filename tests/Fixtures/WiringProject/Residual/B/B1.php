<?php

declare(strict_types=1);

namespace Fixture\Wiring\Residual\B;

use Fixture\Wiring\Residual\A\A1;

// DIコンテナへの登録を担うクラスからの依存（B→C）を除くと、A・B・C の循環が A・B に縮むフィクスチャ
final class B1
{
    public function useA(A1 $a1): void
    {
    }
}
