import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import https from 'node:https';
import { execFileSync } from 'node:child_process';

// Mismas pruebas contra el prototipo (por defecto) o contra la demo sobre el package (E2E_TARGET=demo).
const DEMO = process.env.E2E_TARGET === 'demo';
const TICKET = DEMO ? '/websocket/ticket' : '/ticket';
const db = (...args) => execFileSync('php', ['demo/bin/db.php', ...args]);

const WS_PORT = process.env.WS_PORT;
const URL_APP = `/?ws=${WS_PORT}`;
const contexts = [];

test.beforeEach(() => (DEMO ? db('reset') : fs.rmSync(`${process.env.WS_VAR_DIR}/state.json`, { force: true })));
test.afterEach(async () => { await Promise.all(contexts.splice(0).map((c) => c.close())); });

/** Un dispositivo = un contexto de navegador (su propio localStorage y cookies). */
async function device(browser) {
    const context = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: `http://localhost:${process.env.APP_PORT}` });
    contexts.push(context);
    return context;
}

async function open(context, user) {
    const page = await context.newPage();
    await page.goto(URL_APP);
    await page.evaluate((u) => window.demo.login(u), user);
    await connected(page);
    return page;
}

const connected = (page) => expect(page.locator('#status')).toHaveText('conectado');
const events = (page, type) => page.evaluate((t) => window.demo.events.filter((e) => e.type === t).map((e) => e.detail), type);
const http = (page, method, path, body) => page.evaluate(([m, p, b]) => window.demo.http(m, p, b), [method, path, body]);
const tabs = async (page) => (await http(page, 'GET', '/tabs')).body.tabs;
const tabId = (page) => page.evaluate(() => window.demo.tabId);

test.describe('URL del websocket', () => {
    test('un ?ws= que no es un puerto no cambia el host al que se envía el ticket', async ({ browser }) => {
        const context = await device(browser);
        const page = await context.newPage();
        for (const evil of ['1@evil.example', '8443/../x', '1e3', '99999999', '']) {
            await page.goto(`/?ws=${encodeURIComponent(evil)}`);
            const url = await page.evaluate(() => window.demo.wsUrl);
            expect(url).toBe('wss://localhost:8443/connection/websocket');
        }
        await page.goto(`/?ws=${WS_PORT}`);
        expect(await page.evaluate(() => window.demo.wsUrl)).toBe(`wss://localhost:${WS_PORT}/connection/websocket`);
    });
});

test.describe('aislamiento por tenant', () => {
    test('un aviso llega a su tenant y a ningún otro; el RPC usa el tenant autenticado', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        const beto = await open(await device(browser), 'acme.beto');
        const carla = await open(await device(browser), 'globex.carla');

        await http(ana, 'POST', '/notify', { text: 'solo acme' });
        await expect.poll(() => events(beto, 'publication')).toHaveLength(1);
        await ana.waitForTimeout(500);
        expect(await events(carla, 'publication')).toHaveLength(0);

        // aunque el navegador pida otro tenant, PHP responde con el suyo
        const data = await ana.evaluate(async () => (await window.demo.client.rpc('tenant.data', { tenant: 'globex' })).data);
        expect(data).toEqual({ tenant: 'acme', data: 'ventas de ACME: 100' });
    });

    test('el navegador no puede suscribirse ni publicar en canales por su cuenta', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        const carla = await open(await device(browser), 'globex.carla');

        const subscribe = await ana.evaluate(() => new Promise((resolve) => {
            const sub = window.demo.client.newSubscription('tenant:globex');
            sub.on('subscribed', () => resolve('subscribed'));
            sub.on('unsubscribed', (ctx) => resolve(ctx.code));
            sub.subscribe();
        }));
        expect(subscribe).toBe(103); // permission denied

        for (const channel of ['tenant:globex', 'tenant:acme']) {
            const code = await ana.evaluate((c) => window.demo.client.publish(c, { type: 'notice' }).then(() => 0, (e) => e.code), channel);
            expect(code).toBe(103);
        }
        for (const call of ['presence', 'history']) {
            const code = await ana.evaluate((m) => window.demo.client[m]('user:globex.carla').then(() => 0, (e) => e.code), call);
            expect(code).not.toBe(0);
        }
        expect(await events(carla, 'publication')).toHaveLength(0);
    });
});

