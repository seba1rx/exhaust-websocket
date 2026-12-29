# Desplegar Centrifugo con systemd

Para un VPS Linux con `systemd`. Las unidades están en `deploy/systemd/`; hay una prueba (`DeployUnitsTest`) que impide
que pierdan sus garantías al editarlas. Los pasos de la 1 a la 4 se hacen como root.

## 1. Usuario y binario

```bash
useradd --system --no-create-home --shell /usr/sbin/nologin centrifugo
bin/get-centrifugo.sh                                   # descarga y verifica el SHA-256 (6.10.5 o superior)
install -m 0755 var/bin/centrifugo /usr/local/bin/centrifugo
```

El binario va en `/usr/local/bin`: la unidad oculta `/home` y `/tmp` al proceso (`ProtectHome`, `PrivateTmp`).

## 2. Secretos y configuración

```bash
install -d -m 0750 -o root -g centrifugo /etc/exhaust-websocket
# tres secretos distintos: la API de Centrifugo, el secreto del proxy y la clave de los tickets
umask 077
printf '{"api_key":"%s","proxy_secret":"%s","ticket_key":"%s"}\n' "$(openssl rand -hex 24)" "$(openssl rand -hex 24)" "$(openssl rand -hex 32)" \
    > /etc/exhaust-websocket/secrets.json
php console websocket:config --secrets=/etc/exhaust-websocket/secrets.json --app-url=http://127.0.0.1:8090 \
    --origins=https://app.example.com --out=/etc/exhaust-websocket/centrifugo.json
chown root:centrifugo /etc/exhaust-websocket/centrifugo.json && chmod 0640 /etc/exhaust-websocket/centrifugo.json
```

- La app lee los mismos tres valores para `Services::create` (`api_key`, `proxy_secret`, `ticket_key`). `secrets.json` lo
  lee solo quien ejecuta la app, no `centrifugo`; `centrifugo.json` lo lee el grupo `centrifugo` porque lleva dos de ellos.
- `--app-url` es donde Centrifugo llama a PHP, y debe ser loopback. `--origins`, el origen exacto del navegador.
- Sin `--cert` y `--key`, Centrifugo habla HTTP plano en el puerto público: ponle delante un proxy inverso con TLS. Con
  ellos, la clave privada debe poder leerla el grupo `centrifugo`.
- El puerto interno (8444: API, `/health`, `/metrics`) queda en `127.0.0.1`. **No lo publiques** en el cortafuegos.

## 3. Instalar las unidades

```bash
cp deploy/systemd/centrifugo.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now centrifugo
systemctl status centrifugo
curl -s http://127.0.0.1:8444/health
```

Si cambiaste las rutas del paso 1 o 2, cámbialas también en `ExecStartPre` y `ExecStart`.

### Qué hace la unidad

| Garantía | Cómo |
|---|---|
| Se levanta solo si muere | `Restart=always`, `RestartSec=2`. `systemctl stop` no lo reinicia |
| No se reinicia para siempre con una configuración rota | `ExecStartPre=… checkconfig` y `StartLimitBurst=10` por minuto: pasa a `failed` |
| Descriptores de archivo | `LimitNOFILE=65536`; cada conexión usa uno (5.000 conexiones piden unos 10.000) |
| Menos privilegios | usuario propio, sin capacidades, `NoNewPrivileges`, `ProtectSystem=strict`, sin escribir en disco, filtro de llamadas al sistema |
| Registros | al journal: `journalctl -u centrifugo`. El nivel es `warn`; no lo subas a `info` (escribe tickets y datos de cada RPC) |

`systemd-analyze security centrifugo.service` da una exposición de 1,3 («OK»).

Para más de ~30.000 conexiones por nodo revisa también `fs.file-max`, `net.core.somaxconn` y los límites del proxy
inverso que tengas delante: son independientes de la unidad.

## 4. Mantenimiento periódico

`websocket:maintain` debe correr cada minuto (entrega la cola de publicación y limpia lo vencido). Elige **una**:

- `schedule:run` en cron cada minuto (ver `docs/INTEGRACION.md`), o
- el temporizador, sin cron:

```bash
cp deploy/systemd/exhaust-websocket-maintain.{service,timer} /etc/systemd/system/
# ajusta User, WorkingDirectory y la ruta de php en el .service
systemctl daemon-reload
systemctl enable --now exhaust-websocket-maintain.timer
systemctl list-timers exhaust-websocket-maintain.timer
journalctl -u exhaust-websocket-maintain -n 5      # sent=0 tabs_purged=0
```

