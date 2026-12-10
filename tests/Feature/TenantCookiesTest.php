<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie as CookieFacade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/*
 * Cookies set by a tenant request (session, XSRF-TOKEN, remember me) belong to
 * that tenant: a browser with several tenants open must keep one per tenant.
 * The app's own cookies keep the path they always had.
 */

beforeEach(function () {
    config()->set('session.driver', 'file');
    config()->set('session.files', $this->tenantPath.'/sessions');
    mkdir($this->tenantPath.'/sessions', 0755, true);

    $this->jar = [];
});

/**
 * Store the response cookies as a browser does: one per name and path.
 */
function remember(array &$jar, TestResponse $response): TestResponse
{
    foreach ($response->headers->getCookies() as $cookie) {
        $jar[$cookie->getName().'|'.$cookie->getPath()] = $cookie;
    }

    return $response;
}

/**
 * The cookies a browser sends to a path: those whose path matches, the most
 * specific first, and PHP keeps the first value of a repeated name.
 *
 * @return array<string, string>
 */
function cookiesFor(array $jar, string $path): array
{
    $matching = array_filter($jar, function (Cookie $cookie) use ($path) {
        $prefix = rtrim($cookie->getPath(), '/');

        return ! $cookie->isCleared() && ($prefix === '' || $path === $prefix || str_starts_with($path, $prefix.'/'));
    });

    uasort($matching, fn (Cookie $a, Cookie $b) => strlen($b->getPath()) <=> strlen($a->getPath()));

    $cookies = [];

    foreach ($matching as $cookie) {
        $cookies[$cookie->getName()] ??= $cookie->getValue();
    }

    return $cookies;
}

function createUsersTable(string $tenant): void
{
    Tenant::identify($tenant);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });

    User::forceCreate(['name' => $tenant, 'email' => "user@{$tenant}.test", 'password' => Hash::make('secret')]);

    Tenant::forget();
}

it('scopes the session and XSRF-TOKEN cookies to the tenant path', function () {
    $this->createTenant('acme');

    $response = $this->get('/acme/session/get');

    $paths = collect($response->headers->getCookies())->mapWithKeys(fn (Cookie $cookie) => [$cookie->getName() => $cookie->getPath()]);

    expect($paths[config('session.cookie').'_acme'])->toBe('/acme')
        ->and($paths['XSRF-TOKEN'])->toBe('/acme');

    $central = collect($this->get('/pricing')->headers->getCookies())->mapWithKeys(fn (Cookie $cookie) => [$cookie->getName() => $cookie->getPath()]);

    expect($central['XSRF-TOKEN'])->toBe('/')
        ->and(config('session.path'))->toBe('/');
});

it('accepts the XSRF-TOKEN header of a tenant while another tenant is open in the same browser', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');

    // CSRF verification is skipped while running unit tests.
    $this->app['env'] = 'local';

    remember($this->jar, $this->get('/acme/session/get'));
    remember($this->jar, $this->get('/globex/session/get'));

    // What axios and Inertia do: read XSRF-TOKEN and send it back as a header.
    $cookies = cookiesFor($this->jar, '/acme/session/post');

    $this->call('POST', '/acme/session/post', [], $cookies, [], $this->transformHeadersToServerVars([
        'X-XSRF-TOKEN' => $cookies['XSRF-TOKEN'],
    ]))->assertOk()->assertSee('posted:acme');
});

it('keeps a remember-me cookie per tenant', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');
    createUsersTable('acme');
    createUsersTable('globex');

    remember($this->jar, $this->post('/acme/remember-login'))->assertOk();
    remember($this->jar, $this->post('/globex/remember-login'))->assertOk();

    $this->jar = array_filter($this->jar, fn (Cookie $cookie) => str_starts_with($cookie->getName(), 'remember_'));

    // A new browser session: only the remember-me cookies are left, and
    // nobody is logged in on the application side.
    $this->app['auth']->forgetGuards();
    $this->call('GET', '/acme/whoami', [], cookiesFor($this->jar, '/acme/whoami'))->assertSee('user:acme');

    $this->app['auth']->forgetGuards();
    $this->call('GET', '/globex/whoami', [], cookiesFor($this->jar, '/globex/whoami'))->assertSee('user:globex');
});

