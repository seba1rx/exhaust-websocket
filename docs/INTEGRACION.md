# Integrar ExhaustWebsocket en una app exhaust

Guía para quien usa el package. La demo (`demo/`) es una app completa que sigue estos pasos.

## 1. Servicios (bootstrap)

```php
Websocket::use(Services::create([
    'centrifugo_url'    => 'http://127.0.0.1:8444',  // API interna: nunca publicarla
    'api_key'           => $secrets['api_key'],
    'ticket_key'        => $secrets['ticket_key'],
    'proxy_secret'      => $secrets['proxy_secret'], // lo envía Centrifugo en /centrifugo/*
    'refresh_seconds'   => 60,                       // opcional
    'tab_grace_seconds' => 3600,                     // opcional: cuánto se conserva un tab desconectado
    'table_prefix'      => 'ws_',                    // opcional
], $pdo, $rpc));
```

`$pdo` debe ser la conexión de la app (`ERRMODE_EXCEPTION`): el outbox es transaccional. El tenant lo resuelve
`Tenant::resolveUsing(...)` desde la sesión autenticada, nunca desde el navegador.

## 2. Rutas

```php
$credentials = 'credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver';
Routes::register($routes, ['csrf', $credentials]);  // /centrifugo/connect|refresh|rpc y /websocket/ticket
```

Las rutas de la app que usen el estado en tiempo real (y las que el navegador llama para recuperarlo) llevan el
middleware `$credentials`: así un dispositivo reemplazado recibe 401 en HTTP.

## 3. Tablas

```bash
php console websocket:table --prefix=ws_   # escribe database/migrations/..._create_websocket_tables.php
php console migrate
```

El prefijo debe coincidir con `table_prefix`. Registra el comando en `Kernel::add(new TableCommand())`.

## 4. Mantenimiento periódico

Añade `MaintainCommand` y el planificador a la consola de la app y deja `schedule:run` en el cron cada minuto:

```php
$kernel = (new Kernel('app'))
    ->add(new MaintainCommand())
    ->add(new TableCommand())
    ->add(new ScheduleRunCommand())
    ->schedule(Websocket::schedule(...));   // websocket:maintain cada minuto, sin solaparse
```

`websocket:maintain` entrega lo pendiente del outbox y borra llamadas vencidas, tabs viejos y tickets usados. Sin él,
los avisos que no pudieron publicarse no se reintentan y las tablas crecen.

## 5. Cliente

Carga `assets/exhaust-websocket.js` (requiere `centrifuge-js` 5.8.0):

```js
const ws = new ExhaustWebsocket({
    url: 'wss://host/connection/websocket',
    ticketUrl: '/websocket/ticket',
    headers: () => ({ 'X-CSRF-Token': csrf }),
    methods: { 'tab.state': () => ({ title: document.title }) },  // lo único que el servidor puede llamar
    recover,                                                      // ver sección 6
});
```

Eventos: `connected`, `disconnected`, `unauthorized` (401/419: no reintenta), `publication`, `recovered`, `recover_failed`,
`unavailable` / `available`. El cliente pide un ticket nuevo en cada intento y descarta avisos repetidos por `_mid`.
Cada ticket sirve una sola vez.

Todo dato de un canal o de una respuesta RPC es no confiable: valídalo y escápalo. Si lo pones en el DOM, usa
`textContent`, no HTML.

## 6. Recuperar estado tras una reconexión

Mientras un tab estuvo desconectado pudo perder avisos. Con `options.recover` el cliente llama a tu función tras cada
**re**conexión (no en la primera), retiene los avisos que lleguen mientras tanto y los entrega después de `recovered`.

- `recover` es una función `async` que pide el estado actual **por HTTP** y lo devuelve; el cliente lo entrega en
  `event.detail.state`.
- Si responde con otro estado que 200, lanza un error con `status`. 401 y 419 son definitivos; el resto se reintenta
  (`recoverRetries`=3, `recoverRetryMs`=500) y, si se agotan, se emite `recover_failed` y se suelta lo retenido.
- **El endpoint es de la app y debe filtrar por la sesión**: el tenant y el usuario salen de `Session::identity()`,
  nunca de un parámetro. Debe llevar `$credentials` y `noStore()`. Ejemplo en `demo/src/Controllers/Realtime.php`
  (`notices`).
- Acota lo que guardas: la demo poda a los últimos 100 avisos por tenant, o la tabla crece sin límite.

## 7. Tabs vencidos y `tabmanager`

El registro de tabs del package clasifica cada tab: *Connected*, *Disconnected* (dentro del plazo de gracia),
*Expired* o *Unknown* (nunca visto: se deja a `tabmanager`). `TabReaper` solo **marca como inactivos** los tabs
*Expired*; no borra nada (el borrado sigue siendo de `cleanupInactiveTabs` de `tabmanager`). Si Centrifugo estuvo
caído, no hace nada.

`tabmanager` guarda los datos de cada tab en la sesión del usuario, así que `reap` debe llamarse **dentro de una
petición de esa sesión** (el latido o la apertura de un tab). No puede ir en cron:

```php
Websocket::services()->reaper->reap(Session::identity(), new TabManagerIndex($tabManager));
```

`tabmanager` sigue siendo el respaldo cuando el websocket no está disponible. Es una dependencia sugerida.

## 8. Reglas que no se deben romper

- Nunca publiques el puerto 8444 (API de Centrifugo) ni quites el secreto de `/centrifugo/*`.
- Deja el log de Centrifugo en `warn`: en `info` escribe tickets y el contenido de los RPC.
- Publica **después** de confirmar la transacción (`Publisher` con outbox). Una caída de Centrifugo no debe romper HTTP.
- Los canales los asigna el servidor (`tenant:`, `user:`, `tab:`); el navegador no elige canales ni tenant.
- Usa `localhost`, no `127.0.0.1`, en desarrollo: es el origen permitido.
