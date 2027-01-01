<?php

declare(strict_types=1);

namespace Fixture\Wiring\BaseProvider\Billing;

use Fixture\Wiring\BaseProvider\Infra\SqlInvoiceRepository;
use Fixture\Wiring\BaseProvider\Support\BaseServiceProvider;

// 自前の抽象クラスを挟んで既知の基底クラスを継承する場合の確認用フィクスチャ
final class BillingServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepository::class, SqlInvoiceRepository::class);
    }
}
