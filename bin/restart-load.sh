#!/usr/bin/env bash
# Reinicio masivo: N clientes conectados a la demo (PHP + MySQL), se reinicia Centrifugo y se mide la recuperación.
# Uso: bin/restart-load.sh [conexiones] [graceful|crash] [segundos con Centrifugo abajo]
# Necesita una base de pruebas: WS_DB_DSN, WS_DB_USER y WS_DB_PASSWORD (exhaust_websocket_test o engeen_test).
# Puertos propios: 8390 (la app), 8743 (wss) y 8744 (API interna).
# LIMIT=<n>: pone un proxy de admisión (tests/limit-proxy.mjs) delante de PHP, con un tope de <n> pedidos en curso;
# lo que pasa del tope recibe 503 de inmediato en vez de esperar en la cola. PHP queda en el 8391.
set -euo pipefail
cd "$(dirname "$0")/.."
export WS_VAR_DIR="$PWD/var/restart" APP_PORT=8390 WS_PORT=8743 WS_INTERNAL_PORT=8744 PHP_WORKERS="${PHP_WORKERS:-16}"
export WS_CENTRIFUGO_BIN="$PWD/var/bin/centrifugo"
# un usuario de la demo por cliente (cada uno con su sesión) y sin el límite de tickets por usuario: es solo para medir
export WS_DEMO_LOAD_USERS="${1:-1000}" WS_TICKET_LIMIT=1000000

[ -x "$WS_CENTRIFUGO_BIN" ] || bin/get-centrifugo.sh
rm -rf var/restart && mkdir -p var/restart
php bin/setup.php
php demo/bin/db.php migrate
php demo/bin/db.php reset

# localhost, no 127.0.0.1: es el origen permitido
PHP_PORT="$APP_PORT"
if [ -n "${LIMIT:-}" ]; then PHP_PORT=8391; fi
PHP_CLI_SERVER_WORKERS="$PHP_WORKERS" php -d "opcache.enable_cli=${PHP_OPCACHE:-0}" -S "localhost:$PHP_PORT" demo/router.php >"$WS_VAR_DIR/log/php.log" 2>&1 &
PHP_PID=$!
PROXY_PID=""
cleanup() { [ -z "$PROXY_PID" ] || kill "$PROXY_PID" 2>/dev/null || true; pkill -P $PHP_PID 2>/dev/null || true; kill $PHP_PID 2>/dev/null || true; }
trap cleanup EXIT
if [ -n "${LIMIT:-}" ]; then
  node tests/limit-proxy.mjs "$APP_PORT" "$PHP_PORT" "$LIMIT" 2>"$WS_VAR_DIR/log/limit-proxy.log" &
  PROXY_PID=$!
fi
for _ in $(seq 50); do curl -fs "http://localhost:$APP_PORT/health" >/dev/null 2>&1 && break; sleep 0.2; done

set +e
NODE_EXTRA_CA_CERTS="$WS_VAR_DIR/tls/cert.pem" node tests/restart.mjs "$@"
status=$?
set -e

echo "--- MySQL: conexiones aceptadas por el proxy (un ticket usado = una conexión) y tabs registrados"
php -r '$p = new PDO(getenv("WS_DB_DSN"), getenv("WS_DB_USER"), getenv("WS_DB_PASSWORD")); foreach (["used_tickets", "tabs"] as $t) { echo "  ws_$t: ", $p->query("SELECT COUNT(*) FROM ws_$t")->fetchColumn(), "\n"; }'
echo "--- avisos de Centrifugo (nivel warn): $(grep -c . "$WS_VAR_DIR/log/centrifugo.log" || true) líneas"
grep -oE '"message":"[^"]*"' "$WS_VAR_DIR/log/centrifugo.log" | sort | uniq -c | sort -rn | head -5 || true
exit $status
