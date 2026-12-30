import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

// tabmanager con la presencia del websocket (Websocket::attachTabManager) y flushAfterResponse, sobre la demo.
// La limpieza es la de sessionadmin (`autoCleanupTabs`, WS_DEMO_TAB_CLEANUP = 3 s): corre al abrir la sesión en cada
// petición. Renovación de Centrifugo cada 4 s: un tab cuenta como conectado hasta 8 s sin renovar.
test.skip(process.env.E2E_TARGET !== 'demo', 'solo la demo sobre el package');

const db = (...args) => execFileSync('php', ['demo/bin/db.php', ...args]).toString();
const WS_PORT = process.env.WS_PORT;
const contexts = [];
/** Congela o reanuda solo al Centrifugo de estas pruebas. */
const centrifugo = (signal) => execFileSync('pkill', [`-${signal}`, '-f', `centrifugo -c ${process.env.WS_VAR_DIR}/centrifugo.json`]);

test.beforeEach(() => db('reset'));
test.afterEach(async () => {
    try { centrifugo('CONT'); } catch { /* ya reanudado */ }
    await Promise.all(contexts.splice(0).map((c) => c.close()));
});

async function device(browser) {
    const context = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: `http://localhost:${process.env.APP_PORT}` });
    contexts.push(context);
    return context;
}

/** Entra con la página principal de la demo (sin conectar su websocket) y la deja para las peticiones de control. */
async function login(context, user) {
    const page = await context.newPage();
    await page.goto('/');
    const [tenant, name] = user.split('.');
    const res = await page.evaluate(([t, n]) => window.demo.http('POST', '/login', { tenant: t, name: n, password: 'demo', device: ExhaustWebsocket.deviceId() }), [tenant, name]);
    expect(res.status).toBe(200);
    await page.evaluate((csrf) => { window.demo.csrf = csrf; }, res.body.csrf);
    return page;
}

/** Un tab con tabmanager y el puente, conectado. */
async function openTab(context) {
    const page = await context.newPage();
    await page.goto(`/tm.html?ws=${WS_PORT}`);
    await expect(page.locator('#status')).toHaveText('conectado');
    return page;
}

const http = (page, method, path, body) => page.evaluate(([m, p, b]) => window.demo.http(m, p, b), [method, path, body]);
const tabsOf = async (control) => (await http(control, 'GET', '/tm/tabs')).body;
const tabIdOf = (page) => page.evaluate(() => window.tm.tabId);
const heartbeats = (page) => page.evaluate(() => window.tm.heartbeats);
const tmEvents = (page, type) => page.evaluate((t) => window.tm.events.filter((e) => e.type === t), type);

/** Lo que deja un tab oculto: el navegador avisa `hidden` y tabmanager detiene su latido. */
const hide = (page) => page.evaluate(() => {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
    document.dispatchEvent(new Event('visibilitychange'));
});

