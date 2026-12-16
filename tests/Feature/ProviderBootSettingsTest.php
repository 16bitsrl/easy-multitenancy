<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/*
 * Apps read settings from their database when their service providers boot
 * (InvoiceShelf the mail server and the PDF driver, Monica its instance
 * settings). Served by a web server, a request of a tenant boots them in its
 * tenant: each tenant gets its own settings, central pages the central ones.
 * Each request below is served from scratch by PHP's web server, as by
 * PHP-FPM: the tests of an app boot it once, before their requests.
 */

beforeEach(function () {
    $this->app_path = $this->tenantPath.'/app';
    $files = new Filesystem();
    $files->copyDirectory(dirname(__DIR__).'/Fixtures/BootSettings/app', $this->app_path);
    // Not a link to the vendor folder: the test removes its folder at the end.
    $files->ensureDirectoryExists($this->app_path.'/vendor');
    $files->put($this->app_path.'/vendor/autoload.php', '<?php return require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';');

    foreach (['storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'bootstrap/cache', 'database/tenants'] as $folder) {
        $files->ensureDirectoryExists($this->app_path.'/'.$folder);
    }

    $database = function (string $path, string $host) {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec('create table settings (key varchar primary key, value varchar)');
        $pdo->prepare('insert into settings (key, value) values (?, ?)')->execute(['mail_host', $host]);
    };

    $database($this->app_path.'/database/central.sqlite', 'central-smtp');
    $database($this->app_path.'/database/tenants/acme.sqlite', 'acme-smtp');
    $database($this->app_path.'/database/tenants/globex.sqlite', 'globex-smtp');

    $this->env = [
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'true',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $this->app_path.'/database/central.sqlite',
        'TENANT_DB_PATH' => $this->app_path.'/database/tenants',
        'SESSION_DRIVER' => 'file',
        'CACHE_STORE' => 'file',
        'LOG_CHANNEL' => 'single',
    ];

    $this->server = null;

    $this->serve = function (array $env = []) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->server = Process::path($this->app_path)
            ->env([...$this->env, ...$env])
            ->start([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', 'public', 'public/index.php']);

        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }

        return fn (string $path): Response => Http::withoutRedirecting()->get('http://127.0.0.1:'.$port.$path);
    };
});

afterEach(function () {
    $this->server?->stop();
});

it('boots the providers of a tenant request in the tenant', function () {
    $get = ($this->serve)();

    expect($get('/acme/setting')->body())->toBe('setting:acme-smtp mail:acme-smtp tenant:acme identified:1 switched:1 db:acme-smtp')
        ->and($get('/globex/setting')->body())->toBe('setting:globex-smtp mail:globex-smtp tenant:globex identified:1 switched:1 db:globex-smtp')
        ->and($get('/central')->body())->toBe('setting:central-smtp mail:central-smtp tenant:none identified:0 switched:0 db:central-smtp');
});

it('boots them in the tenant with the configuration and the routes cached', function () {
    Process::path($this->app_path)->env($this->env)->run([PHP_BINARY, 'artisan', 'config:cache'])->throw();
    Process::path($this->app_path)->env($this->env)->run([PHP_BINARY, 'artisan', 'route:cache'])->throw();

    $get = ($this->serve)();

    expect($get('/acme/setting')->body())->toBe('setting:acme-smtp mail:acme-smtp tenant:acme identified:1 switched:1 db:acme-smtp')
        ->and($get('/central')->body())->toBe('setting:central-smtp mail:central-smtp tenant:none identified:0 switched:0 db:central-smtp');
});

it('keeps the tenants unknown, their missing pages and their public files as they were', function () {
    $get = ($this->serve)();

    expect($get('/initech/setting')->status())->toBe(404)
        ->and($get('/acme/missing')->status())->toBe(404)
        ->and($get('/acme/robots.txt')->body())->toBe("User-agent: *\n")
        ->and($get('/acme/setting')->body())->toContain('tenant:acme');
});

it('opens the session of the tenant', function () {
    $get = ($this->serve)();

    $cookie = collect($get('/acme/session')->headers()['Set-Cookie'])->first(fn (string $cookie) => str_contains($cookie, 'session_acme='));

    expect($cookie)->toContain('path=/acme');
});

it('runs the work left for after the response in the tenant, with its settings', function () {
    $get = ($this->serve)();

    $get('/acme/defer');

    expect(file_get_contents($this->app_path.'/deferred.txt'))->toBe('acme mail:acme-smtp');
});

it('leaves central the central routes starting with the name of a tenant', function () {
    copy($this->app_path.'/database/tenants/acme.sqlite', $this->app_path.'/database/tenants/shared.sqlite');

    $get = ($this->serve)();

    expect($get('/shared/info')->body())->toContain('tenant:none identified:0 switched:0 db:central-smtp')
        ->and(file_get_contents($this->app_path.'/storage/logs/laravel.log'))
        ->toContain('the central route shared/info answered a path starting with the name of the tenant shared');
});

it('gives the central connection the central database in tenant requests', function () {
    $get = ($this->serve)(['TENANT_CENTRAL_ENABLED' => 'true']);

    expect($get('/acme/probe')->json())->toMatchArray([
        'tenant' => 'acme',
        'central_db' => 'central.sqlite',
        'central_value' => 'central-smtp',
    ]);
});

it('scopes to the tenant the disks and the settings the providers add or change while booting', function () {
    $get = ($this->serve)();

    expect($get('/acme/probe')->json())->toMatchArray([
        'media_root' => '/storage/app/media/tenants/acme/',
        'public_root' => '/storage/app/public/tenants/acme',
        'public_url' => 'https://cdn.example/acme-smtp/tenants/acme',
        'session_cookie' => 'boot_session_acme',
    ]);
});

// telescope:pause and the pause button of the dashboard keep their flag in the
// central cache; Telescope reads it while booting.
it('keeps Telescope paused in tenant requests', function () {
    $env = ['BOOT_SETTINGS_TELESCOPE' => '1'];
    $artisan = fn (array $arguments) => Process::path($this->app_path)->env([...$this->env, ...$env])->run([PHP_BINARY, 'artisan', ...$arguments])->throw();
    $requests = fn () => (int) (new PDO('sqlite:'.$this->app_path.'/database/central.sqlite'))->query("select count(*) from telescope_entries where type = 'request'")->fetchColumn();

    $artisan(['migrate', '--force', '--realpath', '--path='.dirname(__DIR__, 2).'/vendor/laravel/telescope/database/migrations']);
    $get = ($this->serve)($env);

    $get('/acme/setting');
    expect($requests())->toBe(1);

    $artisan(['telescope:pause']);
    $get('/acme/setting');
    $get('/central');

    expect($requests())->toBe(1);
});

it('boots the providers outside tenants when turned off', function () {
    $get = ($this->serve)(['TENANT_IDENTIFY_BEFORE_BOOT' => 'false']);

    expect($get('/acme/setting')->body())->toBe('setting:central-smtp mail:central-smtp tenant:acme identified:1 switched:1 db:acme-smtp');
});
