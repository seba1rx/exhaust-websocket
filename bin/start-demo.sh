#!/usr/bin/env bash
# Levanta la demo sobre el package: app exhaust en :8090 (PHP) y Centrifugo con wss en :8443.
# Necesita una base MySQL de pruebas: WS_DB_DSN, WS_DB_USER y WS_DB_PASSWORD (exhaust_websocket_test o engeen_test).
set -euo pipefail
cd "$(dirname "$0")/.."

export WS_VAR_DIR="${WS_VAR_DIR:-$PWD/var}" APP_PORT="${APP_PORT:-8090}" WS_PORT="${WS_PORT:-8443}" WS_INTERNAL_PORT="${WS_INTERNAL_PORT:-8444}"

[ -x var/bin/centrifugo ] || bin/get-centrifugo.sh
[ -d vendor ] || composer install --no-interaction
[ -d node_modules ] || npm ci
php bin/setup.php
php demo/bin/db.php migrate

var/bin/centrifugo checkconfig -c "$WS_VAR_DIR/centrifugo.json"

# localhost, no 127.0.0.1: exhaust pone el dominio de la cookie de sesión desde SERVER_NAME
PHP_CLI_SERVER_WORKERS="${PHP_WORKERS:-8}" php -S "localhost:$APP_PORT" demo/router.php >"$WS_VAR_DIR/log/php.log" 2>&1 &
PHP_PID=$!
trap 'pkill -P $PHP_PID 2>/dev/null || true; kill $PHP_PID 2>/dev/null || true' EXIT

echo "Abre http://localhost:$APP_PORT  (la primera vez acepta el certificado en https://localhost:$WS_PORT)"
var/bin/centrifugo -c "$WS_VAR_DIR/centrifugo.json"
