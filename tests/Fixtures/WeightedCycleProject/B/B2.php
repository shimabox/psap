<?php

declare(strict_types=1);

namespace Fixture\WeightedCycle\B;

use Fixture\WeightedCycle\C\C1;

// A→B が3、B→A・B→C・C→A が1ずつの循環（向きごとの依存の数が違う循環）を作るためのフィクスチャ
final class B2
{
    public function useC(C1 $c1): void
    {
    }
}
