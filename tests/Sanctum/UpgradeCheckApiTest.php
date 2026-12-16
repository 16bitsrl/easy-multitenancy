<?php

/*
 * In 1.x "api/*" was excluded from tenant prefixing: the app's API read
 * the central database. tenant:upgrade-check tells where the API is now.
 */

beforeEach(function () {
    $this->scanPath = $this->tenantTestPath.'/app';
    mkdir($this->scanPath, 0755, true);

    // An app upgrading has tenants.
    touch($this->tenantTestPath.'/acme.sqlite');
});

it('notes that the api routes moved into the tenants', function () {
    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('/{tenant}/api/ping')
        ->expectsOutputToContain('Nothing to upgrade')
        ->assertExitCode(0);
});

it('notes api routes kept central by a published config', function () {
    config()->set('easy-multitenancy.routes.excluded_patterns', ['up', 'api/*']);
    app('router')->middleware('api')->get('api/legacy', fn () => 'legacy');

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('keeps "api/*" central')
        ->expectsOutputToContain('/api/legacy')
        ->assertExitCode(0);
});

it('flags code comparing the request path without the tenant segment', function () {
    file_put_contents($this->scanPath.'/Handler.php', <<<'PHP'
        <?php
        $json = $request->is('api/*');
        $rest = request()->is("rest/*");
        $any = Request::is('*/rest/*');
        $model = $post->is($other);
        PHP);

    $this->artisan('tenant:upgrade-check', ['--path' => [$this->scanPath]])
        ->expectsOutputToContain('Handler.php:2 compares the request path')
        ->expectsOutputToContain('Handler.php:3 compares the request path')
        ->doesntExpectOutputToContain('Handler.php:4')
        ->doesntExpectOutputToContain('Handler.php:5')
        ->assertExitCode(1);
});
