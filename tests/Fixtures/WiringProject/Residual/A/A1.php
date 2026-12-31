<?php

declare(strict_types=1);

namespace Fixture\Wiring\Residual\A;

use Fixture\Wiring\Residual\B\B1;

// DIコンテナへの登録を担うクラスからの依存（B→C）を除くと、A・B・C の循環が A・B に縮むフィクスチャ
final class A1
{
    public function useB(B1 $b1): void
    {
    }
}
