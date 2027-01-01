<?php

declare(strict_types=1);

namespace Fixture\Wiring\Mixed\Billing;

// Billing→Infra に、DIコンテナへの登録を担うクラスからの依存とふつうの依存が混ざる循環を作るためのフィクスチャ
interface InvoiceRepository
{
    public function save(string $invoice): void;
}
