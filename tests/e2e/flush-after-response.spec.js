import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { spawn, execFileSync } from 'node:child_process';

// `Websocket::flushAfterResponse()` bajo php-fpm detrás de nginx: la respuesta llega antes de que termine la
// publicación. Bajo `php -S` el cliente espera a los hooks de onTerminate (lo dice exhaust), así que esto solo se puede
// comprobar con php-fpm. Necesita FPM_BIN y NGINX_BIN (binarios sin root: ver docs/DESPLIEGUE.md); sin ellos se salta
// y queda "no verificado". Puertos propios: nginx 8196, php-fpm 8197, Centrifugo lento 8198.
const FPM_BIN = process.env.FPM_BIN;
const NGINX_BIN = process.env.NGINX_BIN;
test.skip(process.env.E2E_TARGET !== 'demo' || !FPM_BIN || !NGINX_BIN, 'needs the demo, FPM_BIN and NGINX_BIN');

const NGINX_PORT = 8196;
const FPM_PORT = 8197;
const SLOW_PORT = 8198;
const DELAY_MS = 2000;
const ROOT = path.resolve('.');
const DIR = path.join(process.env.WS_VAR_DIR ?? 'var/demo-test', 'fpm');
const children = [];
let slow;

/** API de Centrifugo lenta: espera DELAY_MS y reenvía al puerto interno real. */
function slowCentrifugo() {
    return http.createServer((req, res) => {
        const chunks = [];
        req.on('data', (c) => chunks.push(c));
        req.on('end', () => setTimeout(() => {
            const upstream = http.request({ host: '127.0.0.1', port: process.env.WS_INTERNAL_PORT, path: req.url, method: req.method, headers: req.headers }, (up) => {
                res.writeHead(up.statusCode, up.headers);
                up.pipe(res);
            });
            upstream.on('error', () => { res.writeHead(502); res.end(); });
            upstream.end(Buffer.concat(chunks));
        }, DELAY_MS));
    }).listen(SLOW_PORT, '127.0.0.1');
}

function extensionDir() {
    if (process.env.FPM_EXT_DIR) return process.env.FPM_EXT_DIR;
    const lib = path.resolve(path.dirname(FPM_BIN), '../lib/php');
    return path.join(lib, fs.readdirSync(lib).find((d) => /^\d{8}$/.test(d)));
}

async function waitFor(url) {
    for (let i = 0; i < 50; i++) {
        try {
            const res = await fetch(url);
            if (res.status < 500) return;
        } catch { /* todavía no */ }
        await new Promise((r) => setTimeout(r, 200));
    }
    throw new Error(`${url} did not start`);
}