test.describe('fronteras del servidor', () => {
    test('las rutas proxy rechazan a quien no es Centrifugo', async ({ request }) => {
        for (const path of ['/centrifugo/connect', '/centrifugo/refresh', '/centrifugo/rpc']) {
            const res = await request.post(path, {
                headers: { 'X-Proxy-Secret': 'adivinado' },
                data: { user: 'globex.carla', method: 'tenant.data', meta: { ver: 0 } },
            });
            expect(res.status()).toBe(403);
        }
    });

    test('la API de administración no está en el puerto público', async ({ request }) => {
        const key = JSON.parse(fs.readFileSync(`${process.env.WS_VAR_DIR}/secrets.json`)).api_key;
        const options = { headers: { 'X-API-Key': key }, data: {} };
        expect((await request.post(`https://localhost:${WS_PORT}/api/info`, options)).status()).toBe(404);
        expect((await request.post(`http://127.0.0.1:${process.env.WS_INTERNAL_PORT}/api/info`, options)).status()).toBe(200);
    });

    test('wss rechaza un Origin ajeno', async () => {
        const upgrade = (origin) => new Promise((resolve, reject) => {
            const req = https.request({
                host: 'localhost', port: WS_PORT, path: '/connection/websocket', rejectUnauthorized: false,
                headers: { Connection: 'Upgrade', Upgrade: 'websocket', 'Sec-WebSocket-Version': '13', 'Sec-WebSocket-Key': 'dGhlIHNhbXBsZSBub25jZQ==', Origin: origin },
            });
            req.on('upgrade', (res, socket) => { socket.destroy(); resolve(res.statusCode); });
            req.on('response', (res) => resolve(res.statusCode));
            req.on('error', reject);
            req.end();
        });
        expect(await upgrade(`http://localhost:${process.env.APP_PORT}`)).toBe(101);
        expect(await upgrade('https://atacante.example')).toBe(403);
    });

    test('un ticket falsificado no conecta', async ({ browser }) => {
        const page = await (await device(browser)).newPage();
        await page.goto(URL_APP);
        const code = await page.evaluate(() => new Promise((resolve) => {
            const forged = btoa(JSON.stringify({ user: 'globex.carla', tab: 'x', device: 'x', ver: 0, exp: 9999999999 })) + '.00';
            const client = new Centrifuge(window.demo.wsUrl, { data: { ticket: forged } });
            client.on('connected', () => resolve('connected'));
            client.on('disconnected', (ctx) => resolve(ctx.code));
            client.connect();
        }));
        expect(code).toBe(4501);
    });

    test('un ticket válido conecta una sola vez: repetirlo (replay) no abre otra conexión', async ({ browser }) => {
        test.skip(!DEMO, 'un solo uso: solo el package');
        const ana = await open(await device(browser), 'acme.ana');
        // el ticket es de un tab propio de la prueba: no toca la conexión de la página
        const ticket = (await http(ana, 'POST', TICKET, { tab: 'tab-replay-1' })).body.ticket;

        const outcome = await ana.evaluate(({ ticket }) => new Promise((resolve) => {
            const attempt = (name) => new Promise((done) => {
                const client = new Centrifuge(window.demo.wsUrl, { data: { ticket }, minReconnectDelay: 100, maxReconnectDelay: 200 });
                client.on('connected', () => done({ name, connected: true, client }));
                // el rechazo es temporal: el cliente reintenta con el mismo ticket y nunca entra; se da por rechazado a los 2 s
                setTimeout(() => done({ name, connected: false, client }), 2000);
                client.connect();
            });
            attempt('first').then(async (first) => {
                const second = await attempt('second');
                first.client.disconnect();
                second.client.disconnect();
                resolve({ first: first.connected, second: second.connected });
            });
        }), { ticket });

        expect(outcome).toEqual({ first: true, second: false });
        // el ticket nuevo de un cliente legítimo sí entra
        await connected(ana);
    });
});

