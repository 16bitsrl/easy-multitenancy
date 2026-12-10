// Added by 16bit/easy-multitenancy to tenant pages of apps with laravel/passkeys.
// The @laravel/passkeys client fetches fixed paths ("/passkeys/login/options"):
// send exactly those, on this site, to the tenant of the page. Runs once per
// window; a page of another tenant running it again only changes the tenant.
(function (w, tenant, base) {
    var paths = ['/passkeys/login/options', '/passkeys/login', '/passkeys/confirm/options', '/passkeys/confirm', '/user/passkeys/options', '/user/passkeys'];
    var fetch = w.fetch;

    if (typeof fetch !== 'function') {
        return;
    }

    if (fetch.easyMultitenancy) {
        fetch.easyMultitenancy.tenant = tenant;

        return;
    }

    var state = { tenant: tenant };

    var tenantFetch = function (resource, options) {
        try {
            var isRequest = typeof Request !== 'undefined' && resource instanceof Request;
            var url = new URL(isRequest ? resource.url : String(resource), w.location.href);
            var path = url.pathname;

            if (url.origin === w.location.origin && path.indexOf(base) === 0 && paths.indexOf(path.slice(base.length)) !== -1) {
                url.pathname = base + '/' + state.tenant + path.slice(base.length);
                resource = isRequest ? new Request(url.href, resource) : url.href;
            }
        } catch (e) {
            // Leave anything it cannot read as it is.
        }

        return fetch.call(w, resource, options);
    };

    tenantFetch.easyMultitenancy = state;
    w.fetch = tenantFetch;
})
