// Runs the script of tenant pages (resources/js/echo-channels.js) in a window
// (a VM context), then the real pusher-js (its worker build: a global
// WebSocket, fetch, no DOM) against a fake Pusher server, through the steps
// read as JSON from stdin:
//
//   { shim, pusher, key, prefix, paths, base, page: { href, tenant }, steps: [
//       { subscribe: "private-orders.1" }, { unsubscribe: "private-orders.1" },
//       { navigate: "http://localhost/globex/x", tenant: "globex" }   // tenant: the script runs again; null: a page outside tenants
//       { broadcast: "private-tenant@acme.orders.1" },                 // the server sends an event on a channel
//       { xhr: "/broadcasting/auth", body: "..." }, { fetch: "/broadcasting/auth", body: "...", request: true },
//   ] }
//
// Writes what the server received (subscriptions and unsubscriptions, by the
// name on the socket), what each channel of pusher-js got (subscription
// succeeded, events) and the authorization requests, as JSON.
import fs from 'node:fs';
import vm from 'node:vm';

let input = '';
for await (const chunk of process.stdin) {
    input += chunk;
}

const options = JSON.parse(input);
const server = [];
const requests = [];
const sockets = [];
const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

class FakeSocket extends EventTarget {
    static CONNECTING = 0; static OPEN = 1; static CLOSING = 2; static CLOSED = 3;

    constructor(url) {
        super();
        this.url = String(url);
        this.readyState = 0;
        this._on = {};
        sockets.push(this);
        setTimeout(() => {
            this.readyState = 1;
            this._emit('open', new Event('open'));
            this._server({ event: 'pusher:connection_established', data: JSON.stringify({ socket_id: '1.2', activity_timeout: 120 }) });
        }, 0);
    }

    // The server: acknowledges each subscription under the name it got.
    send(data) {
        const message = JSON.parse(data);

        if (message.event === 'pusher:subscribe' || message.event === 'pusher:unsubscribe') {
            server.push(`${message.event.slice(7)} ${message.data.channel}`);
        }

        if (message.event === 'pusher:subscribe') {
            const presence = message.data.channel.startsWith('presence-') ? { presence: { ids: ['1'], hash: { 1: null }, count: 1 } } : {};
            setTimeout(() => this._server({ event: 'pusher_internal:subscription_succeeded', channel: message.data.channel, data: JSON.stringify(presence) }), 0);
        }
    }

    close() { this.readyState = 3; }

    _server(message) { this._emit('message', new MessageEvent('message', { data: JSON.stringify(message) })); }

    _emit(type, event) { this.dispatchEvent(event); }

    // As in browsers, the handler of an on... property runs for any event
    // dispatched, also by the page.
    dispatchEvent(event) { const result = super.dispatchEvent(event); this._on[event.type]?.call(this, event); return result; }

    get onopen() { return this._on.open; } set onopen(h) { this._on.open = h; }
    get onmessage() { return this._on.message; } set onmessage(h) { this._on.message = h; }
    get onclose() { return this._on.close; } set onclose(h) { this._on.close = h; }
    get onerror() { return this._on.error; } set onerror(h) { this._on.error = h; }
}

class XMLHttpRequest {
    open(method, url) { this.request = { method, url: String(url) }; }
    send(body) { requests.push(`${this.request.method} ${this.request.url} ${String(body)}`); }
}

const window = {
    location: new URL(options.page.href),
    WebSocket: FakeSocket,
    XMLHttpRequest,
    async fetch(resource, init) {
        const url = resource instanceof Request ? resource.url : String(resource);
        const body = init?.body !== undefined ? String(init.body) : resource instanceof Request ? await resource.text() : '';
        requests.push(`${init?.method ?? (resource instanceof Request ? resource.method : 'GET')} ${url} ${body}`);

        return new Response('{}');
    },
};
window.window = window;

const context = vm.createContext({
    window, URL, URLSearchParams, Request, Response, MessageEvent, Event, EventTarget, WeakMap, Map, console,
    setTimeout, clearTimeout, setInterval, clearInterval, navigator: { onLine: true },
    addEventListener() {}, removeEventListener() {}, crypto: globalThis.crypto, Uint32Array,
});
context.self = context;

const shim = fs.readFileSync(options.shim, 'utf8').trim();
const runShim = (tenant) => vm.runInContext(`${shim}(window, ${JSON.stringify([tenant, options.base ?? '', options.key, options.prefix ?? 'tenant@', options.paths ?? ['/broadcasting/auth', '/broadcasting/user-auth']]).slice(1, -1)});`, context);

runShim(options.page.tenant);
context.WebSocket = window.WebSocket;
context.fetch = (...args) => window.fetch(...args);
vm.runInContext(fs.readFileSync(options.pusher, 'utf8'), context);

const Pusher = context.Pusher ?? context.self.Pusher;
const pusher = new Pusher(options.key, {
    cluster: 'mt1', wsHost: 'localhost', wsPort: 8080, forceTLS: false, enabledTransports: ['ws'], disableStats: true,
    channelAuthorization: { customHandler: (params, callback) => callback(null, { auth: `${options.key}:signature`, channel_data: JSON.stringify({ user_id: '1' }) }) },
});

const channels = {};

for (const step of options.steps) {
    if (step.subscribe) {
        const record = channels[step.subscribe] ??= { subscribed: false, events: [] };
        const channel = pusher.subscribe(step.subscribe);
        // The next step comes once the server answered, whatever the load
        // of the machine: pusher-js sends nothing to leave a channel whose
        // subscription is still pending.
        const answered = channel.subscribed ? null : new Promise((resolve) => {
            channel.bind('pusher:subscription_succeeded', resolve);
            channel.bind('pusher:subscription_error', resolve);
            setTimeout(resolve, 1000);
        });
        channel.bind('pusher:subscription_succeeded', () => { record.subscribed = true; });
        channel.bind('OrderShipped', (data) => record.events.push(data.on));
        await answered;
    } else if (step.unsubscribe) {
        pusher.unsubscribe(step.unsubscribe);
    } else if (step.navigate) {
        window.location = new URL(step.navigate);

        if (step.tenant) {
            runShim(step.tenant);
        }
    } else if (step.broadcast) {
        sockets[0]._server({ event: 'OrderShipped', channel: step.broadcast, data: JSON.stringify({ on: step.broadcast }) });
    } else if (step.xhr) {
        const xhr = new window.XMLHttpRequest();
        xhr.open('POST', step.xhr, true);
        xhr.send(step.body);
    } else if (step.fetch) {
        await (step.request
            ? window.fetch(new Request(new URL(step.fetch, window.location.href), step.inRequest ? { method: 'POST', body: step.body } : undefined), step.inRequest ? undefined : { method: 'POST', body: step.body })
            : window.fetch(step.fetch, { method: 'POST', body: step.body }));
    }

    await tick();
}

await new Promise((resolve) => setTimeout(resolve, 20));

process.stdout.write(JSON.stringify({ server, channels, requests }));
process.exit(0);
