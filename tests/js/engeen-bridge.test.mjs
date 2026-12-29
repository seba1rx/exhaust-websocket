import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../assets/exhaust-websocket.js');
await import('../../assets/exhaust-websocket-engeen.js');
const { bridgeEngeen } = globalThis.ExhaustWebsocket;

/** Engeen y documento falsos: guardan lo que se les pide. */
function setup({ toastThrows = false, ...options } = {}) {
    const calls = { toast: [], log: [], executeCommands: 0, closed: 0 };
    const Engeen = {
        popToast: Object.fromEntries(['info', 'success', 'warning', 'error', 'question'].map((t) => [t, (args) => { if (toastThrows) throw new Error('driver'); calls.toast.push([t, args]); }])),
        console: { debug: (...a) => calls.log.push(['debug', a]), info: (...a) => calls.log.push(['info', a]), warning: (...a) => calls.log.push(['warning', a]), error: (...a) => calls.log.push(['error', a]) },
        executeCommands: () => { calls.executeCommands++; },
        terminateDialog: () => { calls.closed++; },
    };
    const els = { estado: { textContent: '', innerHTML: '' } };
    const document = { getElementById: (id) => (Object.hasOwn(els, id) ? els[id] : null) };
    const ws = new EventTarget();
    const rejected = [];
    ws.addEventListener('engeen_rejected', (e) => rejected.push(e.detail.reason));
    const off = bridgeEngeen(ws, { Engeen, document, ...options });
    const push = (data, channel = 'tenant:acme') => ws.dispatchEvent(new CustomEvent('publication', { detail: { channel, data } }));
    return { calls, els, rejected, push, off };
}

const XSS = '<img src=x onerror="window.pwned=1">';

test('toast, log y html se aplican; el HTML llega como texto', () => {
    const { calls, els, push } = setup({ htmlTargets: ['estado'] });
    push({ type: 'engeen', commands: { toast: { success: { title: `Hola ${XSS}`, duration: 5000 } }, log: { info: { text: 'x', details: 'd' } }, html: { estado: XSS } } });
    assert.equal(els.estado.textContent, XSS);
    assert.equal(els.estado.innerHTML, '');
    assert.deepEqual(calls.toast, [['success', { title: 'Hola &lt;img src=x onerror=&quot;window.pwned=1&quot;&gt;', duration: 5000 }]]);
    assert.deepEqual(calls.log, [['info', ['x', 'd']]]);
});

test('con trustHtml el HTML pasa tal cual', () => {
    const { calls, els, push } = setup({ trustHtml: true, htmlTargets: ['estado'] });
    push({ type: 'engeen', commands: { toast: { info: { title: '<b>x</b>' } }, html: { estado: '<b>y</b>' } } });
    assert.equal(els.estado.innerHTML, '<b>y</b>');
    assert.equal(calls.toast[0][1].title, '<b>x</b>');
});

test('los comandos que no son toast, log o html no se ejecutan y se avisa', () => {
    const { calls, rejected, push } = setup();
    push({ type: 'engeen', commands: { script: 'window.pwned = 1', dialog: { info: { title: 'x' } }, echo: '<html>', assignValue: { a: 1 }, includeScript: ['x.js'] } });
    assert.equal(calls.executeCommands, 0);
    assert.equal(calls.toast.length + calls.log.length, 0);
    assert.match(rejected[0], /^commands_not_allowed: script,dialog,echo,assignValue,includeScript/);
});

test('el puente no cierra el diálogo abierto (no usa executeCommands)', () => {
    const { calls, push } = setup();
    push({ type: 'engeen', commands: { toast: { info: { title: 'a' } } } });
    assert.equal(calls.closed, 0);
    assert.equal(calls.executeCommands, 0);
});

test('lo que no es un aviso engeen se ignora; el resto se valida', () => {
    const { calls, els, rejected, push } = setup();
    push({ type: 'notice', text: 'x' });
    push('texto');
    push(null);
    push({ type: 'engeen', commands: 'rm -rf' });
    push({ type: 'engeen', commands: { toast: { hack: { title: 'x' }, info: { title: 7 } }, log: { fatal: { text: 'x' }, info: { text: {} } }, html: { noexiste: 'x', estado: 9 } } });
    assert.equal(calls.toast.length + calls.log.length, 0);
    assert.equal(els.estado.textContent, '');
    assert.equal(rejected.length, 7);
});

test('una duración fuera de rango se acota y un toast no pasa de 20 entradas', () => {
    const { calls, push } = setup();
    push({ type: 'engeen', commands: { toast: { info: { title: 'a', duration: 999999 }, error: { title: 'b', duration: 1 }, success: { title: 'c', duration: 'x' } } } });
    assert.deepEqual(calls.toast.map(([, a]) => a.duration), [10000, 1000, 3000]);
});

test('accept filtra por canal y off desconecta el puente', () => {
    const { calls, push, off } = setup({ accept: (c) => c.startsWith('user:') });
    push({ type: 'engeen', commands: { toast: { info: { title: 'a' } } } }, 'tenant:acme');
    assert.equal(calls.toast.length, 0);
    push({ type: 'engeen', commands: { toast: { info: { title: 'a' } } } }, 'user:acme.ana');
    assert.equal(calls.toast.length, 1);
    off();
    push({ type: 'engeen', commands: { toast: { info: { title: 'b' } } } }, 'user:acme.ana');
    assert.equal(calls.toast.length, 1);
});

test('un fallo del driver de toast no pierde los log siguientes', () => {
    const { calls, rejected, push } = setup({ toastThrows: true });
    push({ type: 'engeen', commands: { toast: { info: { title: 'a' } }, log: { info: { text: 'sigue' } } } });
    assert.deepEqual(calls.log, [['info', ['sigue']]]);
    assert.deepEqual(rejected, ['toast_driver_failed']);
});

test('un % del texto de log no altera la cadena de formato de la consola', () => {
    const { calls, push } = setup();
    push({ type: 'engeen', commands: { log: { info: { text: '50% %c listo' } } } });
    assert.deepEqual(calls.log, [['info', ['50%% %%c listo']]]);
});

test('htmlTargets limita en qué elementos puede escribir html', () => {
    const { els, rejected, push } = setup({ htmlTargets: ['otro'] });
    push({ type: 'engeen', commands: { html: { estado: 'x' } } });
    assert.equal(els.estado.textContent, '');
    assert.deepEqual(rejected, ['html_target_or_content_invalid']);
});

test('sin htmlTargets, html no escribe en ningún elemento; null lo abre a cualquiera', () => {
    const closed = setup();
    closed.push({ type: 'engeen', commands: { html: { estado: 'x' } } });
    assert.equal(closed.els.estado.textContent, '');
    assert.deepEqual(closed.rejected, ['html_target_or_content_invalid']);

    const open = setup({ htmlTargets: null });
    open.push({ type: 'engeen', commands: { html: { estado: 'x' } } });
    assert.equal(open.els.estado.textContent, 'x');
});

test('un id de html como __proto__ no contamina nada', () => {
    const { push } = setup();
    push({ type: 'engeen', commands: JSON.parse('{"html":{"__proto__":"x","constructor":"y"}}') });
    assert.equal({}.polluted, undefined);
});
