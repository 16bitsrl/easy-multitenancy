// The cases of the Echo script (resources/js/echo-channels.js) that need a
// page with several sockets, visits without reload or a folder: the script
// runs in a window with a fake WebSocket recording what each socket sends,
// and fetch() recording what reaches the server. Writes, as JSON, "ok" or
// the failure of each case (see EchoScriptCasesTest.php).
import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const script = fs.readFileSync(new URL('../../resources/js/echo-channels.js', import.meta.url), 'utf8');

function page(href, tenant, base = '') {
    const fetched = [];

    class FakeSocket extends EventTarget {
        constructor(url) {
            super();
            this.url = String(url);
            this.sent = [];
        }

        send(data) {
            this.sent.push(JSON.parse(data));
        }

        server(message) {
            this.dispatchEvent(new MessageEvent('message', { data: JSON.stringify(message) }));
        }
    }

    const window = {
        location: new URL(href),
        WebSocket: FakeSocket,
        fetch: async (resource, options) => {
            fetched.push(new Request(resource, options));

            return new Response('{}');
        },
    };
    const context = vm.createContext({ window, URL, URLSearchParams, MessageEvent, WeakMap, WeakSet, Map, JSON, Object, Array, String, Request, Headers, FormData, setTimeout, Promise });

    vm.runInContext(`(${script.trim().replace(/;$/, '')})(window, ${JSON.stringify(tenant)}, ${JSON.stringify(base)}, "app-key", "tenant@", null)`, context);

    const open = () => {
        const socket = new window.WebSocket('ws://localhost:8080/app/app-key');
        socket.got = [];
        socket.addEventListener('message', (event) => socket.got.push(JSON.parse(event.data)));

        return socket;
    };

    return { window, open, fetched, visit: (url) => (window.location = new URL(url)) };
}

const subscribe = (socket, channel) => socket.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel } }));
const unsubscribe = (socket, channel) => socket.send(JSON.stringify({ event: 'pusher:unsubscribe', data: { channel } }));
const sentOf = (socket) => socket.sent.map((m) => `${m.event} ${m.data.channel}`);
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

