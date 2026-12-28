# ExhaustWebsocket

Websockets para apps PHP construidas sobre [exhaust](https://github.com/seba1rx/Exhaust), usando
[Centrifugo](https://centrifugal.dev/) (edición gratuita) como servidor de conexiones. PHP sigue atendiendo por
petición: no hay un proceso PHP permanente.

## Estado

Dos partes:

- **`prototype/`** (con las pruebas de `tests/e2e/`): el prototipo que comprobó que Centrifugo cubre lo que se necesita.
  **No sirve para producción**: usuarios fijos, estado en archivos y certificado autofirmado.
- **`src/`** (con las pruebas de `tests/php/`): el núcleo del package, en construcción. Identidad `tenant.usuario`,
  tickets firmados, regla de un dispositivo, proxy de Centrifugo (connect, refresh, rpc), llamada con respuesta
  síncrona y asíncrona, cola de publicación con reintento y almacenes en MySQL/MariaDB. `src/Exhaust/` lo integra con
  exhaust (rutas, middleware del secreto, sesión, `Tenant::run`). Corre con `vendor/bin/phpunit`; todavía no hay una app
  real en producción; los almacenes están verificados contra MySQL 9.4. Guía para las apps: `docs/INTEGRACION.md`; resumen para modelos: `llms.txt`; despliegue con systemd: `docs/DESPLIEGUE.md`.

| Capacidad | En el prototipo |
|---|---|
| Aislamiento por tenant: cada empresa recibe solo lo suyo, y el navegador no elige sus canales | ✅ |
| Publicación del servidor a un tenant, un usuario o un tab | ✅ |
| RPC del navegador al servidor, con la identidad ya verificada | ✅ |
| Llamada del servidor a un tab, con respuesta | ✅ (ocupa un worker de PHP mientras espera) |
| Una credencial en un solo dispositivo: el que entra expulsa al que estaba | ✅ |
| Varios tabs por usuario, cada uno identificado | ✅ |
| `wss` directo, sin proxy inverso | ✅ con certificado autofirmado |
| Conservar los datos de un tab desconectado durante 1 hora | Pendiente |

## Requisitos

Linux x86_64, PHP 8.4 (extensiones curl y openssl), Node 22+, `openssl` y `curl`.

## Correr

```bash
npm ci
bin/start.sh          # la primera vez descarga Centrifugo y verifica su SHA-256
```

1. Abre `https://localhost:8443` y acepta el certificado (si no, el navegador bloquea el `wss`).
2. Abre `http://localhost:8090`. Usa `localhost`, no `127.0.0.1`: es el origen permitido.
3. Entra con `acme / ana`, `acme / beto` o `globex / carla`. La contraseña es `demo`.
4. Para probar el segundo dispositivo, entra con el mismo usuario desde una ventana privada u otro navegador.

| Puerto | Qué atiende | Se cambia con |
|---|---|---|
| 8090 | PHP (solo loopback) | `APP_PORT` |
| 8443 | `wss`, público | `WS_PORT` |
| 8444 | API de administración de Centrifugo (solo loopback; no debe publicarse) | `WS_INTERNAL_PORT` |

## Probar

```bash
npx playwright install chromium   # la primera vez
npx playwright test               # 14 pruebas en navegador, puertos 8190/8543/8544
bin/load.sh 1000 20               # 1000 conexiones y 20 mensajes, puertos 8290/8643/8644
```

Con el certificado autofirmado aparecen avisos `TLS handshake error` en la salida; las pruebas pasan igual.

Referencia de carga, en una sola máquina (8 núcleos, con servidor y clientes juntos), una corrida por tamaño:

| Conexiones | Memoria de Centrifugo | Mensajes entregados | Latencia p50 / p99 |
|---|---|---|---|
| 1.000 | 134 MB | 20.000 de 20.000 | 51 / 232 ms |
| 5.000 | 325 MB | 100.000 de 100.000 | 195 / 956 ms |

Sirve para comparar entre versiones, no como capacidad de producción.

## Cómo funciona

1. El navegador entra por HTTP y pide un ticket (firmado, válido 30 s) para su tab.
2. Abre el `wss` enviando el ticket. Centrifugo pregunta a PHP (`/centrifugo/connect`), que lo valida y **decide los
   canales**: `tenant:<t>`, `user:<t.u>` y `tab:<t.u>.<tab>`.
3. PHP publica por la API interna de Centrifugo.
4. Los RPC del navegador llegan a `/centrifugo/rpc` con la identidad ya verificada. El tenant sale de esa identidad,
   nunca de lo que envíe el navegador.
5. Llamada de PHP al navegador: PHP publica `{type: "call", id}` en el canal del tab y espera un RPC `call.reply` de
   esa misma conexión, hasta 5 s.
6. Cuando el usuario entra desde otro dispositivo, sube la versión de sus credenciales: HTTP responde 401 al anterior y
   Centrifugo lo desconecta con el código 4501, con el que el cliente no reconecta.

Las rutas `/centrifugo/*` exigen un secreto que solo conoce Centrifugo. Sin él, cualquiera podría hacerse pasar por
cualquier usuario.

| Archivo | Qué hace |
|---|---|
| `bin/get-centrifugo.sh` | descarga el binario oficial de Centrifugo |
| `bin/setup.php` | genera en `var/` los secretos, el certificado y `centrifugo.json` |
| `bin/start.sh` | levanta PHP y Centrifugo |
| `prototype/router.php` | enrutador; exige el secreto en `/centrifugo/*` |
| `prototype/src/web.php` | rutas del navegador |
| `prototype/src/proxy.php` | rutas que llama Centrifugo |
| `prototype/src/app.php` | tickets, estado y cliente de la API de Centrifugo |
| `prototype/public/app.js` | cliente |
| `tests/e2e/` | pruebas en navegador |

## Limitaciones conocidas

- Con Centrifugo caído, el login desde otro dispositivo, el logout y las publicaciones responden error.
- Un ticket se puede reusar durante sus 30 s, para el mismo usuario.
- No hay límite de intentos en login, ticket ni RPC, ni token CSRF.
- Sin probar: suspensión real de un tab (solo simulada), navegadores distintos de Chromium, certificado real, reinicio
  de Centrifugo con clientes conectados, varios nodos y despliegue en un servidor.

## Seguridad

No se ha hecho una revisión de seguridad independiente. No expongas el prototipo a internet.

No subas el nivel de log de Centrifugo a `info` con datos reales: escribe los tickets y el contenido de cada RPC.
