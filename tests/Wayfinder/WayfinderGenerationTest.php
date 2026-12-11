<?php

use Bit16\EasyMultitenancy\Exceptions\WayfinderPatchException;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Bit16\EasyMultitenancy\Tests\WayfinderTestCase;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;

// Contract tests against the installed laravel/wayfinder: they read and run
// the files it generates.

function generateWayfinder(string $path): int
{
    // Form helpers are an option of Wayfinder 0.1 (the starter kits use it).
    $options = Artisan::all()['wayfinder:generate']->getDefinition()->hasOption('with-form') ? ['--with-form' => true] : [];

    return Artisan::call('wayfinder:generate', ['--path' => $path, ...$options]);
}

/**
 * Run the command again as "npm run dev" does, in a new process: the command
 * of Wayfinder 0.1 keeps the folder it wrote last, and would start the next
 * run in it.
 */
function generateAgainAsANewProcess(string $path): int
{
    $command = Artisan::all()['wayfinder:generate'];

    if (property_exists($command, 'pathDirectory')) {
        (fn () => $this->pathDirectory = 'actions')->call($command);
    }

    return generateWayfinder($path);
}

/** @return array<string, string> */
function generatedFiles(string $path): array
{
    $files = [];

    foreach (File::allFiles($path) as $file) {
        $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
    }

    return $files;
}

it('generates tenant routes without the tenant segment, as in the app without tenants', function () {
    expect(generateWayfinder($this->generatedPath))->toBe(0);

    foreach (generatedFiles($this->generatedPath) as $name => $content) {
        // The route placeholder, not the tenant of the patched helper ("${tenant}").
        expect($content)->not->toMatch('/(?<!\$)\{tenant\??\}/');
    }

    $passkeys = File::get($this->generatedPath.'/routes/passkey/index.ts');

    // A single parameter keeps its scalar shorthand: destroy(passkey.id).
    expect($passkeys)
        ->toContain("url: '/user/passkeys/{passkey}'")
        ->toContain("typeof args === 'string' || typeof args === 'number'");

    // The field of a model binding stays: show({ slug }) reads post.slug.
    expect(File::get($this->generatedPath.'/routes/posts/index.ts'))
        ->toContain("url: '/posts/{post}'")
        ->toContain('slug');
});

