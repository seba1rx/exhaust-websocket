// Reinicio masivo: N clientes conectados, se reinicia Centrifugo y se mide cuánto tardan en volver todos.
// Cada conexión pasa por PHP (proxy de conexión con MySQL: ticket de un solo uso y registro del tab).
// Uso: bin/restart-load.sh [conexiones] [graceful|crash] [segundos con Centrifugo abajo]
// TICKETS=http (por defecto): cada intento de conexión pide su ticket a `/websocket/ticket` con la sesión de su usuario,
// como el cliente real; TICKETS=local firma los tickets aquí (solo mide el proxy de conexión).
// Los clientes se reparten en hilos (`SHARD_SIZE`, 500 por defecto): un solo hilo de Node con miles de conexiones TLS
// no alcanza a completar los handshakes y la prueba mediría al cliente, no al servidor. La sonda de `/health`
// corre en su propio hilo por lo mismo.
import { Centrifuge } from 'centrifuge';
import { createHmac, randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import { Worker, isMainThread, parentPort, workerData } from 'node:worker_threads';
import fs from 'node:fs';

const { WS_VAR_DIR, WS_PORT, WS_INTERNAL_PORT, WS_CENTRIFUGO_BIN, APP_PORT } = process.env;
const APP = `http://localhost:${APP_PORT}`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const percentile = (sorted, p) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))];

