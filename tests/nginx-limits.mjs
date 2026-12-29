// Prueba de los límites por IP de nginx delante de Centrifugo (la lanza bin/nginx-limits.sh).
// Un «atacante» (127.0.0.2) abre websockets a toda velocidad y manda un connect con un ticket falso: cada uno que
// llega a Centrifugo obliga a PHP a atender `/centrifugo/connect`. Mientras tanto un usuario legítimo (otra IP de origen)
// debe seguir conectando. Con LIMITS=no se mide lo mismo sin los límites, para ver la diferencia.
import { Centrifuge } from 'centrifuge';
import { createHmac, randomBytes } from 'node:crypto';
import http from 'node:http';
import tls from 'node:tls';
import fs from 'node:fs';

const { WS_VAR_DIR, WS_PORT, APP_PORT } = process.env;
const LIMITS = process.env.LIMITS === 'yes';
const ATTEMPTS = Number(process.env.ATTEMPTS ?? 400);
const RATE = Number(process.env.RATE ?? 50);
const BURST = Number(process.env.BURST ?? 100);
const CONCURRENCY = 50;
const secrets = JSON.parse(fs.readFileSync(`${WS_VAR_DIR}/secrets.json`, 'utf8'));
const ca = fs.readFileSync(`${WS_VAR_DIR}/tls/cert.pem`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const failures = [];
const expect = (ok, what) => { console.log(`  ${ok ? 'OK ' : 'MAL'} ${what}`); if (!ok) failures.push(what); };

/** Pedidos que nginx dejó pasar hasta PHP en el puerto de la app: la medida de «cuánto trabajo le llegó a PHP». */
const phpConnectHits = () => {
    const log = fs.readFileSync(`${WS_VAR_DIR}/log/nginx-ws.log`, 'utf8').split('\n');
    return log.filter((l) => l.startsWith(`${APP_PORT} `) && l.includes('POST /centrifugo/connect') && l.endsWith(' 200')).length;
};

/** Estados que nginx dio a `/centrifugo/connect` en el puerto de la app (200 = lo atendió PHP; 502/504 = PHP no daba abasto). */
const appStatuses = () => {
    const lines = fs.readFileSync(`${WS_VAR_DIR}/log/nginx-ws.log`, 'utf8').split('\n');
    return lines.filter((l) => l.startsWith(`${APP_PORT} `) && l.includes('/centrifugo/connect')).reduce((a, l) => {
        const status = l.slice(l.lastIndexOf(' ') + 1);
        return { ...a, [status]: (a[status] ?? 0) + 1 };
    }, {});
};
const diff = (after, before) => Object.fromEntries(Object.entries(after).map(([k, v]) => [k, v - (before[k] ?? 0)]).filter(([, v]) => v > 0));

/** Una conexión del atacante: handshake de websocket, un connect con ticket falso y espera lo que conteste el servidor. */
function attack() {
    return new Promise((resolve) => {
        let settled = false;
        const done = (r) => { if (!settled) { settled = true; socket.destroy(); resolve(r); } };
        const socket = tls.connect({ host: '127.0.0.1', port: Number(WS_PORT), localAddress: '127.0.0.2', ca, servername: 'localhost' });
        let buffer = Buffer.alloc(0);
        let upgraded = false;
        socket.setTimeout(4000, () => done({ status: 'timeout' }));
        socket.on('error', () => done({ status: 'error' }));
        socket.on('close', () => done({ status: upgraded ? 'closed' : 'error' }));
        socket.on('secureConnect', () => {
            socket.write(`GET /connection/websocket HTTP/1.1\r\nHost: localhost:${WS_PORT}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ${randomBytes(16).toString('base64')}\r\nSec-WebSocket-Version: 13\r\n\r\n`);
        });
        socket.on('data', (chunk) => {
            if (upgraded) return done({ status: 101, reached: true });
            buffer = Buffer.concat([buffer, chunk]);
            if (!buffer.includes('\r\n\r\n')) return;
            const status = Number(buffer.toString('latin1').match(/^HTTP\/1\.1 (\d+)/)?.[1]);
            if (status !== 101) return done({ status });
            upgraded = true;
            // trama de texto con máscara (obligatoria del cliente al servidor): connect con un ticket que no es nuestro
            const payload = Buffer.from(JSON.stringify({ id: 1, connect: { data: { ticket: 'x.y' } } }));
            const mask = randomBytes(4);
            const body = Buffer.from(payload.map((b, i) => b ^ mask[i % 4]));
            socket.write(Buffer.concat([Buffer.from([0x81, 0x80 | payload.length]), mask, body]));
        });
    });
}

const ticket = (i) => {
    const body = Buffer.from(JSON.stringify({
        tenant: 'load', user: `u${i}`, tab: `load-tab-${i}`, device: 'load-device', ver: 0,
        exp: Math.floor(Date.now() / 1000) + 30, jti: randomBytes(12).toString('hex'),
    })).toString('base64url');
    return `${body}.${createHmac('sha256', secrets.ticket_key).update(body).digest('hex')}`;
};

/** Un usuario legítimo conecta con un ticket firmado; devuelve cuánto tardó, o null si no lo logró. */
let legitSeq = 0;
const legitFailures = new Set();
function legit() {
    const i = ++legitSeq;
    return new Promise((resolve) => {
        const started = performance.now();
        const client = new Centrifuge(`wss://localhost:${WS_PORT}/connection/websocket`, {
            getData: async () => ({ ticket: ticket(i) }), minReconnectDelay: 100_000, maxReconnectDelay: 100_000,
        });
        let reason = 'sin respuesta en 5 s';
        let settled = false;
        const finish = (ms) => {
            // disconnect() emite `disconnected` al instante: sin esta marca resolvería con null antes que con el tiempo
            if (settled) return;
            settled = true;
            if (ms === null) legitFailures.add(reason);
            resolve(ms);
            client.disconnect();
        };
        client.on('connected', () => finish(performance.now() - started));
        client.on('error', (e) => { reason = `error ${e.error?.message ?? e.error?.code ?? ''}`; });
        client.on('disconnected', (e) => { reason = `desconectado ${e.code} ${e.reason}`; finish(null); });
        setTimeout(() => finish(null), 5000);
        client.connect();
    });
}

/** Petición a la app por el puerto de nginx, saliendo desde la IP `from`. */
const appPost = (from, headers) => new Promise((resolve, reject) => {
    const req = http.request({ host: '127.0.0.1', port: Number(APP_PORT), path: '/centrifugo/connect', method: 'POST', localAddress: from, headers: { Host: 'localhost', 'Content-Type': 'application/json', ...headers } }, (res) => {
        let text = '';
        res.on('data', (c) => { text += c; });
        res.on('end', () => resolve({ status: res.statusCode, text }));
    });
    req.on('error', reject);
    req.end('{"data":{"ticket":"x.y"}}');
});

console.log(`nginx ${LIMITS ? 'CON' : 'SIN'} límites · ${ATTEMPTS} conexiones falsas con ${CONCURRENCY} a la vez desde 127.0.0.2 · límite ${RATE}/s, ráfaga ${BURST}`);

// 1) base: sin ataque, el usuario legítimo conecta
let times = await Promise.all(Array.from({ length: 5 }, legit));
console.log(`1) sin ataque: ${times.filter((t) => t !== null).length}/5 conectan ${[...legitFailures].join('; ')}`);
expect(times.every((t) => t !== null), 'el usuario legítimo conecta sin ataque (a través de TLS, nginx y Centrifugo)');

// 2) ataque con un usuario legítimo conectando a la vez
const hitsBefore = phpConnectHits();
const appBefore = appStatuses();
const results = [];
let next = 0;
const started = performance.now();
const workers = Array.from({ length: CONCURRENCY }, async () => {
    while (next < ATTEMPTS) { next++; results.push(await attack()); }
});
let attacking = true;
const legitDuring = [];
// ¿sigue atendiendo la app lo demás (la sonda de salud va por nginx, como un usuario)? Latencia y estado de cada pedido
const probes = [];
const probeLoop = (async () => {
    while (attacking) {
        const t = performance.now();
        let status = 'error';
        try { status = (await fetch(`http://localhost:${APP_PORT}/health`, { signal: AbortSignal.timeout(15_000) })).status; } catch { /* error de red */ }
        probes.push([performance.now() - t, status]);
        await sleep(100);
    }
})();
const legitLoop = (async () => { while (attacking) { legitDuring.push(await legit()); await sleep(200); } })();
await Promise.all(workers);
attacking = false;
await Promise.all([legitLoop, probeLoop]);
const seconds = (performance.now() - started) / 1000;
await sleep(500);
const hits = phpConnectHits() - hitsBefore;
const byStatus = results.reduce((a, r) => ({ ...a, [r.status]: (a[r.status] ?? 0) + 1 }), {});
console.log(`2) ataque de ${seconds.toFixed(1)} s: respuestas de nginx/Centrifugo ${JSON.stringify(byStatus)}`);
console.log(`   llegaron a Centrifugo y contestó: ${results.filter((r) => r.reached).length} · pedidos de connect que llegaron a PHP: ${hits}`);
const appCodes = diff(appStatuses(), appBefore);
const probeOk = probes.filter(([, s]) => s === 200).map(([ms]) => ms).sort((a, b) => a - b);
const q = (p) => probeOk[Math.min(probeOk.length - 1, Math.floor(probeOk.length * p))]?.toFixed(0);
console.log(`   /connect en el puerto de la app: ${JSON.stringify(appCodes)} (200 lo atendió PHP; 502/504 no dio abasto)`);
console.log(`   /health durante el ataque: ${probeOk.length}/${probes.length} ok, p50 ${q(0.5)} ms, p95 ${q(0.95)} ms, máx ${q(1)} ms` +
    (probes.length - probeOk.length ? `, fallos: ${JSON.stringify(probes.filter(([, s]) => s !== 200).reduce((a, [, s]) => ({ ...a, [s]: (a[s] ?? 0) + 1 }), {}))}` : ''));
console.log(`RESULT_FPM ${JSON.stringify({ hits, seconds, appCodes, probes: probes.length, probeOk: probeOk.length, p50: Number(q(0.5)), p95: Number(q(0.95)), max: Number(q(1)) })}`);
const okDuring = legitDuring.filter((t) => t !== null);
const sorted = okDuring.slice().sort((a, b) => a - b);
console.log(`   usuario legítimo durante el ataque: ${okDuring.length}/${legitDuring.length} conectan, p50 ${sorted[Math.floor(sorted.length / 2)]?.toFixed(0)} ms, máx ${sorted.at(-1)?.toFixed(0)} ms`);
expect(okDuring.length === legitDuring.length && legitDuring.length > 0, 'el usuario legítimo (otra IP) conecta siempre durante el ataque');
if (LIMITS) {
    const allowed = BURST + 1 + Math.ceil(RATE * seconds) + CONCURRENCY;
    expect(byStatus[503] > 0, 'nginx rechaza con 503 parte de las conexiones del atacante');
    expect(hits <= allowed, `a PHP llegan como mucho ${allowed} pedidos (ráfaga + tasa × duración + las simultáneas): llegaron ${hits}`);
    expect(hits < ATTEMPTS / 2, `a PHP llega menos de la mitad del ataque (${hits} de ${ATTEMPTS})`);
} else {
    console.log(`   (sin límites no se afirma nada del ataque: solo se mide; llegaron ${hits} de ${ATTEMPTS})`);
}

// 3) el límite es por tasa, no un bloqueo: pasado un momento, la IP atacante vuelve a poder conectar
await sleep(3000);
const after = await attack();
console.log(`3) 3 s después, la IP atacante recibe: ${after.status}`);
expect(after.status === 101, 'el límite no es un bloqueo permanente: la IP vuelve a conectar al calmarse');

// 4) limit_conn aislado: 40 websockets que se quedan abiertos desde otra IP, a un ritmo (8/s) que limit_req no frena
if (LIMITS && Number(process.env.CONN ?? 500) <= 30) {
    const CONN = Number(process.env.CONN ?? 500);
    const open = [];
    const statuses = [];
    for (let k = 0; k < 40; k++) {
        await new Promise((resolve) => {
            const socket = tls.connect({ host: '127.0.0.1', port: Number(WS_PORT), localAddress: '127.0.0.3', ca, servername: 'localhost' });
            let got = '';
            socket.on('error', () => { statuses.push('error'); resolve(); });
            socket.on('secureConnect', () => socket.write(`GET /connection/websocket HTTP/1.1\r\nHost: localhost:${WS_PORT}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ${randomBytes(16).toString('base64')}\r\nSec-WebSocket-Version: 13\r\n\r\n`));
            socket.once('data', (chunk) => {
                got = chunk.toString('latin1');
                const status = Number(got.match(/^HTTP\/1\.1 (\d+)/)?.[1]);
                statuses.push(status);
                if (status === 101) open.push(socket); else socket.destroy();
                resolve();
            });
        });
        await sleep(125);
    }
    const accepted = statuses.filter((s) => s === 101).length;
    console.log(`4) 40 conexiones abiertas desde una IP (límite ${CONN}): ${accepted} aceptadas, ${statuses.filter((s) => s === 503).length} rechazadas con 503`);
    expect(accepted === CONN, `limit_conn deja abiertas exactamente ${CONN} por IP (aceptadas: ${accepted})`);
    open.forEach((s) => s.destroy());
    await sleep(300);
    const again = await new Promise((resolve) => {
        const socket = tls.connect({ host: '127.0.0.1', port: Number(WS_PORT), localAddress: '127.0.0.3', ca, servername: 'localhost' });
        socket.on('secureConnect', () => socket.write(`GET /connection/websocket HTTP/1.1\r\nHost: localhost:${WS_PORT}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ${randomBytes(16).toString('base64')}\r\nSec-WebSocket-Version: 13\r\n\r\n`));
        socket.once('data', (c) => { socket.destroy(); resolve(Number(c.toString('latin1').match(/^HTTP\/1\.1 (\d+)/)?.[1])); });
        socket.on('error', () => resolve('error'));
    });
    expect(again === 101, 'al cerrarse las conexiones, la IP vuelve a poder abrir una');
}

// (con CONN > 30 el paso 4 no se ejecuta: 40 conexiones no llegan al tope; pruebe con CONN=20)

// 5) /centrifugo/* solo desde esta máquina
const external = await appPost('127.0.0.2', { 'X-Proxy-Secret': secrets.proxy_secret });
const local = await appPost('127.0.0.1', { 'X-Proxy-Secret': secrets.proxy_secret });
const noSecret = await appPost('127.0.0.1', {});
console.log(`5) /centrifugo/connect: otra IP con el secreto correcto → ${external.status}; esta máquina con secreto → ${local.status}; esta máquina sin secreto → ${noSecret.status}`);
expect(external.status === 403 && external.text.includes('nginx'), 'desde otra IP, nginx lo bloquea aunque el secreto sea correcto');
expect(local.status === 200 && local.text.includes('disconnect'), 'desde esta máquina, con secreto, llega a PHP (que rechaza el ticket falso)');
expect(noSecret.status === 403 && !noSecret.text.includes('nginx'), 'desde esta máquina sin secreto, lo rechaza la app (el secreto sigue siendo obligatorio)');

console.log(failures.length ? `\nFALLÓ: ${failures.length}` : '\nTodo bien');
process.exit(failures.length ? 1 : 0);
