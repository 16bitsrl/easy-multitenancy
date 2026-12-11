<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    Artisan::command('posts:add {title}', function (string $title) {
        if (Tenant::current() === 'broken') {
            $this->error('Something went wrong');

            return 1;
        }

        Post::create(['title' => $title]);
        $this->line('added to '.Tenant::current());

        return 0;
    });

    $this->createTenant('acme');
    $this->createTenant('globex');
});

function postsOf(string $tenant): array
{
    Tenant::identify($tenant);
    $titles = Post::pluck('title')->all();
    Tenant::forget();

    return $titles;
}

it('runs an artisan command once in every tenant', function () {
    $this->artisan('tenant:run', ['artisan' => 'posts:add hello'])
        ->expectsOutputToContain('added to acme')
        ->expectsOutputToContain('added to globex')
        ->assertExitCode(0);

    expect(postsOf('acme'))->toBe(['hello'])
        ->and(postsOf('globex'))->toBe(['hello'])
        ->and(Tenant::current())->toBeNull();
});

it('runs only in the tenants given with --tenant', function () {
    $this->artisan('tenant:run', ['artisan' => 'posts:add hello', '--tenant' => ['globex']])
        ->assertExitCode(0);

    expect(postsOf('acme'))->toBe([])
        ->and(postsOf('globex'))->toBe(['hello']);
});

it('keeps going when a tenant fails and reports it at the end', function () {
    $this->createTenant('broken');

    $this->artisan('tenant:run', ['artisan' => 'posts:add hello'])
        ->expectsOutputToContain('Failed in: broken')
        ->assertExitCode(1);

    expect(postsOf('acme'))->toBe(['hello'])
        ->and(postsOf('globex'))->toBe(['hello']);
});

it('refuses unknown tenants before running anything', function () {
    $this->artisan('tenant:run', ['artisan' => 'posts:add hello', '--tenant' => ['acme', 'ghost']])
        ->expectsOutputToContain("Tenant 'ghost' does not exist.")
        ->assertExitCode(1);

    expect(postsOf('acme'))->toBe([]);
});

it('reads the command as a shell does, keeping the backslashes of class names', function (string $command, string $title) {
    $this->artisan('tenant:run', ['artisan' => $command, '--tenant' => ['acme']])->assertExitCode(0);

    expect(postsOf('acme'))->toBe([$title]);
})->with([
    'double quotes' => ['posts:add "App\Models\Song"', 'App\Models\Song'],
    'single quotes' => ["posts:add 'App\\Models\\Song'", 'App\Models\Song'],
    'unquoted' => ['posts:add App\Models\Song', 'App\Models\Song'],
    'escaped backslashes' => ['posts:add "App\\\\Models\\\\Song"', 'App\Models\Song'],
    'spaces' => ['posts:add "two words"', 'two words'],
    'escaped quote' => ['posts:add "say \"hi\""', 'say "hi"'],
    'quote inside single quotes, as escapeshellarg() writes it' => ["posts:add 'it'\\''s'", "it's"],
    'option value' => ['posts:add --no-interaction "a\b"', 'a\b'],
]);

// Every tenant runs in one process: what the command object or a scoped
// service keeps from a tenant must not be served to the next one, as when
// each tenant ran the command in a process of its own.
it('runs the command of each tenant on a fresh command object and fresh scoped services', function () {
    foreach (['acme' => 'Acme post', 'globex' => 'Globex post'] as $tenant => $title) {
        Tenant::identify($tenant);
        Post::create(['title' => $title]);
        Tenant::forget();
    }

    $this->app->scoped('report.settings', fn () => (object) ['title' => Post::query()->value('title')]);

    $command = new class () extends Command {
        protected $signature = 'report:titles';

        /** @var array<int, string>|null */
        protected ?array $titles = null;

        public function handle(): int
        {
            $this->titles ??= Post::query()->pluck('title')->all();

            $this->line(Tenant::current().' property='.implode(',', $this->titles).' scoped='.app('report.settings')->title);

            return self::SUCCESS;
        }
    };

    $this->app->make(Kernel::class)->registerCommand($command);

    $output = new BufferedOutput();
    Artisan::call('tenant:run', ['artisan' => 'report:titles'], $output);

    expect($output->fetch())
        ->toContain('acme property=Acme post scoped=Acme post')
        ->toContain('globex property=Globex post scoped=Globex post');

    // The command registered by the app is the one it registered.
    expect(Artisan::all()['report:titles'])->toBe($command);
});

