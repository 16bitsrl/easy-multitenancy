<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;

/*
 * The dashboards of Horizon and Telescope are central: they show the jobs
 * and entries of every tenant. Outside the local environment the app's gates
 * (viewHorizon, viewTelescope) decide, with the user of the central session;
 * the users of tenants never reach them (their session belongs to their
 * tenant, and the same email can be registered in any tenant).
 */

function dashboardLink(array $options = []): string
{
    Artisan::call('tenant:dashboard-link', $options);

    preg_match('#https?://\S+#', Artisan::output(), $match);

    return $match[0];
}

beforeEach(function () {
    (require dirname(__DIR__, 2).'/vendor/laravel/telescope/database/migrations/2018_08_08_100000_create_telescope_entries_table.php')->up();
});

it('keeps the dashboards closed outside the local environment', function () {
    $this->get('/horizon')->assertForbidden();
    $this->get('/telescope')->assertForbidden();
    $this->post('/telescope/telescope-api/requests')->assertForbidden();
});

it('keeps the dashboards out of tenants', function () {
    $this->createTenant('acme');

    $this->get('/acme/horizon')->assertNotFound();
    $this->get('/acme/telescope')->assertNotFound();
});

it('opens the dashboards to the central users the gates of the app allow', function () {
    $this->actingAs((new User())->forceFill(['id' => 1, 'email' => 'admin@example.com']));

    $this->get('/horizon')->assertOk();
    $this->get('/telescope')->assertOk();
});

it('keeps the dashboards closed to the central users the gates of the app do not allow', function () {
    $this->actingAs((new User())->forceFill(['id' => 2, 'email' => 'someone@example.com']));

    $this->get('/horizon')->assertForbidden();
    $this->get('/telescope')->assertForbidden();
});

it('opens the dashboards to the browser of a link given by the command', function () {
    $this->get(dashboardLink())->assertRedirect('/horizon');

    $this->get('/horizon')->assertOk();
    $this->get('/telescope')->assertOk();
    $this->post('/telescope/telescope-api/requests')->assertOk();
});

it('opens the dashboard the link asks for', function () {
    $this->get(dashboardLink(['dashboard' => 'telescope']))->assertRedirect('/telescope');
});

it('opens the dashboards once per link', function () {
    $link = dashboardLink();

    $this->get($link)->assertRedirect();
    $this->flushSession();

    $this->get($link)->assertForbidden();
    $this->get('/horizon')->assertForbidden();
});

it('refuses an expired or altered link', function () {
    $link = dashboardLink(['--minutes' => 5]);

    $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();

    $this->travel(6)->minutes();

    $this->get($link)->assertForbidden();
    $this->get('/horizon')->assertForbidden();
});
