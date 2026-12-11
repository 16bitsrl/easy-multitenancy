// Added by 16bit/easy-multitenancy to tenant pages of apps broadcasting with
// Pusher or Reverb. Each tenant broadcasts on its own channels ("orders.1" is
// "tenant@acme.orders.1"), while Echo uses the names of the app without
// tenants. On the WebSocket connections of the app's key only (not Vite's,
// not other sites'): the channels the page subscribes to get the tenant, and
// the messages received on them come back under the name the page used. A
// name already with the tenant of the page (Tenant::channel()) is kept as it
// is, both ways. The channel authorizations (/broadcasting/auth, or the app's
// own endpoint in tenants such as /api/broadcasting/auth, on this site) go to
// the tenant, for the channel with the tenant. Runs once per window; a page
// of another tenant running it again only changes the tenant, and nothing is
// renamed on a page outside the tenant (a visit without reload).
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
    // The channels subscribed to on the socket: by the name sent, the names
    // the page knows them by; by the name of the page, the name sent.
    var subscribed = new Map();
    var sentAs = new Map();

    // The tenant of the page shown: none on a page outside it, reached
    // without reloading (Livewire's wire:navigate).
    var currentTenant = function () {
        var path = w.location.pathname;

        if (base !== '' && path.indexOf(base + '/') === 0) {
            path = path.slice(base.length);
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

    var isAppSocket = function (url) {
        try {
            var parsed = new URL(String(url), w.location.href);
            var path = '/app/' + key;

            return /^wss?:$/.test(parsed.protocol) && parsed.pathname.slice(-path.length) === path;
        } catch (e) {
            return false;
        }
    };

    var subscribe = function (channel) {
        var sent = withTenant(channel);
        var names = subscribed.get(sent) || [];

        if (names.indexOf(channel) === -1) {
            names.push(channel);
        }

        subscribed.set(sent, names);
        sentAs.set(channel, sent);

        return sent;
    };

    // Under the name it was subscribed with, also once the page is in
    // another tenant. Null while the page still listens to the channel under
    // another name: the server would stop sending its events to both.
    var unsubscribe = function (channel) {
        var sent = sentAs.has(channel) ? sentAs.get(channel) : withTenant(channel);
        var names = (subscribed.get(sent) || []).filter(function (name) {
            return name !== channel;
        });

        sentAs.delete(channel);

        if (names.length > 0) {
            subscribed.set(sent, names);

            return null;
        }

        subscribed.delete(sent);

        return sent;
    };

    var outgoing = function (data) {
        if (typeof data !== 'string') {
            return data;
        }

        try {
            var message = JSON.parse(data);

            if (!message || typeof message !== 'object') {
                return data;
            }

            if (message.event === 'pusher:subscribe' && message.data && typeof message.data.channel === 'string') {
                message.data.channel = subscribe(message.data.channel);
            } else if (message.event === 'pusher:unsubscribe' && message.data && typeof message.data.channel === 'string') {
                message.data.channel = unsubscribe(message.data.channel);

                if (message.data.channel === null) {
                    return null;
                }
            } else if (typeof message.channel === 'string') {
                // A client event (whisper).
                message.channel = sentAs.has(message.channel) ? sentAs.get(message.channel) : withTenant(message.channel);
            } else {
                return data;
            }

            return JSON.stringify(message);
        } catch (e) {
            return data;
        }
    };

    // The message for the page, once for each name it subscribed with.
    var incoming = function (event) {
        try {
            var message = typeof event.data === 'string' ? JSON.parse(event.data) : null;
            var names = message && typeof message.channel === 'string' ? subscribed.get(message.channel) : undefined;

            if (!names || (names.length === 1 && names[0] === message.channel)) {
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

    var wrappedListeners = new WeakMap();

    var wrapListener = function (listener) {
        if (!wrappedListeners.has(listener)) {
            wrappedListeners.set(listener, function (event) {
                var events = incoming(event);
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

            Object.defineProperty(this, '__emApp', { value: isAppSocket(url) });
        }

        send(data) {
            var message = this.__emApp ? outgoing(data) : data;

            if (message !== null) {
                return super.send(message);
            }
        }

        addEventListener(type, listener, options) {
            return super.addEventListener(type, this.__emApp && type === 'message' && listener ? wrapListener(listener) : listener, options);
        }

        removeEventListener(type, listener, options) {
            return super.removeEventListener(type, this.__emApp && type === 'message' && listener && wrappedListeners.has(listener) ? wrappedListeners.get(listener) : listener, options);
        }

        get onmessage() {
            return this.__emApp ? this.__emOnmessage || null : super.onmessage;
        }

        set onmessage(handler) {
            if (!this.__emApp) {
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

            if (params.has('channel_name')) {
                params.set('channel_name', withTenant(params.get('channel_name')));
            }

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
                // The body of the Request, read first.
                return resource.clone().text().then(function (body) {
                    return fetch.call(w, new Request(tenantUrl, resource), Object.assign({}, options, { body: authBody(body) }));
                });
            }

            return fetch.call(w, isRequest ? new Request(tenantUrl, resource) : tenantUrl, options);
        };
    }
})
