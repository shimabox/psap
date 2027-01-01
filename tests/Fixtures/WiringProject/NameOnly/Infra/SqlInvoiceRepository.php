<?php

declare(strict_types=1);

namespace Fixture\Wiring\NameOnly\Infra;

use Fixture\Wiring\NameOnly\Billing\InvoiceRepository;

// 名前が ServiceProvider で終わるだけのクラスを、DIコンテナへの登録を担うクラスにしないことの確認用フィクスチャ
final class SqlInvoiceRepository implements InvoiceRepository
{
    public function save(string $invoice): void
    {
    }
}
