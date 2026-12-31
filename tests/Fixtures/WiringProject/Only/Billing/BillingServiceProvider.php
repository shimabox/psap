<?php

declare(strict_types=1);

namespace Fixture\Wiring\Only\Billing;

use Fixture\Wiring\Only\Infra\SqlInvoiceRepository;
use Illuminate\Support\ServiceProvider;

// Billing→Infra がDIコンテナへの登録を担うクラスからだけの循環を作るためのフィクスチャ
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepository::class, SqlInvoiceRepository::class);
    }
}
