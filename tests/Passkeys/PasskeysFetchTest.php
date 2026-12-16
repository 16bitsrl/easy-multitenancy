<?php

use Bit16\EasyMultitenancy\Tests\PasskeysTestCase;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->createTenant('acme');
});

it('serves the passkey endpoints of laravel/passkeys in tenants', function () {
    $this->getJson('/acme/passkeys/login/options')->assertOk()->assertJsonStructure(['options']);
    $this->getJson('/passkeys/login/options')->assertNotFound();
});

it('sends the fixed paths of the passkeys client to the tenant of the page, also with the other paths left alone', function () {
    config()->set('easy-multitenancy.frontend.tenant_paths', false);

    $html = $this->get('/acme/passkey-page')->assertOk()->getContent();

    expect($this->runFetchShim(PasskeysTestCase::scriptsOf($html), 'http://localhost/acme/login', [
        'login_options' => '/passkeys/login/options',
        'login' => 'http://localhost/passkeys/login',
        'register_options' => '/user/passkeys/options?x=1',
        'register' => ['request' => '/user/passkeys'],
        'confirm' => '/passkeys/confirm',
        // Only those paths, exactly, on this site, when the other paths of
        // the page are not sent to the tenant.
        'already_in_tenant' => '/acme/passkeys/login',
        'lookalike' => '/user/passkeys-export',
        'deeper' => '/user/passkeys/7',
        'other_site' => 'https://example.com/passkeys/login',
        'other' => '/dashboard',
    ]))->toMatchArray([
        'login_options' => 'http://localhost/acme/passkeys/login/options',
        'login' => 'http://localhost/acme/passkeys/login',
        'register_options' => 'http://localhost/acme/user/passkeys/options?x=1',
        'register' => 'http://localhost/acme/user/passkeys',
        'confirm' => 'http://localhost/acme/passkeys/confirm',
        'already_in_tenant' => '/acme/passkeys/login',
        'lookalike' => '/user/passkeys-export',
        'deeper' => '/user/passkeys/7',
        'other_site' => 'https://example.com/passkeys/login',
        'other' => '/dashboard',
    ]);
})->skip(fn () => ! PasskeysTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');

it('prefixes once when the script runs again, for the tenant of the last page', function () {
    $this->createTenant('globex');
    $acme = PasskeysTestCase::scriptsOf($this->get('/acme/passkey-page')->getContent());
    $globex = PasskeysTestCase::scriptsOf($this->get('/globex/passkey-page')->getContent());

    expect($this->runFetchShim([...$acme, ...$acme, ...$globex], 'http://localhost/globex/login', [
        'login' => '/passkeys/login',
    ]))->toMatchArray(['login' => 'http://localhost/globex/passkeys/login']);
})->skip(fn () => ! PasskeysTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');

it('prefixes the tenant even when it is named like the first segment of the passkey paths', function () {
    // Reserved names cannot be created by the commands; a tenant from before can exist.
    $this->createTenant('user');
    $scripts = PasskeysTestCase::scriptsOf($this->get('/user/passkey-page')->getContent());

    expect($this->runFetchShim($scripts, 'http://localhost/user/login', [
        'register_options' => '/user/passkeys/options',
    ]))->toMatchArray(['register_options' => 'http://localhost/user/user/passkeys/options']);
})->skip(fn () => ! PasskeysTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');

it('signs the script with the nonce of the content security policy', function () {
    Vite::useCspNonce('n0nce');

    $this->get('/acme/passkey-page')->assertSee('<script nonce="n0nce" data-easy-multitenancy="tenant-paths">', false);
});

it('adds the script to tenant pages only', function () {
    $this->get('/passkey-page')->assertRedirect('http://localhost?to=%2Fpasskey-page');
    $this->getJson('/acme/passkeys/login/options')->assertDontSee('<script', false);
});
