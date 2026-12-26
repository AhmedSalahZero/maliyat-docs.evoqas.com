#!/bin/bash
# An empty test database, one company and a local server. See README.md.
set -e
cd "$(dirname "$0")/../.."
export DB_DATABASE="${BROWSER_DB:-maliyat_docs_test_d}" MAIL_MAILER=log QUEUE_CONNECTION=sync SESSION_DRIVER=file XDEBUG_MODE=off
export APP_URL="http://127.0.0.1:${BROWSER_PORT:-8123}" PHP_CLI_SERVER_WORKERS=4
[[ "$DB_DATABASE" == *_test* ]] || { echo "The database name must contain _test"; exit 1; }
php8.4 artisan migrate:fresh --force --quiet
php8.4 tests/Browser/seed.php
[ "$1" = reset ] && exit 0
exec php8.4 artisan serve --no-reload --port="${BROWSER_PORT:-8123}"
