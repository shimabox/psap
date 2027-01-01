<?php

declare(strict_types=1);

namespace Fixture\Exposed\Port\Billing;

// 実装をインターフェイスの裏に隠し、外からはインターフェイスだけが参照される場合の確認用フィクスチャ
interface PaymentGateway
{
    public function pay(int $amount): void;
}
