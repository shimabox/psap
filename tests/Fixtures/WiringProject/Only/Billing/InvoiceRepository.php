<?php

declare(strict_types=1);

namespace Fixture\Wiring\Only\Billing;

// Billing→Infra がDIコンテナへの登録を担うクラスからだけの循環を作るためのフィクスチャ
interface InvoiceRepository
{
    public function save(string $invoice): void;
}