test.describe('llamada del servidor al navegador', () => {
    test('el servidor recibe la respuesta del tab que eligió', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        const res = await http(ana, 'POST', '/call', { tab: await tabId(ana), method: 'tab.sum', params: { a: 2, b: 3 } });
        expect(res.status).toBe(200);
        expect(res.body.result).toBe(5);
    });

    test('otra conexión no puede contestar, ni contestar dos veces; sin respuesta vence', async ({ browser }) => {
        const context = await device(browser);
        const first = await open(context, 'acme.ana');
        const second = await open(context, 'acme.ana');

        // el tab llamado deja de atender; el otro intenta contestar con el id robado
        await first.evaluate(() => { window.demo.client.removeAllListeners('publication'); window.demo.client.on('publication', (p) => { window.stolen = p.data.id; }); });
        const pending = http(second, 'POST', '/call', { tab: await tabId(first), method: 'tab.state' });
        await expect.poll(() => first.evaluate(() => window.stolen)).toBeTruthy();
        const id = await first.evaluate(() => window.stolen);
        const answer = (page) => page.evaluate((i) => window.demo.client.rpc('call.reply', { id: i, result: 'x' }).then(() => 0, (e) => e.code), id);

        expect(await answer(second)).toBe(403);
        expect(await answer(first)).toBe(0);
        expect(await answer(first)).toBe(403);
        expect((await pending).body.result).toBe('x');

        const silent = await http(second, 'POST', '/call', { tab: await tabId(first), method: 'tab.state' });
        expect(silent.status).toBe(504);
    });
});

test.describe('una credencial, un dispositivo', () => {
    test('el segundo dispositivo expulsa al primero, que no vuelve a entrar', async ({ browser }) => {
        const first = await open(await device(browser), 'acme.ana');
        const stale = (await http(first, 'POST', TICKET, { tab: await tabId(first) })).body.ticket;
        const second = await open(await device(browser), 'acme.ana');

        await expect(first.locator('#status')).toHaveText('sesión reemplazada o cerrada');
        expect((await events(first, 'disconnected')).at(-1).code).toBe(4501);

        // ni por HTTP, ni pidiendo otro ticket, ni con uno guardado de antes
        expect((await http(first, 'GET', '/me')).status).toBe(401);
        // la sesión del botado ya terminó: en la demo el CSRF falla antes (419); el cliente trata ambos como definitivos
        expect(DEMO ? [401, 419] : [401]).toContain((await http(first, 'POST', TICKET, { tab: 'abcdefgh' })).status);
        const code = await first.evaluate((ticket) => new Promise((resolve) => {
            const client = new Centrifuge(window.demo.wsUrl, { data: { ticket } });
            client.on('connected', () => resolve('connected'));
            client.on('disconnected', (ctx) => resolve(ctx.code));
            client.connect();
        }), stale);
        expect(code).toBe(4501);
        await connected(second);
    });

    test('otro tab del mismo dispositivo no expulsa a nadie', async ({ browser }) => {
        const context = await device(browser);
        const first = await open(context, 'acme.ana');
        await open(context, 'acme.ana');
        await first.waitForTimeout(500);
        await connected(first);
    });

    test('si la desconexión por API fallara, la renovación igual expulsa', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        // se sube la versión sin llamar a Centrifugo
        if (DEMO) db('bump', 'acme.ana');
        else fs.writeFileSync(`${process.env.WS_VAR_DIR}/state.json`, JSON.stringify({ leases: { 'acme.ana': { version: 9, device: 'otro' } }, calls: {} }));
        await expect(ana.locator('#status')).not.toHaveText('conectado', { timeout: 40_000 });
    });
});


