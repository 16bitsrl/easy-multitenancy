// Runs the scripts of a page in a window at the given URL (a VM context with
// fake WebSocket, XMLHttpRequest and fetch, as a browser has them), then
// connects as pusher-js does to the app's Pusher or Reverb server, to Vite
// and to another server. Writes what each one sent and received, as JSON.
import vm from 'node:vm';

let input = '';
for await (const chunk of process.stdin) {
    input += chunk;
}

const { scripts, href, key } = JSON.parse(input);
const requests = [];

class WebSocket extends EventTarget {
    static OPEN = 1;

    constructor(url) {
        super();
        this.url = String(url);
        this.sent = [];
        this.handler = null;
    }

    send(data) {
        this.sent.push(data);
    }

    get onmessage() {
        return this.handler;
    }

    set onmessage(handler) {
        this.handler = handler;
    }

    receive(data) {
        const event = new MessageEvent('message', { data });
        this.dispatchEvent(event);
        this.handler?.call(this, event);
    }
}

class XMLHttpRequest {
    open(method, url) {
        this.request = { method, url: String(url) };
    }

    send(body) {
        requests.push({ ...this.request, body: String(body) });
    }
}

const window = {
    location: new URL(href),
    WebSocket,
    XMLHttpRequest,
    fetch(resource, options) {
        requests.push({ method: options?.method ?? 'GET', url: String(resource), body: String(options?.body) });

        return Promise.resolve(new Response('{}'));
    },
};
window.window = window;

const context = vm.createContext({ window, URL, URLSearchParams, Request, Response, MessageEvent, WeakMap, console });

for (const script of scripts) {
    vm.runInContext(script, context);
}

const W = context.window;
const app = new W.WebSocket(`ws://localhost:8080/app/${key}?protocol=7&client=js&version=8.4.0&flash=false`);
const vite = new W.WebSocket('ws://localhost:5173/?token=abc', 'vite-hmr');
const other = new W.WebSocket('wss://ws.example.com/app/other-key');
const received = [];

app.onmessage = (event) => received.push(['app onmessage', JSON.parse(event.data).channel ?? null]);
app.addEventListener('message', (event) => received.push(['app listener', JSON.parse(event.data).channel ?? null]));
vite.onmessage = (event) => received.push(['vite', JSON.parse(event.data).channel ?? null]);

const subscribe = (channel) => JSON.stringify({ event: 'pusher:subscribe', data: { auth: 'signature', channel } });

for (const channel of ['private-orders.1', 'presence-room.1', 'stats', 'private-encrypted-secret.1', 'private-tenant@acme.orders.1', 'private-tenant@globex.orders.1']) {
    app.send(subscribe(channel));
}

app.send(JSON.stringify({ event: 'pusher:unsubscribe', data: { channel: 'stats' } }));
app.send(JSON.stringify({ event: 'client-typing', channel: 'private-orders.1', data: {} }));
app.send(JSON.stringify({ event: 'pusher:ping', data: {} }));
app.send('not json');
vite.send(subscribe('stats'));
other.send(subscribe('stats'));

app.receive(JSON.stringify({ event: 'OrderShipped', channel: 'private-tenant@acme.orders.1', data: '{"order":1}' }));
app.receive(JSON.stringify({ event: 'pusher_internal:subscription_succeeded', channel: 'presence-tenant@acme.room.1', data: '{}' }));
app.receive(JSON.stringify({ event: 'Stats', channel: 'tenant@acme.stats', data: '{}' }));
app.receive(JSON.stringify({ event: 'Other', channel: 'tenant@globex.stats', data: '{}' }));
app.receive(JSON.stringify({ event: 'pusher:connection_established', data: '{"socket_id":"1.2"}' }));
vite.receive(JSON.stringify({ channel: 'tenant@acme.stats' }));

const xhr = (url, body) => {
    const request = new W.XMLHttpRequest();
    request.open('POST', url, true);
    request.send(body);
};

xhr('/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('http://localhost/broadcasting/auth', 'socket_id=1.2&channel_name=presence-tenant%40acme.room.1');
xhr('/broadcasting/user-auth', 'socket_id=1.2');
xhr('/api/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('/central/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('https://example.com/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('/orders', 'channel_name=private-orders.1');
await W.fetch('/broadcasting/auth', { method: 'POST', body: 'socket_id=1.2&channel_name=presence-room.1' });
await W.fetch('/orders', { method: 'POST', body: 'channel_name=private-orders.1' });
xhr('/acme/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('/globex/broadcasting/auth', 'socket_id=1.2&channel_name=private-orders.1');
xhr('/broadcasting/auth', '{"socket_id":"1.2","channel_name":"private-orders.1"}');

process.stdout.write(JSON.stringify({
    app: app.sent.map((data) => { try { const m = JSON.parse(data); return m.data?.channel ?? m.channel ?? m.event; } catch { return data; } }),
    vite: vite.sent.map((data) => JSON.parse(data).data.channel),
    other: other.sent.map((data) => JSON.parse(data).data.channel),
    received,
    requests: requests.map((request) => `${request.method} ${request.url} ${request.body}`),
    native: app instanceof WebSocket && app instanceof W.WebSocket && W.WebSocket.OPEN === 1,
}));
