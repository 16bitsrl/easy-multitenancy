// Added by 16bit/easy-multitenancy to tenant pages of apps broadcasting with
// Pusher or Reverb. Each tenant broadcasts on its own channels ("orders.1" is
// "tenant@acme.orders.1"), while Echo uses the names of the app without
// tenants. On the WebSocket connections of the app's key only (not Vite's,
// not other sites'): the channels the page subscribes to get the tenant, and
// the messages received on them come back under the name the page used,
// while the page shown is in that tenant. A name already with the tenant of
// the page (Tenant::channel()) is kept as it is, both ways; a channel the
// page listens to under two names is subscribed to once. The channel
// authorizations (/broadcasting/auth, or the app's own endpoint in tenants
// such as /api/broadcasting/auth, on this site) go to the tenant, for the
// channel with the tenant. Runs once per window; a page of another tenant
// running it again only changes the tenant, and nothing is renamed on a page
// outside the tenant (a visit without reload).
(function (w, tenant, base, key, prefix, paths) {
    var NativeWebSocket = w.WebSocket;

    if (typeof NativeWebSocket !== 'function') {
        return;
    }

    if (NativeWebSocket.easyMultitenancy) {
        NativeWebSocket.easyMultitenancy.tenant = tenant;

        return;
    }

    var state = { tenant: tenant };
    // Pusher's cache channels keep their type before the tenant.
    var types = ['private-encrypted-cache-', 'private-cache-', 'presence-cache-', 'cache-', 'private-encrypted-', 'private-', 'presence-'];
    // Where Echo posts authorizations, without the tenant: Echo's defaults and
    // the app's endpoints in tenants ("/api/broadcasting/auth").
    var authPaths = paths || ['/broadcasting/auth', '/broadcasting/user-auth'];
    // The messages made up for the page, already under its names.
    var replays = new WeakSet();

    // The tenant of the page shown: none on a page outside it, reached
    // without reloading (Livewire's wire:navigate), nor on a page of another
    // app of the site.
    var currentTenant = function () {
        var path = w.location.pathname;

        if (base !== '') {
            if (path === base) {
                path = '/';
            } else if (path.indexOf(base + '/') === 0) {
                path = path.slice(base.length);
            } else {
                return null;
            }
        }

        return path.split('/')[1] === state.tenant ? state.tenant : null;
    };

    var split = function (channel) {
        for (var i = 0; i < types.length; i++) {
            if (channel.indexOf(types[i]) === 0) {
                return [types[i], channel.slice(types[i].length)];
            }
        }

        return ['', channel];
    };

    var withTenant = function (channel) {
        var current = currentTenant();

        if (current === null) {
            return channel;
        }

        var parts = split(channel);
        var start = prefix + current + '.';

        return parts[1].indexOf(start) === 0 ? channel : parts[0] + start + parts[1];
    };

    // Whether a channel sent to the server is one of the tenant of the page
    // shown, or not one of a tenant at all.
    var ofPage = function (sent) {
        var name = split(sent)[1];
        var current = currentTenant();

        return name.indexOf(prefix) !== 0 || (current !== null && name.indexOf(prefix + current + '.') === 0);
    };

    var isAppSocket = function (url) {
        try {
            var parsed = new URL(String(url), w.location.href);
            var path = '/app/' + key;

            return /^wss?:$/.test(parsed.protocol) && parsed.pathname.slice(-path.length) === path;
        } catch (e) {
            return false;
        }
    };

    // Each socket keeps its own channels: by the name sent, the names the
    // page knows them by; by the name of the page, the name sent; by the
    // name sent, the message telling the subscription succeeded.
    var newChannels = function () {
        return { names: new Map(), sentAs: new Map(), succeeded: new Map() };
    };

    // The name to send, or null when the socket is already subscribed to
    // the channel under another name: the server would refuse it.
    var subscribe = function (socket, channels, channel) {
        var sent = withTenant(channel);
        var names = channels.names.get(sent) || [];
        var others = names.filter(function (name) {
            return name !== channel;
        });

        if (names.indexOf(channel) === -1) {
            names.push(channel);
        }

        channels.names.set(sent, names);
        channels.sentAs.set(channel, sent);

        if (others.length === 0) {
            return sent;
        }

        // Already subscribed: told so under this name too.
        if (channels.succeeded.has(sent)) {
            var message = JSON.parse(channels.succeeded.get(sent));
            message.channel = channel;

            Promise.resolve().then(function () {
                var event = new MessageEvent('message', { data: JSON.stringify(message) });
                replays.add(event);
                socket.dispatchEvent(event);
            });
        }

        return null;
    };

    // Under the name it was subscribed with, also once the page is in
    // another tenant. Null while the page still listens to the channel under
    // another name: the server would stop sending its events to both.
    var unsubscribe = function (channels, channel) {
        var sent = channels.sentAs.has(channel) ? channels.sentAs.get(channel) : withTenant(channel);
        var names = (channels.names.get(sent) || []).filter(function (name) {
            return name !== channel;
        });

        channels.sentAs.delete(channel);

        if (names.length > 0) {
            channels.names.set(sent, names);

            return null;
        }

        channels.names.delete(sent);
        channels.succeeded.delete(sent);

        return sent;
    };

    var outgoing = function (socket, channels, data) {
        if (typeof data !== 'string') {
            return data;
        }

        try {
            var message = JSON.parse(data);

            if (!message || typeof message !== 'object') {
                return data;
            }

            if (message.event === 'pusher:subscribe' && message.data && typeof message.data.channel === 'string') {
                message.data.channel = subscribe(socket, channels, message.data.channel);
            } else if (message.event === 'pusher:unsubscribe' && message.data && typeof message.data.channel === 'string') {
                message.data.channel = unsubscribe(channels, message.data.channel);
            } else if (typeof message.channel === 'string') {
                // A client event (whisper).
                message.channel = channels.sentAs.has(message.channel) ? channels.sentAs.get(message.channel) : withTenant(message.channel);
            } else {
                return data;
            }

            return message.data && message.data.channel === null ? null : JSON.stringify(message);
        } catch (e) {
            return data;
        }
    };

    // The message for the page, once for each name it subscribed with, while
    // the page shown is in the tenant of the channel; under the name sent
    // otherwise, which no channel of the page has.
    var incoming = function (channels, event) {
        try {
            var message = !replays.has(event) && typeof event.data === 'string' ? JSON.parse(event.data) : null;
            var names = message && typeof message.channel === 'string' ? channels.names.get(message.channel) : undefined;

            if (!names) {
                return [event];
            }

            if (message.event === 'pusher_internal:subscription_succeeded') {
                channels.succeeded.set(message.channel, event.data);
            }

            if (!ofPage(message.channel) || (names.length === 1 && names[0] === message.channel)) {
                return [event];
            }

            return names.map(function (name) {
                message.channel = name;

                return new MessageEvent('message', { data: JSON.stringify(message), origin: event.origin, lastEventId: event.lastEventId });
            });
        } catch (e) {
            return [event];
        }
    };

    // By listener, the one the socket calls: the same for every socket, so
    // the channels are those of the socket it is called on.
    var wrappedListeners = new WeakMap();

    var wrapListener = function (listener) {
        if (!wrappedListeners.has(listener)) {
            wrappedListeners.set(listener, function (event) {
                var socket = this && this.__emChannels ? this : event.currentTarget || event.target;
                var events = socket && socket.__emChannels ? incoming(socket.__emChannels, event) : [event];
                var result;

                for (var i = 0; i < events.length; i++) {
                    result = typeof listener === 'function' ? listener.call(this, events[i]) : listener.handleEvent(events[i]);
                }

                return result;
            });
        }

        return wrappedListeners.get(listener);
    };

    class TenantWebSocket extends NativeWebSocket {
        constructor(url, protocols) {
            if (protocols === undefined) {
                super(url);
            } else {
                super(url, protocols);
            }

            Object.defineProperty(this, '__emChannels', { value: isAppSocket(url) ? newChannels() : null });
        }

        send(data) {
            var message = this.__emChannels ? outgoing(this, this.__emChannels, data) : data;

            if (message !== null) {
                return super.send(message);
            }
        }

        addEventListener(type, listener, options) {
            return super.addEventListener(type, this.__emChannels && type === 'message' && listener ? wrapListener(listener) : listener, options);
        }

        removeEventListener(type, listener, options) {
            return super.removeEventListener(type, this.__emChannels && type === 'message' && listener && wrappedListeners.has(listener) ? wrappedListeners.get(listener) : listener, options);
        }

        get onmessage() {
            return this.__emChannels ? this.__emOnmessage || null : super.onmessage;
        }

        set onmessage(handler) {
            if (!this.__emChannels) {
                super.onmessage = handler;

                return;
            }

            Object.defineProperty(this, '__emOnmessage', { value: handler, configurable: true, writable: true });
            super.onmessage = typeof handler === 'function' ? wrapListener(handler) : handler;
        }
    }

    TenantWebSocket.easyMultitenancy = state;
    w.WebSocket = TenantWebSocket;

    // The authorization of a channel, as pusher-js asks for it (a form posted
    // to /broadcasting/auth) or a custom authorizer does (JSON): to the
    // tenant, for the channel with the tenant. In an app served from a
    // folder, Echo's default endpoint (at the root of the site) too.
    var authUrl = function (url) {
        try {
            var current = currentTenant();
            var parsed = new URL(String(url), w.location.href);
            var path = parsed.pathname;

            if (current === null || parsed.origin !== w.location.origin) {
                return null;
            }

            if (base === '' || path.indexOf(base + '/') === 0) {
                path = path.slice(base.length);

                // An authEndpoint already pointing at the tenant of the page.
                if (path.indexOf('/' + current + '/') === 0 && authPaths.indexOf(path.slice(current.length + 1)) !== -1) {
                    return parsed.href;
                }
            }

            if (authPaths.indexOf(path) === -1) {
                return null;
            }

            parsed.pathname = base + '/' + current + path;

            return parsed.href;
        } catch (e) {
            return null;
        }
    };

    var authBody = function (body) {
        // A custom authorizer posting JSON (axios).
        if (typeof body === 'string' && /^\s*\{/.test(body)) {
            try {
                var json = JSON.parse(body);

                if (json && typeof json.channel_name === 'string') {
                    json.channel_name = withTenant(json.channel_name);

                    return JSON.stringify(json);
                }
            } catch (e) {
                // Not JSON after all: sent as it is.
            }

            return body;
        }

        if (typeof body === 'string' || (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams)) {
            var params = new URLSearchParams(body);

            // Any other text is sent as it is.
            if (!params.has('channel_name')) {
                return body;
            }

            params.set('channel_name', withTenant(params.get('channel_name')));

            return typeof body === 'string' ? params.toString() : params;
        }

        if (typeof FormData !== 'undefined' && body instanceof FormData && typeof body.get('channel_name') === 'string') {
            body.set('channel_name', withTenant(body.get('channel_name')));
        }

        return body;
    };

    var Xhr = w.XMLHttpRequest;

    if (typeof Xhr === 'function') {
        var open = Xhr.prototype.open;
        var send = Xhr.prototype.send;

        Xhr.prototype.open = function (method, url) {
            var tenantUrl = authUrl(url);
            var args = Array.prototype.slice.call(arguments);

            Object.defineProperty(this, '__emAuth', { value: tenantUrl !== null, configurable: true, writable: true });

            if (tenantUrl !== null) {
                args[1] = tenantUrl;
            }

            return open.apply(this, args);
        };

        Xhr.prototype.send = function (body) {
            return send.call(this, this.__emAuth ? authBody(body) : body);
        };
    }

    var fetch = w.fetch;

    if (typeof fetch === 'function') {
        w.fetch = function (resource, options) {
            var isRequest = typeof Request !== 'undefined' && resource instanceof Request;
            var tenantUrl = authUrl(isRequest ? resource.url : resource);

            if (tenantUrl === null) {
                return fetch.call(w, resource, options);
            }

            if (options && options.body !== undefined) {
                options = Object.assign({}, options, { body: authBody(options.body) });
            } else if (isRequest && resource.body) {
                // The body of the Request, read first: a form with files as
                // a form, sent with a boundary of its own.
                var multipart = /^multipart\/form-data/i.test(resource.headers.get('content-type') || '');

                return (multipart ? resource.clone().formData() : resource.clone().text()).then(function (body) {
                    var init = { body: authBody(body) };

                    if (multipart && typeof Headers !== 'undefined') {
                        init.headers = new Headers(resource.headers);
                        init.headers.delete('content-type');
                    }

                    return fetch.call(w, new Request(tenantUrl, resource), Object.assign({}, options, init));
                });
            }

            return fetch.call(w, isRequest ? new Request(tenantUrl, resource) : tenantUrl, options);
        };
    }
})
