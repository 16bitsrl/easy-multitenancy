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
