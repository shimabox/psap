<?php

declare(strict_types=1);

namespace Fixture\Wiring\Shortcut\B;

use Fixture\Wiring\Shortcut\A\A1;
use Illuminate\Support\ServiceProvider;

// A→B→C→A がふつうの依存で、B→A だけがDIコンテナへの登録を担うクラスからの循環を作るためのフィクスチャ
final class BServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(A1::class);
    }
}
