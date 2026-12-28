// Reinicio masivo: N clientes conectados, se reinicia Centrifugo y se mide cuánto tardan en volver todos.
// Cada conexión pasa por PHP (proxy de conexión con MySQL: ticket de un solo uso y registro del tab).
// Uso: bin/restart-load.sh [conexiones] [graceful|crash] [segundos con Centrifugo abajo]
// TICKETS=http (por defecto): cada intento de conexión pide su ticket a `/websocket/ticket` con la sesión de su usuario,
// como el cliente real; TICKETS=local firma los tickets aquí (solo mide el proxy de conexión).
// Mientras tanto una sonda pide `/health` cada 200 ms: mide si el resto de la app sigue atendiendo (R4).
import { Centrifuge } from 'centrifuge';
import { createHmac, randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import fs from 'node:fs';

const N = Number(process.argv[2] ?? 1000);
const MODE = process.argv[3] ?? 'graceful';
const DOWN_SECONDS = Number(process.argv[4] ?? 2);
const { WS_VAR_DIR, WS_PORT, WS_INTERNAL_PORT, WS_CENTRIFUGO_BIN, APP_PORT } = process.env;
// esperas de reconexión del cliente: por defecto las del cliente del package (200 ms a 5 s)
const MIN_DELAY = Number(process.env.MIN_DELAY ?? 200);
const MAX_DELAY = Number(process.env.MAX_DELAY ?? 5000);
const HTTP_TICKETS = (process.env.TICKETS ?? 'http') === 'http';
const APP = `http://localhost:${APP_PORT}`;
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const percentile = (sorted, p) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))];

/** Ticket con el mismo formato que `HmacTicketIssuer`. Cada intento de conexión pide uno nuevo (un solo uso). */
let minted = 0;
const ticket = (i) => {
    minted++;
    const body = Buffer.from(JSON.stringify({
        tenant: 'load', user: `u${i}`, tab: `load-tab-${i}`, device: 'load-device', ver: 0,
        exp: Math.floor(Date.now() / 1000) + 30, jti: randomBytes(12).toString('hex'),
    })).toString('base64url');
    return `${body}.${createHmac('sha256', secrets.ticket_key).update(body).digest('hex')}`;
};
let phase = 'inicio';
const ticketStatus = {};   // fase -> { código -> cuántos }
const count_ = (status) => { const p = (ticketStatus[phase] ??= {}); p[status] = (p[status] ?? 0) + 1; };
const sessions = [];

/** Entra con el usuario `load.u<i>` y guarda su cookie y su token CSRF. */
const login = async (i) => {
    const res = await fetch(`${APP}/login`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ tenant: 'load', name: `u${i}`, password: 'demo', device: 'load-device' }) });
    if (res.status !== 200) throw new Error(`login ${i}: ${res.status}`);
    sessions[i] = { cookie: res.headers.getSetCookie().map((c) => c.split(';')[0]).join('; '), csrf: (await res.json()).csrf };
};
/** Lo que hace el cliente del package en cada intento: pedir un ticket a PHP. */
const httpTicket = async (i) => {
    let res;
    try {
        res = await fetch(`${APP}/websocket/ticket`, { method: 'POST', headers: { 'Content-Type': 'application/json', Cookie: sessions[i].cookie, 'X-CSRF-Token': sessions[i].csrf }, body: JSON.stringify({ tab: `load-tab-${i}` }) });
    } catch (error) { count_('red'); throw error; }
    count_(res.status);
    if (!res.ok) throw new Error(`ticket ${res.status}`);
    return (await res.json()).ticket;
};

// --- sonda de la app: ¿atiende el resto de las peticiones mientras todo esto pasa?
const probe = {};
let probing = true;
const probeLoop = (async () => {
    while (probing) {
        const t = performance.now();
        let ok = false;
        try { ok = (await fetch(`${APP}/health`, { signal: AbortSignal.timeout(10_000) })).ok; } catch { /* cuenta como fallo */ }
        (probe[phase] ??= []).push([performance.now() - t, ok]);
        await sleep(200);
    }
})();
const probeStats = () => Object.fromEntries(Object.entries(probe).map(([ph, v]) => {
    const ms = v.map(([m]) => m).sort((a, b) => a - b);
    return [ph, { sondeos: v.length, fallidos: v.filter(([, ok]) => !ok).length, p50_ms: Math.round(percentile(ms, 0.5)), p99_ms: Math.round(percentile(ms, 0.99)), max_ms: Math.round(ms.at(-1)) }];
}));

const api = (method, params) => fetch(`http://127.0.0.1:${WS_INTERNAL_PORT}/api/${method}`, {
    method: 'POST', headers: { 'X-API-Key': secrets.api_key, 'Content-Type': 'application/json' }, body: JSON.stringify(params),
}).then((r) => r.json());
const healthy = () => fetch(`http://127.0.0.1:${WS_INTERNAL_PORT}/health`).then((r) => r.ok, () => false);

