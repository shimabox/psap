<?php

declare(strict_types=1);

namespace Fixture\Wiring\BaseProvider\Infra;

use Fixture\Wiring\BaseProvider\Billing\InvoiceRepository;

// 自前の抽象クラスを挟んで既知の基底クラスを継承する場合の確認用フィクスチャ
final class SqlInvoiceRepository implements InvoiceRepository
{
    public function save(string $invoice): void
    {
    }
}
