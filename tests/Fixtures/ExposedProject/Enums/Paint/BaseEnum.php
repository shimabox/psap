<?php

declare(strict_types=1);

namespace Fixture\Exposed\Enums\Paint;

// 何も継承しない自前の基底クラス。--enum-base で名指しする場合の確認用フィクスチャ
abstract class BaseEnum
{
    final public function __construct(public readonly string $value)
    {
    }
}
