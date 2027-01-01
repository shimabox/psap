<?php

declare(strict_types=1);

namespace Fixture\Wiring\Mixed\Billing;

use Fixture\Wiring\Mixed\Infra\SqlInvoiceRepository;

// Billing→Infra に、DIコンテナへの登録を担うクラスからの依存とふつうの依存が混ざる循環を作るためのフィクスチャ
final class InvoiceExporter
{
    public function export(SqlInvoiceRepository $repository): void
    {
    }
}