if (!isMainThread) {
    // ---------- hilos auxiliares
    const post = (m) => parentPort.postMessage(m);
    let phase = 'inicio';
    parentPort.on('message', (m) => { if (m.phase) phase = m.phase; });

    if (workerData.role === 'probe') {
        // sonda de la app: ¿atiende el resto de las peticiones mientras todo esto pasa?
        const probe = {};
        let probing = true;
        parentPort.on('message', async (m) => {
            if (m.stop) { probing = false; await sleep(500); post({ probe }); }
        });
        while (probing) {
            const t = performance.now();
            let ok = false;
            try { ok = (await fetch(`${APP}/health`, { signal: AbortSignal.timeout(10_000) })).ok; } catch { /* cuenta como fallo */ }
            (probe[phase] ??= []).push([performance.now() - t, ok]);
            await sleep(200);
        }
    } else {
        const { from, to, sessions, httpTickets, minDelay, maxDelay, ticketKey } = workerData;
        const ticketLocal = (i) => {
            const body = Buffer.from(JSON.stringify({
                tenant: 'load', user: `u${i}`, tab: `load-tab-${i}`, device: 'load-device', ver: 0,
                exp: Math.floor(Date.now() / 1000) + 30, jti: randomBytes(12).toString('hex'),
            })).toString('base64url');
            return `${body}.${createHmac('sha256', ticketKey).update(body).digest('hex')}`;
        };
        const tick = (status) => post({ ticket: [phase, status] });
        /** Lo que hace el cliente del package en cada intento: pedir un ticket a PHP. */
        const httpTicket = async (i) => {
            let res;
            try {
                res = await fetch(`${APP}/websocket/ticket`, { method: 'POST', headers: { 'Content-Type': 'application/json', Cookie: sessions[i - from].cookie, 'X-CSRF-Token': sessions[i - from].csrf }, body: JSON.stringify({ tab: `load-tab-${i}` }) });
            } catch (error) { tick('red'); throw error; }
            tick(res.status);
            if (!res.ok) throw new Error(`ticket ${res.status}`);
            return (await res.json()).ticket;
        };
        const clients = [];
        parentPort.on('message', (m) => { if (m.close) { clients.forEach((c) => c.disconnect()); post({ closed: true }); } });
        for (let a = from; a < to; a += 100) {
            await Promise.all(Array.from({ length: Math.min(100, to - a) }, (_, k) => new Promise((resolve) => {
                const i = a + k;
                const client = new Centrifuge(`wss://localhost:${WS_PORT}/connection/websocket`, {
                    getData: async () => { if (!httpTickets) post({ minted: 1 }); return { ticket: httpTickets ? await httpTicket(i) : ticketLocal(i) }; },
                    minReconnectDelay: minDelay, maxReconnectDelay: maxDelay,
                });
                client.on('connected', () => { post({ up: [i, true] }); resolve(); });
                // al caer el servidor centrifuge-js pasa a `connecting` (reintenta), no a `disconnected`
                client.on('connecting', () => post({ up: [i, false] }));
                client.on('disconnected', () => post({ up: [i, false] }));
                client.on('error', () => post({ error: 1 }));
                client.on('publication', ({ channel }) => { if (channel === 'tenant:load') post({ received: i }); });
                client.connect();
                clients.push(client);
            })));
        }
        post({ ready: true });
    }
} else {
const N = Number(process.argv[2] ?? 1000);
const MODE = process.argv[3] ?? 'graceful';
const DOWN_SECONDS = Number(process.argv[4] ?? 2);
// esperas de reconexión del cliente: por defecto las del cliente del package (200 ms a 5 s)
const MIN_DELAY = Number(process.env.MIN_DELAY ?? 200);
const MAX_DELAY = Number(process.env.MAX_DELAY ?? 5000);
const HTTP_TICKETS = (process.env.TICKETS ?? 'http') === 'http';
const SHARD_SIZE = Number(process.env.SHARD_SIZE ?? 500);
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`));

let phase = 'inicio';
const workers = [];
const setPhase = (p) => { phase = p; workers.forEach((w) => w.postMessage({ phase: p })); };
const ticketStatus = {};   // fase -> { código -> cuántos }
let minted = 0;
let errors = 0;
const connected = new Array(N).fill(false);
const received = new Array(N).fill(0);
const onMessage = (m) => {
    if (m.up) connected[m.up[0]] = m.up[1];
    else if (m.error) errors++;
    else if (m.received !== undefined) received[m.received]++;
    else if (m.minted) minted++;
    else if (m.ticket) { const [ph, st] = m.ticket; const p = (ticketStatus[ph] ??= {}); p[st] = (p[st] ?? 0) + 1; minted++; }
};

/** Entra con el usuario `load.u<i>` y guarda su cookie y su token CSRF. */
const login = async (i) => {
    let res;
    // un proxy delante de PHP puede rechazar (503/504) mientras se entra en masa: se reintenta
    for (let attempt = 0; attempt < 8; attempt++) {
        res = await fetch(`${APP}/login`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ tenant: 'load', name: `u${i}`, password: 'demo', device: 'load-device' }) });
        if (res.status < 500) break;
        await sleep(500 * (attempt + 1));
    }
    if (res.status !== 200) throw new Error(`login ${i}: ${res.status}`);
    return { cookie: res.headers.getSetCookie().map((c) => c.split(';')[0]).join('; '), csrf: (await res.json()).csrf };
};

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
// si el arnés cae (p. ej. un login falla) no deja un Centrifugo huérfano ocupando los puertos
process.on('exit', () => server?.kill('SIGKILL'));
await waitHealthy();

const sessions = new Array(N);
if (HTTP_TICKETS) {
    const loginStart = Date.now();
    let nextLogin = 0;
    await Promise.all(Array.from({ length: 16 }, async () => { while (nextLogin < N) { const i = nextLogin++; sessions[i] = await login(i); } }));
    console.error(`login de ${N} usuarios: ${((Date.now() - loginStart) / 1000).toFixed(1)} s`);
}

const probeWorker = new Worker(new URL(import.meta.url), { workerData: { role: 'probe' } });
let probe = {};
probeWorker.on('message', (m) => { if (m.probe) probe = m.probe; });
workers.push(probeWorker);
setPhase('conexion inicial');

// --- conexión inicial: un hilo por cada SHARD_SIZE clientes
const initialStart = Date.now();
const shards = [];
for (let from = 0; from < N; from += SHARD_SIZE) {
    const to = Math.min(N, from + SHARD_SIZE);
    const w = new Worker(new URL(import.meta.url), { workerData: { role: 'clients', from, to, sessions: sessions.slice(from, to), httpTickets: HTTP_TICKETS, minDelay: MIN_DELAY, maxDelay: MAX_DELAY, ticketKey: secrets.ticket_key } });
    shards.push(new Promise((resolve) => w.on('message', (m) => { if (m.ready) resolve(); else onMessage(m); })));
    workers.push(w);
}
workers.forEach((w) => w.postMessage({ phase }));
await Promise.all(shards);
const count = () => connected.filter(Boolean).length;
const initialSeconds = (Date.now() - initialStart) / 1000;
setPhase('estable');
await sleep(3000);
const before = count();
const mintedBefore = minted;
const errorsBefore = errors;

// --- reinicio
const stopped = Date.now();
setPhase('centrifugo caido');
await stop(MODE === 'crash' ? 'SIGKILL' : 'SIGTERM');
await sleep(DOWN_SECONDS * 1000);   // `RestartSec` de la unidad systemd
const restarted = Date.now();
start();
await waitHealthy();
const ready = Date.now();
setPhase('recuperacion');
const mintedAtReady = minted;
const errorsAtReady = errors;

// --- recuperación: se muestrea cada 100 ms
const probeStats = () => Object.fromEntries(Object.entries(probe).map(([ph, v]) => {
    const ms = v.map(([m]) => m).sort((a, b) => a - b);
    return [ph, { sondeos: v.length, fallidos: v.filter(([, ok]) => !ok).length, p50_ms: Math.round(percentile(ms, 0.5)), p99_ms: Math.round(percentile(ms, 0.99)), max_ms: Math.round(ms.at(-1)) }];
}));
const marks = { 50: null, 90: null, 99: null, 100: null };
const series = [];
const limit = ready + Number(process.env.RECOVERY_SECONDS ?? 120) * 1000;
while (Date.now() < limit && marks[100] === null) {
    const now = count();
    series.push([Math.round((Date.now() - ready) / 100) / 10, now]);
    for (const p of [50, 90, 99, 100]) if (marks[p] === null && now >= (N * p) / 100) marks[p] = (Date.now() - ready) / 1000;
    await sleep(100);
}
const recovered = count();
setPhase('despues');
await sleep(3000);   // que el nodo termine de registrar las suscripciones

// --- ¿todo sigue funcionando? una difusión a todos
await api('publish', { channel: 'tenant:load', data: { text: 'despues del reinicio' } });
await sleep(3000);
probeWorker.postMessage({ stop: true });
await sleep(1500);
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
    sonda_de_la_app_health_por_fase: probeStats(),
    arranque_de_centrifugo_s: (ready - restarted) / 1000,
    corte_total_s: (ready - stopped) / 1000,
}, null, 2));

workers.forEach((w) => w.postMessage({ close: true }));
await stop('SIGTERM');
process.exit(recovered === N && delivered === N ? 0 : 1);
}
