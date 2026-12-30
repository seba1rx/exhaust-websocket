import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../assets/exhaust-websocket.js');
await import('../../assets/exhaust-websocket-tabmanager.js');
const { bridgeTabManager } = globalThis.ExhaustWebsocket;

const TAB = '6ff19a11-97cb-4060-b68f-3b81836ec5f0';
const OWN = `tab:acme.ana.${TAB}`;

/** TabManagerClient falso: guarda las llamadas. */
function setup({ tabId = TAB, wsTab = TAB } = {}) {
    const calls = { lost: 0, liveness: [] };
    const TabManagerClient = {
        tab: { id: tabId },
        liveness: { source: null },
        useLiveness: (source) => { calls.liveness.push(source); TabManagerClient.liveness.source = source; },
        sessionLost: () => { calls.lost++; },
    };
    const ws = new EventTarget();
    ws.tabId = wsTab;
    const rejected = [];
    ws.addEventListener('tabmanager_rejected', (e) => rejected.push(e.detail.reason));
    const off = bridgeTabManager(ws, TabManagerClient);
    const push = (data, channel = OWN) => ws.dispatchEvent(new CustomEvent('publication', { detail: { channel, data } }));
    return { calls, ws, rejected, push, off, TabManagerClient };
}

test('da a tabmanager una fuente de vida que sigue al websocket', () => {
    const { calls, ws } = setup();
    const [source] = calls.liveness;
    assert.ok(source instanceof EventTarget);
    assert.notEqual(source, ws);
    const seen = [];
    for (const type of ['connected', 'disconnected', 'unavailable', 'available']) source.addEventListener(type, (e) => seen.push([type, e.detail]));
    const fire = (type, detail = {}) => ws.dispatchEvent(new CustomEvent(type, { detail }));

    fire('connecting');                                 // primer intento: no había conexión que perder
    fire('connected', { client: 'c1', reconnected: false });
    fire('connecting');                                 // caída pasajera: centrifuge-js reintenta
    fire('connecting');
    fire('unavailable');
    fire('available');
    fire('connected', { client: 'c2', reconnected: true });
    fire('disconnected', { code: 3000 });
    assert.deepEqual(seen, [
        ['connected', { reconnected: false }],
        ['disconnected', {}],
        ['unavailable', {}],
        ['available', {}],
        ['connected', { reconnected: true }],
        ['disconnected', { code: 3000 }],
    ]);
});

test('al terminar la sesión (logout o reemplazo) el puente suelta la fuente de vida sin avisar disconnected y la retoma al reconectar', () => {
    for (const reason of ['logout', 'session_replaced']) {
        const { calls, ws, push } = setup();
        const [source] = calls.liveness;
        const seen = [];
        for (const type of ['connected', 'disconnected']) source.addEventListener(type, () => seen.push(type));
        ws.dispatchEvent(new CustomEvent('connected', { detail: { reconnected: false } }));
        ws.dispatchEvent(new CustomEvent('disconnected', { detail: { code: 4001, reason } }));

        assert.deepEqual(seen, ['connected'], reason);
        assert.equal(calls.liveness.at(-1), null, 'quita la fuente de vida de tabmanager');

        // un nuevo login sin recargar (`ws.start()` otra vez): la fuente vuelve y el aviso se sigue escuchando
        ws.dispatchEvent(new CustomEvent('connected', { detail: { reconnected: false } }));
        assert.equal(calls.liveness.at(-1), source, reason);
        assert.deepEqual(seen, ['connected', 'connected'], reason);
        push({ type: 'tabmanager', event: 'session_lost' });
        assert.equal(calls.lost, 1, reason);
    }
});

test('si el websocket ya estaba conectado, tabmanager lo sabe al instante', () => {
    const TabManagerClient = { tab: { id: TAB }, useLiveness: (s) => { TabManagerClient.source = s; }, sessionLost: () => {} };
    const ws = new EventTarget();
    ws.client = { state: 'connected' };
    const seen = [];
    const realUse = TabManagerClient.useLiveness;
    TabManagerClient.useLiveness = (s) => { realUse(s); s.addEventListener('connected', (e) => seen.push(e.detail)); };
    bridgeTabManager(ws, TabManagerClient);
    assert.deepEqual(seen, [{ reconnected: false }]);
});

test('el aviso de pérdida por el canal propio llama a sessionLost', () => {
    const { calls, push, rejected } = setup();
    push({ type: 'tabmanager', event: 'session_lost', _mid: 'abc' });
    push({ type: 'tabmanager', event: 'session_lost' });
    assert.equal(calls.lost, 2);
    assert.deepEqual(rejected, []);
});

test('por otro canal (tenant, user o el tab de otro) se rechaza', () => {
    const { calls, push, rejected } = setup();
    const msg = { type: 'tabmanager', event: 'session_lost' };
    push(msg, 'tenant:acme');
    push(msg, 'user:acme.ana');
    push(msg, 'tab:acme.ana.7aa19a11-97cb-4060-b68f-3b81836ec5f1');
    push(msg, `user:acme.ana.${TAB}`);
    push(msg, null);
    assert.equal(calls.lost, 0);
    assert.deepEqual(rejected, Array(5).fill('channel_not_allowed'));
});

test('solo la forma exacta: otro evento o campos de más se rechazan', () => {
    const { calls, push, rejected } = setup();
    push({ type: 'tabmanager', event: 'session_lost', script: 'x' });
    push({ type: 'tabmanager', event: 'other' });
    push({ type: 'tabmanager' });
    push({ type: 'tabmanager', event: ['session_lost'] });
    assert.equal(calls.lost, 0);
    assert.deepEqual(rejected, Array(4).fill('message_not_allowed'));
});

test('lo que no es de tabmanager se ignora sin aviso', () => {
    const { calls, push, rejected } = setup();
    push({ type: 'notice', text: 'x' });
    push(null);
    push('session_lost');
    push(['tabmanager']);
    assert.equal(calls.lost, 0);
    assert.deepEqual(rejected, []);
});

test('si el websocket usa otro id que tabmanager, el aviso no es de este tab', () => {
    const { calls, push, rejected } = setup({ wsTab: '7aa19a11-97cb-4060-b68f-3b81836ec5f1' });
    push({ type: 'tabmanager', event: 'session_lost' }, 'tab:acme.ana.7aa19a11-97cb-4060-b68f-3b81836ec5f1');
    assert.equal(calls.lost, 0);
    assert.deepEqual(rejected, ['tab_mismatch']);
});

test('desconectar el puente quita la fuente de vida y deja de escuchar', () => {
    const { calls, push, off } = setup();
    off();
    assert.deepEqual(calls.liveness.at(-1), null);
    push({ type: 'tabmanager', event: 'session_lost' });
    assert.equal(calls.lost, 0);
});

test('sin un TabManagerClient ≥ 1.3 falla al conectar, no en silencio', () => {
    assert.throws(() => bridgeTabManager(new EventTarget(), { tab: { id: TAB } }), /tabmanager >= 1.3/);
    assert.throws(() => bridgeTabManager(new EventTarget(), undefined), /tabmanager >= 1.3/);
});
