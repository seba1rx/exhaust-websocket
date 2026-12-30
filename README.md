# ExhaustWebsocket

Websockets para aplicaciones PHP, sobre [Centrifugo](https://centrifugal.dev/) (edición gratuita). Funciona con
cualquier app PHP 8.4: trae una integración lista para [exhaust](https://github.com/seba1rx/Exhaust) y un puente
opcional con engeen.js, pero **el núcleo no depende de ninguno de los dos**.

*English: realtime websockets for PHP 8.4 apps on top of Centrifugo OSS. Framework-agnostic core, optional exhaust
integration. Docs are in Spanish; `llms.txt` is the English summary meant for AI assistants.*

PHP sigue atendiendo **una petición a la vez**: no hay un proceso PHP permanente. Centrifugo mantiene las conexiones y
le pregunta a PHP (por HTTP) quién puede conectarse y a qué canales.

## Qué da

| Capacidad | |
|---|---|
| Aislamiento por tenant (empresa): cada una recibe solo lo suyo; **el navegador no elige sus canales** | ✅ |
| Publicar desde PHP a un tenant, un usuario o un tab | ✅ |
| El navegador llama a PHP (RPC) con la identidad ya verificada | ✅ |
| PHP llama a un tab del navegador y espera su respuesta | ✅ |
| Una credencial, un dispositivo: el que entra expulsa al anterior | ✅ |
| Varios tabs por usuario, cada uno identificado; registro de «conectado / desconectado / vencido» | ✅ |
| Si Centrifugo se cae, tu app HTTP sigue funcionando (cola de publicación con reintento) | ✅ |
| Tickets firmados de un solo uso, límite de frecuencia por usuario, métricas Prometheus | ✅ |
| Reconexión y recuperación de estado en el cliente JS | ✅ |
| Puente con `engeen.js` (toast, log, html) con lista de comandos permitidos | ✅ opcional |
| Con `seba1rx/tabmanager` ≥ 1.3: la limpieza no borra tabs ocultos que siguen conectados y el tab borrado se entera al instante | ✅ opcional |

## Estado

Versión **1.1.1**: sirve para un piloto en **un solo nodo, con un objetivo de 1.500 conexiones
simultáneas**. Lo que se probó y lo que no está en `docs/DESPLIEGUE.md`. En concreto, todavía **no** hay:
revisión de seguridad hecha por una persona (solo por modelos), certificado real probado, varios nodos (Redis) ni
despliegue en un servidor de producción. Si lo usas con datos reales, haz tu propia revisión.

Las pruebas: 207 de PHPUnit (las de MySQL necesitan una base de pruebas), 39 del cliente JS y las de navegador
real con Playwright (Chromium).

## Cómo funciona

```
navegador ──HTTP──▶ tu app PHP ──▶ emite un ticket firmado (30 s, un solo uso)
navegador ──wss───▶ Centrifugo ──HTTP──▶ PHP /centrifugo/connect   (valida el ticket y decide los canales)
tu app PHP ──API interna──▶ Centrifugo ──▶ navegadores            (publicar)
navegador ──RPC──▶ Centrifugo ──HTTP──▶ PHP /centrifugo/rpc        (identidad ya verificada)
```

Los canales los asigna el servidor: `tenant:<t>`, `user:<t.u>` y `tab:<t.u.tab>`. El tenant sale de la identidad
autenticada de tu app, nunca de lo que envíe el navegador.

## Requisitos

- PHP ≥ 8.4 con `curl`, `hash`, `json`, `pdo` y `pdo_mysql`; MySQL o MariaDB para el estado (hoy no hay otro almacén).
- [Centrifugo](https://github.com/centrifugal/centrifugo/releases) **≥ 6.10.5** (`bin/get-centrifugo.sh` lo descarga y verifica su SHA-256).
- Un navegador moderno y [centrifuge-js](https://github.com/centrifugal/centrifuge-js) **5.8.0** (versión exacta con la que se probó).
- En producción: nginx (o similar) delante, con TLS. Linux.

## Instalar

```bash
composer require seba1rx/exhaust-websocket
npm install centrifuge@5.8.0
```

Los archivos del navegador están en `vendor/seba1rx/exhaust-websocket/assets/`: `exhaust-websocket.js` (cliente) y
`exhaust-websocket-engeen.js` (puente, opcional). Cópialos a tu carpeta pública, tras `centrifuge.js`.

## Integrar

Hay tres caminos. Los pasos 1 a 3 son iguales para todos; después sigue el de tu app. Cada camino tiene un ejemplo que
corre: `demo/` (exhaust, con puente engeen) y `docs/examples/plain-php/` (sin framework).

### Pasos comunes

**1. Instalar** (ver arriba) y tener un Centrifugo ≥ 6.10.5 (`bin/get-centrifugo.sh`).

**2. Tablas en MySQL/MariaDB.** Con un prefijo (`ws_` por defecto: letras minúsculas, dígitos y `_`):

- exhaust: `php console websocket:table --prefix=ws_` y `php console migrate`.
- Otro sistema: ejecuta cada sentencia de `ExhaustWebsocket\Pdo\Schema::create('ws_')` con tu herramienta de
  migraciones (son `CREATE TABLE IF NOT EXISTS`; `Schema::drop('ws_')` las borra).

**3. Configuración de Centrifugo.** Necesitas tres secretos que **no** van en el código ni en la línea de comandos:
`api_key` y `proxy_secret` (mínimo 16 caracteres; son los que comparten Centrifugo y PHP) y `ticket_key` (mínimo 32
bytes; solo lo usa PHP para firmar tickets). Genera `centrifugo.json` con los proxies, los orígenes exactos y el log
seguro:

- exhaust: `php console websocket:config --secrets=/ruta/secrets.json --app-url=http://127.0.0.1:8090 --origins=https://app.example.com --cert=… --key=… --out=/ruta/centrifugo.json`
  (`secrets.json` lleva `api_key` y `proxy_secret`; el archivo se crea con permisos 0600).
- Otro sistema: `file_put_contents($ruta, json_encode(CentrifugoConfig::build(['app_url' => 'http://127.0.0.1:8090',
  'origins' => ['https://app.example.com'], 'api_key' => $a, 'proxy_secret' => $p, 'tls' => ['cert' => …, 'key' => …]])))`
  y luego `chmod 600`.
- Comprueba con `centrifugo checkconfig -c centrifugo.json`. Sin `tls`, Centrifugo habla HTTP plano: ponle delante nginx
  con TLS (plantilla en `deploy/nginx/`; guía en `docs/DESPLIEGUE.md`). Arráncalo con systemd (`deploy/systemd/`).
- El puerto interno (8444) queda solo en loopback. `app_url` es donde Centrifugo llama a tu PHP.

### Camino A: una app exhaust

Guía completa con ejemplos de cada paso: `docs/INTEGRACION.md`. Resumen:

1. **Servicios** en el arranque, con el tenant sacado de la sesión autenticada:
   ```php
   Tenant::resolveUsing(static fn (): ?string => $_SESSION['app_tenant'] ?? null);
   Websocket::use(Services::create([
       'centrifugo_url' => 'http://127.0.0.1:8444', 'api_key' => $k, 'ticket_key' => $t, 'proxy_secret' => $p,
   ], $pdo, $rpc));   // $pdo: tu conexión (ERRMODE_EXCEPTION) o una función que la abre al primer uso
   ```
2. **Rutas:** `Routes::register($routes, ['csrf', 'credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver']);`
   crea `POST /websocket/ticket` y `POST /centrifugo/{connect,refresh,rpc}`. Las rutas tuyas que leen estado en vivo
   llevan también `credentials` (un dispositivo reemplazado recibe 401).
3. **No abras la sesión en `/centrifugo/*`:** declara `'request' => ['api_prefixes' => ['centrifugo']]` y abre la sesión
   solo si `\Exhaust\App::usesSession($app->request)` (si no, cada intento falso crea un archivo de sesión).
4. **Login y logout:** tras el login de tu app, `Session::begin($deviceId)` (expulsa al dispositivo anterior); al salir,
   `Session::end()`.
5. **Mantenimiento:** agrega `MaintainCommand`, `TableCommand`, `ConfigCommand` y `Websocket::schedule(...)` a tu consola, y
   `schedule:run` en el cron cada minuto (o el temporizador de systemd).
6. **Publicar y RPC:** `Websocket::services()->publisher->publish(Channels::user($who), [...])` dentro de tu transacción, y
   `Websocket::flushAfterResponse()` una vez en el arranque (exhaust ≥ 1.10): publica después de enviar la respuesta, así
   un Centrifugo lento no demora al usuario y lo de una transacción revertida no sale nunca. Sin exhaust 1.10, `flush()`
   después del commit. Registra los métodos que el navegador puede llamar en el `RpcRegistry`.
7. **Cliente** (abajo) y, si quieres, `/ready` con `Websocket::health()` y métricas con `websocket:metrics`.

### Camino B: exhaust con engeen.js (toast, log y texto)

Sigue el camino A y agrega el puente. En PHP, construye el aviso con `Push` y publícalo como cualquier otro:

```php
use ExhaustWebsocket\Engeen\Push;
$publisher->publish(Channels::user($who), Push::new()->toast('success', 'Listo', 4000)->log('info', 'Importación terminada')->text('estado', 'Terminado')->toArray());
```

En el navegador, carga los scripts en este orden y conecta el puente:

```html
<script src="/centrifuge.js"></script>
<script src="/exhaust-websocket.js"></script>
<script src="/exhaust-websocket-engeen.js"></script>
<script src="/engeen.js"></script>   <!-- con su driver de diálogos registrado -->
<script>
  ExhaustWebsocket.bridgeEngeen(ws, { Engeen, accept: (c) => c.startsWith('user:'), htmlTargets: ['estado'] });
</script>
```

Solo se ejecutan `toast`, `log` y `html`; todo lo demás (`script`, `dialog`, `includeScript`…) se descarta. Los textos
se tratan como **texto**, no como HTML: manda texto plano y no lo escapes en PHP. `htmlTargets` lista los ids que `html`
puede escribir (por defecto ninguno). Desde exhaust 1.9.1, `Engeen.executeCommands(msg, allowed)` ya no cierra el diálogo
abierto, pero pasa el HTML tal cual: el puente sigue siendo el camino recomendado. Detalle en `docs/INTEGRACION.md`,
sección 8.

### Con `seba1rx/tabmanager` (≥ 1.3): tabs ocultos y aviso de pérdida

tabmanager deduce si un tab vive por un latido JavaScript, que calla con el tab oculto, congelado o recargándose; su
limpieza puede borrar los datos de un tab que sigue abierto. Con el websocket, Centrifugo renueva cada conexión contra PHP
aunque el tab esté oculto, y la limpieza de tabmanager pregunta por esa presencia:

```php
$tabs = new \Seba1rx\TabManager\Bridge\SessionAdminBridge();
Websocket::attachTabManager($tabs);   // antes de activateSession(); el usuario sale de la sesión al limpiar
$session->setTabHandler($tabs);
```

```html
<script src="/seba1rx_tabmanagerclient.js"></script>
<script src="/exhaust-websocket.js"></script>
<script src="/exhaust-websocket-tabmanager.js"></script>
<script>ExhaustWebsocket.bridgeTabManager(ws, TabManagerClient); ws.start();</script>
```

Un tab conectado no se borra; uno sin conexión se borra pasado el plazo y, si sigue abierto, recibe el aviso por su
canal y dispara `tabmanager:session-lost` al instante. Mientras hay conexión el latido HTTP se detiene; sin Centrifugo
todo vuelve a la regla de tabmanager. Detalle en `docs/INTEGRACION.md`, sección 9.

### Camino C: cualquier otro sistema PHP (framework propio, Laravel, Symfony, PHP puro)

El núcleo solo necesita PHP, PDO y que tú le digas quién es el usuario. Copia `docs/examples/plain-php/`
(`bootstrap.php`, `centrifugo.php`, `app.php`, `maintain.php`) y adáptalo:

1. **Servicios:** `$ws = websocketServices(['api_key' => $a, 'ticket_key' => $t, 'proxy_secret' => $p], $pdo);`. Guarda
   `$ws` donde tu app guarde servicios (contenedor, estático…).
2. **Login:** cuando tu login tenga éxito, `$version = $ws['access']->login(new Identity($tenant, $user), $deviceId)->version;`
   y guarda `$version` y `$deviceId` en tu sesión. `$tenant` y `$user` salen de tu autenticación, **nunca** del navegador.
   Los ids son letras, dígitos y guiones. Al salir: `$ws['access']->logout($who, $version)`.
3. **Ruta del ticket** (`POST /websocket/ticket`, con tu sesión y tu CSRF): `app.php::websocketTicket()` devuelve
   `[estado, cuerpo]`; responde 401 si otro dispositivo tomó la credencial. Limita la ruta por usuario.
4. **Rutas de Centrifugo** (`POST /centrifugo/connect`, `/refresh`, `/rpc`): llama a `handleCentrifugo()` con el último
   tramo de la ruta, la cabecera `X-Proxy-Secret` y el cuerpo crudo. **Sin sesión, sin cookies, sin CSRF**: el secreto
   compartido es la autenticación (`hash_equals`). Si tu app guarda un «tenant actual» global, pásalo a `ProxyHandler` con
   el argumento `tenantRunner`.
5. **Publicar:** `$ws['publisher']->publish(Channels::tenant($t), ['type' => 'notice', 'text' => '…']);` y
   `$ws['publisher']->flush();` después de confirmar la transacción. Una caída de Centrifugo solo deja el mensaje en cola.
6. **RPC del navegador:** `(new RpcRegistry())->register('nombre', fn (RpcContext $c, array $data) => [...])`. Usa
   `$c->who` (identidad verificada); ignora cualquier tenant o usuario que venga en `$data`.
7. **Mantenimiento cada minuto** (cron o systemd): `$ws['housekeeping']->run();` (reintenta la cola y borra lo vencido).
8. **Ruta de recuperación de estado** (opcional): un endpoint tuyo que devuelve el estado actual filtrado por tu sesión;
   se usa en `recover` del cliente.
9. **nginx delante** con TLS y límites por IP, y el puerto 8444 sin publicar (`docs/DESPLIEGUE.md`).

Con otro framework, `handleCentrifugo()` se convierte en una acción de controlador y `websocketTicket()` en otra; la
lógica no cambia. Si no usas MySQL, implementa las interfaces de `src/Contracts/` (`LeaseStore`, `CallStore`, `Outbox`,
`UsedTickets`) y `TabRegistry` con tu almacén.

### Cliente en el navegador (todos los caminos)

Copia `assets/exhaust-websocket.js` (y, si los usas, `exhaust-websocket-engeen.js` y `exhaust-websocket-tabmanager.js`) después
de `centrifuge.js`:

```js
const ws = new ExhaustWebsocket({
  url: 'wss://tu-dominio/connection/websocket',
  ticketUrl: '/websocket/ticket',
  headers: () => ({ 'X-CSRF-Token': csrf }),                      // lo que pida tu app
  methods: { 'tab.state': () => ({ title: document.title }) },    // lo único que PHP puede llamar en este tab
  recover: async () => (await fetch('/estado')).json(),           // estado por HTTP tras reconectar (opcional)
});
ws.addEventListener('publication', (e) => console.log(e.detail.channel, e.detail.data));
ws.addEventListener('unauthorized', () => { /* sesión terminada o reemplazada: no reintenta */ });
await ws.start();
```

El cliente pide un ticket nuevo en cada intento, descarta avisos repetidos y no ejecuta nada que no esté en `methods`.
Todo dato de un canal es no confiable: ponlo en el DOM con `textContent`, no como HTML.

## Cuánta carga aguanta

Objetivo: **1.500 conexiones simultáneas en un nodo**. Medido en una sola máquina (8 núcleos, servidor y clientes
juntos): 1.000 conexiones, 20.000 mensajes entregados de 20.000, latencia p50 / p99 de 51 / 232 ms, y 1.000 clientes
vuelven en ~6 s tras reiniciar Centrifugo. Lo delicado es **reiniciar Centrifugo con miles de usuarios conectados**:
todos reconectan a la vez a través de PHP y, sin protección, una cola de PHP saturada puede no recuperarse.
`docs/DESPLIEGUE.md` explica los límites de nginx (por IP), el tamaño de php-fpm y el pool aparte para `/centrifugo/*`
que lo evitan, con las mediciones. 1.500 exactos no se midieron; 5.000 sí colapsan.

## Seguridad: lo que no debes cambiar

- **Nunca publiques el puerto interno de Centrifugo** (8444 por defecto) ni quites el secreto de `/centrifugo/*`:
  sin él cualquiera se haría pasar por cualquier usuario. `docs/DESPLIEGUE.md` trae una plantilla de nginx.
- Mantén el log de Centrifugo en `warn`: en `info` escribe los tickets y el contenido de cada RPC.
- Todo dato que llega por un canal o una respuesta RPC es **no confiable**: valídalo y escápalo.
- Tenant e identidad salen de tu sesión autenticada; los canales los asigna el servidor.
- Usa `localhost`, no `127.0.0.1`, en desarrollo: es el origen permitido.

Para reportar una vulnerabilidad, abre un aviso privado de seguridad en el repositorio de GitHub.

## Probar

```bash
composer install && npm ci && npx playwright install chromium    # la primera vez
vendor/bin/phpunit --display-warnings           # las pruebas de MySQL se saltan sin EXHAUST_WEBSOCKET_TEST_DB_DSN/_USER/_PASSWORD
node --test tests/js/                           # cliente JS
npx playwright test                             # navegador real, sobre el prototipo (puertos 8190/8543/8544)
WS_DB_DSN=… WS_DB_USER=… WS_DB_PASSWORD=… npx playwright test -c playwright.demo.config.js   # la demo (8195/8548/8549)
```

Con `FPM_BIN` y `NGINX_BIN` la demo comprueba además, bajo php-fpm, que `flushAfterResponse()` responde antes de publicar
(puertos 8196/8197/8198); sin ellos esa prueba se salta.

Las pruebas de MySQL solo corren contra una base llamada `exhaust_websocket_test` o `engeen_test`.

## Qué hay en el repositorio

| Carpeta | Contenido |
|---|---|
| `src/` | El núcleo (identidad, tickets, proxy, llamadas, cola de publicación, almacenes PDO, tabs). Sin dependencias de framework. |
| `src/Exhaust/` | La integración con exhaust (rutas, middleware, sesión, comandos). Lo único que usa exhaust. |
| `assets/` | Cliente JS y puentes con engeen.js y con tabmanager |
| `docs/` | `INTEGRACION.md` (exhaust), `DESPLIEGUE.md` (nginx, php-fpm, systemd, mediciones), `examples/plain-php/` |
| `deploy/` | Plantillas de nginx y unidades de systemd |
| `demo/` | App exhaust completa de ejemplo (necesita MySQL) |
| `prototype/` | El prototipo que sirvió para validar la idea. **No es para producción.** |
| `llms.txt` | Resumen para asistentes de IA |

## Licencia

[MIT](LICENSE). Centrifugo (edición gratuita) y centrifuge-js tienen sus propias licencias.
