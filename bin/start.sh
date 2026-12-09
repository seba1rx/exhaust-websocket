#!/usr/bin/env bash
# Levanta el prototipo: PHP en :8090 y Centrifugo con wss en :8443 (API interna en :8444).
set -euo pipefail
cd "$(dirname "$0")/.."

export WS_VAR_DIR="${WS_VAR_DIR:-$PWD/var}" APP_PORT="${APP_PORT:-8090}" WS_PORT="${WS_PORT:-8443}" WS_INTERNAL_PORT="${WS_INTERNAL_PORT:-8444}"

[ -x var/bin/centrifugo ] || bin/get-centrifugo.sh
[ -d node_modules ] || npm ci
php bin/setup.php

var/bin/centrifugo checkconfig -c "$WS_VAR_DIR/centrifugo.json"

# varios workers: /call espera la respuesta que llega en otra petición
PHP_CLI_SERVER_WORKERS="${PHP_WORKERS:-8}" php -S "127.0.0.1:$APP_PORT" prototype/router.php >"$WS_VAR_DIR/log/php.log" 2>&1 &
PHP_PID=$!
# los workers de php -S son hijos: hay que terminarlos también
trap 'pkill -P $PHP_PID 2>/dev/null || true; kill $PHP_PID 2>/dev/null || true' EXIT

echo "Abre http://localhost:$APP_PORT  (la primera vez acepta el certificado en https://localhost:$WS_PORT)"
var/bin/centrifugo -c "$WS_VAR_DIR/centrifugo.json"
