<?php

declare(strict_types=1);

namespace Fixture\Wiring\NameOnly\Billing;

use Fixture\Wiring\NameOnly\Infra\SqlInvoiceRepository;

// 名前が ServiceProvider で終わるだけのクラスを、DIコンテナへの登録を担うクラスにしないことの確認用フィクスチャ
final class BillingServiceProvider
{
    public function repositoryClass(): string
    {
        return SqlInvoiceRepository::class;
    }
}