test.describe('Centrifugo caído (R4)', () => {
    /** Congela solo al Centrifugo de estas pruebas (config en var/test); el proceso sigue vivo y no responde. */
    const centrifugo = (signal) => execFileSync('pkill', [`-${signal}`, '-f', `centrifugo -c ${process.env.WS_VAR_DIR}/centrifugo.json`]);
    test.afterEach(() => { try { centrifugo('CONT'); } catch { /* ya reanudado */ } });

    test('sin Centrifugo el login y el logout siguen funcionando y el relevo igual expulsa', async ({ browser }) => {
        const first = await open(await device(browser), 'acme.ana');
        const page = await (await device(browser)).newPage();
        await page.goto(URL_APP);

        centrifugo('STOP');
        const login = await http(page, 'POST', '/login', { tenant: 'acme', name: 'ana', password: 'demo', device: 'segundo-dispositivo' });
        expect(login.status).toBe(200);
        expect(login.body.replaced).toBe(true);
        await page.evaluate((csrf) => { window.demo.csrf = csrf; }, login.body.csrf);
        expect((await http(page, 'GET', '/me')).body.user).toBe('acme.ana');
        // PHP ya no acepta al primero aunque la desconexión por API no se haya podido hacer
        expect((await http(first, 'GET', '/me')).status).toBe(401);

        expect((await http(page, 'POST', '/logout', {})).status).toBe(200);
        expect((await http(page, 'GET', '/me')).status).toBe(401);
        centrifugo('CONT');
    });

    test('con Centrifugo congelado /ready sigue en 200 y las métricas lo informan', async ({ request }) => {
        test.skip(!DEMO, 'métricas: solo el package');
        centrifugo('STOP');
        const started = Date.now();
        const ready = await request.get('/ready');
        // un sondeo de balanceador suele rendirse al segundo: con Centrifugo congelado /ready debe contestar antes
        expect(Date.now() - started).toBeLessThan(1500);
        expect(ready.status()).toBe(200);
        const check = (await ready.json()).checks.websocket;
        expect([check.ok, check.skipped, check.message]).toEqual([true, true, 'websocket server unreachable']);
        expect(execFileSync('php', ['demo/bin/console.php', 'websocket:metrics']).toString()).toContain('exhaust_websocket_up 0');
        centrifugo('CONT');
    });

    test('las operaciones que necesitan a Centrifugo responden 503 controlado, no un error', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');

        centrifugo('STOP');
        const needServer = [['GET', '/tabs'], ['POST', '/call', { tab: await tabId(ana), method: 'tab.state' }]];
        // el prototipo publica directo (503); el package encola y reintenta (202)
        if (!DEMO) needServer.push(['POST', '/notify', { text: 'hola' }]);
        for (const [method, path, body] of needServer) {
            const res = await http(ana, method, path, body);
            expect([path, res.status, res.body.error]).toEqual([path, 503, 'websocket_unavailable']);
        }
        if (DEMO) expect((await http(ana, 'POST', '/notify', { text: 'hola' })).status).toBe(202);
        centrifugo('CONT');
    });

    test('con el package, un aviso que no pudo salir queda en cola y llega cuando Centrifugo vuelve', async ({ browser }) => {
        test.skip(!DEMO, 'cola de publicación: solo el package');
        const ana = await open(await device(browser), 'acme.ana');
        const beto = await open(await device(browser), 'acme.beto');

        centrifugo('STOP');
        const queued = await http(ana, 'POST', '/notify', { text: 'encolado' });
        centrifugo('CONT');
        expect([queued.status, queued.body]).toEqual([202, { queued: true }]);

        // el reintento espera 2 s; el siguiente aviso (o un worker) vacía la cola
        await ana.waitForTimeout(2500);
        expect((await http(ana, 'POST', '/notify', { text: 'siguiente' })).status).toBe(200);
        // al menos una vez: el primer envío pudo llegar a Centrifugo congelado y el reintento duplicarlo; `_mid` lo deduplica
        const distinct = async () => [...new Map((await events(beto, 'publication')).map((e) => [e.data._mid, e.data.text])).values()].sort();
        await expect.poll(distinct).toEqual(['encolado', 'siguiente']);
    });

    test('el comando de mantenimiento entrega lo encolado cuando Centrifugo vuelve', async ({ browser }) => {
        test.skip(!DEMO, 'cola de publicación: solo el package');
        const ana = await open(await device(browser), 'acme.ana');
        const beto = await open(await device(browser), 'acme.beto');

        centrifugo('STOP');
        expect((await http(ana, 'POST', '/notify', { text: 'por-comando' })).status).toBe(202);
        centrifugo('CONT');

        // el reintento queda a 2 s; el comando es lo que un cron ejecutaría cada minuto, sin ninguna petición web
        await ana.waitForTimeout(2500);
        const out = execFileSync('php', ['demo/bin/console.php', 'websocket:maintain'], { encoding: 'utf8' });
        expect(out).toMatch(/sent=[1-9]/);
        const texts = async () => (await events(beto, 'publication')).map((e) => e.data.text);
        await expect.poll(texts).toContain('por-comando');
    });
});

