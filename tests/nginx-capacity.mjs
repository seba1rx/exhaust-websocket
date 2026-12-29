// Capacidad de la app detrás de nginx (php-fpm con pm.max_children acotado): pedidos `/centrifugo/connect` con tickets
// VÁLIDOS (ticket de un solo uso, registro del tab y lectura de la credencial en MySQL) con una concurrencia fija durante
// unos segundos, y una sonda de `/health` al lado. Va directo al puerto de la app (no pasa por los límites del wss):
// mide lo que PHP aguanta, no lo que nginx deja pasar. La lanza bin/nginx-limits.sh con SCENARIO=capacity.
import { createHmac, randomBytes } from 'node:crypto';
import http from 'node:http';
import fs from 'node:fs';

const { WS_VAR_DIR, APP_PORT } = process.env;
const SECONDS = Number(process.env.PHASE_SECONDS ?? 8);
const LEVELS = (process.env.CONCURRENCY ?? '10,50,200,1000').split(',').map(Number);
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`, 'utf8'));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const agent = new http.Agent({ keepAlive: true, maxSockets: Infinity });
const probeAgent = new http.Agent({ keepAlive: true, maxSockets: 4 });

let seq = 0;
const body = () => {
    const i = ++seq % 40;
    const claims = Buffer.from(JSON.stringify({
        tenant: 'load', user: `u${i}`, tab: `cap-tab-${i}`, device: 'cap-device', ver: 0,
        exp: Math.floor(Date.now() / 1000) + 30, jti: randomBytes(12).toString('hex'),
    })).toString('base64url');
    return JSON.stringify({ data: { ticket: `${claims}.${createHmac('sha256', secrets.ticket_key).update(claims).digest('hex')}` } });
};

/** Un pedido; resuelve [ms, estado, ¿aceptado?]. `error` si la red falla, `timeout` si pasa de 20 s. */
const request = (path, method, payload, headers, useAgent) => new Promise((resolve) => {
    const t = performance.now();
    const req = http.request({ host: '127.0.0.1', port: Number(APP_PORT), path, method, agent: useAgent, headers: { Host: 'localhost', ...headers }, timeout: 20_000 }, (res) => {
        let text = '';
        res.on('data', (c) => { text += c; });
        res.on('end', () => resolve([performance.now() - t, res.statusCode, text.includes('"result"'), text]));
    });
    req.on('timeout', () => { req.destroy(); resolve([performance.now() - t, 'timeout', false]); });
    req.on('error', () => resolve([performance.now() - t, 'error', false]));
    if (payload) req.end(payload); else req.end();
});

const pct = (arr, p) => arr[Math.min(arr.length - 1, Math.floor(arr.length * p))];
const count = (rows) => rows.reduce((a, [, s]) => ({ ...a, [s]: (a[s] ?? 0) + 1 }), {});
const results = [];
console.log(`php-fpm: ${process.env.FPM_CHILDREN ?? 'sin fpm'} procesos · ${SECONDS} s por nivel de concurrencia`);

for (const level of LEVELS) {
    const rows = [];
    const probes = [];
    let running = true;
    const started = performance.now();
    const workers = Array.from({ length: level }, async () => {
        while (running) rows.push(await request('/centrifugo/connect', 'POST', body(), { 'Content-Type': 'application/json', 'X-Proxy-Secret': secrets.proxy_secret }, agent));
    });
    const probe = (async () => { while (running) { probes.push(await request('/health', 'GET', null, {}, probeAgent)); await sleep(100); } })();
    await sleep(SECONDS * 1000);
    running = false;
    await Promise.all([...workers, probe]);
    const seconds = (performance.now() - started) / 1000;
    const okRows = rows.filter(([, s, accepted]) => s === 200 && accepted);
    const lat = okRows.map(([ms]) => ms).sort((a, b) => a - b);
    const probeOk = probes.filter(([, s]) => s === 200).map(([ms]) => ms).sort((a, b) => a - b);
    // un 200 que no es una aceptación es una respuesta de rechazo de la app: se muestra cuál (no se supone)
    const refused = [...new Set(rows.filter(([, s, accepted]) => s === 200 && !accepted).map(([, , , text]) => text.slice(0, 120)))].slice(0, 3);
    const r = {
        concurrency: level, rps: Math.round(rows.length / seconds), accepted: okRows.length, statuses: count(rows),
        p50: Math.round(pct(lat, 0.5) ?? 0), p95: Math.round(pct(lat, 0.95) ?? 0), max: Math.round(lat.at(-1) ?? 0),
        health_ok: `${probeOk.length}/${probes.length}`, health_p50: Math.round(pct(probeOk, 0.5) ?? 0), health_max: Math.round(probeOk.at(-1) ?? 0), health_fail: count(probes.filter(([, s]) => s !== 200)), refused,
    };
    results.push(r);
    console.log(`concurrencia ${String(level).padStart(4)}: ${String(r.rps).padStart(4)} connect/s · aceptados ${r.accepted} · estados ${JSON.stringify(r.statuses)} · latencia p50 ${r.p50} ms, p95 ${r.p95} ms, máx ${r.max} ms · /health ${r.health_ok} p50 ${r.health_p50} ms máx ${r.health_max} ms ${JSON.stringify(r.health_fail)}${refused.length ? ` · 200 sin aceptar: ${JSON.stringify(refused)}` : ''}`);
    await sleep(1500);
}
const sessions = fs.existsSync(`${WS_VAR_DIR}/sessions`) ? fs.readdirSync(`${WS_VAR_DIR}/sessions`).length : 0;
console.log(`archivos de sesión que dejaron los pedidos: ${sessions}`);
console.log(`RESULT_CAP ${JSON.stringify({ children: process.env.FPM_CHILDREN ?? null, results })}`);
process.exit(0);
