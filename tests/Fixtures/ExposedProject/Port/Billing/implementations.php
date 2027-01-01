<?php

declare(strict_types=1);

namespace Fixture\Exposed\Port\Billing;

// PaymentGateway の裏にある具象クラス10個。コンポーネントの外からは参照されない
final class CardGateway implements PaymentGateway
{
    public function pay(int $amount): void
    {
    }
}

final class CardNumber
{
}

final class CardToken
{
}

final class CardClient
{
}

final class CardResponse
{
}

final class Receipt
{
}

final class ReceiptNumber
{
}

final class Refund
{
}

final class RefundPolicy
{
}

final class RetryPolicy
{
}
