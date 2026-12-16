#!/usr/bin/env sh
# Starts the Laravel dev server with upload limits that match the 200 MB textbook limit, without editing php.ini.
# Usage: sh scripts/serve-large-uploads.sh [port]
# Limits go straight to the built-in server as -d flags: `php artisan serve` does not reliably pass PHP_INI_SCAN_DIR on.
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT/public" || exit 1
FLAGS="-d upload_max_filesize=210M -d post_max_size=220M -d memory_limit=1G -d max_input_time=600 -d max_execution_time=600"
# shellcheck disable=SC2086
php $FLAGS -r "echo 'upload_max_filesize=' . ini_get('upload_max_filesize') . '  post_max_size=' . ini_get('post_max_size') . PHP_EOL;"
# shellcheck disable=SC2086
exec php $FLAGS -S "127.0.0.1:${1:-8000}" "$ROOT/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
