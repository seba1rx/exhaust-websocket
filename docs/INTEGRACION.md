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

`$pdo` debe ser la conexión de la app (`ERRMODE_EXCEPTION`): el outbox es transaccional. Puede ser también una función
`static fn (): \PDO => ...` que la entregue: se llama como mucho una vez y solo cuando algo toca la base, así un `connect` con
un ticket falso (se rechaza por su firma) no abre ninguna conexión; con 1.000 intentos falsos por segundo, eso es lo que
evita 1.000 conexiones a MySQL. `table_prefix` se valida (minúsculas, dígitos y `_`, empieza por letra, máx. 31): se
interpola en el SQL. El tenant lo resuelve
`Tenant::resolveUsing(...)` desde la sesión autenticada, nunca desde el navegador.

## 2. Rutas

```php
$credentials = 'credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver';
Routes::register($routes, ['csrf', $credentials]);  // /centrifugo/connect|refresh|rpc y /websocket/ticket
```

Las rutas de la app que usen el estado en tiempo real (y las que el navegador llama para recuperarlo) llevan el
middleware `$credentials`: así un dispositivo reemplazado recibe 401 en HTTP.

**No abra la sesión en `/centrifugo/*`.** Esas rutas las llama Centrifugo, sin cookie, y no usan `$_SESSION` (la identidad sale
del ticket firmado o de la conexión ya autenticada). Si el arranque de su app abre la sesión en todas las rutas, cada
`connect`, también con un ticket falso, crea un archivo de sesión: miles por minuto bajo un ataque. Declare el prefijo en
la configuración de exhaust (`'request' => ['api_prefixes' => ['centrifugo']]`) y abra la sesión solo si
`\Exhaust\App::usesSession($app->request)` es verdadero (ejemplo en `demo/bootstrap.php`).

## 3. Tablas

```bash
php console websocket:table --prefix=ws_   # escribe database/migrations/..._create_websocket_tables.php
php console migrate
```

El prefijo debe coincidir con `table_prefix`. Registra el comando en `Kernel::add(new TableCommand())`.

## 4. Configuración de Centrifugo

```bash
php console websocket:config --secrets=/ruta/secrets.json --app-url=http://127.0.0.1:8090 \
    --origins=https://app.example.com --cert=/ruta/cert.pem --key=/ruta/key.pem --out=/ruta/centrifugo.json
```

- `secrets.json` lleva `api_key` y `proxy_secret` (mínimo 16 caracteres). Los secretos no se pasan por la línea de
  comandos. El archivo generado los contiene: se crea con permisos 0600.
- `--origins` es una lista de orígenes exactos (`https://host[:puerto]`, separados por coma). Se rechaza el comodín `*`.
- Sin `--cert` y `--key`, Centrifugo habla HTTP plano: ponle delante un proxy inverso con TLS.
- La API de administración queda en el puerto interno, solo en loopback (`--internal-port`, 8444 por defecto): no la
  publiques. El log queda en `warn`; `info` escribe tickets y datos de cada RPC.
- Define los canales `tenant`, `user` (con presencia) y `tab`, y envía el secreto en cada llamada de proxy.
  Comprueba el resultado con `centrifugo checkconfig -c centrifugo.json`.

## 5. Mantenimiento periódico

El despliegue de Centrifugo y el temporizador de `systemd` están en `docs/DESPLIEGUE.md`.

Añade `MaintainCommand` y el planificador a la consola de la app y deja `schedule:run` en el cron cada minuto:

```php
$kernel = (new Kernel('app'))
    ->add(new MaintainCommand())
    ->add(new TableCommand())
    ->add(new ConfigCommand())
    ->add(new ScheduleRunCommand())
    ->schedule(Websocket::schedule(...));   // websocket:maintain cada minuto, sin solaparse
```

`websocket:maintain` entrega lo pendiente del outbox y borra llamadas vencidas, tabs viejos y tickets usados. Sin él,
los avisos que no pudieron publicarse no se reintentan y las tablas crecen.

## 6. Cliente

Carga `assets/exhaust-websocket.js` (requiere `centrifuge-js` 5.8.0):

```js
const ws = new ExhaustWebsocket({
    url: 'wss://host/connection/websocket',
    ticketUrl: '/websocket/ticket',
    headers: () => ({ 'X-CSRF-Token': csrf }),
    methods: { 'tab.state': () => ({ title: document.title }) },  // lo único que el servidor puede llamar
    recover,                                                      // ver sección 7
});
```

