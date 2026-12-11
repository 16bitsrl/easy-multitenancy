<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Pulse\Facades\Pulse;

function pulseMigrations(): string
{
    return dirname(__DIR__, 2).'/vendor/laravel/pulse/database/migrations';
}

function createPulseTables(): void
{
    (require pulseMigrations().'/2023_06_07_000001_create_pulse_tables.php')->up();
}

it('keeps the dashboard of Pulse central', function () {
    $route = app('router')->getRoutes()->getByName('pulse');

    expect($route)->not->toBeNull()
        ->and(TenantParameter::of($route))->toBeNull()
        ->and($route->uri())->toBe('pulse');
});

// Round 10: a config published from 1.x (no "pulse" in its patterns) keeps
// the dashboard central all the same, with the path of pulse.path, and
// tenant:upgrade-check has nothing to say about it.
it('keeps the dashboard of Pulse central with the patterns of a config published from 1.x', function () {
    config()->set('easy-multitenancy.routes.excluded_patterns', ['api/*', 'livewire/*']);

    $provider = app()->getProvider(Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider::class);
    $patterns = (fn () => $this->excludedPatterns())->call($provider);

    $this->artisan('tenant:upgrade-check', ['--path' => [sys_get_temp_dir().'/em-no-such-folder']])
        ->doesntExpectOutputToContain('Pulse');

    expect($patterns)->toContain('pulse')->toContain('pulse/*');
});

it('stores the entries of Pulse in the central database, from a tenant', function () {
    $this->createTenant('acme');
    createPulseTables();

    Tenant::identify('acme');
    Pulse::record('tenant-entry', 'key', 1)->count();
    Pulse::ingest();
    Tenant::forget();

    expect(DB::table('pulse_entries')->where('type', 'tenant-entry')->count())->toBe(1);
});

// R7-10: the ids of users repeat from one tenant database to another.
it('tells apart the users of two tenants with the same id', function () {
    createPulseTables();

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        User::forceCreate(['name' => "admin of {$tenant}", 'email' => "admin@{$tenant}.example", 'password' => 'x']);
        Tenant::forget();
    }

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/pulse-user', function () {
        Auth::login(User::query()->firstOrFail());
        Pulse::record('user_request', (string) Pulse::resolveAuthenticatedUserId(), 1)->count();
        Pulse::ingest();

        return 'ok';
    });

    $this->get('/acme/pulse-user')->assertOk();
    $this->get('/globex/pulse-user')->assertOk();

    expect(DB::table('pulse_entries')->where('type', 'user_request')->pluck('key')->unique()->sort()->values()->all())->toBe(['acme:1', 'globex:1'])
        // After the response (Pulse's request recorders), the tenant is left.
        ->and(Tenant::current())->toBeNull()
        ->and(Pulse::resolveAuthenticatedUserId())->toBe('globex:1');
});

// The dashboard reads each user in the database of its tenant.
it('shows on the dashboard the users of the tenants', function () {
    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        User::forceCreate(['name' => "admin of {$tenant}", 'email' => "admin@{$tenant}.example", 'password' => 'x']);
        Tenant::forget();
    }

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    User::forceCreate(['name' => 'central admin', 'email' => 'admin@example.com', 'password' => 'x']);
    config()->set('auth.providers.users.model', User::class);

    $users = Pulse::resolveUsers(collect(['acme:1', 'globex:1', 1, 'gone:1']));

    expect($users->find('acme:1')->name)->toBe('admin of acme')
        ->and($users->find('globex:1')->name)->toBe('admin of globex')
        ->and($users->find(1)->name)->toBe('central admin')
        ->and($users->find('gone:1')->name)->toBe('ID: gone:1')
        ->and(Tenant::current())->toBeNull();
});

it('leaves the migration of Pulse out of tenant:migrate and tenant:run migrate', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');

    $this->app->make('migrator')->path(pulseMigrations());

    $this->artisan('tenant:migrate', ['tenant' => 'acme'])->assertExitCode(0);
    $this->artisan('tenant:run', ['artisan' => 'migrate --force'])->assertExitCode(0);

    Tenant::identify('globex');
    $tables = Schema::hasTable('pulse_entries');
    Tenant::forget();

    expect($tables)->toBeFalse()
        ->and(Schema::hasTable('pulse_entries'))->toBeFalse();
});

// R7-11: the migrations of the tenants, or of a tool, in a folder of their own.
it('leaves the central migrations of a --path out of tenant:run migrate', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');

    $this->artisan('tenant:run', ['artisan' => 'migrate --force --realpath --path='.pulseMigrations()])->assertExitCode(0);

    Tenant::identify('globex');
    $tables = Schema::hasTable('pulse_entries');
    Tenant::forget();

    expect($tables)->toBeFalse()
        ->and(Schema::hasTable('pulse_entries'))->toBeFalse();
});

// Merge of round 8: on a presence channel of a tenant the member has the id
// of its sign-in on the socket ("tenant@acme.1"), while Pulse keys the same
// user "acme:1". The authorization of the channel is a request of the user:
// Pulse records it under its own key, never under the id of the socket, and
// the channel keeps the id of the socket.
it('keys in Pulse the user authorizing a presence channel of a tenant, whose member has the id of the socket', function () {
    createPulseTables();

    foreach (['acme', 'globex'] as $tenant) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        User::forceCreate(['name' => "admin of {$tenant}", 'email' => "admin@{$tenant}.example", 'password' => 'x']);
        Tenant::forget();
    }

    config()->set('broadcasting.default', 'pusher');
    config()->set('broadcasting.connections.pusher', [
        'driver' => 'pusher', 'key' => 'pusher-key', 'secret' => 'pusher-secret', 'app_id' => '1',
        'options' => ['host' => 'pusher.test', 'port' => 443, 'scheme' => 'https'],
    ]);
    Illuminate\Support\Facades\Broadcast::channel('room.{room}', fn ($user, $room) => ['id' => $user->getKey(), 'name' => $user->name]);

    app('router')->middleware(['web', 'tenant'])->post('{tenant}/room-auth', function (Illuminate\Http\Request $request) {
        Auth::login(User::query()->firstOrFail());

        return Illuminate\Support\Facades\Broadcast::auth($request);
    });
    app('router')->getRoutes()->refreshNameLookups();

    foreach (['acme', 'globex'] as $tenant) {
        $member = json_decode($this->post("/{$tenant}/room-auth", ['channel_name' => "presence-tenant@{$tenant}.room.1", 'socket_id' => '1234.5678'])
            ->assertOk()->json('channel_data'), true);

        expect($member)->toBe(['user_id' => "tenant@{$tenant}.1", 'user_info' => ['id' => 1, 'name' => "admin of {$tenant}"]]);
    }

    Pulse::ingest();

    expect(DB::table('pulse_entries')->where('type', 'user_request')->pluck('key')->unique()->sort()->values()->all())->toBe(['acme:1', 'globex:1'])
        ->and(Tenant::current())->toBeNull();
});
