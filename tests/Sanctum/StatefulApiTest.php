<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\AppTestCase;
use Bit16\EasyMultitenancy\Tests\Fixtures\ApiUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/*
 * An app calling its API from its own pages with the session cookie, as
 * $middleware->statefulApi() sets it up (Sanctum's SPA authentication):
 * Sanctum's middleware opens the session itself, so it must do it in the
 * tenant, with the session of the tenant.
 *
 * Each request starts from the cookies it carries, as a browser sends them,
 * not from the sessions the test keeps between requests.
 */

/**
 * @param  array<string, string>  $cookies
 * @param  array<string, string>  $headers
 */
function statefulRequest(AppTestCase $test, string $method, string $uri, array $cookies, array $headers = []): TestResponse
{
    auth()->forgetGuards();
    Tenant::flushSessionState();
    (fn () => $this->tenantTestSessions = [])->call($test);

    $test->flushHeaders();

    foreach ($cookies as $name => $value) {
        $test->withUnencryptedCookie($name, $value);
    }

    return $test->withHeaders($headers)->call($method, $uri, server: collect($headers)
        ->mapWithKeys(fn ($value, $name) => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])
        ->all());
}

/**
 * @return array<string, string> the cookies a browser keeps from a response, for the path of the request
 */
function statefulCookiesFor(TestResponse $response, string $path): array
{
    return collect($response->headers->getCookies())
        ->filter(fn ($cookie) => str_starts_with($path, rtrim($cookie->getPath(), '/').'/') || $cookie->getPath() === '/')
        ->mapWithKeys(fn ($cookie) => [$cookie->getName() => $cookie->getValue()])
        ->all();
}

beforeEach(function () {
    $sessions = sys_get_temp_dir().'/easy-multitenancy-sessions-'.getmypid();
    Illuminate\Support\Facades\File::ensureDirectoryExists($sessions);
    config(['session.driver' => 'file', 'session.files' => $sessions]);

    $this->createTenant('acme');

});

it('authenticates the requests of the pages of a tenant to its api with the session of the tenant', function () {
    Tenant::identify('acme');
    ApiUser::create(['name' => 'Ada', 'email' => 'ada@acme.test', 'password' => 'secret']);
    Tenant::forget();

    $login = statefulRequest($this, 'GET', '/acme/spa-login', [])->assertOk();
    expect($login->json('session'))->toEndWith('_acme');

    $cookies = statefulCookiesFor($login, '/acme/api/spa-user');
    $page = ['Referer' => 'http://localhost/acme/dashboard', 'Accept' => 'application/json'];

    $api = statefulRequest($this, 'GET', '/acme/api/spa-user', $cookies, $page)->assertOk();

    expect($api->json())->toBe(['tenant' => 'acme', 'user' => 'ada@acme.test', 'session' => $login->json('session')])
        // No cookie of the central session.
        ->and(collect($api->headers->getCookies())->map->getPath()->unique()->values()->all())->toBe(['/acme']);

    statefulRequest($this, 'POST', '/acme/api/spa-action', $cookies, [...$page, 'X-XSRF-TOKEN' => $cookies['XSRF-TOKEN'] ?? ''])
        ->assertOk()
        ->assertJson(['user' => 'ada@acme.test']);
});

it('never authenticates the api of a tenant with the central session', function () {
    Schema::create('users', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    ApiUser::create(['name' => 'Central', 'email' => 'central@example.test', 'password' => 'secret']);

    Tenant::identify('acme');
    ApiUser::create(['name' => 'Ada', 'email' => 'ada@acme.test', 'password' => 'secret']);
    Tenant::forget();

    $login = statefulRequest($this, 'GET', '/central-spa-login', [])->assertOk();

    statefulRequest($this, 'GET', '/acme/api/spa-user', statefulCookiesFor($login, '/acme/api/spa-user'), [
        'Referer' => 'http://localhost/acme/dashboard',
        'Accept' => 'application/json',
    ])->assertUnauthorized();
});

it('scopes the remember cookie of a login through the api to the tenant', function () {
    Tenant::identify('acme');
    ApiUser::create(['name' => 'Ada', 'email' => 'ada@acme.test', 'password' => 'secret']);
    Tenant::forget();

    $login = statefulRequest($this, 'POST', '/acme/api/spa-login', [], [
        'Referer' => 'http://localhost/acme/login',
        'Accept' => 'application/json',
    ])->assertOk();

    $paths = collect($login->headers->getCookies())->mapWithKeys(fn ($cookie) => [$cookie->getName() => $cookie->getPath()]);

    expect($paths->filter(fn ($path, $name) => str_starts_with($name, 'remember_web_'))->values()->all())->toBe(['/acme'])
        ->and($paths->get('laravel_session_acme'))->toBe('/acme');
});