Eventos: `connected`, `disconnected`, `unauthorized` (401/419: no reintenta), `publication`, `recovered`, `recover_failed`,
`unavailable` / `available`. El cliente pide un ticket nuevo en cada intento y descarta avisos repetidos por `_mid`.
Cada ticket sirve una sola vez.

Todo dato de un canal o de una respuesta RPC es no confiable: valídalo y escápalo. Si lo pones en el DOM, usa
`textContent`, no HTML.

## 7. Recuperar estado tras una reconexión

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

## 8. Avisos con `engeen.js` (toast, consola y texto)

El puente deja que el servidor muestre un toast, escriba en la consola o ponga texto en un elemento de la página, usando el
`engeen.js` de exhaust. **Solo esas tres cosas**: `script`, `dialog`, `echo`, `assignValue`, `includeScript` e
`includeCss` nunca se ejecutan por esta vía, aunque lleguen en el aviso.

```php
use ExhaustWebsocket\Engeen\Push;

$publisher->publish(Channels::user($who), Push::new()
    ->toast('success', 'Listo', 4000)          // tipos: info, success, warning, error, question
    ->log('info', 'Importación terminada')     // tipos: debug, info, warning, error
    ->text('estado', 'Terminado')              // texto del elemento con id="estado"
    ->toArray());
```

```html
<script src="/exhaust-websocket.js"></script>
<script src="/exhaust-websocket-engeen.js"></script>   <!-- después del cliente -->
<script src="/engeen.js"></script>                     <!-- con su driver de diálogos registrado -->
<script>
    ExhaustWebsocket.bridgeEngeen(ws, { Engeen, accept: (channel) => channel.startsWith('user:'), htmlTargets: ['estado'] });
</script>
```

- **Lo que llega por un canal no es de confianza.** `html` y los toast de `engeen.js` interpretan HTML (un `<img onerror>`
  ejecuta código). Por eso el puente trata los textos como **texto**: `html` usa `textContent` y el título del toast se
  escapa. Mande texto plano y no lo escape en PHP (se vería doble). `trustHtml: true` los deja pasar tal cual; úselo solo si
  cada valor de usuario se escapó en PHP.
- No usa `Engeen.executeCommands`: al terminar cierra el diálogo abierto, y un aviso no debe cerrarle al usuario el diálogo
  en el que trabaja.
- `Push` valida tipos, largos (2.000 caracteres), duración (1–10 s) e ids; el puente vuelve a validar y descarta lo que no
  encaja, avisando con el evento `engeen_rejected` (`detail.reason`).
- Use `accept` para limitarlo a los canales que quiera (p. ej. solo `user:`): un aviso de otro canal se ignora, y
  `htmlTargets: ['estado']` para que `html` solo pueda escribir en esos ids. Sin `htmlTargets`, `html` no escribe en ningún
  elemento (toast y log siguen funcionando); `htmlTargets: null` lo abre a cualquier id de la página, solo si lo necesita.
- Un aviso es como cualquier otro: pasa por el outbox, se entrega al menos una vez y se descarta el repetido por su `_mid`.
  Los que lleguen durante una recuperación (sección 7) se aplican después del estado.

## 9. Tabs vencidos y `tabmanager`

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

## 10. Límites de frecuencia y CSRF

`Routes::register()` limita por **usuario** (no por IP) el ticket (60 por minuto) y el RPC (120 por minuto). El
alias `ws.throttle:<máximo>,<segundos>,<ámbito>` lo implementa; los contadores van al `Cache::store()` de la app, que
debe ser compartido entre procesos (el `FileCache` por defecto lo es; con varios nodos usa `DatabaseCache` o Redis).

```php
Routes::register($routes, ['csrf', $credentials], ['ticket' => [30, 60], 'rpc' => null]);  // cambiar o apagar (null)
```

- Superado el límite, el ticket responde `429` con `Retry-After`. El RPC responde (HTTP 200) un error temporal
  `{code: 429, message: 'rate_limited'}` que llega al cliente.
- El límite va **después** de `csrf` y `credentials`: lo que la autenticación rechaza no gasta el cupo del usuario.
- `connect` no se limita (no hay identidad verificada, y cada intento exige un ticket firmado de un solo uso, que sí está
  limitado). `refresh` tampoco: lo dispara Centrifugo, el navegador no puede llamarlo, y si respondiera un error
  Centrifugo cerraría la conexión.