let server = null;
const start = () => {
    const out = fs.openSync(`${WS_VAR_DIR}/log/centrifugo.log`, 'a');
    server = spawn(WS_CENTRIFUGO_BIN, ['-c', `${WS_VAR_DIR}/centrifugo.json`], { stdio: ['ignore', out, out] });
};
const stop = (signal) => new Promise((resolve) => { server.once('exit', resolve); server.kill(signal); });
const waitHealthy = async () => { while (!(await healthy())) await sleep(50); };

start();
await waitHealthy();

if (HTTP_TICKETS) {
    const loginStart = Date.now();
    let nextLogin = 0;
    await Promise.all(Array.from({ length: 16 }, async () => { while (nextLogin < N) await login(nextLogin++); }));
    console.error(`login de ${N} usuarios: ${((Date.now() - loginStart) / 1000).toFixed(1)} s`);
}
phase = 'conexion inicial';

// --- conexión inicial
const connected = new Array(N).fill(false);
const received = new Array(N).fill(0);
let errors = 0;
const clients = [];
const initialStart = Date.now();
for (let from = 0; from < N; from += 100) {
    await Promise.all(Array.from({ length: Math.min(100, N - from) }, (_, k) => new Promise((resolve) => {
        const i = from + k;
                const client = new Centrifuge(`wss://localhost:${WS_PORT}/connection/websocket`, {
            getData: async () => ({ ticket: HTTP_TICKETS ? await httpTicket(i) : ticket(i) }), minReconnectDelay: MIN_DELAY, maxReconnectDelay: MAX_DELAY,
        });
        client.on('connected', () => { connected[i] = true; resolve(); });
        // al caer el servidor centrifuge-js pasa a `connecting` (reintenta), no a `disconnected`
        client.on('connecting', () => { connected[i] = false; });
        client.on('disconnected', () => { connected[i] = false; });
        client.on('error', () => { errors++; });
        client.on('publication', ({ channel }) => { if (channel === 'tenant:load') received[i]++; });
        client.connect();
        clients.push(client);
    })));
}
const count = () => connected.filter(Boolean).length;
const initialSeconds = (Date.now() - initialStart) / 1000;
phase = 'estable';
await sleep(3000);
const before = count();
const mintedBefore = minted;
const errorsBefore = errors;

// --- reinicio
const stopped = Date.now();
phase = 'centrifugo caido';
await stop(MODE === 'crash' ? 'SIGKILL' : 'SIGTERM');
await sleep(DOWN_SECONDS * 1000);   // `RestartSec` de la unidad systemd
const restarted = Date.now();
start();
await waitHealthy();
const ready = Date.now();
phase = 'recuperacion';
const mintedAtReady = minted;
const errorsAtReady = errors;

// --- recuperación: se muestrea cada 100 ms
const marks = { 50: null, 90: null, 99: null, 100: null };
const series = [];
const limit = ready + 120_000;
while (Date.now() < limit && marks[100] === null) {
    const now = count();
    series.push([Math.round((Date.now() - ready) / 100) / 10, now]);
    for (const p of [50, 90, 99, 100]) if (marks[p] === null && now >= (N * p) / 100) marks[p] = (Date.now() - ready) / 1000;
    await sleep(100);
}
const recovered = count();
phase = 'despues';
await sleep(3000);   // que el nodo termine de registrar las suscripciones

// --- ¿todo sigue funcionando? una difusión a todos
await api('publish', { channel: 'tenant:load', data: { text: 'despues del reinicio' } });
await sleep(3000);
const delivered = received.filter((n) => n > 0).length;

// el tamaño de cada «ola»: cuántos se reconectaron en cada segundo
const perSecond = [];
for (const [t, c] of series) { const s = Math.floor(t); perSecond[s] = Math.max(perSecond[s] ?? 0, c); }

console.log(JSON.stringify({
    conexiones: N,
    modo: MODE,
    espera_de_reconexion_ms: [MIN_DELAY, MAX_DELAY],
    tickets: HTTP_TICKETS ? 'http (/websocket/ticket)' : 'locales',
    segundos_con_centrifugo_abajo: DOWN_SECONDS,
    segundos_en_la_conexion_inicial: initialSeconds,
    conexiones_por_segundo_iniciales: Math.round(N / initialSeconds),
    conectados_antes: before,
    conectados_despues: recovered,
    segundos_hasta: Object.fromEntries(Object.entries(marks).map(([p, s]) => [`${p}%`, s === null ? null : Math.round(s * 10) / 10])),
    intentos_con_centrifugo_abajo: mintedAtReady - mintedBefore,
    intentos_tras_arrancar: minted - mintedAtReady,
    errores_con_centrifugo_abajo: errorsAtReady - errorsBefore,
    errores_tras_arrancar: errors - errorsAtReady,
    recibieron_la_difusion_posterior: `${delivered} de ${N}`,
    conectados_por_segundo_tras_arrancar: perSecond,
    pedidos_de_ticket_a_php_por_fase_y_codigo: ticketStatus,
    sonda_de_la_app_health_por_fase: (probing = false, await probeLoop, probeStats()),
    arranque_de_centrifugo_s: (ready - restarted) / 1000,
    corte_total_s: (ready - stopped) / 1000,
}, null, 2));

clients.forEach((c) => c.disconnect());
await stop('SIGTERM');
process.exit(recovered === N && delivered === N ? 0 : 1);
