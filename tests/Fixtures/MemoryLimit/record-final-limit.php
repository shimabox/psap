<?php

// 終了時の memory_limit を、環境変数で渡されたファイルへ書く。
// ini_get の値と確保できる量は食い違うことがあるため、64MB を確保できたときだけ書く。

declare(strict_types=1);

register_shutdown_function(static function (): void {
    str_repeat("\0", 64 * 1024 * 1024);

    file_put_contents((string) getenv('PSAP_TEST_FINAL_LIMIT_FILE'), ini_get('memory_limit'));
});