test.describe('id de usuario', () => {
    test('el login rechaza un tenant o nombre con el separador, vacío o que no sea texto', async ({ request }) => {
        const device = 'dispositivo-1';
        for (const [tenant, name] of [['acme.ana', 'x'], ['acme', 'ana.x'], ['acme', ''], ['', 'ana'], [['acme'], 'ana'], ['acme', { a: 1 }], [null, null]]) {
            const res = await request.post('/login', { data: { tenant, name, password: 'demo', device } });
            expect([tenant, name, res.status()]).toEqual([tenant, name, 422]);
        }
        const ok = await request.post('/login', { data: { tenant: 'acme', name: 'ana', password: 'demo', device } });
        expect(ok.status()).toBe(200);
    });
});

test.describe('límite de frecuencia', () => {
    test('el login se bloquea tras cinco contraseñas erróneas de la misma cuenta, sin afectar a otras', async ({ request }) => {
        test.skip(!DEMO, 'límites: solo el package');
        const name = `intruso${Math.random().toString(36).slice(2, 8)}`;
        const bad = () => request.post('/login', { data: { tenant: 'acme', name, password: 'mala', device: 'dispositivo-1' } });
        for (let i = 0; i < 5; i++) expect((await bad()).status()).toBe(401);
        const blocked = await bad();
        expect(blocked.status()).toBe(429);
        expect(blocked.headers()['retry-after']).toMatch(/^\d+$/);
        // otra cuenta desde la misma IP sigue entrando, y los fallos de una cuenta no cuentan a un acierto de otra
        const other = await request.post('/login', { data: { tenant: 'acme', name: 'beto', password: 'demo', device: 'dispositivo-1' } });
        expect(other.status()).toBe(200);
    });

    test('los tickets se limitan por usuario: quien se pasa recibe 429 y otro usuario sigue entrando', async ({ playwright, baseURL }) => {
        test.skip(!DEMO, 'límites: solo el package');
        const login = async (tenant, name) => {
            const ctx = await playwright.request.newContext({ baseURL });
            const res = await ctx.post('/login', { data: { tenant, name, password: 'demo', device: `lim-${name}` } });
            expect(res.status()).toBe(200);
            const csrf = (await res.json()).csrf;
            return { ctx, ticket: () => ctx.post('/websocket/ticket', { data: { tab: 'tab-limite' }, headers: { 'X-CSRF-Token': csrf } }) };
        };
        // `dora` solo se usa aquí: así agotar su cupo no afecta a las demás pruebas
        const dora = await login('globex', 'dora');
        let limited = null;
        // si se repite dentro del minuto, el cupo ya puede venir gastado: lo único exigido es que se llegue al 429
        for (let i = 0; i < 80 && !limited; i++) {
            const res = await dora.ticket();
            if (res.status() === 429) limited = res;
            else expect(res.status()).toBe(200);
        }
        expect(limited, 'a los 80 tickets debía haber un 429').not.toBeNull();
        expect(limited.headers()['retry-after']).toMatch(/^\d+$/);

        const beto = await login('acme', 'beto');
        expect((await beto.ticket()).status()).toBe(200);
        await dora.ctx.dispose();
        await beto.ctx.dispose();
    });
});