// R7-19: a singleton of the app reading "the settings of the app" once, as
// each command ran in a process of its own before.
it('does not serve the singletons resolved in a tenant to the next ones', function () {
    foreach (['acme', 'globex'] as $tenant) {
        Tenant::identify($tenant);
        Post::create(['title' => "Settings of {$tenant}"]);
        Tenant::forget();
    }

    app()->singleton('settings', fn () => (object) ['site' => Post::query()->value('title')]);

    $seen = [];
    Artisan::command('report:settings', function () use (&$seen) {
        $seen[] = Tenant::current().' => '.app('settings')->site;
    });

    $this->artisan('tenant:run', ['artisan' => 'report:settings'])->assertExitCode(0);

    expect($seen)->toBe(['acme => Settings of acme', 'globex => Settings of globex']);
});

// The app's singletons building a client of a library from the settings of
// the tenant (a Stripe client with the tenant's key).
it('does not serve the clients the app built in a tenant to the next ones', function () {
    config()->set('services.stripe.secret', 'sk_platform');
    Illuminate\Support\Facades\Event::listen(Bit16\EasyMultitenancy\Events\TenantIdentified::class, fn ($event) => config()->set('services.stripe.secret', "sk_live_{$event->tenant}"));
    app()->singleton('stripe', fn () => new Illuminate\Support\Fluent(['key' => config('services.stripe.secret')]));

    $seen = [];
    Artisan::command('report:stripe', function () use (&$seen) {
        $seen[] = Tenant::current().' => '.app('stripe')->key;
    });

    $this->artisan('tenant:run', ['artisan' => 'report:stripe'])->assertExitCode(0);

    expect($seen)->toBe(['acme => sk_live_acme', 'globex => sk_live_globex']);
});

it('does not serve the services of the app bound by class name in a tenant to the next ones', function () {
    app()->singleton(RunCommandSiteSettings::class);

    $seen = [];
    Artisan::command('report:site', function () use (&$seen) {
        $seen[] = app(RunCommandSiteSettings::class)->tenant;
    });

    $this->artisan('tenant:run', ['artisan' => 'report:site'])->assertExitCode(0);

    expect($seen)->toBe(['acme', 'globex']);
});

it('keeps the singletons of the framework and of libraries for the next tenants', function () {
    app()->singleton(Illuminate\Support\Fluent::class);

    $seen = [];
    Artisan::command('report:shared', function () use (&$seen) {
        $seen[] = spl_object_id(app(Illuminate\Support\Fluent::class));
    });

    $this->artisan('tenant:run', ['artisan' => 'report:shared'])->assertExitCode(0);

    expect($seen)->toHaveCount(2)
        ->and($seen[0])->toBe($seen[1]);
});

it('gives the caller fresh scoped services and facades, not those of the last tenant', function () {
    $this->app->scoped('report.scope', fn () => (object) ['tenant' => Tenant::current() ?? 'central']);
    app()->singleton('settings', fn () => (object) ['tenant' => Tenant::current() ?? 'central']);

    // A scoped service of a library.
    $this->app->scoped(Illuminate\Support\Fluent::class);
    $inTenants = [];

    Artisan::command('report:scope', function () use (&$inTenants) {
        app('report.scope');
        RunCommandSettings::getFacadeRoot();
        $inTenants[] = app(Illuminate\Support\Fluent::class);
    });

    $this->artisan('tenant:run', ['artisan' => 'report:scope'])->assertExitCode(0);

    expect(app('report.scope')->tenant)->toBe('central')
        ->and(app(Illuminate\Support\Fluent::class))->not->toBeIn($inTenants)
        ->and(RunCommandSettings::getFacadeRoot()->tenant)->toBe('central');
});

it('gives the caller its scoped services of libraries through their facades too', function () {
    $this->app->scoped(Illuminate\Support\Fluent::class);
    $caller = RunCommandFluent::getFacadeRoot();

    Artisan::command('report:fluent', function () {
        RunCommandFluent::getFacadeRoot();
    });

    $this->artisan('tenant:run', ['artisan' => 'report:fluent'])->assertExitCode(0);

    expect(RunCommandFluent::getFacadeRoot())->toBe($caller)->toBe(app(Illuminate\Support\Fluent::class));
});

