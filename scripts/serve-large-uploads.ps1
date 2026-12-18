# Starts the Laravel dev server with upload limits that match the 200 MB textbook limit, without editing php.ini.
# Usage:  powershell -File scripts/serve-large-uploads.ps1 [-Port 8000]
# The limits are passed as -d flags to the built-in server directly: `php artisan serve` does not reliably hand
# PHP_INI_SCAN_DIR to the server process it starts, so the old limits stayed in force.
param([int]$Port = 8000, [string]$HostName = '127.0.0.1')
$root = Split-Path -Parent $PSScriptRoot
$public = Join-Path $root 'public'
$router = Join-Path $root 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
Set-Location $public
$env:PHP_CLI_SERVER_WORKERS = '4'
php -d upload_max_filesize=210M -d post_max_size=220M -d memory_limit=1G -d max_input_time=600 -d max_execution_time=600 `
    -r "echo 'upload_max_filesize=' . ini_get('upload_max_filesize') . '  post_max_size=' . ini_get('post_max_size') . PHP_EOL;"
php -d upload_max_filesize=210M -d post_max_size=220M -d memory_limit=1G -d max_input_time=600 -d max_execution_time=600 `
    -S "${HostName}:${Port}" $router
