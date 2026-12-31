<?php

declare(strict_types=1);

namespace Fixture\WeightedCycle\A;

use Fixture\WeightedCycle\B\B1;
use Fixture\WeightedCycle\B\B2;
use Fixture\WeightedCycle\B\B3;

// A→B が3、B→A・B→C・C→A が1ずつの循環（向きごとの依存の数が違う循環）を作るためのフィクスチャ
final class A1
{
    public function useAll(B1 $b1, B2 $b2, B3 $b3): void
    {
    }
}