test.describe('tabmanager con presencia del websocket', () => {
    test('un tab oculto e inactivo sigue conectado: la limpieza no lo borra y no hay latido HTTP', async ({ browser }) => {
        const context = await device(browser);
        const control = await login(context, 'acme.ana');
        const tab = await openTab(context);
        const id = await tabIdOf(tab);
        const beats = await heartbeats(tab);

        await hide(tab);
        // como lo deja una recarga (`beforeunload`): inactivo, el caso que tabmanager solo no distingue de un cierre
        await http(control, 'POST', '/tm/tab-close', { tab_id: id });
        // más que el plazo de la limpieza (3 s) y que una renovación (4 s)
        await control.waitForTimeout(6000);

        const state = await tabsOf(control);   // esta petición ya corrió la limpieza al abrir la sesión
        expect(state.reliable).toBe(true);
        expect(state.tabs[id]).toEqual({ active: false });
        expect(await heartbeats(tab)).toBe(beats);
        expect(await tmEvents(tab, 'session_lost')).toHaveLength(0);
    });

    test('un tab cerrado de verdad se borra pasado el plazo', async ({ browser }) => {
        const context = await device(browser);
        const control = await login(context, 'acme.ana');
        const kept = await openTab(context);
        const closed = await openTab(context);
        const closedId = await tabIdOf(closed);
        await closed.close({ runBeforeUnload: true });

        // sin conexión: conectado hasta 8 s desde su última renovación, más los 3 s de la limpieza
        await expect.poll(async () => Object.keys((await tabsOf(control)).tabs), { timeout: 25_000, intervals: [1000] })
            .not.toContain(closedId);
        expect(Object.keys((await tabsOf(control)).tabs)).toContain(await tabIdOf(kept));
    });

    test('si la limpieza borra un tab que sigue abierto, el aviso llega por su canal y session-lost se dispara de inmediato', async ({ browser }) => {
        const context = await device(browser);
        const control = await login(context, 'acme.ana');
        const tab = await openTab(context);
        const id = await tabIdOf(tab);
        await http(control, 'POST', '/tm/tab-close', { tab_id: id });
        await control.waitForTimeout(4000);   // su último latido ya es más viejo que el plazo

        // el registro deja de ver renovaciones de ese tab (Centrifugo no renovó su conexión), y la petición siguiente
        // limpia. Una renovación justo entre ambos pasos lo vuelve a dar por vivo: se reintenta.
        let removedAt = 0;
        for (let attempt = 0; attempt < 3 && removedAt === 0; attempt++) {
            db('backdate-tab', 'acme.ana', id, '3600');
            const started = Date.now();
            if (!Object.hasOwn((await tabsOf(control)).tabs, id)) removedAt = started;
        }
        expect(removedAt).toBeGreaterThan(0);

        await expect(tab.locator('#session')).toHaveText('perdida', { timeout: 3000 });
        const [lost] = await tmEvents(tab, 'session_lost');
        expect(lost.detail).toEqual({ tabId: id });
        // por el websocket, sin esperar a que el tab vuelva a estar visible (no hubo visibilitychange)
        expect(lost.at - removedAt).toBeLessThan(2000);
        const publications = await tmEvents(tab, 'publication');
        expect(publications.map((p) => p.detail.channel)).toEqual([expect.stringMatching(new RegExp(`^tab:acme\\.ana\\.${id}$`))]);
        expect(await tmEvents(tab, 'tabmanager_rejected')).toHaveLength(0);
    });

    test('con Centrifugo congelado la limpieza vuelve a la regla de tabmanager y el latido HTTP vuelve (R4)', async ({ browser }) => {
        const context = await device(browser);
        const control = await login(context, 'acme.ana');
        const visible = await openTab(context);
        const hidden = await openTab(context);
        const visibleId = await tabIdOf(visible);
        const hiddenId = await tabIdOf(hidden);
        await hide(hidden);
        await http(control, 'POST', '/tm/tab-close', { tab_id: hiddenId });
        const beats = await heartbeats(visible);

        centrifugo('STOP');
        // el cliente deja de recibir pings, se da por desconectado y tabmanager retoma su latido
        await expect.poll(() => heartbeats(visible), { timeout: 30_000, intervals: [1000] }).toBeGreaterThan(beats + 1);
        // sin renovaciones en 8 s la presencia no afirma nada: el tab oculto e inactivo cae por la regla de siempre,
        // el visible sigue gracias a su latido
        await expect.poll(async () => {
            const state = await tabsOf(control);
            return [state.reliable, Object.hasOwn(state.tabs, hiddenId), Object.hasOwn(state.tabs, visibleId)];
        }, { timeout: 30_000, intervals: [1000] }).toEqual([false, false, true]);

        centrifugo('CONT');
        // al volver, la reconexión comprueba el tab y el latido se detiene otra vez
        await expect(visible.locator('#status')).toHaveText('conectado', { timeout: 20_000 });
        await expect.poll(async () => (await tmEvents(visible, 'connected')).some((e) => e.detail.reconnected), { timeout: 10_000 }).toBe(true);
        const after = await heartbeats(visible);
        await visible.waitForTimeout(2500);
        expect(await heartbeats(visible)).toBe(after);
        expect(await tmEvents(visible, 'session_lost')).toHaveLength(0);
    });
});

test.describe('flushAfterResponse', () => {
    test('publica después de responder y nunca lo de una transacción revertida', async ({ browser }) => {
        const ana = await login(await device(browser), 'acme.ana');
        const betoContext = await device(browser);
        const beto = await betoContext.newPage();
        await beto.goto(`/?ws=${WS_PORT}`);
        await beto.evaluate(() => window.demo.login('acme.beto'));
        await expect(beto.locator('#status')).toHaveText('conectado');
        const notices = () => beto.evaluate(() => window.demo.events.filter((e) => e.type === 'publication').map((e) => e.detail.data.text));

        const failed = await http(ana, 'POST', '/notify-after', { text: 'revertido', fail: true });
        expect(failed.status).toBe(422);
        const ok = await http(ana, 'POST', '/notify-after', { text: 'confirmado' });
        expect([ok.status, ok.body]).toEqual([202, { queued: true }]);

        // el controlador no llama a flush(): lo publica el hook de onTerminate
        await expect.poll(notices).toEqual(['confirmado']);
        await beto.waitForTimeout(1000);
        expect(await notices()).toEqual(['confirmado']);
        expect(db('count-notices', 'acme').trim()).toBe('1');
    });
});
