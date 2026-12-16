// Runs the scripts of a page in a window at the given URL (a VM context with
// the fetch API of Node, an XMLHttpRequest and a document recording what they
// are given), then makes each call. Writes the URL each call reached, or the
// href of the <base> a router reads, as JSON.
import vm from 'node:vm';

let input = '';
for await (const chunk of process.stdin) {
    input += chunk;
}

const { scripts, href, calls, baseInPage = null } = JSON.parse(input);
const reached = [];

class XMLHttpRequest {
    open(method, url) {
        reached.push(String(url));
    }
}

const element = (tag, attributes = {}) => ({
    tagName: tag.toUpperCase(),
    attributes: { ...attributes },
    getAttribute(name) {
        return this.attributes[name] ?? null;
    },
    setAttribute(name, value) {
        this.attributes[name] = String(value);
    },
});

const inPage = { base: baseInPage === null ? null : element('base', { href: baseInPage }), div: element('div') };
const added = [];

const document = {
    querySelector(selector) {
        return inPage[selector.trim().toLowerCase()] ?? null;
    },
    createElement(tag) {
        return element(tag);
    },
    appendChild(node) {
        added.push(node);
    },
};

const window = {
    location: new URL(href),
    document,
    XMLHttpRequest,
    fetch(resource) {
        reached.push(resource instanceof Request ? resource.method + ' ' + resource.url : String(resource));

        return Promise.resolve(new Response('{}'));
    },
};
window.window = window;

const context = vm.createContext({ window, URL, Request, Response, console });

for (const script of scripts) {
    vm.runInContext(script, context);
}

const results = {};

for (const [key, call] of Object.entries(calls)) {
    reached.length = 0;

    if (call.location) {
        window.location = new URL(call.location, href);
        continue;
    }

    if (call.base) {
        const found = context.window.document.querySelector(call.base);
        results[key] = found === null ? null : found.getAttribute('href');
        continue;
    }

    if (call.xhr) {
        new context.window.XMLHttpRequest().open(call.method || 'GET', call.xhr, true);
    } else if (call.request) {
        await context.window.fetch(new Request(new URL(call.request, window.location.href), { method: call.method || 'POST', body: '{}' }), {});
    } else {
        await context.window.fetch(call.url instanceof Object ? call.url : call.url, {});
    }

    results[key] = reached[0] ?? null;
}

results.elements_added = added.length;

process.stdout.write(JSON.stringify(results));
