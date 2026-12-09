// Prueba de carga: N conexiones wss reales (ticket + proxy de conexión en PHP) y difusión a todas.
// Uso: bin/load.sh [conexiones] [mensajes]
import { Centrifuge } from 'centrifuge';
import { createHmac, randomUUID } from 'node:crypto';
import { execSync } from 'node:child_process';
import fs from 'node:fs';

const N = Number(process.argv[2] ?? 1000);
const MESSAGES = Number(process.argv[3] ?? 20);
const { WS_VAR_DIR, WS_PORT, WS_INTERNAL_PORT } = process.env;
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`));

const ticket = (user) => {
    const body = Buffer.from(JSON.stringify({ user, tab: randomUUID(), device: 'load', ver: 0, exp: Math.floor(Date.now() / 1000) + 600 })).toString('base64url');
    return `${body}.${createHmac('sha256', secrets.ticket_key).update(body).digest('hex')}`;
};
const rss = () => Math.round(Number(execSync(`ps -o rss= -p $(pgrep -xo centrifugo)`).toString()) / 1024);
const api = (method, params) => fetch(`http://127.0.0.1:${WS_INTERNAL_PORT}/api/${method}`, {
    method: 'POST', headers: { 'X-API-Key': secrets.api_key, 'Content-Type': 'application/json' }, body: JSON.stringify(params),
}).then((r) => r.json());
const percentile = (sorted, p) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))];

const latencies = [];
let failures = 0;
const idle = rss();
const clients = [];
const started = Date.now();

for (let from = 0; from < N; from += 100) {
    await Promise.all(Array.from({ length: Math.min(100, N - from) }, (_, i) => new Promise((resolve) => {
        const client = new Centrifuge(`wss://localhost:${WS_PORT}/connection/websocket`, { data: { ticket: ticket(`load.u${from + i}`) } });
        client.on('publication', ({ channel, data }) => channel === 'tenant:load' && latencies.push(Date.now() - data.sent));
        client.once('connected', resolve);
        client.once('disconnected', () => { failures++; resolve(); });
        client.connect();
        clients.push(client);
    })));
}

const connectSeconds = (Date.now() - started) / 1000;
await new Promise((r) => setTimeout(r, 12_000)); // las estadísticas del nodo se refrescan cada pocos segundos
const server = (await api('info', {})).result.nodes[0];
const loaded = rss();

for (let m = 0; m < MESSAGES; m++) {
    await api('publish', { channel: 'tenant:load', data: { sent: Date.now(), text: 'x'.repeat(200) } });
    await new Promise((r) => setTimeout(r, 250));
}
await new Promise((r) => setTimeout(r, 2000));

latencies.sort((a, b) => a - b);
console.log(JSON.stringify({
    conexiones_pedidas: N,
    conexiones_en_servidor: server.num_clients,
    fallidas: failures,
    segundos_en_conectar: connectSeconds,
    memoria_centrifugo_MB: { sin_carga: idle, con_carga: loaded },
    KB_por_conexion: Math.round(((loaded - idle) * 1024) / N),
    entregas: `${latencies.length} de ${MESSAGES * N}`,
    latencia_ms: { p50: percentile(latencies, 0.5), p99: percentile(latencies, 0.99), max: latencies.at(-1) },
}, null, 2));
const ok = failures === 0 && latencies.length === MESSAGES * N;
clients.forEach((c) => c.disconnect());
process.exit(ok ? 0 : 1);
