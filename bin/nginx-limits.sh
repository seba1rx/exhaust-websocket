#!/usr/bin/env bash
# Prueba nginx real con limit_conn y limit_req por IP delante de Centrifugo (y /centrifugo/* cerrado hacia fuera).
# Uso: [NGINX_BIN=/ruta/nginx] [NO_LIMITS=1] bin/nginx-limits.sh
# Necesita una base de pruebas (WS_DB_DSN, WS_DB_USER, WS_DB_PASSWORD) y un binario de nginx (NGINX_BIN o en el PATH).
# Sin root: `apt-get download nginx nginx-common` y `dpkg -x` en una carpeta basta para obtener el binario.
# Puertos: 8390 (app, por nginx), 8391 (PHP), 8743 (wss, por nginx), 8744 (API interna), 8745 (Centrifugo, texto plano).
# NO_LIMITS=1 quita los límites (las líneas «# LIMIT» de la plantilla) para medir la diferencia.
# Variables del límite: RATE (pedidos/s por IP, 50), BURST (100), CONN (conexiones simultáneas por IP, 500), ATTEMPTS (2000).
# FPM_BIN=/ruta/php-fpm [FPM_EXT_DIR=carpeta de las extensiones] [FPM_CHILDREN=8]: usa php-fpm (pm = static con FPM_CHILDREN
# procesos, opcache activo) en vez del servidor HTTP de PHP. Puerto de FastCGI: 8392.
# FPM_WS_CHILDREN=<n>: además, un pool propio (puerto 8393) con <n> procesos solo para /centrifugo/*; el resto de la app
# queda en el pool de FPM_CHILDREN.
# SCENARIO=nat (en vez del ataque): CLIENTS usuarios legítimos tras UNA misma IP conectan a la vez y reconectan tras reiniciar Centrifugo.
set -euo pipefail
cd "$(dirname "$0")/.."
NGINX_BIN="${NGINX_BIN:-nginx}"
command -v "$NGINX_BIN" >/dev/null || { echo "No encuentro nginx: use NGINX_BIN=/ruta/nginx" >&2; exit 2; }
export WS_VAR_DIR="$PWD/var/nginx" APP_PORT=8390 WS_PORT=8743 WS_INTERNAL_PORT=8744 PHP_PORT=8391 CENTRIFUGO_PORT=8745
export WS_CENTRIFUGO_BIN="$PWD/var/bin/centrifugo" WS_DEMO_LOAD_USERS=50 WS_TICKET_LIMIT=1000000
export CLIENTS="${CLIENTS:-100}" RATE="${RATE:-50}" BURST="${BURST:-100}" CONN="${CONN:-500}" ATTEMPTS="${ATTEMPTS:-2000}"

[ -x "$WS_CENTRIFUGO_BIN" ] || bin/get-centrifugo.sh
rm -rf var/nginx && mkdir -p var/nginx
php bin/setup.php
mkdir -p "$WS_VAR_DIR/log" "$WS_VAR_DIR/nginx-tmp"
php demo/bin/db.php migrate
php demo/bin/db.php reset

# Centrifugo sin TLS (lo pone nginx) en su propio puerto; el origen sigue siendo el de la app
php -r '
$f = getenv("WS_VAR_DIR") . "/centrifugo.json";
$c = json_decode(file_get_contents($f), true);
$c["http_server"]["port"] = (int) getenv("CENTRIFUGO_PORT");
$c["http_server"]["tls"] = ["enabled" => false];
unset($c["http_server"]["tls_external"]);
file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'

V="$WS_VAR_DIR"
FPM_PORT=8392
if [ -n "${FPM_BIN:-}" ]; then PASS=deploy/nginx/app-fastcgi.snippet; else PASS=deploy/nginx/app-proxy.snippet; fi
sed -e "s#@RATE@#$RATE#; s#@BURST@#$BURST#; s#@CONN@#$CONN#; s#@WSS_PORT@#$WS_PORT#; s#@APP_PORT@#$APP_PORT#" \
    -e "s#@PHP_PORT@#$PHP_PORT#; s#@CENTRIFUGO_PORT@#$CENTRIFUGO_PORT#; s#@CERT@#$V/tls/cert.pem#; s#@KEY@#$V/tls/key.pem#" \
    deploy/nginx/exhaust-websocket.conf.template > "$V/site.conf.1"