// R7-7: tenant:run called by the app from a tenant (a job, a page).
it('gives the tenant it was called from back, as it was', function () {
    Artisan::command('noop', fn () => 0);
    config()->set('services.example.key', 'central');
    $this->app->scoped('job.state', fn () => new stdClass());

    Tenant::identify('globex');
    config()->set('mail.from.address', 'set-by-the-job@globex.example');
    app('job.state')->step = 'before tenant:run';

    Artisan::call('tenant:run', ['artisan' => 'noop', '--tenant' => ['acme']]);

    $after = [Tenant::current(), config('mail.from.address'), app('job.state')->step ?? 'lost'];
    Tenant::forget();

    expect($after)->toBe(['globex', 'set-by-the-job@globex.example', 'before tenant:run']);
});

function writeMigrationsOfThreeConnections(string $paths, string $databases): void
{
    if (! is_dir($paths)) {
        mkdir($paths);
    }

    foreach (['reports' => "'reports'", 'items' => 'null', 'central_entries' => "'testing'"] as $table => $connection) {
        file_put_contents($paths."/2026_01_01_000000_create_{$table}_table.php", <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Migration
            {
                protected \$connection = {$connection};

                public function up(): void
                {
                    Schema::connection(\$this->connection)->create('{$table}', fn (Blueprint \$table) => \$table->id());
                }
            };
            PHP);
    }

    // A database of the tenant for its reports, set by the app.
    $database = $databases.'/reports.sqlite';
    config()->set('database.connections.reports', ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']);
    touch($database);
}

it('runs migrate --database on the connection given, without the migrations of other connections', function (string $how) {
    // A path relative to the app, as given on the command line.
    $relative = 'database/run-command-'.getmypid();
    $paths = $how === 'relative path' ? base_path($relative) : $this->tenantPath.'/migrations';
    writeMigrationsOfThreeConnections($paths, $this->tenantPath);
    $this->beforeApplicationDestroyed(fn () => (new Illuminate\Filesystem\Filesystem())->deleteDirectory(base_path($relative)));

    $options = match ($how) {
        'realpath' => " --realpath --path={$paths}",
        'realpath, path apart' => " --realpath --path {$paths}",
        'relative path' => " --path={$relative}",
        'paths of the app' => '',
    };

    if ($how === 'paths of the app') {
        app('migrator')->path($paths);
    }

    $this->artisan('tenant:run', ['artisan' => "migrate --database=reports --force{$options}", '--tenant' => ['acme']])->assertExitCode(0);

    expect(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('reports'))->toBeTrue()
        ->and(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('items'))->toBeTrue()
        ->and(Illuminate\Support\Facades\Schema::connection('testing')->hasTable('central_entries'))->toBeFalse();
})->with(['realpath', 'realpath, path apart', 'relative path', 'paths of the app']);

it('runs migrate:fresh in every tenant without the migrations of other connections', function () {
    $paths = $this->tenantPath.'/migrations';
    writeMigrationsOfThreeConnections($paths, $this->tenantPath);

    $this->artisan('tenant:run', ['artisan' => "migrate:fresh --database=reports --force --realpath --path={$paths}"])->assertExitCode(0);

    expect(Illuminate\Support\Facades\Schema::connection('testing')->hasTable('central_entries'))->toBeFalse();
});

it('keeps leaving out the migrations the app leaves out', function () {
    $paths = $this->tenantPath.'/migrations';
    writeMigrationsOfThreeConnections($paths, $this->tenantPath);
    $withoutMigrations = new ReflectionProperty(Illuminate\Database\Migrations\Migrator::class, 'withoutMigrations');
    Illuminate\Database\Migrations\Migrator::withoutMigrations(['2026_01_01_000000_create_items_table']);

    try {
        $this->artisan('tenant:run', ['artisan' => "migrate --database=reports --force --realpath --path={$paths}", '--tenant' => ['acme']])->assertExitCode(0);

        expect(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('reports'))->toBeTrue()
            ->and(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('items'))->toBeFalse()
            ->and($withoutMigrations->getValue())->toBe(['2026_01_01_000000_create_items_table']);
    } finally {
        Illuminate\Database\Migrations\Migrator::withoutMigrations([]);
    }
});

class RunCommandSettings extends Illuminate\Support\Facades\Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'settings';
    }
}

class RunCommandFluent extends Illuminate\Support\Facades\Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Illuminate\Support\Fluent::class;
    }
}

class RunCommandSiteSettings
{
    public ?string $tenant;

    public function __construct()
    {
        $this->tenant = Tenant::current();
    }
}
