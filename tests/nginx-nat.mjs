// Muchos usuarios legítimos detrás de UNA misma IP, con los límites por IP de nginx (la lanza bin/nginx-limits.sh con
// SCENARIO=nat). Mide (1) cuánto tardan en conectar todos a la vez y (2) cuánto tardan en volver tras reiniciar
// Centrifugo a la fuerza (kill -9), con las esperas de reconexión del cliente del package (200 ms a 5 s).
import { Centrifuge } from 'centrifuge';
import { createHmac, randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import fs from 'node:fs';

const { WS_VAR_DIR, WS_PORT, WS_CENTRIFUGO_BIN } = process.env;
const N = Number(process.env.CLIENTS ?? 100);
const PHASE_SECONDS = Number(process.env.PHASE_SECONDS ?? 60);
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`, 'utf8'));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const ticket = (i) => {
    const body = Buffer.from(JSON.stringify({
        tenant: 'load', user: `u${i}`, tab: `nat-tab-${i}`, device: 'nat-device', ver: 0,
        exp: Math.floor(Date.now() / 1000) + 30, jti: randomBytes(12).toString('hex'),
    })).toString('base64url');
    return `${body}.${createHmac('sha256', secrets.ticket_key).update(body).digest('hex')}`;
};

/** Estados HTTP que nginx dio en el puerto wss desde la última llamada. */
let logOffset = 0;
const wssStatuses = () => {
    const text = fs.readFileSync(`${WS_VAR_DIR}/log/nginx-ws.log`, 'utf8');
    const lines = text.slice(logOffset).split('\n').filter((l) => l.startsWith(`${WS_PORT} `));
    logOffset = text.length;
    return lines.reduce((a, l) => { const s = l.slice(l.lastIndexOf(' ') + 1); return { ...a, [s]: (a[s] ?? 0) + 1 }; }, {});
};
wssStatuses();

const up = new Set();
const clients = Array.from({ length: N }, (_, i) => {
    const c = new Centrifuge(`wss://localhost:${WS_PORT}/connection/websocket`, {
        getData: async () => ({ ticket: ticket(i) }), minReconnectDelay: 200, maxReconnectDelay: 5000,
    });
    c.on('connected', () => up.add(i));
    c.on('connecting', () => up.delete(i));
    c.on('disconnected', () => up.delete(i));
    return c;
});

/** Espera a que haya al menos `target` conectados; devuelve la serie de «conectados a los 2, 5, 10, 20, 40 s» y el tiempo. */
async function waitFor(target, label) {
    const started = performance.now();
    const marks = {};
    const checkpoints = [2, 5, 10, 20, 40];
    let reached = null;
    while ((performance.now() - started) / 1000 < PHASE_SECONDS) {
        const t = (performance.now() - started) / 1000;
        for (const c of checkpoints) if (t >= c && marks[c] === undefined) marks[c] = up.size;
        if (up.size >= target && reached === null) reached = t;
        if (reached !== null && t >= reached) break;
        await sleep(100);
    }
    const final = up.size;
    return { label, target, reached, final, marks, statuses: wssStatuses() };
}

const report = [];
const show = (r) => {
    console.log(`${r.label}: ${r.reached === null ? `NO llegaron (${r.final}/${N} a los ${PHASE_SECONDS} s)` : `${r.target}/${N} en ${r.reached.toFixed(1)} s`}` +
        ` · conectados a los ${Object.entries(r.marks).map(([s, n]) => `${s} s: ${n}`).join(', ')} · nginx: ${JSON.stringify(r.statuses)}`);
    report.push(r);
};

console.log(`${N} usuarios tras una IP · límites: ${process.env.LIMITS === 'yes' ? `${process.env.RATE}/s, ráfaga ${process.env.BURST}, ${process.env.CONN} conexiones` : 'ninguno'}`);
clients.forEach((c) => c.connect());
show(await waitFor(N, 'conexión simultánea'));

// reinicio a la fuerza de Centrifugo: caen todas las conexiones y vuelven con la espera del cliente
const everyoneUp = up.size;
if (everyoneUp > 0) {
    try { process.kill(Number(fs.readFileSync(`${WS_VAR_DIR}/centrifugo.pid`, 'utf8')), 'SIGKILL'); } catch { /* ya no estaba */ }
    await sleep(1500);
    const out = fs.openSync(`${WS_VAR_DIR}/log/centrifugo2.log`, 'a');
    const child = spawn(WS_CENTRIFUGO_BIN, ['-c', `${WS_VAR_DIR}/centrifugo.json`], { stdio: ['ignore', out, out] });
    process.on('exit', () => child.kill('SIGKILL'));
    wssStatuses();
    show(await waitFor(Math.ceil(everyoneUp * 0.99), `reinicio de Centrifugo (con ${everyoneUp} conectados antes)`));
}
console.log(`RESULT ${JSON.stringify({ n: N, limits: process.env.LIMITS, rate: process.env.RATE, burst: process.env.BURST, conn: process.env.CONN, report })}`);
clients.forEach((c) => c.disconnect());
await sleep(300);
process.exit(0);
