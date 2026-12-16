<?php

use Bit16\EasyMultitenancy\Tests\WayfinderTestCase;
use Illuminate\Support\Facades\Vite;

/*
 * A single page app (InvoiceShelf: Vue with vue-router's createWebHistory()
 * and axios) is written for the app at the root of the site: its router reads
 * the path of the page from the root, and it calls fixed paths ("/login",
 * "/api/v1/customers") with any method. Inside a tenant both must go to the
 * tenant of the page, without changing how the links of the page resolve.
 */

const SPA_PAGE = '<!DOCTYPE html><html><head><title>App</title><script type="module" src="/build/app.js"></script></head><body><div id="app"></div></body></html>';

beforeEach(function () {
    $this->createTenant('acme');
    $this->app->usePublicPath($this->tenantPath.'/public');
    mkdir(public_path('build'), 0755, true);
    mkdir(public_path('storage'), 0755, true);
    file_put_contents(public_path('build/app.js'), 'app');
    file_put_contents(public_path('favicon.ico'), 'icon');
    file_put_contents(public_path('index.php'), '<?php // front controller');

    $router = app('router');
    $router->middleware(['web', 'tenant'])->get('{tenant}/admin/{vue?}', fn () => response(SPA_PAGE))->where('vue', '[\/\w\.-]*');
    $router->middleware(['web', 'tenant'])->get('{tenant}/app-login', fn () => response(SPA_PAGE));
    $router->middleware(['web', 'tenant'])->get('{tenant}', fn () => response(SPA_PAGE));
    $router->middleware(['web', 'tenant'])->put('{tenant}/api/items/{item}', fn (string $item) => 'updated:'.$item);
    $router->getRoutes()->refreshNameLookups();
});

function runTenantPaths(array $scripts, string $href, array $calls, ?string $baseInPage = null): array
{
    $input = json_encode(['scripts' => $scripts, 'href' => $href, 'calls' => $calls, 'baseInPage' => $baseInPage]);

    $process = proc_open(['node', __DIR__.'/run-tenant-paths.mjs'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], (string) $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    proc_close($process);

    $result = json_decode((string) $output, true);

    if (! is_array($result)) {
        throw new RuntimeException('Node failed: '.$errors.$output);
    }

    return $result;
}

/**
 * @return array<int, string>
 */
function inlineScriptsOf(string $html): array
{
    preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $matches);

    return array_values(array_filter($matches[1], fn (string $script) => trim($script) !== ''));
}

$node = fn () => ! WayfinderTestCase::nodeIsAvailableForTests();

