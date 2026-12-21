// Cliente del prototipo. window.demo expone lo que usan las pruebas.
const demo = window.demo = { events: [], client: null, tabId: null };
const $ = (id) => document.getElementById(id);

function log(type, detail) {
    demo.events.push({ type, detail });
    // textContent: nada de lo que llega por el canal se interpreta como HTML
    $('log').textContent += `${type} ${detail === undefined ? '' : JSON.stringify(detail)}\n`;
}

async function http(method, path, body) {
    const res = await fetch(path, {
        method,
        headers: { ...(body ? { 'Content-Type': 'application/json' } : {}), ...(demo.csrf ? { 'X-CSRF-Token': demo.csrf } : {}) },
        body: body ? JSON.stringify(body) : undefined,
    });
    return { status: res.status, body: await res.json() };
}
demo.http = http;

function newId() {
    return crypto.randomUUID();
}

// El dispositivo es el navegador (localStorage); el tab es sessionStorage.
const device = localStorage.getItem('device') ?? newId();
localStorage.setItem('device', device);

// Al duplicar un tab se copia sessionStorage: se pregunta a los demás si el id está en uso.
async function claimTabId() {
    const bus = new BroadcastChannel('exhaust-websocket-tabs');
    let id = sessionStorage.getItem('tab') ?? newId();
    const taken = await new Promise((resolve) => {
        bus.onmessage = (e) => e.data.type === 'taken' && e.data.id === id && resolve(true);
        bus.postMessage({ type: 'who', id });
        setTimeout(() => resolve(false), 150);
    });
    if (taken) id = newId();
    sessionStorage.setItem('tab', id);
    bus.onmessage = (e) => e.data.type === 'who' && e.data.id === id && bus.postMessage({ type: 'taken', id });
    return id;
}

// Métodos que el servidor puede llamar. Lista cerrada: nunca eval.
const methods = {
    'tab.state': () => ({ title: document.title, visibility: document.visibilityState }),
    'tab.sum': ({ a, b }) => a + b,
};

async function connect() {
    demo.client?.disconnect();
    demo.tabId ??= await claimTabId();
    $('tab').textContent = demo.tabId.slice(0, 8);

    // un ticket nuevo en cada intento: así PHP vuelve a decidir en cada reconexión
    const ticket = async () => {
        const res = await http('POST', '/websocket/ticket', { tab: demo.tabId });
        if (res.status === 401 || res.status === 419) { // sesión terminada o reemplazada: respuesta definitiva, no se reintenta
            log('ticket_refused', res.body.error);
            demo.client.disconnect();
            throw new Error('unauthorized');
        }
        return { ticket: res.body.ticket };
    };

    const client = new Centrifuge(demo.wsUrl, { getData: ticket, minReconnectDelay: 200, maxReconnectDelay: 1000 });
    demo.client = client;

    client.on('connected', (ctx) => { demo.clientId = ctx.client; $('status').textContent = 'conectado'; log('connected'); });
    client.on('connecting', () => { $('status').textContent = 'conectando'; });
    client.on('disconnected', (ctx) => {
        $('status').textContent = ctx.code === 4501 ? 'sesión reemplazada o cerrada' : 'desconectado';
        log('disconnected', { code: ctx.code, reason: ctx.reason });
    });
    const seen = new Set();
    client.on('publication', async ({ channel, data }) => {
        // la entrega es «al menos una vez»: un reintento puede repetir un mensaje, y `_mid` lo identifica
        if (data._mid && seen.has(data._mid)) return;
        data._mid && seen.add(data._mid);
        log('publication', { channel, data });
        if (data.type !== 'call') return;
        const method = Object.hasOwn(methods, data.method) ? methods[data.method] : null;
        await client.rpc('call.reply', { id: data.id, result: method ? method(data.params ?? {}) : { error: 'unknown_method' } });
    });
    client.connect();
}

demo.login = async (user, password = 'demo') => {
    const [tenant, name] = user.split('.');
    const res = await http('POST', '/login', { tenant, name, password, device });
    if (res.status !== 200) {
        log('login_failed', res.body);
        return res;
    }
    $('user').textContent = res.body.user;
    demo.csrf = res.body.csrf;
    await connect();
    return res;
};

$('login').addEventListener('submit', (e) => {
    e.preventDefault();
    const form = new FormData(e.target);
    demo.login(form.get('user'), form.get('password'));
});
$('data').addEventListener('click', async () => log('rpc', (await demo.client.rpc('tenant.data', {})).data));
$('notify').addEventListener('click', () => http('POST', '/notify', { text: `hola de ${$('user').textContent}` }));
$('call').addEventListener('click', async () => log('server_call', (await http('POST', '/call', { tab: demo.tabId, method: 'tab.state' })).body));
$('logout').addEventListener('click', () => http('POST', '/logout', {}));

demo.wsUrl = `wss://localhost:${new URLSearchParams(location.search).get('ws') ?? 8443}/connection/websocket`;