it('forgets on logout a remember-me cookie set before cookies were scoped to tenants', function () {
    $this->createTenant('acme');
    createUsersTable('acme');

    $login = $this->post('/acme/remember-login');
    $recaller = collect($login->headers->getCookies())->first(fn (Cookie $cookie) => str_starts_with($cookie->getName(), 'remember_'));

    $logout = $this->call('POST', '/acme/logout', [], [$recaller->getName() => $recaller->getValue()]);

    $cleared = collect($logout->headers->getCookies())
        ->filter(fn (Cookie $cookie) => $cookie->getName() === $recaller->getName() && $cookie->isCleared())
        ->map(fn (Cookie $cookie) => $cookie->getPath())
        ->values()
        ->all();

    expect($cleared)->toContain('/acme')->toContain('/');
});

/**
 * @return array<string, string> cookie name => path
 */
function cookiePaths(TestResponse $response): array
{
    return collect($response->headers->getCookies())
        ->mapWithKeys(fn (Cookie $cookie) => [$cookie->getName() => $cookie->getPath()])
        ->all();
}

/**
 * Server variables of a request to an app served from the /sub folder. Such
 * requests take absolute URLs: a relative one is resolved against the root
 * of the previous request, which already includes the folder.
 *
 * @return array<string, string>
 */
function inSubfolder(): array
{
    return ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/var/www/sub/index.php'];
}

it('keeps the path of the cookies the app sets in a tenant', function () {
    $this->createTenant('acme');
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/app-cookies', function () {
        CookieFacade::queue('locale', 'it', 60);
        CookieFacade::queue(CookieFacade::forget('trusted_device'));

        return response('ok')->cookie('theme', 'dark', 60);
    });

    $paths = cookiePaths($this->get('/acme/app-cookies'));

    expect($paths['locale'])->toBe('/')
        ->and($paths['trusted_device'])->toBe('/')
        ->and($paths['theme'])->toBe('/')
        ->and($paths[config('session.cookie').'_acme'])->toBe('/acme');
});

it('scopes the tenant cookies under the folder the app is served from', function () {
    $this->createTenant('acme');
    createUsersTable('acme');

    $login = $this->call('POST', 'http://localhost/sub/acme/remember-login', [], [], [], inSubfolder());
    $paths = cookiePaths($login);
    $recaller = collect($login->headers->getCookies())->first(fn (Cookie $cookie) => str_starts_with($cookie->getName(), 'remember_'));

    expect($paths[config('session.cookie').'_acme'])->toBe('/sub/acme')
        ->and($paths['XSRF-TOKEN'])->toBe('/sub/acme')
        ->and($recaller->getPath())->toBe('/sub/acme');

    // Before cookies were scoped, a remember-me cookie was set on the
    // configured session path, "/": logging out clears that one too.
    $logout = $this->call('POST', 'http://localhost/sub/acme/logout', [], [$recaller->getName() => $recaller->getValue()], [], inSubfolder());

    $cleared = collect($logout->headers->getCookies())
        ->filter(fn (Cookie $cookie) => $cookie->getName() === $recaller->getName() && $cookie->isCleared())
        ->map(fn (Cookie $cookie) => $cookie->getPath())
        ->values()
        ->all();

    expect($cleared)->toEqualCanonicalizing(['/sub/acme', '/']);
});

it('scopes the tenant cookies under the path of a forced root URL', function () {
    $this->createTenant('acme');

    // A proxy publishes the app under /app without telling it.
    URL::forceRootUrl('https://public.example/app');

    $paths = cookiePaths($this->get('http://internal/acme/session/get'));

    expect($paths[config('session.cookie').'_acme'])->toBe('/app/acme')
        ->and($paths['XSRF-TOKEN'])->toBe('/app/acme');
});

it('shares the recent tenants cookie only within the folder the app is served from', function () {
    config()->set('easy-multitenancy.track_recent_tenants', true);
    $this->createTenant('acme');

    $paths = cookiePaths($this->call('GET', 'http://localhost/sub/acme/dashboard', [], [], [], inSubfolder()));

    expect($paths['em_recent_tenants'])->toBe('/sub');
});

it('puts the default cookie path back after a tenant request', function () {
    $this->createTenant('acme');

    $this->get('/acme/session/get')->assertOk();

    CookieFacade::queue('later', 'value', 60);

    expect(CookieFacade::queued('later')->getPath())->toBe('/')
        ->and(config('session.path'))->toBe('/');
});