it('sends the fixed paths the scripts of a tenant page call to its tenant, with any method', function () {
    $scripts = inlineScriptsOf($this->get('/acme/admin/dashboard')->assertOk()->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/admin/dashboard', [
        'api' => ['url' => '/api/v1/customers?page=2'],
        'full_url' => ['url' => 'http://localhost/api/v1/customers'],
        'login_post' => ['request' => '/login', 'method' => 'POST'],
        'xhr_put' => ['xhr' => '/api/items/1', 'method' => 'PUT'],
        'xhr_delete' => ['xhr' => 'http://localhost/api/items/1', 'method' => 'DELETE'],
        'root' => ['url' => '/'],
    ]))->toMatchArray([
        'api' => 'http://localhost/acme/api/v1/customers?page=2',
        'full_url' => 'http://localhost/acme/api/v1/customers',
        'login_post' => 'POST http://localhost/acme/login {}',
        'xhr_put' => 'http://localhost/acme/api/items/1',
        'xhr_delete' => 'http://localhost/acme/api/items/1',
        'root' => 'http://localhost/acme',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

// ky, and any code giving fetch() a Request: its body is sent, not streamed.
it('sends the requests given to fetch() to the tenant with their body', function () {
    $scripts = inlineScriptsOf($this->get('/acme/admin/dashboard')->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/admin/dashboard', [
        'post' => ['request' => '/api/items', 'body' => 'hello'],
        'put' => ['request' => '/api/items/1', 'method' => 'PUT', 'body' => 'a=1&b=2', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']],
        'get' => ['request' => '/api/items?page=2', 'method' => 'GET'],
    ]))->toMatchArray([
        'post' => 'POST http://localhost/acme/api/items hello',
        'put' => 'PUT http://localhost/acme/api/items/1 a=1&b=2',
        'get' => 'GET http://localhost/acme/api/items?page=2',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('leaves paths with the tenant, files of public/, central routes and other sites as they are', function () {
    $scripts = inlineScriptsOf($this->get('/acme/admin/dashboard')->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/admin/dashboard', [
        'with_tenant' => ['url' => '/acme/api/v1/customers'],
        'tenant_root' => ['url' => '/acme'],
        'relative' => ['url' => 'customers'],
        'xhr_with_tenant' => ['xhr' => '/acme/api/items/1'],
        'build' => ['url' => '/build/app.js'],
        'storage' => ['url' => '/storage/tenants/acme/logo.png'],
        'favicon' => ['url' => '/favicon.ico'],
        'central' => ['url' => '/pricing'],
        'central_with_parameter' => ['url' => '/central-posts/hello'],
        'central_asset_route' => ['url' => '/livewire-3cf89dd2/livewire.js'],
        'other_site' => ['url' => 'https://example.com/api/v1/customers'],
        'xhr_other_site' => ['xhr' => 'https://example.com/api/items/1'],
        // No route of the tenant starts like them.
        'lookalike' => ['url' => '/acme-docs/intro'],
        'another_tenant' => ['url' => '/globex/api/v1/customers'],
        'another_app' => ['url' => '/phpmyadmin/index.php'],
    ]))->toMatchArray([
        'with_tenant' => '/acme/api/v1/customers',
        'tenant_root' => '/acme',
        'relative' => 'customers',
        'xhr_with_tenant' => '/acme/api/items/1',
        'build' => '/build/app.js',
        'storage' => '/storage/tenants/acme/logo.png',
        'favicon' => '/favicon.ico',
        'central' => '/pricing',
        'central_with_parameter' => '/central-posts/hello',
        'central_asset_route' => '/livewire-3cf89dd2/livewire.js',
        'other_site' => 'https://example.com/api/v1/customers',
        'xhr_other_site' => 'https://example.com/api/items/1',
        'lookalike' => '/acme-docs/intro',
        'another_tenant' => '/globex/api/v1/customers',
        'another_app' => '/phpmyadmin/index.php',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

// vue-router's createWebHistory() and Angular read document.querySelector('base').
it('gives the routers reading the base of the document the tenant, without a base element in the page', function () {
    $html = $this->get('/acme/app-login')->getContent();

    expect($html)->not->toMatch('/<base\s[^>]*href/i');

    expect(runTenantPaths(inlineScriptsOf($html), 'http://localhost/acme/app-login', [
        'base' => ['base' => 'base'],
        'other_selector' => ['base' => 'div'],
    ]))->toMatchArray([
        'base' => '/acme/',
        'other_selector' => null,
        'elements_added' => 0,
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

// Angular needs a base element: the index.html of Angular CLI has
// <base href="/">, the start of the app at the root of the site.
it('gives the tenant to the routers of a page whose base element is the root of the app', function () {
    $scripts = inlineScriptsOf($this->get('/acme/app-login')->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/app-login', ['base' => ['base' => 'base']], baseInPage: '/'))
        ->toMatchArray(['base' => '/acme/', 'elements_added' => 0])
        ->and(runTenantPaths($scripts, 'http://localhost/acme/app-login', ['base' => ['base' => 'base']], baseInPage: 'http://localhost/'))
        ->toMatchArray(['base' => '/acme/']);
})->skip($node, 'Node 23+ is needed to run the script.');

it('keeps the base element of a page that has one', function () {
    $scripts = inlineScriptsOf($this->get('/acme/app-login')->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/app-login', [
        'base' => ['base' => 'base'],
    ], baseInPage: '/acme/app/'))->toMatchArray(['base' => '/acme/app/']);
})->skip($node, 'Node 23+ is needed to run the script.');

// Every visitor of a tenant page reads the script: hidden central paths and
// stray files of public/ stay out of it.
it('lists on tenant pages only the central paths and the files of public/ a path of the tenant starts like', function () {
    file_put_contents(public_path('backup.zip'), 'zip');
    app('router')->middleware('web')->get('api/health', fn () => 'ok');
    app('router')->middleware('web')->get('internal-admin/{page}', fn () => 'admin');
    app('router')->getRoutes()->refreshNameLookups();

    $html = $this->get('/acme/admin/dashboard')->getContent();

    expect($html)->not->toContain('"/pricing"')
        ->not->toContain('internal-admin')
        ->not->toContain('backup.zip')
        ->not->toContain('favicon.ico');

    expect(runTenantPaths(inlineScriptsOf($html), 'http://localhost/acme/admin/dashboard', [
        'central' => ['url' => '/api/health'],
        'tenant' => ['url' => '/api/items/1'],
        'hidden' => ['url' => '/internal-admin/x'],
        'file' => ['url' => '/backup.zip'],
    ]))->toMatchArray([
        'central' => '/api/health',
        'tenant' => 'http://localhost/acme/api/items/1',
        'hidden' => '/internal-admin/x',
        'file' => '/backup.zip',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('changes nothing once the page shown is outside the tenant, reached without reloading', function () {
    $scripts = inlineScriptsOf($this->get('/acme/admin/dashboard')->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/admin/dashboard', [
        'visit' => ['location' => '/pricing'],
        'api' => ['url' => '/api/v1/customers'],
        'xhr' => ['xhr' => '/api/items/1'],
        'base' => ['base' => 'base'],
    ]))->toMatchArray([
        'api' => '/api/v1/customers',
        'xhr' => '/api/items/1',
        'base' => null,
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('sends the paths to the tenant of the last page once when the script runs again', function () {
    $this->createTenant('globex');
    $acme = inlineScriptsOf($this->get('/acme/admin/dashboard')->getContent());
    $globex = inlineScriptsOf($this->get('/globex/admin/dashboard')->getContent());

    expect(runTenantPaths([...$acme, ...$acme, ...$globex], 'http://localhost/globex/admin/dashboard', [
        'api' => ['url' => '/api/v1/customers'],
        'xhr' => ['xhr' => '/api/items/1'],
        'base' => ['base' => 'base'],
    ]))->toMatchArray([
        'api' => 'http://localhost/globex/api/v1/customers',
        'xhr' => 'http://localhost/globex/api/items/1',
        'base' => '/globex/',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('sends the paths of an app served from a folder to the tenant inside that folder', function () {
    $server = ['SCRIPT_FILENAME' => '/var/www/myapp/index.php', 'SCRIPT_NAME' => '/myapp/index.php', 'PHP_SELF' => '/myapp/index.php'];
    $scripts = inlineScriptsOf($this->call('GET', '/myapp/acme/admin/dashboard', server: $server)->assertOk()->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/myapp/acme/admin/dashboard', [
        'api' => ['url' => '/myapp/api/v1/customers'],
        'outside_the_folder' => ['url' => '/api/v1/customers'],
        'build' => ['url' => '/myapp/build/app.js'],
        'base' => ['base' => 'base'],
    ]))->toMatchArray([
        'api' => 'http://localhost/myapp/acme/api/v1/customers',
        'outside_the_folder' => '/api/v1/customers',
        'build' => '/myapp/build/app.js',
        'base' => '/myapp/acme/',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('adds the script once, to the html pages of tenants only, with the nonce of the content security policy', function () {
    Vite::useCspNonce('n0nce');

    $html = $this->get('/acme/app-login')->getContent();

    expect(substr_count($html, 'data-easy-multitenancy="tenant-paths"'))->toBe(1)
        ->and($html)->toContain('<script nonce="n0nce" data-easy-multitenancy="tenant-paths">');

    $this->get('/pricing')->assertDontSee('data-easy-multitenancy', false);
    $this->put('/acme/api/items/1')->assertDontSee('<script', false);
});

it('can be turned off', function () {
    config()->set('easy-multitenancy.frontend.tenant_paths', false);

    $this->get('/acme/app-login')->assertOk()->assertDontSee('data-easy-multitenancy', false);
});

// A link or location.assign() to a page of the app, not through its router.
it('sends a page of a single page app opened without the tenant to the tenant of the page linking it', function () {
    $this->get('/admin/customers/1', ['Referer' => 'http://localhost/acme/admin/dashboard'])
        ->assertRedirect('http://localhost/acme/admin/customers/1');

    $this->get('/admin/customers')->assertRedirect('http://localhost?to=%2Fadmin%2Fcustomers');
});

// InvoiceShelf: "{company:slug}/customer/{vue?}".
it('sends every path to the tenant when a route of the tenant starts with a parameter', function () {
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/{company}/customer/{vue?}', fn () => response(SPA_PAGE))->where('vue', '[\/\w\.-]*');
    app('router')->getRoutes()->refreshNameLookups();

    $scripts = inlineScriptsOf($this->get('/acme/company-acme/customer/login')->assertOk()->getContent());

    expect(runTenantPaths($scripts, 'http://localhost/acme/company-acme/customer/login', [
        'portal' => ['url' => '/company-acme/customer/api/dashboard'],
        'build' => ['url' => '/build/app.js'],
        'central' => ['url' => '/pricing'],
    ]))->toMatchArray([
        'portal' => 'http://localhost/acme/company-acme/customer/api/dashboard',
        'build' => '/build/app.js',
        'central' => '/pricing',
    ]);
})->skip($node, 'Node 23+ is needed to run the script.');

it('does not send to a tenant what only a catch-all route of every path would answer', function () {
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/{page}', fn () => response(SPA_PAGE))->where('page', '.*');
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('/whatever/page', ['Referer' => 'http://localhost/acme/admin/dashboard'])->assertNotFound();
});
