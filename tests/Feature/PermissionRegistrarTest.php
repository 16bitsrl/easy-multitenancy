<?php

/*
 * spatie/laravel-permission keeps the permissions and their roles in a
 * singleton bound by the package (PermissionRegistrar), loaded once from
 * "the" database. A process serving many tenants (a queue worker,
 * tenant:run, so every scheduled command) must not judge a tenant with the
 * permissions of the previous one. Round 10, from the final review (P-1).
 */

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('auth.providers.users.model', PermissionRegistrarUser::class);
    app()->register(PermissionServiceProvider::class);

    // acme: user 1 is an admin, and admins delete posts.
    // globex: user 1 is a viewer, and nobody deletes posts.
    foreach (['acme' => 'admin', 'globex' => 'viewer'] as $tenant => $roleName) {
        $this->createTenant($tenant);
        Tenant::identify($tenant);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
        });
        (require dirname((new ReflectionClass(PermissionRegistrar::class))->getFileName(), 2).'/database/migrations/create_permission_tables.php.stub')->up();

        $permission = Permission::create(['name' => 'delete posts']);
        $role = Role::create(['name' => $roleName]);

        if ($tenant === 'acme') {
            $role->givePermissionTo($permission);
        }

        PermissionRegistrarUser::query()->create(['email' => "user@{$tenant}.example"])->assignRole($role);

        Tenant::forget();
    }

    PermissionRegistrarSeen::$seen = [];
});

it('checks the permissions of each tenant in the jobs of a queue worker', function () {
    Schema::connection('testing')->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.connection', null);
    config()->set('queue.failed.driver', 'null');

    foreach (['acme', 'globex', 'acme'] as $tenant) {
        Tenant::identify($tenant);
        PermissionRegistrarJob::dispatch();
        Tenant::forget();
    }

    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    expect(PermissionRegistrarSeen::$seen)->toBe([
        'acme: user@acme.example may delete posts',
        'globex: user@globex.example may not delete posts',
        'acme: user@acme.example may delete posts',
    ]);
});

it('checks the permissions of each tenant in tenant:run', function () {
    Artisan::command('permission-registrar:check', fn () => PermissionRegistrarSeen::record());

    $this->artisan('tenant:run', ['artisan' => 'permission-registrar:check'])->assertExitCode(0);

    expect(PermissionRegistrarSeen::$seen)->toBe([
        'acme: user@acme.example may delete posts',
        'globex: user@globex.example may not delete posts',
    ]);
});

it('checks the permissions of each tenant switched to in turn, and of none outside tenants', function () {
    Tenant::identify('globex');
    PermissionRegistrarSeen::record();
    Tenant::identify('acme');
    PermissionRegistrarSeen::record();
    Tenant::forget();

    expect(PermissionRegistrarSeen::$seen)->toBe([
        'globex: user@globex.example may not delete posts',
        'acme: user@acme.example may delete posts',
    ])->and((fn () => $this->permissions)->call(app(PermissionRegistrar::class)))->toBeNull();
});

class PermissionRegistrarUser extends User
{
    use HasRoles;

    public $timestamps = false;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

class PermissionRegistrarSeen
{
    /** @var array<int, string> */
    public static array $seen = [];

    public static function record(): void
    {
        $user = PermissionRegistrarUser::query()->findOrFail(1);

        self::$seen[] = Tenant::current().': '.$user->email.' '.($user->hasPermissionTo('delete posts') ? 'may' : 'may not').' delete posts';
    }
}

class PermissionRegistrarJob implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        PermissionRegistrarSeen::record();
    }
}
