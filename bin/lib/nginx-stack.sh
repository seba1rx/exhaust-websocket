#!/usr/bin/env bash
# Pila nginx (TLS y límites por IP) + php-fpm o `php -S` delante de la demo, para las pruebas de nginx y de reinicio masivo.
# Se carga con `source`; no se ejecuta sola. Necesita, ya exportados y desde la raíz del proyecto: WS_VAR_DIR, APP_PORT, WS_PORT,
# PHP_PORT, CENTRIFUGO_PORT, NGINX_BIN, RATE, BURST, CONN (y opcionales NO_LIMITS, FPM_BIN, FPM_EXT_DIR, FPM_CHILDREN,
# FPM_WS_CHILDREN). `nginx_stack_up` deja Centrifugo en texto plano en CENTRIFUGO_PORT (lo lanza quien llama) y arranca PHP y nginx;
# define PHP_PID y NGINX_PID. `nginx_stack_down` los para (solo esos dos procesos). El cuerpo va sin sangrar por los heredoc.
nginx_stack_up() {
mkdir -p "$WS_VAR_DIR/log" "$WS_VAR_DIR/nginx-tmp" "$WS_VAR_DIR/sessions"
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
}

nginx_stack_down() {
  kill "${NGINX_PID:-}" 2>/dev/null || true
  pkill -P "${PHP_PID:-0}" 2>/dev/null || true
  kill "${PHP_PID:-}" 2>/dev/null || true
}