FPM_WS_PORT=8393
if [ -n "${FPM_WS_CHILDREN:-}" ]; then sed "s#@FPM_PORT@#@FPM_WS_PORT@#" "$PASS" > "$V/ws.snippet"; else cp "$PASS" "$V/ws.snippet"; fi
php -r '$c = file_get_contents($argv[1]); $c = str_replace("@APP_PASS@", rtrim(file_get_contents($argv[2])), $c); $c = str_replace("@WS_PASS@", rtrim(file_get_contents($argv[3])), $c); file_put_contents($argv[4], $c);' "$V/site.conf.1" "$PASS" "$V/ws.snippet" "$V/site.conf"
sed -i "s#@PHP_PORT@#$PHP_PORT#g; s#@FPM_PORT@#$FPM_PORT#g; s#@FPM_WS_PORT@#$FPM_WS_PORT#g; s#@DOCROOT@#$PWD/demo/public#g" "$V/site.conf"
[ -z "${NO_LIMITS:-}" ] || sed -i '/# LIMIT$/d' "$V/site.conf"
sed -e "s#@VAR@#$V#g; s#@CONF@#$V/site.conf#" tests/nginx.conf.main.template > "$V/nginx.conf"
"$NGINX_BIN" -t -p "$V/nginx-tmp" -e "$V/log/nginx-error.log" -c "$V/nginx.conf"

if [ -n "${FPM_BIN:-}" ]; then
  FPM_CHILDREN="${FPM_CHILDREN:-8}"
  cat > "$V/php.ini" <<INI
extension_dir = ${FPM_EXT_DIR:-/usr/lib/php/20240924}
extension = pdo
extension = mysqlnd
extension = pdo_mysql
extension = mbstring
extension = ctype
extension = curl
extension = fileinfo
extension = iconv
extension = tokenizer
extension = phar
zend_extension = opcache
opcache.enable = 1
opcache.validate_timestamps = 0
date.timezone = UTC
session.save_path = $V/sessions
INI
  cat > "$V/php-fpm.conf" <<CONF
[global]
pid = $V/php-fpm.pid
error_log = $V/log/php-fpm.log
daemonize = no
[www]
listen = 127.0.0.1:$FPM_PORT
pm = static
pm.max_children = $FPM_CHILDREN
clear_env = no
catch_workers_output = yes
request_terminate_timeout = 30s
CONF
  if [ -n "${FPM_WS_CHILDREN:-}" ]; then
    cat >> "$V/php-fpm.conf" <<CONF
[ws]
listen = 127.0.0.1:$FPM_WS_PORT
pm = static
pm.max_children = $FPM_WS_CHILDREN
clear_env = no
catch_workers_output = yes
request_terminate_timeout = 30s
CONF
  fi
  "$FPM_BIN" -n -c "$V/php.ini" -y "$V/php-fpm.conf" -F >"$V/log/php.log" 2>&1 &
else
  PHP_CLI_SERVER_WORKERS=16 php -S "localhost:$PHP_PORT" demo/router.php >"$V/log/php.log" 2>&1 &
fi
PHP_PID=$!
"$NGINX_BIN" -p "$V/nginx-tmp" -e "$V/log/nginx-error.log" -c "$V/nginx.conf" -g 'daemon off;' &
NGINX_PID=$!
"$WS_CENTRIFUGO_BIN" -c "$V/centrifugo.json" >"$V/log/centrifugo.log" 2>&1 &
CENTRIFUGO_PID=$!
echo "$CENTRIFUGO_PID" > "$V/centrifugo.pid"
cleanup() { kill "$CENTRIFUGO_PID" "$NGINX_PID" 2>/dev/null || true; pkill -P "$PHP_PID" 2>/dev/null || true; kill "$PHP_PID" 2>/dev/null || true; }
trap cleanup EXIT
for _ in $(seq 50); do curl -fs "http://localhost:$APP_PORT/health" >/dev/null 2>&1 && break; sleep 0.2; done
for _ in $(seq 50); do curl -fs "http://127.0.0.1:$WS_INTERNAL_PORT/health" >/dev/null 2>&1 && break; sleep 0.2; done

set +e
NODE_EXTRA_CA_CERTS="$V/tls/cert.pem" LIMITS="$([ -z "${NO_LIMITS:-}" ] && echo yes || echo no)" node "tests/nginx-${SCENARIO:-limits}.mjs"
status=$?
set -e
echo "--- nginx (error.log): $(grep -c 'limiting' "$V/log/nginx-error.log" || true) líneas de limitación"
exit $status
