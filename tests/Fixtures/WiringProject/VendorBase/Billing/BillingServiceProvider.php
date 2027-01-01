<?php

declare(strict_types=1);

namespace Fixture\Wiring\VendorBase\Billing;

use Fixture\Vendor\PackageServiceProvider;
use Fixture\Wiring\VendorBase\Infra\SqlInvoiceRepository;

// 既定の一覧にない、解析対象外の基底クラスを --composition-root で名指しする場合の確認用フィクスチャ
final class BillingServiceProvider extends PackageServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepository::class, SqlInvoiceRepository::class);
    }
}
