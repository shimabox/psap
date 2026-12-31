<?php

declare(strict_types=1);

namespace Fixture\Wiring\Residual\B;

use Fixture\Wiring\Residual\C\C1;
use Illuminate\Support\ServiceProvider;

// DIコンテナへの登録を担うクラスからの依存（B→C）を除くと、A・B・C の循環が A・B に縮むフィクスチャ
final class BServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(C1::class);
    }
}
