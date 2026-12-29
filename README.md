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

## Estado

Versión **0.1** (primer release): sirve para un piloto en **un solo nodo, con un objetivo de 1.500 conexiones
simultáneas**. Lo que se probó y lo que no está en `docs/DESPLIEGUE.md`. En concreto, todavía **no** hay:
revisión de seguridad hecha por una persona (solo por modelos), certificado real probado, varios nodos (Redis) ni
despliegue en un servidor de producción. Si lo usas con datos reales, haz tu propia revisión.

Las pruebas: 197 de PHPUnit (las de MySQL necesitan una base de pruebas), 29 del cliente JS y las de navegador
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

Mientras el package no esté en Packagist, instálalo desde el repositorio:

```bash
composer config repositories.exhaust-websocket vcs https://github.com/seba1rx/ExhaustWebsocket
composer require seba1rx/exhaust-websocket:^0.1
```

Los archivos del navegador están en `vendor/seba1rx/exhaust-websocket/assets/`: `exhaust-websocket.js` (cliente) y
`exhaust-websocket-engeen.js` (puente, opcional). Cópialos a tu carpeta pública, tras `centrifuge.js`.

## Empezar

Elige el camino:

1. **Tu app usa exhaust** → `docs/INTEGRACION.md`, paso a paso (servicios, rutas, login, tabs, recuperación de estado).
   `demo/` es una app exhaust completa que sigue esa guía.
2. **Tu app es PHP sin framework, o usa otro framework** → `docs/examples/plain-php/` (tres archivos, probados contra
   MySQL real). El núcleo se usa así:

```php
$ws = websocketServices(['api_key' => $a, 'ticket_key' => $t, 'proxy_secret' => $p], $pdo);   // bootstrap.php

// 1. tras el login de TU app:
$version = $ws['access']->login(new Identity($tenant, $user), $deviceId)->version;   // guárdala en tu sesión

// 2. POST /websocket/ticket (con tu sesión y tu CSRF):
$ticket = $ws['tickets']->issue($who, $tabId, $deviceId, $version);

// 3. POST /centrifugo/{connect,refresh,rpc}: la ruta que llama Centrifugo, con el secreto compartido
[$status, $json] = handleCentrifugo($ws, $action, $_SERVER['HTTP_X_PROXY_SECRET'] ?? null, file_get_contents('php://input'));

// 4. publicar (después de confirmar tu transacción):
$ws['publisher']->publish(Channels::tenant($tenant), ['type' => 'notice', 'text' => 'Hola']);
$ws['publisher']->flush();
```

3. **Quieres mostrar toasts con engeen.js** → `ExhaustWebsocket\Engeen\Push` en PHP y `bridgeEngeen()` en el navegador (ver `llms.txt`).

Las tablas se crean con `ExhaustWebsocket\Pdo\Schema::create($prefix)` (lista de sentencias SQL) o, en exhaust, con
`websocket:table`. Hay que vaciar la cola periódicamente: `Housekeeping`/`websocket:maintain` cada minuto (cron o el
temporizador de systemd de `deploy/systemd/`).

### Configurar Centrifugo

`ExhaustWebsocket\Server\CentrifugoConfig::build([...])` devuelve el contenido de `centrifugo.json` con los proxies,
los orígenes exactos y el nivel de log seguros; en exhaust, `websocket:config` lo escribe con permisos 0600. Compruébalo con
`centrifugo checkconfig -c centrifugo.json`.

### Cliente en el navegador

```js
const ws = new ExhaustWebsocket({
  url: 'wss://tu-dominio/connection/websocket',
  ticketUrl: '/websocket/ticket',
  headers: () => ({ 'X-CSRF-Token': csrf }),                      // lo que pida tu app
  methods: { 'tab.state': () => ({ title: document.title }) },    // lo único que PHP puede llamar en este tab
  recover: async () => (await fetch('/estado')).json(),           // estado por HTTP tras reconectar
});
ws.addEventListener('publication', (e) => console.log(e.detail.data));
await ws.start();
```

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
```

Las pruebas de MySQL solo corren contra una base llamada `exhaust_websocket_test` o `engeen_test`.

## Qué hay en el repositorio

| Carpeta | Contenido |
|---|---|
| `src/` | El núcleo (identidad, tickets, proxy, llamadas, cola de publicación, almacenes PDO, tabs). Sin dependencias de framework. |
| `src/Exhaust/` | La integración con exhaust (rutas, middleware, sesión, comandos). Lo único que usa exhaust. |
| `assets/` | Cliente JS y puente con engeen.js |
| `docs/` | `INTEGRACION.md` (exhaust), `DESPLIEGUE.md` (nginx, php-fpm, systemd, mediciones), `examples/plain-php/` |
| `deploy/` | Plantillas de nginx y unidades de systemd |
| `demo/` | App exhaust completa de ejemplo (necesita MySQL) |
| `prototype/` | El prototipo que sirvió para validar la idea. **No es para producción.** |
| `llms.txt` | Resumen para asistentes de IA |

## Licencia

[MIT](LICENSE). Centrifugo (edición gratuita) y centrifuge-js tienen sus propias licencias.
