<?php

declare(strict_types=1);

namespace Fixture\Wiring\Mixed\Infra;

use Fixture\Wiring\Mixed\Billing\InvoiceRepository;

// Billing→Infra に、DIコンテナへの登録を担うクラスからの依存とふつうの依存が混ざる循環を作るためのフィクスチャ
final class SqlInvoiceRepository implements InvoiceRepository
{
    public function save(string $invoice): void
    {
    }
}