it('links the tenant of the page in the browser', function () {
    generateWayfinder($this->generatedPath);

    expect($this->runGenerated([
        'home' => ['routes/index.ts', 'm.home().url'],
        'home_query' => ['routes/index.ts', "m.home.url({ query: { tab: 'a' } })"],
        'login' => ['routes/index.ts', 'm.login().url'],
        'login_form' => ['routes/login/index.ts', 'm.store.form().action'],
        'profile_form' => ['routes/profile/index.ts', 'm.update.form().action'],
        'passkey' => ['routes/passkey/index.ts', 'm.destroy(42).url'],
        'passkey_action' => ['actions/Bit16/EasyMultitenancy/Tests/Fixtures/Wayfinder/PasskeyController.ts', 'm.destroy({ passkey: 7 }).url'],
        'pricing' => ['routes/index.ts', 'm.pricing().url'],
        'health' => ['routes/index.ts', 'm.health().url'],
        'well_known' => ['routes/well-known/index.ts', 'm.passkeys().url'],
    ], 'acme'))->toBe([
        'home' => '/acme',
        'home_query' => '/acme?tab=a',
        'login' => '/acme/login',
        'login_form' => '/acme/login',
        'profile_form' => '/acme/settings/profile?_method=PATCH',
        'passkey' => '/acme/user/passkeys/42',
        'passkey_action' => '/acme/user/passkeys/7',
        'pricing' => '/pricing',
        'health' => '/up',
        'well_known' => '/.well-known/passkey-endpoints',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('keeps central and tenant routes on the same path apart', function () {
    expect(generateWayfinder($this->generatedPath))->toBe(0);

    $calls = [
        'central_about' => ['routes/index.ts', 'm.about().url'],
        'central_about_definition' => ['routes/index.ts', 'm.about.definition.url'],
        'tenant_about' => ['routes/team/index.ts', 'm.about().url'],
        'tenant_about_definition' => ['routes/team/index.ts', 'm.about.definition.url'],
        'tenant_about_form' => ['routes/team/index.ts', 'm.about.form().action'],
        'central_pricing' => ['routes/index.ts', 'm.pricing().url'],
        'tenant_subscribe' => ['routes/index.ts', 'm.subscribe().url'],
    ];

    expect($this->runGenerated($calls, 'acme'))->toBe([
        'central_about' => '/about',
        'central_about_definition' => '/about',
        'tenant_about' => '/acme/about',
        'tenant_about_definition' => '/about',
        'tenant_about_form' => '/acme/about',
        'central_pricing' => '/pricing',
        'tenant_subscribe' => '/acme/pricing',
    ])->and($this->runGenerated($calls, null, browser: false))->toMatchArray([
        'central_about' => '/about',
        'tenant_about' => '/__em_tenant__/about',
    ])->and($this->runGenerated($calls, null))->toMatchArray([
        'central_about' => '/about',
        'tenant_about' => '/about',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('keeps central and tenant routes on the same path apart with a forced root URL', function () {
    URL::forceRootUrl('https://app.test/shop');

    expect(generateWayfinder($this->generatedPath))->toBe(0);

    expect($this->runGenerated([
        'central_about' => ['routes/index.ts', 'm.about().url'],
        'tenant_about' => ['routes/team/index.ts', 'm.about().url'],
        'login' => ['routes/index.ts', 'm.login().url'],
    ], 'acme'))->toBe([
        'central_about' => 'https://app.test/shop/about',
        'tenant_about' => 'https://app.test/shop/acme/about',
        'login' => 'https://app.test/shop/acme/login',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('fails loudly on a tenant route it cannot tell from a central route', function () {
    // Both on a domain of their own: the copy of the tenant route without its
    // segment is the central route.
    Route::domain('admin.test')->middleware(['web', 'tenant'])->get('{tenant}/reports', fn () => 'tenant reports')->name('tenant.reports');
    Tenant::centralRoutes(fn () => Route::domain('admin.test')->middleware('web')->get('reports', fn () => 'central reports')->name('central.reports'));

    generateWayfinder($this->generatedPath);
})->throws(WayfinderPatchException::class, 'could not add the tenant to the generated routes: the tenant route tenant.reports and the central route central.reports');

it('prefixes the tenant even when it is named like the first segment of a route', function () {
    generateWayfinder($this->generatedPath);

    expect($this->runGenerated(['profile' => ['routes/profile/index.ts', 'm.edit().url']], 'settings'))
        ->toBe(['profile' => '/settings/settings/profile'])
        ->and($this->runGenerated(['passkey' => ['routes/passkey/index.ts', 'm.destroy(7).url']], 'user'))
        ->toBe(['passkey' => '/user/user/passkeys/7']);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('leaves the links of a page outside tenants unprefixed, instead of guessing the tenant from its URL', function () {
    generateWayfinder($this->generatedPath);

    expect($this->runGenerated(['login' => ['routes/index.ts', 'm.login().url']], null))
        ->toBe(['login' => '/login']);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('links a placeholder for the tenant during server-side rendering, without state shared between requests', function () {
    generateWayfinder($this->generatedPath);

    expect($this->runGenerated([
        'login' => ['routes/index.ts', 'm.login().url'],
        'home' => ['routes/index.ts', 'm.home().url'],
        'pricing' => ['routes/index.ts', 'm.pricing().url'],
    ], null, browser: false))->toBe([
        'login' => '/__em_tenant__/login',
        'home' => '/__em_tenant__',
        'pricing' => '/pricing',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('patches each generated file once', function () {
    generateWayfinder($this->generatedPath);
    $patched = generatedFiles($this->generatedPath);

    app(WayfinderIntegration::class)->patch($this->generatedPath, config('app.url'));

    expect(generatedFiles($this->generatedPath))->toBe($patched)
        ->and(substr_count($patched['routes/index.ts'], 'login.url = __emWithTenantUrl(login.url)'))->toBe(1)
        ->and(substr_count($patched['wayfinder/index.ts'], 'export const withTenantPrefix'))->toBe(1);
});

it('leaves unchanged files alone when generating again, as Wayfinder does (npm run dev)', function () {
    generateWayfinder($this->generatedPath);
    $patched = generatedFiles($this->generatedPath);

    foreach (File::allFiles($this->generatedPath) as $file) {
        touch($file->getPathname(), 1_000_000);
    }

    clearstatcache();
    generateAgainAsANewProcess($this->generatedPath);
    clearstatcache();

    foreach (File::allFiles($this->generatedPath) as $file) {
        expect([$file->getRelativePathname(), $file->getMTime()])->toBe([$file->getRelativePathname(), 1_000_000]);
    }

    expect(generatedFiles($this->generatedPath))->toBe($patched);

    // A changed route is written again, with the tenant.
    app(Router::class)->getRoutes()->getByName('login')->setUri('{tenant}/sign-in');
    generateAgainAsANewProcess($this->generatedPath);
    clearstatcache();

    expect(File::lastModified($this->generatedPath.'/routes/index.ts'))->not->toBe(1_000_000)
        ->and(File::get($this->generatedPath.'/routes/index.ts'))->toContain("url: '/sign-in'")->toContain('login.url = __emWithTenantUrl(login.url)')
        ->and(File::lastModified($this->generatedPath.'/routes/passkey/index.ts'))->toBe(1_000_000);
});

it('keeps the package tenant picker out of the generated actions', function () {
    generateWayfinder($this->generatedPath);

    expect(File::exists($this->generatedPath.'/actions/Bit16/EasyMultitenancy/Http/Controllers/CentralHomeController.ts'))->toBeFalse();
});

it('puts the tenant routes back after generating in the same process', function () {
    $routes = app(Router::class)->getRoutes();

    generateWayfinder($this->generatedPath);

    expect(app(Router::class)->getRoutes())->toBe($routes)
        ->and($routes->getByName('login')->uri())->toBe('{tenant}/login')
        ->and(route('login', ['tenant' => 'acme'], false))->toBe('/acme/login');

    $this->createTenant('acme');
    $this->get('/acme/login')->assertOk()->assertSee('login');
});

it('generates the routes from cached routes as well', function () {
    // What the route cache loads: a compiled collection, whose routes are new
    // objects each time they are read.
    $router = app(Router::class);
    $router->setCompiledRoutes($router->getRoutes()->compile());

    expect(generateWayfinder($this->generatedPath))->toBe(0);

    foreach (generatedFiles($this->generatedPath) as $name => $content) {
        // The route placeholder, not the tenant of the patched helper ("${tenant}").
        expect($content)->not->toMatch('/(?<!\$)\{tenant\??\}/');
    }

    expect($this->runGenerated([
        'login' => ['routes/index.ts', 'm.login().url'],
        'passkey' => ['routes/passkey/index.ts', 'm.destroy(42).url'],
        'passkey_action' => ['actions/Bit16/EasyMultitenancy/Tests/Fixtures/Wayfinder/PasskeyController.ts', 'm.destroy(7).url'],
    ], 'acme'))->toBe([
        'login' => '/acme/login',
        'passkey' => '/acme/user/passkeys/42',
        'passkey_action' => '/acme/user/passkeys/7',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('fails loudly when it cannot recognize the files Wayfinder generates', function () {
    // A future Wayfinder writing its route definitions another way.
    View::prependNamespace('wayfinder', __DIR__.'/../Fixtures/Wayfinder/unknown-layout');

    generateWayfinder($this->generatedPath);
})->throws(WayfinderPatchException::class, 'could not add the tenant');

it('puts the tenant after the path of an app served from a folder', function () {
    config()->set('app.url', 'http://localhost/shop');

    generateWayfinder($this->generatedPath);

    expect($this->runGenerated([
        'home' => ['routes/index.ts', 'm.home().url'],
        'home_query' => ['routes/index.ts', "m.home.url({ query: { tab: 'a' } })"],
        'login' => ['routes/index.ts', 'm.login().url'],
        'pricing' => ['routes/index.ts', 'm.pricing().url'],
    ], 'acme'))->toBe([
        'home' => '/shop/acme',
        'home_query' => '/shop/acme?tab=a',
        'login' => '/shop/acme/login',
        'pricing' => '/shop/pricing',
    ]);
})->skip(fn () => ! WayfinderTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the generated TypeScript.');

it('fails loudly when Wayfinder writes no route of a tenant, unless asked to skip them', function () {
    expect(Artisan::call('wayfinder:generate', ['--path' => $this->generatedPath, '--skip-routes' => true, '--skip-actions' => true]))->toBe(0)
        ->and(File::exists($this->generatedPath.'/routes'))->toBeFalse();

    // A Wayfinder writing its routes in other folders.
    File::deleteDirectory($this->generatedPath.'/routes');
    File::deleteDirectory($this->generatedPath.'/actions');

    expect(fn () => app(WayfinderIntegration::class)->patch($this->generatedPath, config('app.url')))
        ->toThrow(WayfinderPatchException::class, 'could not add the tenant');
});

it('updates what it added when a route leaves the tenants or the app moves to a folder', function () {
    generateWayfinder($this->generatedPath);

    expect(File::get($this->generatedPath.'/routes/index.ts'))->toContain('login.url = __emWithTenantUrl(login.url)');

    // "login" becomes a central route, the app is served from a folder.
    $login = app(Router::class)->getRoutes()->getByName('login');
    $login->setUri('login');
    $login->setAction(array_diff_key([...$login->getAction(), 'central' => true], ['tenant_parameter' => true]));
    config()->set('app.url', 'http://localhost/shop');

    generateAgainAsANewProcess($this->generatedPath);

    expect(File::get($this->generatedPath.'/routes/index.ts'))->not->toContain('login.url = __emWithTenantUrl(login.url)')
        ->and(File::get($this->generatedPath.'/wayfinder/index.ts'))->toContain('const __emBasePath: string = "/shop"');
});
