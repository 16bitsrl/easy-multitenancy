// Runs the scripts of a page in a window at the given URL (a VM context with
// the fetch API of Node), then calls fetch() with each input. Writes the URL
// each call reached, as JSON.
import vm from 'node:vm';

let input = '';
for await (const chunk of process.stdin) {
    input += chunk;
}

const { scripts, href, calls } = JSON.parse(input);
const reached = [];

const window = {
    location: new URL(href),
    fetch(resource) {
        reached.push(resource instanceof Request ? resource.url : String(resource));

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
    const resource = typeof call === 'string' ? call : new Request(new URL(call.request, href), { method: 'POST', body: '{}' });
    await context.window.fetch(resource, {});
    results[key] = reached[0];
}

results.wrappers = String(context.window.fetch).length;

process.stdout.write(JSON.stringify(results));