test.describe('métricas', () => {
    const consoleOut = (...args) => execFileSync('php', ['demo/bin/console.php', ...args]).toString();
    const metric = (text, name) => Number(new RegExp(`^${name} (\\d+)$`, 'm').exec(text)?.[1] ?? NaN);

    test('las métricas ven las conexiones y los tabs reales, y no llevan datos de nadie', async ({ browser, request }) => {
        test.skip(!DEMO, 'métricas: solo el package');
        const before = consoleOut('websocket:metrics');
        expect(metric(before, 'exhaust_websocket_up')).toBe(1);

        await open(await device(browser), 'acme.ana');
        await open(await device(browser), 'globex.carla');
        // Centrifugo publica el recuento de cada nodo cada pocos segundos
        await expect.poll(() => metric(consoleOut('websocket:metrics'), 'exhaust_websocket_clients') - metric(before, 'exhaust_websocket_clients'), { timeout: 12_000 }).toBe(2);
        const text = consoleOut('websocket:metrics');
        expect(metric(text, 'exhaust_websocket_tabs_connected')).toBe(2);
        expect(metric(text, 'exhaust_websocket_outbox_pending')).toBe(0);
        for (const leak of ['acme', 'globex', 'ana', 'carla']) expect(text).not.toContain(leak);

        // /ready de exhaust incluye al websocket
        const ready = await request.get('/ready');
        expect(ready.status()).toBe(200);
        expect((await ready.json()).checks.websocket.ok).toBe(true);
    });

    test('/metrics de Centrifugo existe solo en el puerto interno', async ({ request }) => {
        test.skip(!DEMO, 'métricas: solo el package');
        const internal = await request.get(`http://127.0.0.1:${process.env.WS_INTERNAL_PORT}/metrics`);
        expect(internal.status()).toBe(200);
        expect(await internal.text()).toContain('centrifugo_');
        // el puerto público (wss, certificado autofirmado) no sirve métricas
        const pub = await request.get(`https://localhost:${process.env.WS_PORT}/metrics`, { ignoreHTTPSErrors: true });
        expect(pub.status()).toBe(404);
    });
});

