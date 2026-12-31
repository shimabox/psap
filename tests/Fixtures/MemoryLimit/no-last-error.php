<?php

// 最後のエラーがない状態で終了させる。

declare(strict_types=1);

register_shutdown_function(static function (): void {
    error_clear_last();
});
