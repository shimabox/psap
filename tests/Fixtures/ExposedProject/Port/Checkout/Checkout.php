<?php

declare(strict_types=1);

namespace Fixture\Exposed\Port\Checkout;

use Fixture\Exposed\Port\Billing\PaymentGateway;

// どのコンポーネントからも参照されない側
final class Checkout
{
    public function __construct(private readonly PaymentGateway $gateway)
    {
    }

    public function complete(int $amount): void
    {
        $this->gateway->pay($amount);
    }
}
