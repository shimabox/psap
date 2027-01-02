<?php

declare(strict_types=1);

namespace Fixture\Exposed\Enums\Shop;

use Fixture\Exposed\Enums\Order\OrderStatus;
use Fixture\Exposed\Enums\Paint\Color;

final class Cart
{
    public function __construct(
        public readonly OrderStatus $status,
        public readonly Color $color,
    ) {
    }
}
