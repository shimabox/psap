<?php

declare(strict_types=1);

namespace Fixture\Wiring\VendorBase\Infra;

use Fixture\Wiring\VendorBase\Billing\InvoiceRepository;

// 既定の一覧にない、解析対象外の基底クラスを --composition-root で名指しする場合の確認用フィクスチャ
final class SqlInvoiceRepository implements InvoiceRepository
{
    public function save(string $invoice): void
    {
    }
}
