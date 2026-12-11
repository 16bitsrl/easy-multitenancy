<?php

use Bit16\EasyMultitenancy\Http\TenantPathRecovery;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/*
 * Links an app writes as fixed paths ("/dashboard", "sw.js" from a page at
 * /acme/) miss the tenant segment. A GET without the tenant, made from a page
 * of a tenant, continues to the page in that tenant; files of public/ are
 * served under the tenant segment too.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->app->usePublicPath($this->tenantPath.'/public');
    mkdir(public_path('js'), 0755, true);
    file_put_contents(public_path('sw.js'), 'self.addEventListener("fetch", () => {});');
    file_put_contents(public_path('js/app.js'), 'app');
    file_put_contents(public_path('index.php'), '<?php // front controller');
    file_put_contents(public_path('.htaccess'), 'secret');
});

it('sends a page without the tenant, linked from a page of a tenant, to that tenant', function () {
    $this->get('/dashboard?tab=2', ['Referer' => 'http://localhost/acme/links'])
        ->assertRedirect('http://localhost/acme/dashboard?tab=2');

    $this->get('/acme/dashboard')->assertOk()->assertSee('tenant:acme');
});

it('sends a page without the tenant to the tenant picker when no tenant page linked it', function (?string $referer) {
    $this->get('/dashboard', $referer ? ['Referer' => $referer] : [])
        ->assertRedirect('http://localhost?to=%2Fdashboard');
})->with([
    'no referer' => null,
    'another site' => 'https://elsewhere.test/acme/links',
    'a central page' => 'http://localhost/pricing',
    'a tenant that does not exist' => 'http://localhost/globex/links',
]);

it('answers 404 to an api client asking a tenant endpoint without the tenant, unless a tenant page called it', function () {
    $this->getJson('/dashboard')->assertNotFound();
    $this->getJson('/dashboard', ['Referer' => 'http://localhost/acme/links'])->assertRedirect('http://localhost/acme/dashboard');
});

it('leaves other not found pages alone', function () {
    Schema::connection('testing')->create('posts', function (Blueprint $table) {
        $table->id();
        $table->string('title');
    });

    $this->get('/nothing-here/at-all', ['Referer' => 'http://localhost/acme/links'])->assertNotFound();
    $this->get('/acme/nothing-here', ['Referer' => 'http://localhost/acme/links'])->assertNotFound();
    $this->post('/session/post', [], ['Referer' => 'http://localhost/acme/links'])->assertStatus(404);
    $this->get('/central-posts/missing', ['Referer' => 'http://localhost/acme/links'])->assertNotFound();
});

it('serves the files of public/ under the tenant segment', function () {
    $response = $this->get('/acme/sw.js')->assertOk();

    // The real path: on Windows the temporary folder may be given with its
    // short name (RUNNER~1).
    expect($response->baseResponse->getFile()->getPathname())->toBe(realpath(public_path('sw.js')))
        ->and($response->headers->get('Content-Type'))->toContain('javascript');

    $this->get('/acme/js/app.js')->assertOk();
});

// A single page app answering every path of the tenant (Koel) answers 404 to
// the files it does not know, inside the tenant.
it('serves the files of public/ under the tenant segment past a fallback route of the tenant', function () {
    app('router')->get('{tenant}/{fallbackPlaceholder}', fn () => abort(404))
        ->where('fallbackPlaceholder', '.*')->fallback()->middleware(['web', 'tenant']);

    $this->get('/acme/sw.js')->assertOk();
    $this->get('/acme/missing.js')->assertNotFound();
    $this->get('/acme/index.php')->assertNotFound();
});

it('does not serve code, hidden files or files of unknown tenants under a tenant segment', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/acme/index.php', '/acme/.htaccess', '/acme/js/../index.php', '/globex/sw.js', '/acme/missing.js']);

it('ignores a Referer outside the folder of the app', function () {
    $request = Request::create('/myapp/dashboard', 'GET', server: [
        'SCRIPT_FILENAME' => '/var/www/myapp/index.php',
        'SCRIPT_NAME' => '/myapp/index.php',
        'HTTP_REFERER' => 'http://localhost/acme/other',
    ]);

    expect($request->getBaseUrl())->toBe('/myapp');

    $response = app(TenantPathRecovery::class)->recover($request);

    expect((string) $response?->headers->get('Location'))->not->toContain('/acme/dashboard');
});

it('answers 404 to an api endpoint asked without the tenant, also by a client not asking for json', function () {
    app('router')->middleware(['api', 'tenant'])->get('{tenant}/api/items', fn () => ['items' => []]);
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('/api/items')->assertNotFound();
    $this->get('/api/items', ['Referer' => 'http://localhost/acme/links'])->assertRedirect('http://localhost/acme/api/items');
});

it('answers 404 to a path of the api asked without the tenant, also on a tenant route of the web group', function () {
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/api/reports', fn () => ['reports' => []]);
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('/api/reports')->assertNotFound();
});

it('recognizes the tenant pages of a domain', function () {
    app('router')->domain('app.example.test')->middleware(['web', 'tenant'])->get('{tenant}/reports', fn () => 'reports:'.Bit16\EasyMultitenancy\Facades\Tenant::current());
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('http://app.example.test/reports', ['Referer' => 'http://app.example.test/acme/links'])
        ->assertRedirect('http://app.example.test/acme/reports');
});

// Neon V1: an app served from a folder (/myapp/index.php).
it('recovers the pages of an app served from a folder', function (?string $referer, string $location) {
    $this->call('GET', '/myapp/dashboard', server: [
        'SCRIPT_FILENAME' => '/var/www/myapp/index.php',
        'SCRIPT_NAME' => '/myapp/index.php',
        'PHP_SELF' => '/myapp/index.php',
        ...($referer !== null ? ['HTTP_REFERER' => $referer] : []),
    ])->assertRedirect($location);
})->with([
    'linked from a page of a tenant' => ['http://localhost/myapp/acme/links', 'http://localhost/myapp/acme/dashboard'],
    'opened in the browser' => [null, 'http://localhost/myapp?to=%2Fdashboard'],
]);

// Neon V8: an API client of a tenant page (fetch('/api/items') with the
// Referer of the page) follows the redirect to the endpoint of the tenant.
it('sends a json request without the tenant, made from a page of a tenant, to that tenant', function () {
    app('router')->middleware(['api', 'tenant'])->get('{tenant}/api/items', fn () => ['items' => []]);
    app('router')->getRoutes()->refreshNameLookups();

    $this->getJson('/api/items', ['Referer' => 'http://localhost/acme/links'])->assertRedirect('http://localhost/acme/api/items');
    $this->getJson('/api/items')->assertNotFound();
});