test.beforeAll(async () => {
    for (const sub of ['sessions', 'log', 'tmp']) fs.mkdirSync(path.join(DIR, sub), { recursive: true });
    fs.writeFileSync(path.join(DIR, 'php.ini'), [
        `extension_dir = ${extensionDir()}`,
        ...['pdo', 'mysqlnd', 'pdo_mysql', 'mbstring', 'ctype', 'curl', 'fileinfo', 'iconv', 'tokenizer'].map((e) => `extension = ${e}`),
        'date.timezone = UTC',
        `session.save_path = ${path.join(DIR, 'sessions')}`,
    ].join('\n'));
    fs.writeFileSync(path.join(DIR, 'php-fpm.conf'), [
        '[global]', `error_log = ${path.join(DIR, 'log/php-fpm.log')}`, 'daemonize = no',
        '[www]', `listen = 127.0.0.1:${FPM_PORT}`, 'pm = static', 'pm.max_children = 4', 'clear_env = no', 'catch_workers_output = yes',
    ].join('\n'));
    fs.writeFileSync(path.join(DIR, 'nginx.conf'), `
pid ${DIR}/nginx.pid;
error_log ${DIR}/log/nginx-error.log warn;
events { worker_connections 256; }
http {
    access_log off;
    client_body_temp_path ${DIR}/tmp/body; proxy_temp_path ${DIR}/tmp/proxy; fastcgi_temp_path ${DIR}/tmp/fastcgi;
    uwsgi_temp_path ${DIR}/tmp/uwsgi; scgi_temp_path ${DIR}/tmp/scgi;
    server {
        listen ${NGINX_PORT};
        server_name localhost;
        location / {
            fastcgi_pass 127.0.0.1:${FPM_PORT};
            fastcgi_param SCRIPT_FILENAME ${ROOT}/demo/router.php;
            fastcgi_param REQUEST_METHOD $request_method;
            fastcgi_param QUERY_STRING $query_string;
            fastcgi_param CONTENT_TYPE $content_type;
            fastcgi_param CONTENT_LENGTH $content_length;
            fastcgi_param REQUEST_URI $request_uri;
            fastcgi_param SERVER_NAME $server_name;
            fastcgi_param SERVER_PORT $server_port;
            fastcgi_param SERVER_PROTOCOL $server_protocol;
            fastcgi_param REMOTE_ADDR $remote_addr;
            fastcgi_param HTTPS '';
        }
    }
}`);
    slow = slowCentrifugo();
    const env = { ...process.env, WS_INTERNAL_PORT: String(SLOW_PORT) };
    children.push(spawn(FPM_BIN, ['-n', '-c', path.join(DIR, 'php.ini'), '-y', path.join(DIR, 'php-fpm.conf'), '-F'], { env, stdio: 'ignore' }));
    children.push(spawn(NGINX_BIN, ['-e', `${DIR}/log/nginx-error.log`, '-p', DIR, '-c', path.join(DIR, 'nginx.conf'), '-g', 'daemon off;'], { stdio: 'ignore' }));
    await waitFor(`http://localhost:${NGINX_PORT}/health`);
});

test.afterAll(() => {
    for (const child of children.splice(0)) child.kill('SIGTERM');
    slow?.close();
});

test.beforeEach(() => execFileSync('php', ['demo/bin/db.php', 'reset']));

test('bajo php-fpm la respuesta llega antes de que termine la publicación (Centrifugo lento)', async ({ browser }) => {
    // ana trabaja contra nginx + php-fpm, que publica a través del Centrifugo lento
    const anaContext = await browser.newContext({ baseURL: `http://localhost:${NGINX_PORT}` });
    const ana = await anaContext.newPage();
    await ana.goto('/');
    const login = await ana.evaluate(() => window.demo.http('POST', '/login', { tenant: 'acme', name: 'ana', password: 'demo', device: ExhaustWebsocket.deviceId() }));
    expect(login.status).toBe(200);
    await ana.evaluate((csrf) => { window.demo.csrf = csrf; }, login.body.csrf);

    // beto escucha por la demo de siempre
    const betoContext = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: `http://localhost:${process.env.APP_PORT}` });
    const beto = await betoContext.newPage();
    await beto.goto(`/?ws=${process.env.WS_PORT}`);
    await beto.evaluate(() => window.demo.login('acme.beto'));
    await expect(beto.locator('#status')).toHaveText('conectado');
    const arrivals = () => beto.evaluate(() => window.demo.events.filter((e) => e.type === 'publication').map((e) => e.detail.data.text));

    const timed = async (pathname, body) => {
        const started = Date.now();
        const res = await ana.evaluate(([p, b]) => window.demo.http('POST', p, b), [pathname, body]);
        return { ...res, ms: Date.now() - started, started };
    };

    const after = await timed('/notify-after', { text: 'después de responder' });
    expect(after.status).toBe(202);
    expect(after.ms).toBeLessThan(DELAY_MS / 2);
    await expect.poll(arrivals, { timeout: 10_000 }).toEqual(['después de responder']);
    // la publicación terminó después de la respuesta: tardó lo que tarda Centrifugo
    expect(Date.now() - after.started).toBeGreaterThanOrEqual(DELAY_MS);

    // comparación: publicar dentro del controlador (flush() en línea) hace esperar al usuario
    const inline = await timed('/notify', { text: 'en línea' });
    expect(inline.status).toBe(200);
    expect(inline.ms).toBeGreaterThanOrEqual(DELAY_MS);

    await anaContext.close();
    await betoContext.close();
});