const cases = {
    // R7-14: two connections of the app's key on one page (a widget with its
    // own client, a reconnection overlapping the old socket).
    'a second socket keeps receiving a channel the first one left': async () => {
        const { open } = page('http://localhost/acme/dashboard', 'acme');
        const a = open(), b = open();
        subscribe(a, 'orders.1');
        subscribe(b, 'orders.1');
        unsubscribe(a, 'orders.1');
        b.server({ event: 'OrderShipped', channel: 'tenant@acme.orders.1', data: '{}' });
        assert.deepEqual(b.got.map((m) => m.channel), ['orders.1']);
        assert.deepEqual(sentOf(a), ['pusher:subscribe tenant@acme.orders.1', 'pusher:unsubscribe tenant@acme.orders.1']);
    },

    // R7-14b.
    'a socket leaving a channel another socket has under another name leaves it on the server': async () => {
        const { open } = page('http://localhost/acme/dashboard', 'acme');
        const a = open(), b = open();
        subscribe(a, 'orders.1');
        subscribe(b, 'tenant@acme.orders.1');
        unsubscribe(a, 'orders.1');
        assert.deepEqual(sentOf(a), ['pusher:subscribe tenant@acme.orders.1', 'pusher:unsubscribe tenant@acme.orders.1']);
    },

    // R7-15: Pusher answers a second subscription to a channel with an error.
    'the same channel under two names is subscribed once on the socket, and left once': async () => {
        const { open } = page('http://localhost/acme/dashboard', 'acme');
        const a = open();
        subscribe(a, 'private-orders.1');
        subscribe(a, 'private-tenant@acme.orders.1');
        unsubscribe(a, 'private-orders.1');
        unsubscribe(a, 'private-tenant@acme.orders.1');
        assert.deepEqual(sentOf(a), ['pusher:subscribe private-tenant@acme.orders.1', 'pusher:unsubscribe private-tenant@acme.orders.1']);
    },

    'the second name of a channel already subscribed to is told it is subscribed': async () => {
        const { open } = page('http://localhost/acme/dashboard', 'acme');
        const a = open();
        subscribe(a, 'presence-room.1');
        a.server({ event: 'pusher_internal:subscription_succeeded', channel: 'presence-tenant@acme.room.1', data: '{"presence":{"count":1}}' });
        subscribe(a, 'presence-tenant@acme.room.1');
        await tick();
        assert.deepEqual(a.got.map((m) => `${m.event} ${m.channel} ${m.data}`), [
            'pusher_internal:subscription_succeeded presence-room.1 {"presence":{"count":1}}',
            'pusher_internal:subscription_succeeded presence-tenant@acme.room.1 {"presence":{"count":1}}',
        ]);
    },

    'the same channel under two names: events reach both names, leaving one keeps the other': async () => {
        const { open } = page('http://localhost/acme/dashboard', 'acme');
        const a = open();
        subscribe(a, 'orders.1');
        subscribe(a, 'tenant@acme.orders.1');
        a.server({ event: 'E', channel: 'tenant@acme.orders.1', data: '{}' });
        unsubscribe(a, 'orders.1');
        a.server({ event: 'E2', channel: 'tenant@acme.orders.1', data: '{}' });
        assert.deepEqual(a.got.map((m) => `${m.event} ${m.channel}`), ['E orders.1', 'E tenant@acme.orders.1', 'E2 tenant@acme.orders.1']);
        assert.equal(a.sent.filter((m) => m.event === 'pusher:unsubscribe').length, 0);
    },

    // R7-16: a page of another tenant reached without reloading (the script
    // runs again and changes the tenant): the channels the layout of the
    // first tenant subscribed to are not those of the page.
    'after a visit to another tenant, the events of the first one keep their full name': async () => {
        const p = page('http://localhost/acme/dashboard', 'acme');
        const a = p.open();
        subscribe(a, 'private-App.Models.User.1');
        p.visit('http://localhost/globex/dashboard');
        p.window.WebSocket.easyMultitenancy.tenant = 'globex';
        a.server({ event: 'Notification', channel: 'private-tenant@acme.App.Models.User.1', data: '{}' });
        assert.deepEqual(a.got.map((m) => m.channel), ['private-tenant@acme.App.Models.User.1']);
        // Left under the name it was subscribed with.
        unsubscribe(a, 'private-App.Models.User.1');
        assert.deepEqual(sentOf(a).pop(), 'pusher:unsubscribe private-tenant@acme.App.Models.User.1');
    },

    'after a visit to a central page, the events of the tenant keep their full name, and get the name back in it': async () => {
        const p = page('http://localhost/acme/dashboard', 'acme');
        const a = p.open();
        subscribe(a, 'orders.1');
        p.visit('http://localhost/pricing');
        a.server({ event: 'E', channel: 'tenant@acme.orders.1', data: '{}' });
        p.visit('http://localhost/acme/orders');
        a.server({ event: 'E2', channel: 'tenant@acme.orders.1', data: '{}' });
        assert.deepEqual(a.got.map((m) => `${m.event} ${m.channel}`), ['E tenant@acme.orders.1', 'E2 orders.1']);
    },

    'app in a folder: channels get the tenant, the pages of the folder outside tenants do not': async () => {
        const p = page('http://localhost/shop/acme/dashboard', 'acme', '/shop');
        const a = p.open();
        subscribe(a, 'orders.1');
        p.visit('http://localhost/shop');
        subscribe(a, 'news');
        assert.deepEqual(a.sent.map((m) => m.data.channel), ['tenant@acme.orders.1', 'news']);
    },

    // R7-17.
    'app in a folder named as the tenant: the central page of the folder is not taken for the tenant': async () => {
        const p = page('http://localhost/shop/shop/dashboard', 'shop', '/shop');
        const a = p.open();
        subscribe(a, 'orders.1');
        p.visit('http://localhost/shop');
        subscribe(a, 'news');
        p.visit('http://localhost/shop/');
        subscribe(a, 'alerts');
        assert.deepEqual(a.sent.map((m) => m.data.channel), ['tenant@shop.orders.1', 'news', 'alerts']);
    },

    // Neon V3: a Request with a FormData body.
    'an authorization posted as a Request with a FormData body keeps its body, with the channel of the tenant': async () => {
        const p = page('http://localhost/acme/dashboard', 'acme');
        const body = new FormData();
        body.append('socket_id', '1.2');
        body.append('channel_name', 'private-orders.1');

        await p.window.fetch(new Request('http://localhost/broadcasting/auth', { method: 'POST', body }));

        const sent = p.fetched[0];
        const form = await sent.formData();
        assert.equal(sent.url, 'http://localhost/acme/broadcasting/auth');
        assert.deepEqual([...form.entries()], [['socket_id', '1.2'], ['channel_name', 'private-tenant@acme.orders.1']]);
    },

    'an authorization posted as a Request with a form body gets the channel of the tenant': async () => {
        const p = page('http://localhost/acme/dashboard', 'acme');

        await p.window.fetch(new Request('http://localhost/broadcasting/auth', { method: 'POST', body: new URLSearchParams({ socket_id: '1.2', channel_name: 'private-orders.1' }) }));

        assert.equal(await p.fetched[0].text(), 'socket_id=1.2&channel_name=private-tenant%40acme.orders.1');
    },

    'a text body without a channel is sent as it is': async () => {
        const p = page('http://localhost/acme/dashboard', 'acme');

        await p.window.fetch('http://localhost/broadcasting/auth', { method: 'POST', body: 'plain text, not a form' });

        assert.equal(await p.fetched[0].text(), 'plain text, not a form');
    },
};

const results = {};

for (const [name, run] of Object.entries(cases)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e.message).split('\n').slice(0, 12).join('\n');
    }
}

process.stdout.write(JSON.stringify(results));
