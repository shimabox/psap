<?php

declare(strict_types=1);

namespace Fixture\Wiring\NameOnly\Billing;

// 名前が ServiceProvider で終わるだけのクラスを、DIコンテナへの登録を担うクラスにしないことの確認用フィクスチャ
interface InvoiceRepository
{
    public function save(string $invoice): void;
}
