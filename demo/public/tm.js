// tabmanager con la presencia del websocket. window.tm expone lo que usan las pruebas.
const tm = window.tm = { events: [], heartbeats: 0, csrf: null, ws: null };
const $ = (id) => document.getElementById(id);

function log(type, detail) {
    tm.events.push({ type, detail, at: Date.now() });
    $('log').textContent += `${type} ${detail === undefined ? '' : JSON.stringify(detail)}\n`;
}

// cuenta los latidos HTTP de tabmanager: con el websocket conectado no debe haber ninguno
const originalFetch = window.fetch.bind(window);
window.fetch = (url, options) => {
    if (url === window.TABMANAGER_HEARTBEAT_URL) tm.heartbeats++;
    return originalFetch(url, options);
};

tm.http = async (method, path, body) => {
    const res = await fetch(path, {
        method,
        headers: { ...(body ? { 'Content-Type': 'application/json' } : {}), ...(tm.csrf ? { 'X-CSRF-Token': tm.csrf } : {}) },
        body: body ? JSON.stringify(body) : undefined,
    });
    return { status: res.status, body: await res.json() };
};

document.addEventListener('tabmanager:session-lost', (e) => {
    $('session').textContent = 'perdida';
    log('session_lost', e.detail);
});

const wsPort = /^\d{1,5}$/.test(new URLSearchParams(location.search).get('ws') ?? '') ? new URLSearchParams(location.search).get('ws') : '8443';

tm.start = async () => {
    const me = await tm.http('GET', '/me');
    if (me.status !== 200) {
        log('not_logged_in');
        return;
    }
    tm.csrf = me.body.csrf;
    // sin options.tabId: el cliente usa el id de tabmanager, el mismo que la presencia y el aviso
    const ws = tm.ws = new ExhaustWebsocket({
        url: `wss://localhost:${wsPort}/connection/websocket`,
        ticketUrl: '/websocket/ticket',
        headers: () => ({ 'X-CSRF-Token': tm.csrf }),
        minReconnectDelay: 200,
        maxReconnectDelay: 1000,
    });
    // antes de start(): tabmanager debe ver el primer `connected`
    ExhaustWebsocket.bridgeTabManager(ws, TabManagerClient);
    ws.addEventListener('tabmanager_rejected', (e) => log('tabmanager_rejected', e.detail.reason));
    ws.addEventListener('connected', (e) => { $('status').textContent = 'conectado'; log('connected', { reconnected: e.detail.reconnected }); });
    ws.addEventListener('disconnected', () => { $('status').textContent = 'desconectado'; log('disconnected'); });
    ws.addEventListener('unavailable', () => log('unavailable'));
    ws.addEventListener('publication', (e) => log('publication', e.detail));
    await ws.start();
    $('tab').textContent = ws.tabId;
    tm.tabId = ws.tabId;
};

TabManagerClient.ready.then(() => tm.start());