test.describe('tabs', () => {
    test('el registro del websocket sigue a un tab: conectado, desconectado dentro de la gracia y vencido', async ({ browser }) => {
        test.skip(!DEMO, 'registro de tabs: solo el package');
        const context = await device(browser);
        const watcher = await open(context, 'acme.ana');
        const closing = await open(context, 'acme.ana');
        const id = await tabId(closing);
        const state = async () => (await http(watcher, 'GET', '/tabs/registry')).body.tabs[id]?.state;

        await expect.poll(state).toBe('connected');
        await closing.close(); // el navegador no avisa al backend

        // renueva cada 4 s: a los 8 s sin renovar deja de estar conectado; la gracia de la prueba es de 16 s
        await expect.poll(state, { timeout: 20_000 }).toBe('disconnected');
        await expect.poll(state, { timeout: 25_000 }).toBe('expired');
        expect(await tabs(watcher)).not.toContain(id);
    });

    test('el servidor ve cada tab y deja de verlo al cerrarse, sin que el navegador avise', async ({ browser }) => {
        const context = await device(browser);
        const first = await open(context, 'acme.ana');
        const second = await open(context, 'acme.ana');
        const secondId = await tabId(second);
        await expect.poll(() => tabs(first)).toHaveLength(2);

        await second.close({ runBeforeUnload: false });
        await expect.poll(() => tabs(first)).not.toContain(secondId);
    });

    test('los avisos guardados no crecen sin límite: se conservan los últimos 100 por tenant', async ({ browser }) => {
        test.skip(!DEMO, 'estado de la demo sobre el package');
        const ana = await open(await device(browser), 'acme.ana');
        const carla = await open(await device(browser), 'globex.carla');
        await http(carla, 'POST', '/notify', { text: 'uno-de-globex' });
        await ana.evaluate(async () => { for (let i = 0; i < 130; i++) await window.demo.http('POST', '/notify', { text: `aviso ${i}` }); });

        expect(Number(db('count-notices', 'acme').toString())).toBe(100);
        expect(Number(db('count-notices', 'globex').toString())).toBe(1);
        const kept = (await http(ana, 'GET', '/notices')).body.notices.map((n) => n.text);
        expect(kept.at(-1)).toBe('aviso 129');
        expect(kept).toHaveLength(20);
    });

    test('tras perder la conexión el cliente recupera por HTTP el estado de su tenant y no el de otro', async ({ browser }) => {
        test.skip(!DEMO, 'recuperación de estado: solo el package');
        const notifier = await open(await device(browser), 'acme.ana');
        const stranger = await open(await device(browser), 'globex.carla');
        const sleeper = await open(await device(browser), 'acme.beto');

        // el tab no ejecuta: Centrifugo lo da por caído y los avisos de ese rato no le llegan
        const asleep = sleeper.evaluate(() => { const end = Date.now() + 12_000; while (Date.now() < end); });
        await notifier.waitForTimeout(8000);
        await http(notifier, 'POST', '/notify', { text: 'perdido' });
        await http(stranger, 'POST', '/notify', { text: 'de-otro-tenant' });
        await asleep;

        await expect.poll(async () => (await events(sleeper, 'recovered')).length, { timeout: 20_000 }).toBeGreaterThan(0);
        const state = (await events(sleeper, 'recovered')).at(-1);
        expect(state.notices.map((n) => n.text)).toEqual(['perdido']);
        // lo que sí llegó en vivo antes no se pierde ni se duplica
        expect((await events(sleeper, 'publication')).map((p) => p.data.text)).not.toContain('de-otro-tenant');
    });

    test('un tab duplicado recibe un id propio', async ({ browser }) => {
        const context = await device(browser);
        const first = await open(context, 'acme.ana');
        const copy = await context.newPage();
        await copy.goto(URL_APP);
        await copy.evaluate((id) => sessionStorage.setItem('tab', id), await tabId(first));
        await copy.evaluate(() => window.demo.login('acme.ana'));
        await connected(copy);
        expect(await tabId(copy)).not.toBe(await tabId(first));
    });

    // Page.setWebLifecycleState no congela en Chromium headless (los timers siguen), así que se
    // bloquea el hilo: para el servidor es lo mismo, un tab que no contesta los pings.
    test('un tab que deja de ejecutar sale de la presencia y vuelve con el mismo id', async ({ browser }) => {
        const context = await device(browser);
        const watcher = await open(context, 'acme.ana');
        const sleeper = await open(context, 'acme.ana');
        const id = await tabId(sleeper);

        const asleep = sleeper.evaluate(() => { const end = Date.now() + 12_000; while (Date.now() < end); });
        await expect.poll(() => tabs(watcher), { timeout: 11_000 }).not.toContain(id);

        await asleep;
        await expect.poll(() => tabs(watcher), { timeout: 20_000 }).toContain(id);
        expect(await tabId(sleeper)).toBe(id);
    });
});

