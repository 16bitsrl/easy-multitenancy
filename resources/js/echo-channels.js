// Added by 16bit/easy-multitenancy to tenant pages of apps broadcasting with
// Pusher or Reverb. Each tenant broadcasts on its own channels ("orders.1" is
// "tenant@acme.orders.1"), while Echo uses the names of the app without
// tenants. On the WebSocket connections of the app's key only (not Vite's,
// not other sites'): the channels the page subscribes to, unsubscribes from or
// whispers on get the tenant, and the messages received on them lose it. The
// channel authorizations (/broadcasting/auth, or the app's own endpoint in
// tenants such as /api/broadcasting/auth, on this site) go to the tenant,
// for the channel with the tenant. Names already with the tenant of the page
// are left as they are. Runs once per window; a page of another tenant
// running it again only changes the tenant.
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
    var types = ['private-encrypted-', 'private-', 'presence-'];
    // Where Echo posts authorizations, without the tenant: Echo's defaults and
    // the app's endpoints in tenants ("/api/broadcasting/auth").
    var authPaths = paths || ['/broadcasting/auth', '/broadcasting/user-auth'];

    var split = function (channel) {
        for (var i = 0; i < types.length; i++) {
            if (channel.indexOf(types[i]) === 0) {
                return [types[i], channel.slice(types[i].length)];
            }
        }

        return ['', channel];
    };

    var tenantPrefix = function () {
        return prefix + state.tenant + '.';
    };

    var withTenant = function (channel) {
        var parts = split(channel);

        return parts[1].indexOf(tenantPrefix()) === 0 ? channel : parts[0] + tenantPrefix() + parts[1];
    };

    var withoutTenant = function (channel) {
        var parts = split(channel);

        return parts[1].indexOf(tenantPrefix()) === 0 ? parts[0] + parts[1].slice(tenantPrefix().length) : channel;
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

    var outgoing = function (data) {
        if (typeof data !== 'string') {
            return data;
        }

        try {
            var message = JSON.parse(data);

            if (!message || typeof message !== 'object') {
                return data;
            }

            if ((message.event === 'pusher:subscribe' || message.event === 'pusher:unsubscribe') && message.data && typeof message.data.channel === 'string') {
                message.data.channel = withTenant(message.data.channel);
            } else if (typeof message.channel === 'string') {
                message.channel = withTenant(message.channel);
            } else {
                return data;
            }

            return JSON.stringify(message);
        } catch (e) {
            return data;
        }
    };

    var incoming = function (event) {
        try {
            var message = typeof event.data === 'string' ? JSON.parse(event.data) : null;

            if (!message || typeof message.channel !== 'string' || withoutTenant(message.channel) === message.channel) {
                return event;
            }

            message.channel = withoutTenant(message.channel);

            return new MessageEvent('message', { data: JSON.stringify(message), origin: event.origin, lastEventId: event.lastEventId });
        } catch (e) {
            return event;
        }
    };

    var wrappedListeners = new WeakMap();

    var wrapListener = function (listener) {
        if (!wrappedListeners.has(listener)) {
            wrappedListeners.set(listener, function (event) {
                var renamed = incoming(event);

                return typeof listener === 'function' ? listener.call(this, renamed) : listener.handleEvent(renamed);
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
            return super.send(this.__emApp ? outgoing(data) : data);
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
            super.onmessage = typeof handler === 'function' ? function (event) { return handler.call(this, incoming(event)); } : handler;
        }
    }

    TenantWebSocket.easyMultitenancy = state;
    w.WebSocket = TenantWebSocket;

    // The authorization of a channel, as pusher-js asks for it (a form posted
    // to /broadcasting/auth) or a custom authorizer does (JSON): to the
    // tenant, for the channel with the tenant.
    var authUrl = function (url) {
        try {
            var parsed = new URL(String(url), w.location.href);
            var path = parsed.pathname;

            if (parsed.origin !== w.location.origin || path.indexOf(base) !== 0) {
                return null;
            }

            path = path.slice(base.length);

            // An authEndpoint already pointing at the tenant of the page.
            if (path.indexOf('/' + state.tenant + '/') === 0 && authPaths.indexOf(path.slice(state.tenant.length + 1)) !== -1) {
                return parsed.href;
            }

            if (authPaths.indexOf(path) === -1) {
                return null;
            }

            parsed.pathname = base + '/' + state.tenant + path;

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

            if (tenantUrl === null || isRequest) {
                // A Request (rare for authorizations) keeps its body.
                return fetch.call(w, tenantUrl === null ? resource : new Request(tenantUrl, resource), options);
            }

            if (options && options.body !== undefined) {
                options = Object.assign({}, options, { body: authBody(options.body) });
            }

            return fetch.call(w, tenantUrl, options);
        };
    }
})
