import { test } from 'node:test';
import assert from 'node:assert/strict';


// el archivo es un script de navegador: al importarlo deja la clase en globalThis
await import('../../assets/exhaust-websocket.js');
const ExhaustWebsocket = globalThis.ExhaustWebsocket;

/** Centrifuge falso: guarda las opciones y deja disparar eventos a mano. */
class FakeCentrifuge {
    static last = null;
    constructor(url, options) {
        this.url = url;
        this.options = options;
        this.handlers = {};
        this.rpcs = [];
        this.disconnects = 0;
        FakeCentrifuge.last = this;
    }
    on(event, fn) { this.handlers[event] = fn; }
    connect() {}
    disconnect() { this.disconnects += 1; }
    async rpc(method, data) { this.rpcs.push([method, data]); return {}; }
    fire(event, ctx = {}) { return this.handlers[event]?.(ctx); }
}

const reply = (status, body = {}) => ({ status, ok: status >= 200 && status < 300, json: async () => body });

function make(overrides = {}) {
    const fetches = [];
    const ws = new ExhaustWebsocket({
        url: 'wss://x/connection/websocket',
        ticketUrl: '/websocket/ticket',
        tabId: 'tab-12345678',
        Centrifuge: FakeCentrifuge,
        fetch: async (url, init) => { fetches.push([url, init]); return (overrides.respond ?? (() => reply(200, { ticket: 't' })))(fetches.length); },
        headers: () => ({ 'X-CSRF-Token': 'csrf-1' }),
        ...overrides.options,
    });
    const events = [];
    for (const type of ['connected', 'unauthorized', 'available', 'unavailable', 'publication', 'recover', 'disconnected']) {
        ws.addEventListener(type, (e) => events.push([type, e.detail]));
    }
    return { ws, fetches, events, types: () => events.map((e) => e[0]) };
}

test('pide un ticket nuevo en cada intento, con el id de tab y las cabeceras', async () => {
    const { ws, fetches } = make();
    await ws.start();
    await FakeCentrifuge.last.options.getData();
    await FakeCentrifuge.last.options.getData();
    assert.equal(fetches.length, 2);
    assert.equal(fetches[0][0], '/websocket/ticket');
    assert.deepEqual(JSON.parse(fetches[0][1].body), { tab: 'tab-12345678' });
    assert.equal(fetches[0][1].headers['X-CSRF-Token'], 'csrf-1');
});

test('401 y 419 son definitivos: no reintenta y avisa unauthorized', async () => {
    for (const status of [401, 419]) {
        const { ws, events } = make({ respond: () => reply(status) });
        await ws.start();
        await assert.rejects(FakeCentrifuge.last.options.getData(), /unauthorized/);
        assert.equal(FakeCentrifuge.last.disconnects, 1, 'el ticket definitivo corta la conexión');
        assert.deepEqual(events.at(-1), ['unauthorized', { status }]);
        assert.equal(ws.stopped, true);
    }
});

test('5xx y fallos de red se reintentan y, tras varios seguidos, avisa unavailable una sola vez', async () => {
    const { ws, types } = make({ respond: () => reply(503) });
    await ws.start();
    for (let i = 0; i < 5; i++) await assert.rejects(FakeCentrifuge.last.options.getData(), /ticket 503/);
    assert.deepEqual(types().filter((t) => t === 'unavailable'), ['unavailable']);
    assert.equal(ws.available, false);
    assert.equal(ws.stopped, false, 'sigue reintentando');
});

test('un fallo aislado no marca el servicio como no disponible', async () => {
    let n = 0;
    const { ws, types } = make({ respond: () => (++n === 1 ? reply(500) : reply(200, { ticket: 't' })) });
    await ws.start();
    await assert.rejects(FakeCentrifuge.last.options.getData());
    await FakeCentrifuge.last.options.getData();
    FakeCentrifuge.last.fire('connected', { client: 'c1' });
    assert.equal(ws.available, true);
    assert.equal(types().includes('unavailable'), false);
});

test('vuelve a available al conectar y avisa recover solo en las reconexiones', async () => {
    const { ws, types } = make({ respond: () => reply(503) });
    await ws.start();
    for (let i = 0; i < 3; i++) await assert.rejects(FakeCentrifuge.last.options.getData());
    assert.equal(ws.available, false);

    FakeCentrifuge.last.fire('connected', { client: 'c1' });
    assert.deepEqual(types().filter((t) => ['available', 'recover'].includes(t)), ['available']);
    FakeCentrifuge.last.fire('connected', { client: 'c2' });
    assert.deepEqual(types().filter((t) => t === 'recover'), ['recover']);
});

test('descarta un mensaje repetido por su _mid', async () => {
    const { ws, events } = make();
    await ws.start();
    const c = FakeCentrifuge.last;
    await c.fire('publication', { channel: 'tenant:acme', data: { text: 'a', _mid: 'm1' } });
    await c.fire('publication', { channel: 'tenant:acme', data: { text: 'a', _mid: 'm1' } });
    await c.fire('publication', { channel: 'tenant:acme', data: { text: 'b', _mid: 'm2' } });
    await c.fire('publication', { channel: 'tenant:acme', data: { text: 'sin id' } });
    await c.fire('publication', { channel: 'tenant:acme', data: { text: 'sin id' } });
    assert.deepEqual(events.filter((e) => e[0] === 'publication').map((e) => e[1].data.text), ['a', 'b', 'sin id', 'sin id']);
});

test('responde las llamadas del servidor solo con métodos registrados', async () => {
    let evaluated = false;
    const { ws } = make({ options: { methods: {
        'tab.sum': ({ a, b }) => a + b,
        'tab.boom': () => { throw new Error('interno'); },
    } } });
    await ws.start();
    const c = FakeCentrifuge.last;
    const call = (id, method, params) => c.fire('publication', { channel: 'tab:x', data: { type: 'call', id, method, params } });
    await call('1', 'tab.sum', { a: 2, b: 3 });
    await call('2', 'no.existe', {});
    await call('3', 'tab.boom', {});
    await call('4', 'constructor', {});
    await call('5', '__proto__', {});
    assert.deepEqual(c.rpcs.map(([m, d]) => [m, d.id, d.result]), [
        ['call.reply', '1', 5],
        ['call.reply', '2', { error: 'unknown_method' }],
        ['call.reply', '3', { error: 'method_failed' }],
        ['call.reply', '4', { error: 'unknown_method' }],
        ['call.reply', '5', { error: 'unknown_method' }],
    ]);
    assert.equal(evaluated, false);
});

test('usa el id de tab de tabmanager cuando está presente', async () => {
    globalThis.TabManagerClient = { ready: Promise.resolve(), tab: { id: '6ff19a11-97cb-4060-b68f-3b81836ec5f0' } };
    try {
        const { ws, fetches } = make({ options: { tabId: undefined } });
        await ws.start();
        await FakeCentrifuge.last.options.getData();
        assert.equal(JSON.parse(fetches[0][1].body).tab, '6ff19a11-97cb-4060-b68f-3b81836ec5f0');
    } finally {
        delete globalThis.TabManagerClient;
    }
});

test('stop() corta la conexión y deja de contar fallos', async () => {
    const { ws } = make({ respond: () => reply(503) });
    await ws.start();
    ws.stop();
    for (let i = 0; i < 5; i++) await assert.rejects(FakeCentrifuge.last.options.getData());
    assert.equal(ws.available, true, 'parado a propósito no es una caída del servicio');
});
