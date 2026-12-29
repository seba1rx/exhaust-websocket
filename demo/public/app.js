// Demo sobre el package: usa el cliente de ExhaustWebsocket. window.demo expone lo que usan las pruebas.
const demo = window.demo = { events: [], client: null, tabId: null, csrf: null };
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

const device = ExhaustWebsocket.deviceId();
// el puerto sale de la URL solo para las pruebas: se acepta únicamente un número, o `?ws=1@otro.host` enviaría el ticket a otro servidor
const wsPort = /^\d{1,5}$/.test(new URLSearchParams(location.search).get('ws') ?? '') ? new URLSearchParams(location.search).get('ws') : '8443';
demo.wsUrl = `wss://localhost:${wsPort}/connection/websocket`;

// Lo que el servidor puede llamar en este tab: lista cerrada, nunca eval.
const ws = new ExhaustWebsocket({
    url: demo.wsUrl,
    ticketUrl: '/websocket/ticket',
    headers: () => (demo.csrf ? { 'X-CSRF-Token': demo.csrf } : {}),
    methods: {
        'tab.state': () => ({ title: document.title, visibility: document.visibilityState }),
        'tab.sum': ({ a, b }) => a + b,
    },
    // tras una reconexión se pudo perder algo: el estado se pide por HTTP
    recover: async () => {
        const res = await http('GET', '/notices');
        if (res.status !== 200) throw Object.assign(new Error('recover'), { status: res.status });
        return res.body;
    },
    minReconnectDelay: 200,
    maxReconnectDelay: 1000,
});
demo.ws = ws;

// engeen.js con un driver de diálogos mínimo que, como los reales (SweetAlert2, Notiflix), pone el título del toast
// como HTML: sin el escape del puente, un `onerror` en el título ejecutaría código.
demo.pwned = 0;
demo.rejected = [];
demo.logLines = [];
Engeen.setDialogDriver({
    toast: ({ type, title }) => { const el = document.createElement('div'); el.className = `toast ${type}`; el.innerHTML = title; document.getElementById('toasts').append(el); },
    dialog: () => {},
    close: () => { demo.dialogsClosed = (demo.dialogsClosed ?? 0) + 1; },
    loading: () => {},
});
const consoleLog = console.log;
console.log = (...args) => { demo.logLines.push(args.map(String).join(' ')); consoleLog(...args); };
ExhaustWebsocket.bridgeEngeen(ws, { Engeen, accept: (channel) => channel.startsWith('user:'), htmlTargets: ['push-target'] });
ws.addEventListener('engeen_rejected', (e) => demo.rejected.push(e.detail.reason));

ws.addEventListener('connected', (e) => { demo.clientId = e.detail.client; $('status').textContent = 'conectado'; log('connected'); });
ws.addEventListener('connecting', () => { $('status').textContent = 'conectando'; });
ws.addEventListener('disconnected', (e) => {
    $('status').textContent = e.detail.code === 4501 ? 'sesión reemplazada o cerrada' : 'desconectado';
    log('disconnected', e.detail);
});
ws.addEventListener('unauthorized', (e) => {
    $('status').textContent = 'sesión reemplazada o cerrada';
    log('ticket_refused', e.detail.status);
});
ws.addEventListener('publication', (e) => log('publication', e.detail));
ws.addEventListener('recovered', (e) => log('recovered', e.detail.state));
ws.addEventListener('recover_failed', () => log('recover_failed'));
ws.addEventListener('unavailable', () => log('websocket_unavailable'));
ws.addEventListener('available', () => log('websocket_available'));

async function connect() {
    await ws.start();
    demo.client = ws.client;
    demo.tabId = ws.tabId;
    $('tab').textContent = demo.tabId.slice(0, 8);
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
