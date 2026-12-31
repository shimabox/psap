<?php

declare(strict_types=1);

namespace Fixture\Wiring\Only\Infra;

use Fixture\Wiring\Only\Billing\InvoiceRepository;

// Billing→Infra がDIコンテナへの登録を担うクラスからだけの循環を作るためのフィクスチャ
final class SqlInvoiceRepository implements InvoiceRepository
{
    public function save(string $invoice): void
    {
    }
}