Si deja de correr, `exhaust_websocket_outbox_overdue_seconds` crece (ver las métricas en `docs/INTEGRACION.md`).

## Qué exponer y qué limitar

Defensa en profundidad, a configurar en el proxy inverso que tenga delante. La configuración de nginx está en
`deploy/nginx/exhaust-websocket.conf.template` (TLS en nginx, Centrifugo detrás en texto plano y solo en loopback; reemplace
los `@MARCADORES@`) y la probó `bin/nginx-limits.sh` con nginx 1.26.3 real (2026-12-29, ver «Qué se midió»):

- **`/centrifugo/*` no es para Internet.** Lo llama Centrifugo, no el navegador. Hoy solo lo protege el secreto del proxy;
  si ese secreto se filtrara, cualquiera podría hacerse pasar por un usuario. Bloquéelo hacia fuera y déjelo pasar solo
  desde la propia máquina: `location /centrifugo/ { allow 127.0.0.1; allow ::1; deny all; ... }`. Verificado: desde otra IP nginx
  responde 403 aunque el secreto sea el correcto; desde la propia máquina sin secreto lo rechaza la app.
- **Límite por IP en el puerto `wss` público.** Cada conexión, aun sin ticket válido, hace que Centrifugo llame a
  `/centrifugo/connect` y PHP arranque la app antes de rechazarla. Ponga `limit_conn` (conexiones simultáneas) y
  `limit_req` (conexiones por segundo) por IP delante del puerto de Centrifugo, o un cortafuegos equivalente. El límite
  de pedidos hacia PHP de más abajo protege a PHP, pero no frena a quien llena Centrifugo. Valores de la plantilla: 50 conexiones por
  segundo por IP, ráfaga de 100 y 500 conexiones simultáneas. **No baje de ahí sin medir con sus usuarios** (ver «Usuarios
  detrás de una misma IP»): con 10/s, ráfaga 20 y 20 conexiones, solo conectan 20 usuarios de una oficina y los demás no
  entran nunca. Con `limit_req` por IP no se puede distinguir a un atacante de esa oficina.
- **La API interna (8444) y `/metrics` nunca se publican**, ni se quita el secreto de `/centrifugo/*`.
- **La URL de la API** (`centrifugo_url`) debe ser `https` o de esta misma máquina: el package rechaza una URL `http` hacia
  otro host porque la clave viajaría en claro.

### Qué se midió con nginx

`bin/nginx-limits.sh` (necesita un binario de nginx: `NGINX_BIN=/ruta/nginx`; sin root sirve `apt-get download nginx
nginx-common` y `dpkg -x`). Un atacante en otra IP de origen abre websockets y manda un `connect` con un ticket falso;
cada uno que llega a Centrifugo obliga a PHP a atender `/centrifugo/connect`. Un usuario legítimo conecta a la vez desde
otra IP. Con 4.000 conexiones falsas, 50 a la vez:

| | pedidos de `connect` que llegan a PHP | duración del ataque | usuario legítimo (conectó siempre) |
|---|---|---|---|
| sin límites | 4.039 | 28,8 s | p50 470 ms, máx 1.037 ms |
| `limit_conn 20` + `limit_req 10r/s burst 20` (valores estrictos, ver abajo) | 175 (3.851 rechazadas con 503) | 13,2 s | p50 267 ms, máx 682 ms |

También se comprobó que `limit_conn` por sí solo deja abiertas exactamente 20 conexiones por IP (las otras 20 reciben 503) y
que el límite no bloquea para siempre: 3 s después de un ataque la IP vuelve a conectar. Límites: todo ocurre en loopback con
IPs de origen distintas (127.0.0.2 y 127.0.0.3); no se midió con tráfico de Internet, con IPv6 ni con php-fpm, y el
atacante no es distribuido (con muchas IPs el límite por IP no basta: use un cortafuegos o un servicio contra ataques).

### Usuarios detrás de una misma IP

Los valores estrictos de arriba protegen más a PHP pero castigan a quien comparte IP. `SCENARIO=nat bin/nginx-limits.sh`
conecta N usuarios legítimos desde **una** IP, todos a la vez, y después reinicia Centrifugo a la fuerza (`kill -9`) para
ver cuánto tardan en volver con las esperas del cliente (200 ms a 5 s). Tiempo hasta que están todos (o el 99 % tras el
reinicio):

