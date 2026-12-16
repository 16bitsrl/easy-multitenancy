// Added by 16bit/easy-multitenancy to tenant pages. The scripts of a page are
// written for the app at the root of the site: they call fixed paths
// ("/api/users", "/login", "/passkeys/login") and their router reads the
// path of the page from the root. While the page shown is in its tenant:
//
// - fetch() and XMLHttpRequest send the paths of this site without the tenant
//   to the tenant, with any method, when a route of the tenant starts like
//   them, but for the files of public/ ("/build/", "/storage/") and the
//   central routes of the app, which stay where they are;
// - a router reading the <base> of the document to know where the app starts
//   (vue-router's createWebHistory(), Angular) gets the tenant, from a <base>
//   that is not in the document, when the page has none or one at the root
//   of the app (an href of "/"): the links, anchors ("#top") and relative
//   URLs of the page resolve as they do without the package.
//
// With "all" false, only the paths of "always" go to the tenant (passkeys).
// Runs once per window; a page of another tenant running it again only
// changes the tenant and the paths.
(function (w, tenant, base, paths) {
    var installed = w.__easyMultitenancyPaths;

    if (installed) {
        installed.tenant = tenant;
        installed.paths = paths;

        return;
    }

    var state = { tenant: tenant, paths: paths };

    Object.defineProperty(w, '__easyMultitenancyPaths', { value: state, configurable: true });

    // The tenant of the page shown: none on a page outside it, reached
    // without reloading (Livewire's wire:navigate, an Inertia visit), nor on
    // a page of another app of the site.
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

    var startsWithAny = function (path, starts) {
        for (var i = 0; i < starts.length; i++) {
            if (path.indexOf(starts[i]) === 0) {
                return true;
            }
        }

        return false;
    };

    // The URL in the tenant, or null to leave it as it is.
    var tenantUrl = function (url) {
        try {
            var current = currentTenant();
            var parsed = new URL(String(url), w.location.href);
            var path = parsed.pathname;
            var rules = state.paths;

            if (current === null || parsed.origin !== w.location.origin) {
                return null;
            }

            if (base !== '') {
                if (path !== base && path.indexOf(base + '/') !== 0) {
                    return null;
                }

                path = path.slice(base.length) || '/';
            }

            // Exactly those paths, even in a tenant named like their first
            // segment (a tenant "user" and "/user/passkeys").
            if (rules.always.indexOf(path) === -1) {
                if (!rules.all || path === '/' + current || path.indexOf('/' + current + '/') === 0) {
                    return null;
                }

                // A path no route of the tenant starts with (another tenant,
                // another app of the site) stays where it is.
                if (rules.segments !== null && rules.segments.indexOf(path.split('/')[1]) === -1) {
                    return null;
                }

                if (rules.exact.indexOf(path) !== -1 || startsWithAny(path, rules.prefixes)) {
                    return null;
                }
            }

            parsed.pathname = base + '/' + current + (path === '/' ? '' : path);

            return parsed.href;
        } catch (e) {
            // Leave anything it cannot read as it is.
            return null;
        }
    };

    // A Request at another URL. Its body is read first: given as it is, a
    // stream, browsers would send a streaming upload, which Chromium refuses
    // over HTTP/1.1 and Firefox does not support.
    var copyRequest = function (request, url) {
        var init = {
            method: request.method,
            headers: request.headers,
            mode: request.mode === 'navigate' ? 'same-origin' : request.mode,
            credentials: request.credentials,
            cache: request.cache,
            redirect: request.redirect,
            referrer: request.referrer,
            referrerPolicy: request.referrerPolicy,
            integrity: request.integrity,
            keepalive: request.keepalive,
            signal: request.signal
        };

        if (request.method === 'GET' || request.method === 'HEAD' || request.body === null) {
            return Promise.resolve(new Request(url, init));
        }

        return request.clone().blob().then(function (body) {
            init.body = body;

            return new Request(url, init);
        });
    };

    var fetch = w.fetch;

    if (typeof fetch === 'function') {
        w.fetch = function (resource, options) {
            var isRequest = typeof Request !== 'undefined' && resource instanceof Request;
            var url = tenantUrl(isRequest ? resource.url : resource);

            if (url === null) {
                return fetch.call(w, resource, options);
            }

            if (!isRequest) {
                return fetch.call(w, url, options);
            }

            var original = resource;

            return Promise.resolve().then(function () {
                return copyRequest(original, url);
            }).then(function (copy) {
                return fetch.call(w, copy, options);
            }, function () {
                // A request that cannot be copied goes as it is.
                return fetch.call(w, original, options);
            });
        };
    }

    var Xhr = w.XMLHttpRequest;

    if (typeof Xhr === 'function' && Xhr.prototype && typeof Xhr.prototype.open === 'function') {
        var open = Xhr.prototype.open;

        Xhr.prototype.open = function (method, url) {
            var args = Array.prototype.slice.call(arguments);
            var tenantOpenUrl = tenantUrl(url);

            if (tenantOpenUrl !== null) {
                args[1] = tenantOpenUrl;
            }

            return open.apply(this, args);
        };
    }

    var doc = w.document;

    if (doc && typeof doc.querySelector === 'function' && typeof doc.createElement === 'function') {
        var querySelector = doc.querySelector;
        var fakeBase = null;

        // A base element at the root of the app (an href of "/", which
        // Angular needs) says where the app starts, as no base element does.
        var atAppRoot = function (element) {
            try {
                var href = new URL(String(element.getAttribute('href')), w.location.href);

                return href.origin === w.location.origin && href.pathname === base + '/';
            } catch (e) {
                return false;
            }
        };

        doc.querySelector = function (selector) {
            var found = querySelector.apply(this, arguments);

            if (typeof selector !== 'string' || !/^\s*base\s*$/i.test(selector) || !state.paths.all || (found !== null && !atAppRoot(found))) {
                return found;
            }

            var current = currentTenant();

            if (current === null) {
                return found;
            }

            // Not added to the document: it changes nothing else.
            fakeBase = fakeBase || doc.createElement('base');
            fakeBase.setAttribute('href', base + '/' + current + '/');

            return fakeBase;
        };
    }
})