test.describe('puente con engeen.js', () => {
    test.skip(!DEMO, 'puente: solo el package');
    const XSS = '<img src=x onerror="window.demo.pwned=1">';
    const publish = async (request, channel, data) => {
        const key = JSON.parse(fs.readFileSync(`${process.env.WS_VAR_DIR}/secrets.json`)).api_key;
        const res = await request.post(`http://127.0.0.1:${process.env.WS_INTERNAL_PORT}/api/publish`, { headers: { 'X-API-Key': key }, data: { channel, data } });
        expect(res.status()).toBe(200);
    };

    test('un aviso muestra toast, consola y texto, y un <img onerror> llega como texto en los tres', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        const res = await http(ana, 'POST', '/push', { toast: `Listo ${XSS}`, log: `linea ${XSS}`, html: XSS });
        expect(res.status).toBe(200);

        await expect(ana.locator('#toasts .toast')).toHaveCount(1);
        await expect(ana.locator('#push-target')).toHaveText(XSS);
        expect(await ana.locator('#toasts img, #push-target img').count()).toBe(0);
        expect(await ana.locator('#toasts .toast').innerHTML()).toContain('&lt;img');
        expect(await ana.evaluate(() => window.demo.pwned)).toBe(0);
        expect(await ana.evaluate(() => window.demo.logLines.some((l) => l.includes('linea')))).toBe(true);
    });

    test('un aviso publicado con comandos de más ignora script, dialog y echo pero muestra el toast', async ({ browser, request }) => {
        const ana = await open(await device(browser), 'acme.ana');
        await publish(request, 'user:acme.ana', {
            type: 'engeen',
            commands: { script: 'window.demo.pwned = 1', dialog: { info: { title: 'x' } }, echo: '<html><body>secuestrada</body></html>', toast: { success: { title: 'visible' } } },
        });
        await expect(ana.locator('#toasts .toast')).toHaveText('visible');
        expect(await ana.evaluate(() => window.demo.pwned)).toBe(0);
        expect(await ana.locator('#status').textContent()).toBe('conectado');
        expect(await ana.evaluate(() => window.demo.rejected.some((r) => r.startsWith('commands_not_allowed')))).toBe(true);
    });

    test('un aviso no cierra el diálogo que el usuario tiene abierto', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        expect((await http(ana, 'POST', '/push', { toast: 'aviso', log: 'x', html: 'y' })).status).toBe(200);
        await expect(ana.locator('#toasts .toast')).toHaveCount(1);
        // antes de exhaust 1.9.1, `Engeen.executeCommands` llamaba a `close()` del driver si la respuesta no traía `dialog`
        expect(await ana.evaluate(() => window.demo.dialogsClosed ?? 0)).toBe(0);
    });

    test('el aviso llega solo al usuario que lo pidió, no a otro del mismo tenant', async ({ browser }) => {
        const anaDevice = await device(browser); // un dispositivo por usuario
        const ana = await open(anaDevice, 'acme.ana');
        const beto = await open(await device(browser), 'acme.beto');
        await http(ana, 'POST', '/push', { toast: 'solo para ana', log: 'x', html: 'y' });
        await expect(ana.locator('#toasts .toast')).toHaveText('solo para ana');
        await ana.waitForTimeout(1000);
        expect(await beto.locator('#toasts .toast').count()).toBe(0);
        expect(await beto.locator('#push-target').textContent()).toBe('—');
    });

    test('un texto que el servidor no admite se rechaza con 422 y no se publica', async ({ browser }) => {
        const ana = await open(await device(browser), 'acme.ana');
        expect((await http(ana, 'POST', '/push', { toast: '', log: 'x', html: 'y' })).status).toBe(422);
        expect((await http(ana, 'POST', '/push', { toast: 'x', log: 'x', html: 'y'.repeat(5000) })).status).toBe(422);
        await ana.waitForTimeout(500);
        expect(await ana.locator('#toasts .toast').count()).toBe(0);
    });
});