| límites (`limit_req` por segundo / ráfaga / `limit_conn`) | 100 usuarios: conectar / tras reinicio | 300 usuarios: conectar / tras reinicio |
|---|---|---|
| ninguno | 1,3 s / 2,7 s | 4,0 s / 3,5 s |
| 10 / 20 / 20 | **solo conectan 20 de 100**, nunca el resto | **solo conectan 20 de 300**, nunca el resto (5.163 rechazos) |
| 10 / 20 / 500 | 10,0 s / 12,8 s | 30,2 s / 30,8 s |
| 50 / 100 / 500 (plantilla) | 1,7 s / 2,9 s | 6,2 s / 7,1 s |
| 100 / 200 / 1000 | 1,4 s / 1,8 s | 4,0 s / 3,7 s |

- **`limit_conn` es el más peligroso**: es un tope duro por IP. Debe ser mayor que (usuarios × pestañas) de la mayor
  oficina que atienda; con menos, los que sobran se quedan fuera indefinidamente y reintentan sin parar.
- **`limit_req`** solo retrasa: con 10/s, 300 usuarios tardan 30 s en volver tras un reinicio; con 50/s y ráfaga 100, 6 s.
- El coste de aflojar: un atacante desde una IP hace llegar a PHP ~50 pedidos/s en vez de ~10 (ataque de 2.000 conexiones:
  562 llegaron a PHP en 9,3 s con los valores de la plantilla, contra 175 de 4.000 con los estrictos). PHP con 16 procesos
  lo atiende; si el suyo es menor, baje `limit_req` pero suba `limit_conn`.
- Un solo hilo de Node simula los usuarios (hasta 300); no se midieron más ni usuarios reales detrás de un NAT de operador.

## Qué se verificó y qué no

Verificado con Centrifugo real y `systemd` 257 en WSL2 (2026-12-27), usando la unidad completa y endurecida como unidad
de **usuario**:
- arranca con todo el endurecimiento y responde `/health`; `Max open files` es 65536;
- tras `kill -9` systemd lo levanta en unos 2 s y vuelve a responder;
- tras `systemctl stop` no se reinicia;
- con una configuración inválida nunca llega a `active` y, tras 10 intentos en un minuto, queda en `failed`;
- el temporizador dispara `websocket:maintain` en el minuto exacto, termina bien y deja su línea en el journal.

**No verificado:**
- como unidad de **sistema** con `User=centrifugo` y con `ProtectHome` y `PrivateTmp` activos (en la prueba hubo que
  quitar esas dos para ver el binario de prueba);
- en un VPS real, y con el cortafuegos o el proxy inverso delante;
- el reinicio masivo con php-fpm; con 5.000 clientes y `php -S` la recuperación **colapsó** (ver abajo).

## Reiniciar Centrifugo con usuarios conectados

Al reiniciar caen **todas** las conexiones y cada cliente reconecta pasando por PHP (ticket y `/centrifugo/connect`).
Medido con `php -S` (16 workers) y `bin/restart-load.sh`: con 1.000 clientes todos vuelven en ~6 s y la app sigue
respondiendo; con 5.000 **no se recuperó ninguno en 120 s** y la app dejó de responder. Recomendaciones:
- no reinicie con miles de usuarios conectados sin haber medido su propio PHP: con 5.000 la cola de PHP se llena de
  pedidos que Centrifugo ya dio por perdidos (plazo de 5 s) y no se recupera sola;
- ponga un límite de pedidos simultáneos hacia PHP delante de él (con nginx: `limit_conn` por servidor y
  `limit_conn_status 503`; medido con un tope de 32 y 16 workers, sin él 2.500 clientes no se recuperaban y con él sí en
  ~70 s). Un rechazo dentro de PHP no basta: se probó y no recuperó nada (backlog corto o límite de conexiones en el proxy inverso, para responder 503 rápido en
  vez de encolar) y el número de procesos de php-fpm;
- reinicie fuera de horas de uso y dimensione php-fpm para el número de conexiones simultáneas;
- mida en su servidor con `bin/restart-load.sh <clientes> graceful 2` (los clientes de la prueba comparten máquina con
  el servidor, así que sobrestima la carga).