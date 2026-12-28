// Proxy de admisión de prueba delante de PHP: deja pasar como máximo MAX pedidos a la vez y responde 503 al instante
// al resto, en vez de dejarlos esperando en la cola de PHP. Hace lo mismo que `limit_conn` de nginx, pero nativo
// (nginx en Docker Desktop añade una red que domina la medida). Uso: node tests/limit-proxy.mjs <puerto> <puerto de PHP> <máx>
import http from 'node:http';

const [listen, target, max] = [Number(process.argv[2]), Number(process.argv[3]), Number(process.argv[4] ?? 32)];
const agent = new http.Agent({ keepAlive: false });
let inflight = 0;
let rejected = 0;
let passed = 0;

http.createServer((req, res) => {
    if (inflight >= max) {
        rejected++;
        req.resume();
        res.writeHead(503, { 'Retry-After': '1', 'Content-Length': '0' }).end();
        return;
    }
    inflight++;
    passed++;
    let done = false;
    const finish = () => { if (!done) { done = true; inflight--; } };
    const up = http.request({ host: 'localhost', port: target, path: req.url, method: req.method, headers: req.headers, agent }, (r) => {
        res.writeHead(r.statusCode, r.headers);
        r.pipe(res);
        r.on('end', finish);
        r.on('error', finish);
    });
    up.on('error', () => { finish(); if (!res.headersSent) res.writeHead(502).end(); else res.destroy(); });
    res.on('close', finish);
    req.pipe(up);
}).listen(listen, 'localhost', () => console.error(`limit-proxy :${listen} -> :${target}, máx ${max}`));

process.on('SIGTERM', () => { console.error(`limit-proxy: ${passed} pasaron, ${rejected} rechazados con 503`); process.exit(0); });
