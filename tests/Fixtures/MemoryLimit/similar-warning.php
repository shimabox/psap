<?php

// メモリ不足と同じ文言で始まる、E_ERROR ではないエラーを最後に残す。

declare(strict_types=1);

register_shutdown_function(static function (): void {
    @trigger_error('Allowed memory size of 1 bytes exhausted', E_USER_WARNING);
});
