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

it('runs migrate --database on the connection given, without the migrations of other connections', function (bool $withPath) {
    $paths = $this->tenantPath.'/migrations';
    mkdir($paths);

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
    config()->set('database.connections.reports', ['driver' => 'sqlite', 'database' => $this->tenantPath.'/reports.sqlite', 'prefix' => '']);
    touch($this->tenantPath.'/reports.sqlite');

    if (! $withPath) {
        app('migrator')->path($paths);
    }

    $options = $withPath ? " --realpath --path={$paths}" : '';
    $this->artisan('tenant:run', ['artisan' => "migrate --database=reports --force{$options}", '--tenant' => ['acme']])->assertExitCode(0);

    expect(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('reports'))->toBeTrue()
        ->and(Illuminate\Support\Facades\Schema::connection('reports')->hasTable('items'))->toBeTrue()
        ->and(Illuminate\Support\Facades\Schema::connection('testing')->hasTable('central_entries'))->toBeFalse();
})->with(['with --path' => true, 'with the paths of the app' => false]);