- CSRF: el ticket exige el token de exhaust (`csrf`, 419 sin él). Las rutas `/centrifugo/*` **no** llevan CSRF: no las
  llama un navegador, se protegen con el secreto compartido.
- **El login es de la app** y debe limitarse por su cuenta. Cuenta los intentos *fallidos* (por cuenta e IP) y reinicia
  el contador al acertar; ver `demo/src/Controllers/Auth.php`. Detrás de un proxy inverso configura
  `request.trusted_proxies`: si no, todos los usuarios comparten IP y un atacante podría bloquear logins ajenos.
- Las rutas propias de la app que publican o llaman a un tab (`/notify`, `/call` en la demo) llevan
  `ws.throttle:<n>,60,session` al final de su lista de middlewares.

## 11. Métricas y `/ready`

```php
// bootstrap.php, tras Websocket::use(...)
Websocket::health();   // añade el check `websocket` al /ready de exhaust
// consola: ->add(new MetricsCommand())
```

`php console websocket:metrics` imprime en formato Prometheus (para el colector de archivos de texto de
`node_exporter`, p. ej. una tarea cada minuto que escriba el resultado en su directorio; así no hace falta publicar
ninguna ruta con métricas):

| Métrica | Qué dice |
|---|---|
| `exhaust_websocket_up` | 1 si Centrifugo responde, 0 si no |
| `exhaust_websocket_clients` | conexiones abiertas (unos segundos de retraso: Centrifugo las publica por nodo cada pocos segundos) |
| `exhaust_websocket_outbox_pending` / `_due` / `_retrying` | cola de publicación: en total, lista para enviar, ya intentada |
| `exhaust_websocket_outbox_overdue_seconds` | cuánto espera el mensaje vencido más antiguo; **crece si `websocket:maintain` dejó de correr** |
| `exhaust_websocket_tabs_known` / `_tabs_connected` | tabs en el registro / los que renovaron hace poco |
| `exhaust_websocket_last_renewal_age_seconds` | segundos desde que cualquier tab renovó |

Solo hay números agregados, sin etiquetas: ni tenants, ni usuarios, ni canales. Alertas útiles: `up == 0`,
`outbox_overdue_seconds > 300`.

- **`/ready` es informativo por defecto.** Con Centrifugo caído, o con la cola sin vaciarse, el check `websocket`
  aparece como `skipped` con el motivo, pero `/ready` sigue en 200. Es a propósito (R4): la app debe seguir sirviendo
  sin websocket, y un `/ready` que fallara sacaría al nodo del balanceador justo cuando el HTTP funciona. Si tu nodo no
  sirve de nada sin websocket, usa `Websocket::health(strict: true)`.
- Cada `/ready` hace una llamada a Centrifugo con un timeout propio y corto (0,5 s; `Websocket::health(timeout: ...)`),
  menor que el de un sondeo típico: un Centrifugo congelado acepta la conexión y no responde, y de otro modo el sondeo
  fallaría y sacaría el nodo. Si lo consulta un balanceador muy seguido, sube el intervalo.
- Centrifugo trae sus propias métricas (conexiones, mensajes, duración de comandos): `websocket:config` activa
  `prometheus` y se sirven en `/metrics` del **puerto interno** (loopback). El puerto público responde 404. No publiques
  el interno; si hay que scrapearlo desde otra máquina, hazlo por un túnel o un proxy con autenticación.

## 12. Reglas que no se deben romper

- Nunca publiques el puerto 8444 (API de Centrifugo) ni quites el secreto de `/centrifugo/*`.
- Deja el log de Centrifugo en `warn`: en `info` escribe tickets y el contenido de los RPC. `websocket:config` y
  `CentrifugoConfig::build` rechazan `info` y `debug` salvo con `--allow-verbose-log=yes` / `allow_verbose_log: true`.
- Publica **después** de confirmar la transacción (`Publisher` con outbox). Una caída de Centrifugo no debe romper HTTP.
- Los canales los asigna el servidor (`tenant:`, `user:`, `tab:`); el navegador no elige canales ni tenant.
- Usa `localhost`, no `127.0.0.1`, en desarrollo: es el origen permitido.
