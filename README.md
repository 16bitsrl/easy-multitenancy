# Easy Multitenancy for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/16bit/easy-multitenancy.svg?style=flat-square)](https://packagist.org/packages/16bit/easy-multitenancy)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/16bitsrl/easy-multitenancy/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/16bitsrl/easy-multitenancy/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/16bitsrl/easy-multitenancy/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/16bitsrl/easy-multitenancy/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/16bit/easy-multitenancy.svg?style=flat-square)](https://packagist.org/packages/16bit/easy-multitenancy)

A simple, drop-in Laravel package for database-per-tenant multitenancy using SQLite. Perfect for SaaS applications where each tenant gets their own isolated SQLite database with automatic URL-based tenant identification and seamless database switching.

## Requirements

- PHP 8.4 or later
- Laravel 13
- The app's migrations must run on SQLite: each tenant has a SQLite database, created and migrated
  with them. An app written for MySQL or PostgreSQL only (BookStack: raw `ALTER TABLE ... ENGINE`,
  `NOT NULL` columns added without a default, columns dropped with their index) cannot create a
  tenant until its migrations are made portable. `tenant:create` names the migration that failed;
  `tenant:upgrade-check` notes the raw SQL that only MySQL or PostgreSQL run (`ENGINE =`,
  `FULLTEXT`, `ALTER COLUMN`, ...), outside comments, `try` blocks, `down()` and migrations that
  check `DB::getDriverName()`. It cannot tell the rest without running the migrations, which it
  never does: the schema builder writes SQL for SQLite, and what SQLite refuses there only shows
  when a tenant is created. The same goes for queries of the app written for another database.

If the app's `composer.json` pins an older PHP in `config.platform.php` (to stay installable on
PHP 8.3, as Koel does), `composer require` refuses the package: raise the pin to 8.4 once the
servers run it.

Upgrading from 1.x or 0.x? See [UPGRADE.md](UPGRADE.md) and run `php artisan tenant:upgrade-check`.
Installing it for the first time, run it too: before any tenant exists it lists what to review for
the app to work in tenants, without failing.

## Installation

```bash
composer require 16bit/easy-multitenancy
php artisan tenant:create acme
```

That is all: every route of the app now answers under `/{tenant}` (`/acme/login`,
`/acme/dashboard`), with its own database, session, cache and files, and `/` shows a tenant picker.
Your existing tests keep passing (see [Testing Your Application](#testing-your-application)).

### What changes in the app

- **Routes.** Every web route gets the `{tenant}` prefix, including the app's `/`, which becomes each
  tenant's root page (`/acme`). `/` itself serves the package's tenant picker, unless you declare a
  central `/` with `Tenant::centralRoutes()`. The API is a tenant route too (`/acme/api/...`), so
  it works on the tenant's data. `up`, Horizon, Telescope, Pulse, `/.well-known/*` and asset URLs (`*.js`,
  `*.css`) stay central. A route that already has its own
  `{tenant}` parameter, such as a Filament panel with tenancy (`app/{tenant}`), keeps it and gets the
  tenant segment as `{_tenant}` (`/acme/app/{team}`).
- **URLs.** `route()` and `url()` add the current tenant. Outside a tenant (a central page, a job
  without tenant), `route()` to a tenant page links the tenant picker, which continues to that page
  once the tenant is chosen (`/?to=%2Flogin`); `route('login', 'acme')` links acme's page.
- **Data.** Each tenant has a SQLite database in `database/tenants`, migrated with the app's
  migrations. Sessions, every cache store, the `local` and `public` disks (and the app's other local
  disks in `storage/` or with a `url`), Sanctum tokens and Scout indexes are scoped to the tenant. Queued jobs run in
  the tenant that dispatched them, scheduled tasks in every tenant. Database sessions stay in the
  tenant database, or on the central connection when enabled (one cookie per tenant).
- **Settings read at boot.** A web request of a tenant is in the tenant before the app's service
  providers boot, so the settings they read from the database (mail server, PDF driver, instance
  settings) are the tenant's; central pages read the central ones (but those starting with the name
  of a tenant). See [Limitations](#limitations)
  for queue workers and the other processes that boot once.
- **Paths.** In a tenant the request path starts with the tenant (`acme/api/users`):
  `$request->is('api/*')` and `str_starts_with($request->path(), 'api/')` no longer match;
  `tenant:upgrade-check` flags these checks. The callback deciding which errors are JSON
  (`$exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*'))`) keeps working: it
  is also asked with the path without the tenant.
- **Cookies.** The session, `XSRF-TOKEN` and remember-me cookies of a tenant use the tenant path
  (`/acme`, under the folder or prefix of the app's URLs), so one browser can stay logged in to
  several tenants. The app's own cookies keep their path.
- **Frontend.** Laravel's Inertia starter kits (React, Vue) work as they are: Wayfinder's routes,
  server-side rendering, `@laravel/passkeys`, Echo (Pusher, Reverb) and Ziggy follow the tenant of
  the page. Single page apps served by Laravel (Vue with vue-router, Angular) work under the tenant
  too: the fixed paths their scripts call (`/api/v1/users`, `/login`) go to the tenant of the page,
  and their router starts at `/acme/`. See [Single page apps](#single-page-apps). Run
  `npm run build` (or restart `npm run dev`) once after installing. See
  [Inertia, Wayfinder and SSR](#inertia-wayfinder-and-ssr).
- **Tenant names.** Names taken by a path the app serves (`api`, `build`, the first segment of a
  route such as `settings`, `register`, `user`) are rejected by `tenant:create`.

### Configuration (optional)

Nothing needs configuring. To change the defaults, publish the config file:

```bash
php artisan vendor:publish --tag="easy-multitenancy-config"
```

This is the contents of the published config file:

```php
return [

    'database' => [
        'path' => env('TENANT_DB_PATH', database_path('tenants')),
        'connection' => env('TENANT_DB_CONNECTION', 'tenant'),
        'extension' => '.sqlite',
    ],

    /*
     * Optional "central" (landlord) connection. When enabled, a stable
     * connection name is registered pointing at the application's default
     * connection as it was at boot time. Models using the
     * `UsesCentralConnection` trait (or `$connection = 'central'`) always
     * query the central database, even while a tenant is active.
     */
    'central' => [
        'enabled' => env('TENANT_CENTRAL_ENABLED', false),
        'connection' => env('TENANT_CENTRAL_CONNECTION', 'central'),

        // Serve a default central home (tenant picker) at "/" when the app
        // has not defined its own root route. Publish the view to customize it.
        'default_home' => env('TENANT_CENTRAL_DEFAULT_HOME', true),

        // Tenant names one client (IP address) can try on the default central
        // home per minute: each answer tells whether a tenant exists. 0 turns
        // the limit off.
        'picker_attempts' => (int) env('TENANT_PICKER_ATTEMPTS', 20),
    ],

    'cache' => [
        'prefix_enabled' => env('TENANT_CACHE_PREFIX', true),
    ],

    'session' => [
        'suffix_enabled' => env('TENANT_SESSION_SUFFIX', true),

        // Database sessions are kept in the tenant database, or on the
        // central connection when enabled, each tenant with its own cookie.
        // Set to true to keep them in the tenant database also with a central
        // connection, and to use the "database" session driver in tenants
        // (each tenant database then needs the sessions table).
        'use_tenant_db' => env('TENANT_SESSION_USE_DB', false),
    ],

    'storage' => [
        // Give each tenant its own folder inside the disks below: a directory
        // for local disks, an object prefix for remote ones such as S3.
        'suffix_enabled' => env('TENANT_STORAGE_SUFFIX', true),
        'path' => env('TENANT_STORAGE_PATH', 'tenants'),
        'disks' => ['local', 'public'],

        // Give a tenant folder to the app's other local disks too: those in
        // storage/ and those building the URLs of their files ("url"). Local
        // disks elsewhere (files shipped with the code, or files in public/
        // whose URLs the app builds itself) are left shared. A local disk in
        // public/ without a "url" stays shared even when listed above: the
        // web server serves its files at the paths the app links itself.
        'other_local_disks' => env('TENANT_STORAGE_LOCAL_DISKS', true),
    ],

    'context' => [
        // Configuration a tenant may change at runtime (a sender or mail
        // credentials read from its settings) put back when the tenant is
        // left, so the next tenant served by the same process (queue
        // workers, Octane, tenant:run, the scheduler) does not inherit it.
        // What the listeners of TenantIdentified and DatabaseSwitched set is
        // put back, and the keys they add removed (but for new top-level
        // keys while they load a service provider: its configuration,
        // merged once); the rest stays as the app set it. Keys in dot
        // notation: add the ones the app sets for each tenant elsewhere
        // ('services.stripe'); [] puts back only what the listeners set.
        'restored_config' => ['mail'],
    ],

    // Track recently visited tenants in a shared cookie (readable via Tenant::getRecentTenants()).
    'track_recent_tenants' => env('TENANT_TRACK_RECENT', false),

    'recent_tenants' => [
        'cookie' => env('TENANT_RECENT_COOKIE', 'em_recent_tenants'),
        'max' => (int) env('TENANT_RECENT_MAX', 5),
        'lifetime' => (int) env('TENANT_RECENT_LIFETIME', 43200), // minutes (~30 days)
    ],

    'queue' => [
        // Automatically inject the current tenant into queued jobs and restore it on processing.
        'tenant_aware' => env('TENANT_QUEUE_AWARE', true),

        // Strict mode: fail jobs whose tenant no longer exists at processing time.
        'strict_mode' => env('TENANT_QUEUE_STRICT', true),

        // Verbose logging for queue tenant injection.
        'debug_logging' => env('TENANT_QUEUE_DEBUG', false),

        // Jobs that must NOT receive tenant context (exact class names).
        'excluded_jobs' => [
            // \App\Jobs\BackupAllTenants::class,
        ],

        // Pattern-based exclusions (Str::is wildcards against the job class).
        'excluded_patterns' => [
            // 'App\\Jobs\\System\\*',
        ],

        // Jobs implementing this interface are excluded from tenant injection.
        'exclusion_interface' => \Bit16\EasyMultitenancy\Contracts\GlobalJob::class,
    ],

    'schedule' => [
        // Run the scheduled tasks (schedule:run) in every tenant: before the
        // package they worked on the app's database, now each tenant's.
        // Artisan commands run through tenant:run, callbacks and jobs in each
        // tenant in turn. Mark a task with ->inCentral() to run it once
        // outside tenants, or with ->everyTenant() to run a command listed
        // below in every tenant.
        'tenant_aware' => env('TENANT_SCHEDULE_AWARE', true),

        // Commands of the infrastructure, run once outside tenants (Str::is
        // patterns against the command name).
        'central_commands' => [
            'tenant:*',
            'schedule:*',
            'queue:*',
            'horizon:*',
            'telescope:*',
            'pulse:*',
            // cashier:webhook creates the endpoint of the account, the
            // central /stripe/webhook.
            'cashier:*',
            'backup:*',
            'octane:*',
            'reverb:*',
            'nightwatch:*',
            'db:monitor',
            'health:*',
            'schedule-monitor:*',
            'up',
            'down',
            'optimize*',
            'config:*',
            'route:*',
            'view:*',
            'event:*',
        ],
    ],

    'broadcasting' => [
        // The events of each tenant are broadcast on its own channels
        // ("private-tenant@acme.orders.1"); in a tenant, only the channels of
        // that tenant are authorized. Public channels stay public.
        //
        // The start of the channel names of every tenant, before the tenant
        // and a dot. Outside tenants, channels starting with it are refused.
        // An empty value falls back to 'tenant@'.
        'channel_prefix' => env('TENANT_BROADCASTING_CHANNEL_PREFIX', 'tenant@'),

        // With a Pusher or Reverb connection, a small script on tenant pages
        // lets Echo keep the names of the app without tenants: on the
        // WebSocket of the app's key it adds the tenant to the channels, and
        // sends the channel authorizations to the tenant.
        'echo_script' => env('TENANT_BROADCASTING_ECHO_SCRIPT', true),
    ],

    'frontend' => [
        // A small script on tenant pages sends the paths the page's scripts
        // call without the tenant ("/api/users", "/login", with fetch() or
        // XMLHttpRequest, any method) to the tenant of the page, but for the
        // files of public/ and the central routes. The routers of single
        // page apps that read the <base> of the document (vue-router's
        // createWebHistory(), Angular) get the tenant as the start of the
        // app, without a <base> element in the page or with one at its root
        // ("/").
        'tenant_paths' => env('TENANT_FRONTEND_PATHS', true),
    ],

    'seeders' => [
        'on_create' => [
            // eventual Seeder to run after new tenant database creation
        ],
    ],

    // A web request of a tenant (its first segment) is in the tenant before
    // the app's service providers boot, so settings they read from the
    // database are the tenant's. Set to false to boot them outside tenants,
    // as in 2.0.
    'identify_before_boot' => env('TENANT_IDENTIFY_BEFORE_BOOT', true),

    'routes' => [
        'parameter' => 'tenant',
        'middleware' => ['web'],
        'auto_prefix' => env('TENANT_AUTO_PREFIX_ROUTES', true),
        // Route names to keep central (unprefixed). The app's "/" is not one of
        // them: it becomes each tenant's root page, "/" itself shows the
        // tenant picker. Declare central pages with Tenant::centralRoutes().
        'excluded_routes' => [
            //
        ],
        // The app's API ("api/*") is not here: it works on the data of the
        // tenant, at /{tenant}/api/..., like the pages calling it. Keep an API
        // central with Tenant::centralRoutes() or by adding 'api/*' here.
        'excluded_patterns' => [
            'up',
            'horizon*',
            'telescope*',
            'pulse',
            'pulse/*',
            '_debugbar/*',
            '_boost/*',
            // Well-known URLs (RFC 8615) belong to the root of the site.
            '.well-known/*',
            // Livewire's testing harness registers a temporary route here for
            // the initial render; prefixing it would break component tests.
            'livewire-unit-test-endpoint/*',
            '*.js',
            '*.css',
            '*.map',
        ],
    ],

    'testing' => [
        // While PHPUnit or Pest runs, only tests using the
        // Bit16\EasyMultitenancy\Testing\InteractsWithTenants trait get tenant
        // routes. The app's other tests see the app as it was before the
        // package was installed (no tenant segment, default database), so they
        // keep passing unchanged. Set to false to prefix routes in every test.
        'tenants_only_with_trait' => true,
    ],

];
```

## Limitations

Read this before running the package in production.

**Laravel Octane is not supported.** The package resets its own state between the requests, tasks
and ticks of an Octane worker, but this has only been tested with a simulated worker, never with a
real Octane server (Swoole, RoadRunner or FrankenPHP). Serve the app with PHP-FPM, or any server that
starts each request from scratch. If you run it under Octane anyway, you do so at your own risk, and
the limit below applies to every web request too.

**Singletons bound by libraries are shared between tenants in processes that serve many of them.**
Queue workers (Horizon included), `tenant:run` and the scheduler serve one tenant after the other in
the same PHP process. Between two tenants the package rebuilds everything it knows depends on the
tenant: database, cache, session, disks, mail, queue, the configuration set for the tenant, the
singletons the app itself binds (`singleton()`, `scoped()` in your own code) and the permissions of
`spatie/laravel-permission`. It cannot know what a library keeps for itself: a library that builds
its client the first time it is used, with a setting of the tenant (an API key read from the
tenant's database or configuration), keeps that client, and the next tenant served by the same
worker uses the first tenant's client.

Web requests under PHP-FPM serve one tenant each and are not affected; queued jobs, `tenant:run` and
scheduled tasks are. If a library you use per tenant works this way, do one of these:

```php
// In AppServiceProvider::register(): bind it yourself, so it is rebuilt for each tenant.
$this->app->singleton(\Vendor\Library\Client::class, fn () => new \Vendor\Library\Client(config('services.library.key')));

// Or, in AppServiceProvider::boot(): forget it each time a tenant is entered.
Event::listen(\Bit16\EasyMultitenancy\Events\TenantIdentified::class,
    fn () => app()->forgetInstance(\Vendor\Library\Client::class));
```

**Settings read while the app boots are those of the first context in processes that boot once.**
Some apps read settings from their database in the `boot()` of a service provider and put them in
the configuration (a mail server, a PDF driver, the disk of uploads). A web request served by PHP-FPM
boots the app in the tenant of its URL (the first segment, when it is an existing tenant), so those
providers read the tenant's settings; central pages boot outside tenants. Queue workers (Horizon
included), `tenant:run`, the scheduler and Octane boot the app once, outside tenants, and then serve
one tenant after the other: those providers have read the central database, and every tenant they
serve gets the central settings. The tests of the app boot it once too, before their requests. If
your app reads settings at boot, apply them each time a tenant is entered as well:

```php
// In AppServiceProvider::boot(): read them again in each tenant.
$this->app->make(\App\Settings::class)->apply();

Event::listen(\Bit16\EasyMultitenancy\Events\TenantIdentified::class,
    fn () => $this->app->make(\App\Settings::class)->apply());
```

List the configuration keys they set in `context.restored_config` (`['mail', 'pdf']`), so the next
tenant does not keep them. A central route whose first segment is also the name of a tenant (a
tenant created before the route) boots in that tenant, then runs outside it: its page gets the
settings the providers read from the tenant's database, while the keys of `context.restored_config`
are back to the central ones. The package logs a warning when it happens and `tenant:upgrade-check`
lists these tenants: rename the tenant or the route, or set `identify_before_boot` to `false` to boot
every web request outside tenants, as in 2.0.

## Features

- **Database-per-tenant architecture** using SQLite
- **Automatic route prefixing** with tenant identification
- **Seamless database switching** based on URL
- **Tenant-isolated storage, cache, and sessions**
- **Automatic tenant injection** for queued jobs
- **Artisan commands** for tenant management
- **Events** for tenant lifecycle hooks
- **Custom URL generator** for tenant-aware routing

## Usage

### Creating a Tenant

```bash
# Interactive creation with prompts
php artisan tenant:create

# Create with specific name
php artisan tenant:create acme

# Create without user
php artisan tenant:create acme --no-user
```

Tenant identifiers are 2-63 characters of lowercase letters, numbers and single hyphens, not
starting or ending with a hyphen (`acme`, `acme-corp`). Names that collide with paths the app
already serves (`api`, `up`, `horizon`, the first segment of the app's routes, tenant ones included)
are rejected.

### Listing Tenants

```bash
php artisan tenant:list
```

### Running Migrations

```bash
# Migrate specific tenant
php artisan tenant:migrate acme

# Migrate with fresh (drop all tables)
php artisan tenant:migrate acme --fresh

# Migrate and seed
php artisan tenant:migrate acme --seed

# Migrate all tenants
php artisan tenant:migrate-all
```

### Seeding Databases

```bash
# Seed specific tenant
php artisan tenant:seed acme

# Seed with specific seeder class
php artisan tenant:seed acme --class=DatabaseSeeder

# Seed all tenants
php artisan tenant:seed-all
```

Seeders run in the tenant, without a request: `route()` and `url()` still include the tenant, also
when a parameter `tenant` is passed empty (as Filament's `Resource::getUrl()` does). When a seeder
fails, the command prints the error and exits with a failure code; the rows written before the error
stay in the tenant database, and the command prints how to seed it again from an empty database.

### Running a Command in Every Tenant

```bash
# Every tenant
php artisan tenant:run "reports:send --daily"

# Only some tenants
php artisan tenant:run "reports:send --daily" --tenant=acme --tenant=globex
```

The command runs once per tenant, with that tenant's database, cache and disks. If it fails in a
tenant, the others still run and `tenant:run` exits with a failure listing them. The command is read
as a shell reads it: quote arguments with spaces or backslashes
(`tenant:run "scout:import 'App\Models\Post'"`). Each tenant gets its own instances of the app's
singletons (what the app binds with `singleton()` or `scoped()`, clients of libraries built with the
tenant's settings included), as in a request, and their event listeners are called on the
instance of the tenant; the singletons libraries bind are shared, except the permissions of
`spatie/laravel-permission`, read again in each tenant. Launched from a tenant page, job or command
(also inside a transaction, which stays open), `tenant:run` gives that tenant back, with its
configuration, when it ends.

### Scheduled Tasks

`schedule:run` runs the app's scheduled tasks in every tenant, including those registered by
packages: Artisan commands through `tenant:run`, callbacks and jobs in each tenant in turn. Nothing
to change in the crontab. Mark the tasks that work on central data, or that enter the tenants
themselves, with `->inCentral()`; `tenant:upgrade-check` lists the tasks of the app not marked yet.

```php
Schedule::command('reports:send')->dailyAt('07:00');          // in every tenant
Schedule::command('sitemap:generate')->daily()->inCentral();  // once, outside tenants
Schedule::command('backup:clean')->daily()->everyTenant();    // central by default, here per tenant
```

Commands of the infrastructure run once, outside tenants: those matching `schedule.central_commands`
(`tenant:*`, `queue:*`, `horizon:*`, `backup:*`, `db:monitor`, `health:*`, `optimize`,
`config:*`...), shell commands (`Schedule::exec()`) and jobs kept out of tenants (`GlobalJob`,
`queue.excluded_jobs`). A task's filters (`when()`, `skip()`) are checked once, outside tenants. A
callback that loops the tenants itself (`Tenant::all()`) belongs in the central context: mark it
`->inCentral()`. A task not marked that enters other tenants and does not come back to its own,
or enters all of them, is run in the first tenant only, with a warning (one reading another tenant
and coming back runs in every tenant); `->everyTenant()` and `->inCentral()` always win over what the package guesses. Each
tenant gets its own instances of the app's singletons and its own `defer()` callbacks. Set
`TENANT_SCHEDULE_AWARE=false` to run every task in the central context only.

Why every tenant by default: before the package the scheduled tasks worked on the app's database;
with the package that data is in the tenants, and the central database has none. Running them
centrally would do nothing, silently.

### Deleting and Renaming Tenants

```bash
# Asks for confirmation, keeps a copy of the database in database/tenants/backups
php artisan tenant:delete acme

# Also delete the tenant folder on the tenant-scoped disks
php artisan tenant:delete acme --files

# Rename the database and move the files
php artisan tenant:rename acme acme-corp
```

`--force` skips the confirmation and `tenant:delete --no-backup` skips the copy. After a rename the
tenant's URLs change and its users have to log in again; let the queue drain first, since jobs queued
for the old name fail.

### Accessing Tenants in Code

The package automatically identifies tenants from the URL and switches the database context. All routes are automatically prefixed with `{tenant}` parameter.

The tenant is identified before the session starts, so every tenant gets its own session cookie
(named after the tenant and limited to its path, like the `XSRF-TOKEN` and remember-me cookies) and
route model bindings resolve against the tenant database. The tenant parameter is removed from the
route parameters once identified: controllers and closures receive only their own parameters
(`function (Post $post)` on `{tenant}/posts/{post}`). Use `Tenant::current()` to read the tenant.

```php
use Bit16\EasyMultitenancy\Facades\Tenant;

// Get current tenant
$currentTenant = Tenant::current(); // Returns tenant identifier (e.g., 'acme')

// Get current tenant ID (alias for current())
$tenantId = Tenant::id();

// Get current database path
$database = Tenant::database();

// Check if tenant exists
if (Tenant::exists('acme')) {
    // Tenant exists
}

// Get all tenants
$tenants = Tenant::all();

// Manually switch tenant (rarely needed)
Tenant::identify('acme');

// Forget current tenant context (closes its connection, rolling back an open transaction)
Tenant::forget();

// Leave it for a while, keeping its open transaction to come back to
Tenant::forget(keepOpenTransaction: true);
```

### Events

The package dispatches several events you can listen to:

```php
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Events\TenantNotFound;
use Bit16\EasyMultitenancy\Events\DatabaseSwitched;

// Listen to tenant identified event
Event::listen(TenantIdentified::class, function ($event) {
    // $event->tenant
    // $event->database
});

// Listen to database switched event
Event::listen(DatabaseSwitched::class, function ($event) {
    // $event->tenant
    // $event->database
    // $event->connection
});

// Listen to tenant not found event
Event::listen(TenantNotFound::class, function ($event) {
    // $event->tenant
});
```

### Central (Landlord) Connection

Some data is shared across all tenants (e.g. the list of tenants, global users, billing).
Enable the optional central connection to keep the landlord database reachable even while a
tenant connection is active:

```php
// config/easy-multitenancy.php
'central' => [
    'enabled' => env('TENANT_CENTRAL_ENABLED', true),
    'connection' => env('TENANT_CENTRAL_CONNECTION', 'central'),
],
```

When enabled, a `central` connection is registered pointing at your application's default
connection as configured at boot. Add the `UsesCentralConnection` trait to any model that must
always query the central database, regardless of the current tenant:

```php
use Bit16\EasyMultitenancy\Traits\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    use UsesCentralConnection;
}
```

> **Storage note:** when storage isolation is enabled, every disk listed in `storage.disks` is
> scoped to the current tenant: local disks get a `tenants/{tenant}` folder (public URLs follow),
> remote disks such as S3 a `tenants/{tenant}` object prefix. The app's other local disks are scoped
> too when their root is in `storage/` or they build the URLs of their files (`url`), unless
> `storage.other_local_disks` is `false`. Add your remote disks to the list to isolate them too. The
> default disk setting is never changed; the other disks (remote ones not listed, local disks
> elsewhere without a `url`) are shared. A local disk in `public/` without a `url` (BookStack's
> `local` disk is `public/` itself, its pages link `url('/uploads/images/...')`) stays shared even
> when listed: a tenant folder would move its files away from the paths the app links. Its files
> are public, and `tenant:delete --files` leaves them.

### Central Routes

Declare landlord routes that must never be tenant-prefixed (marketing pages, tenant sign-up,
the landlord dashboard) with `Tenant::centralRoutes()`:

```php
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Route;

Tenant::centralRoutes(function () {
    Route::get('/', [LandingController::class, 'index']);
    Route::get('/pricing', [PricingController::class, 'index']);
});
```

These routes keep their original URI (no `{tenant}/` prefix), run on the default/central
connection, and are skipped by tenant identification. A central `/` replaces the package's tenant
picker.

A central page can still link tenant pages: `route('login')` there points at the tenant picker
(`/?to=%2Flogin`), which sends the user to `/{tenant}/login` once they choose a tenant. Forms,
endpoints and signed URLs cannot go through the picker and still need the tenant
(`route('logout', ['tenant' => 'acme'])` or `route('logout', 'acme')`). The picker accepts 20 tenant
names per minute from one client (`central.picker_attempts`, `0` for no limit).

Links written as fixed paths (`<a href="/dashboard">` in a tenant page) are recovered: a GET to a
tenant page without the tenant, coming from a tenant page, is redirected to that tenant's page, other
GET requests to the tenant picker. Static files of `public/` requested under a tenant
(`/acme/sw.js`, `/acme/docs/guide.pdf`) are served; source maps, hidden files and files of an unknown
type are not. Forms posted to a fixed path cannot be recovered: build their URL with `url()` or `route()`.

Livewire components work on central pages too: their updates go to a central endpoint.

### API and Sanctum

The app's API routes (`routes/api.php`) are tenant routes: `/acme/api/users` works on acme's
database, as the pages calling it do. A frontend building its API URL from the page (`url('/api')`)
calls its own tenant. Sanctum's personal access tokens are stored in the tenant database, so a token
issued in acme only works under `/acme/api/...`. SPAs on the session (`$middleware->statefulApi()`)
use the session of the tenant: a page of acme logs in and calls `/acme/api/...` with its cookies.
Cross-origin requests are answered with `config/cors.php`, whose paths (`api/*`) also hold right
after the segment of a tenant (`/acme/api/...`); so do the paths left out of the CSRF check
(`validateCsrfTokens(except: ['webhooks/*'])` covers `/acme/webhooks/...`).

To keep an API central (a landlord API, webhooks of a payment provider), declare it with
`Tenant::centralRoutes()`, or add `'api/*'` to `routes.excluded_patterns`.

In a tenant the request path starts with the tenant: `$request->path()` is `acme/api/users`, so
`$request->is('api/*')` does not match. Use `$request->expectsJson()` or route names
(`routeIs()`): a pattern such as `*/api/*` also matches central paths whose second segment is `api`.
The callback of `$exceptions->shouldRenderJsonWhen()` is the exception: it is asked with the path
without the tenant too, so the errors of the API of a tenant stay JSON (401, 422, 404).

**MCP servers and OAuth discovery.** The well-known URLs stay at the root of the site. Those naming
a resource after their own path (RFC 9728, RFC 8414), as `laravel/mcp` and Passport serve them, are
answered in that tenant: a client of `/acme/mcp` reads
`/.well-known/oauth-protected-resource/acme/mcp`, which names the authorization server
`http://example.com/acme`, described at `/.well-known/oauth-authorization-server/acme` with acme's
endpoints (`/acme/oauth/token`, `/acme/oauth/register`). Without a tenant in the path
(`/.well-known/oauth-authorization-server`) there is no authorization server to describe: 404.

**CardDAV and CalDAV.** The DAV server of `monicahq/laravel-sabre` answers in each tenant at
`/{tenant}/dav`, with the links of that tenant. A central redirect such as
`/.well-known/carddav` cannot know the tenant: clients are given the address of the tenant
(`https://example.com/acme/dav`).

### Recently Visited Tenants

Enable `track_recent_tenants` to keep a per-browser list of recently visited tenants in a shared
cookie. Read it (typically from a central route) with `Tenant::getRecentTenants()`:

```php
// config/easy-multitenancy.php
'track_recent_tenants' => env('TENANT_TRACK_RECENT', true),

// Returns ['acme' => 1717000000, 'contoso' => 1716990000] (newest first)
$recent = Tenant::getRecentTenants();
```

### Queued Jobs

When `queue.tenant_aware` is enabled (default), the current tenant is automatically injected into
every queued job at dispatch and restored before the job runs — no trait required. Opt a job out of
tenant context by implementing the `GlobalJob` interface, listing it under `queue.excluded_jobs` /
`queue.excluded_patterns`, or setting a public `$tenantAware = false` property:

```php
use Bit16\EasyMultitenancy\Contracts\GlobalJob;

class BackupAllTenants implements ShouldQueue, GlobalJob
{
    // Runs in the central context, without a tenant.
}
```

Exclusions also apply to queued mailables, notifications, listeners and broadcast events (match the
mailable/notification/listener class). Jobs without a tenant always run in the central context, and
the previous context is restored after each attempt, so a worker never carries a tenant over to the
next job and a sync job never changes the tenant of the request that dispatched it. The instances of
the app's own singletons a job resolves in its tenant (a Stripe client built with the tenant's key)
are dropped when it ends, as `tenant:run` does: the next job, of another tenant, builds its own.

With `queue.strict_mode` enabled (default), a job whose tenant no longer exists is marked as failed
without running. With strict mode off, it runs in the central context.

Queues using the `database` driver always store jobs on the central connection, even when dispatched
from a tenant.

With SQLite as the central database, the web server, `tenant:seed` and the workers write to the same
file (the `jobs` table), and writes may fail with "database is locked" (a worker then retries the job
and may fail it as attempted too many times). The queue reads a job and then updates it in the same
transaction, so waiting is not enough: in `config/database.php` give the central `sqlite` connection
`'busy_timeout' => 5000`, `'journal_mode' => 'WAL'` and `'transaction_mode' => 'IMMEDIATE'`, or keep
the queue elsewhere (Redis). The package leaves the central connection as the app configured it.

### Route Configuration

By default, all routes are automatically prefixed with the tenant parameter, the app's `/` included.
Prefer `Tenant::centralRoutes()` for central pages; to exclude routes by name or URI pattern instead,
publish the config:

```php
// In config/easy-multitenancy.php
'routes' => [
    'parameter' => 'tenant',
    'middleware' => ['web'],
    'auto_prefix' => env('TENANT_AUTO_PREFIX_ROUTES', true),
    'excluded_routes' => [
        // 'marketing.home',
    ],
    'excluded_patterns' => [
        'up',
        'horizon*',
        'telescope*',
        '_debugbar/*',
        '_boost/*',
        'livewire-unit-test-endpoint/*',
        'pulse',
        'pulse/*',
        '.well-known/*',
        '*.js',
        '*.css',
        '*.map',
    ],
],
```

Tenant names that collide with a path the app serves are rejected by `tenant:create`,
`tenant:rename` and `Tenant::rename()`: the first segment of the app's routes, tenant ones included
(`dashboard`, `settings`, `register`), an excluded pattern, a route left unprefixed such as
`flux/flux.js`, a file or folder of `public/` such as `build` or `storage`.

### Generating URLs

The package includes a custom URL generator that automatically includes the tenant parameter:

```php
// Generate URL to a route
url('/dashboard'); // Automatically becomes /{tenant}/dashboard

// Named routes
route('dashboard'); // Automatically includes tenant parameter

// Generate URL for a specific tenant
route('dashboard', ['tenant' => 'acme']);

// A route with its own {tenant} parameter (a Filament panel with tenancy): "tenant" is the
// route's own, the tenant segment ({_tenant}) is the current tenant
route('filament.app.pages.settings', ['tenant' => $team]); // /acme/app/{team}/settings
route('filament.app.pages.settings', ['tenant' => $team, '_tenant' => 'globex']);

// Route::redirect() destinations relative to the page stay relative (the browser resolves them
// inside the tenant); those starting with "/" get the tenant

// Central routes (Tenant::centralRoutes()) are never prefixed
route('pricing'); // /pricing
url('/pricing'); // /pricing

// Outside a tenant, a tenant page links the tenant picker
route('dashboard'); // /?to=%2Fdashboard
```

Inside a tenant, `url('/')` points at the tenant root page (the app's `/`).

### Inertia, Wayfinder and SSR

Laravel's Inertia starter kits work in tenants without changing a file of the app:

- **Wayfinder.** `wayfinder:generate` (run by `npm run build` and `npm run dev`) writes the routes
  without the tenant segment (`login.url()` is `/login`), and the generated files add the tenant of
  the page at runtime (`/acme/login`). The tenant comes from
  `<meta name="easy-multitenancy-tenant" content="acme">`, which the package adds to the `<head>` of
  the HTML pages of tenants. Central routes (`Tenant::centralRoutes()`) stay as they are, also when a
  tenant route has the same path (a central and a tenant `/pricing` keep one URL each), and it works
  with `route:cache`. Files whose content does not change are not written again. Supported:
  laravel/wayfinder 0.1. If Wayfinder writes files the package does not know (1.0 / the `next`
  branch), or cannot tell a central and a tenant route apart, the command fails with an explicit
  error ("could not add the tenant...") rather than leaving URLs without the tenant.
- **Visits between tenants.** The package ties Inertia's asset version to the tenant
  (`{version}-tenant-acme`). An Inertia visit from a page of one tenant (or a central page) to a page
  of another tenant (or a central page) answers 409 with `X-Inertia-Location`: the browser loads the
  page in full, so the frontend never keeps the previous tenant. Visits within a tenant are not
  affected, whatever the `Referrer-Policy`. An app whose Inertia `ResponseFactory` is its own subclass
  keeps its own version, and such visits are not detected.
- **Server-side rendering.** Supported with Inertia v2 and v3. The SSR server renders the page with a
  placeholder for the tenant, which the package replaces in the HTML it returns: Node keeps no tenant
  state, and one SSR server serves every tenant. Tenant URLs in the props are rendered like the page
  URL, so active links match during rendering too. If the app replaces the package's SSR gateway, the
  package still puts the tenant in the links of the HTML and logs a warning once.
  Inertia 3.0 to 3.5.1 reuse the first server-rendered page of an application instance, so a test
  rendering pages of two tenants gets the first one twice: use Inertia 3.5.2 or later.
- **Passkeys.** `@laravel/passkeys` calls fixed paths (`/user/passkeys`, `/passkeys/login`...): the
  script of tenant pages (see [Single page apps](#single-page-apps)) sends them to the tenant, even
  with `frontend.tenant_paths` off. With a Content Security Policy, call `Vite::useCspNonce()`: the
  script carries the nonce.
- **Ziggy.** `route()` in JavaScript includes the tenant once (Ziggy's `url` is the site root).

### Single page apps

A single page app served by a Laravel route (a Vue, React or Angular app whose pages are all
`view('app')`) is written for the root of the site: its router reads the path of the page from `/`,
and it calls fixed paths (`axios.post('/login')`, `fetch('/api/v1/customers')`). Tenant pages get a
small inline script (with the nonce of `Vite::useCspNonce()`) that, while the page shown is in the
tenant:

- sends the requests the page makes with `fetch()` and `XMLHttpRequest` (axios) to paths of the
  site without the tenant to the tenant, with any method: `/api/v1/customers` becomes `/acme/api/v1/customers`. Only
  the paths starting like a route of the tenant change; paths that already have the tenant, the
  files of `public/` (`/build/...`, `/storage/...`), the central routes and other sites stay as they
  are;
- gives the routers that read the `<base>` of the document to know where the app starts
  (vue-router's `createWebHistory()` without a base, Angular) `/acme/` as that start, when the page
  has no `<base>` or one at the root of the app (`<base href="/">`, as in the `index.html` of Angular
  CLI). The page's own `<base>` is left as it is, and none is added: its links, anchors (`#top`) and
  relative URLs resolve as without the package.

A full page load of a path without the tenant (a plain link, `location.assign('/admin/items')`, an
`<iframe>`) from a tenant page is redirected to the tenant, also for the pages of a catch-all route
below a path of its own (`admin/{any}`).

Not covered: routers that do not read the `<base>` (React Router needs its `basename`, for example
from `document.querySelector('meta[name="easy-multitenancy-tenant"]')` with Wayfinder, or from the
first segment of `location.pathname`), `EventSource`, `navigator.sendBeacon()`, WebSockets other
than Echo's, and the requests of Web Workers and service workers, which have their own `fetch()`
(give them the tenant's paths, for example from the page's `location.pathname`). Turn the script off with `frontend.tenant_paths` (`TENANT_FRONTEND_PATHS=false`); the
paths of `@laravel/passkeys` are still sent to the tenant.

The names of the first segment of the app's routes (`settings`, `user`, `register`, `passkeys`...)
cannot be tenant names: `/settings/profile` would be ambiguous. A route added later with a new first
segment reserves that name too. An existing tenant named like one keeps its pages, but inside it
`url('/settings/profile')` and `redirect('/settings/profile')` miss the tenant (they give
`/settings/profile`, the page `profile` of the tenant `settings`). `tenant:upgrade-check` lists such
tenants and fails until they are renamed with `tenant:rename`.

### Broadcasting

Inside a tenant, events are broadcast on channels of that tenant: `orders.1` becomes
`tenant@acme.orders.1` (`private-tenant@acme.orders.1` for a private channel), so tenants never
receive each other's events. Channel callbacks in `routes/channels.php` are written as before, for
the name without the tenant, and run in the tenant (channels with their own `guards` included).
`/{tenant}/broadcasting/auth` authorizes only the channels of its tenant and answers 403 to the
channels of other tenants and to names without the tenant; outside tenants, tenant channels are
refused.

- **Echo works as it is** with a Pusher or Reverb connection: tenant pages get a small script that,
  on the WebSocket of the app's key only (Vite's HMR and other sockets are left alone), adds the
  tenant to the channels Echo subscribes to, removes it from the messages received and sends the
  authorizations posted to `/broadcasting/auth` (or to the app's own authorization endpoint of
  tenants, such as `/api/broadcasting/auth`) to the tenant. `Echo.private('orders.1')` and
  `useEcho('orders.1')` listen to the channel of the tenant of the page. With a Content Security
  Policy, call `Vite::useCspNonce()`. `TENANT_BROADCASTING_ECHO_SCRIPT=false` leaves it out.
- **Other clients** use the names of the tenant: Echo with another connection, an `authEndpoint` or
  authorizer other than Laravel's broadcasting routes (a path that is not a tenant route, or a
  controller of the app), Pusher's transports other than WebSocket,
  mobile apps, server-side clients. `Tenant::channel('orders.1')` gives `tenant@acme.orders.1`
  (`Echo.private()` adds `private-`), and the authorization goes to `/{tenant}/broadcasting/auth`:

  ```js
  new Echo({ /* ... */ authEndpoint: `/${tenant}/broadcasting/auth` });
  Echo.private(channelFromServer).listen('OrderShipped', (e) => { /* ... */ });
  ```
- **Central channels** listened to from tenant pages get the tenant from the script: listen to them
  from central pages, or turn the script off and name the channels yourself.
- **Public channels are public.** They get the tenant prefix too, but anyone who knows the name can
  listen: never send tenant data on them.
- **Users signed in on the socket** (Pusher's user authentication) get the tenant in their id
  (`tenant@acme.1`), and so do the members of presence channels: send to
  `Tenant::channel((string) $user->id)`.
- Authorizations refused for a name without the tenant, or sent to an authorization endpoint outside
  tenants, are logged as warnings.
- `TENANT_BROADCASTING_CHANNEL_PREFIX` changes the start of the names (`tenant@`); outside tenants,
  channels starting with it are refused.

### AI assistants (Laravel Boost)

The package ships a [Laravel Boost](https://github.com/laravel/boost) guideline and two skills:
`easy-multitenancy` (how to build features in a multi-tenant app) and `easy-multitenancy-upgrade`
(upgrading from 1.x or 0.x to 2.0). Run `php artisan boost:install` (or `boost:update`) in your app to add them.

### Translations

The default central home follows the application locale; English and Italian are included. Publish
the translations to change the texts or add a language:

```bash
php artisan vendor:publish --tag="easy-multitenancy-translations"
```

### Octane, Livewire and Redis

The tenant context, the session, the logged-in user and the tenant of the URL generator are reset
between requests, tasks and ticks of Octane, but Octane is not supported: see
[Limitations](#limitations). Livewire update requests go
through the tenant URL (`/{tenant}/livewire-…/update`) and run in the tenant; the tenant middleware
is one of Livewire's persistent middleware, so a page of another tenant is never updated there.
Livewire on central pages has central update, upload and preview endpoints. With Redis as cache or
session store, keys are prefixed per tenant, and so are the counters of `throttleWithRedis()`.
`Redis::throttle()` and `Redis::funnel()` use the keys the app gives them: add the tenant
(`Tenant::current()`) to keys that must be per tenant.

Streamed responses (`response()->streamDownload()`, `stream()`, `eventStream()`,
`Storage::download()`) write their body in the tenant of the request, although it is sent after the
request has left the tenant. So does the work left for after the response: `defer()`, jobs
dispatched with `dispatchAfterResponse()`, the `terminate()` of middleware.

The configuration the listeners of `TenantIdentified` and `DatabaseSwitched` set for a tenant
(`config(['services.stripe.secret' => ...])`) is put back when the tenant is left, so the next
tenant, the central pages and the next request of an Octane worker never see it, and the keys a
listener adds (`config(['branding.color' => ...])`) are removed; only the configuration a service
provider merges when a listener loads it stays, with any new top-level key set meanwhile. Mail
configuration changed anywhere while a
tenant is active (`config(['mail.from' => ...])`, such as mail settings an app reads from the
tenant's database) is put back too, values memoized with `once()` are forgotten, and mailers,
transports registered with `Mail::extend()` and notification channels are built again: a queue
worker or an Octane process never gives one tenant the sender of the previous one. The rest of the
configuration set outside those listeners is left as the app sets it; list other keys the app sets
per tenant in `context.restored_config` (`['mail', 'services.stripe']`).

The package works with Filament panels, also with Filament's own tenancy (teams inside each tenant),
and with `php artisan optimize`. Horizon, Telescope and Pulse stay central (their dashboards, and
Pulse's entries on the central connection, with users keyed by tenant, `acme:1`);
`tenant:migrate` and `tenant:run migrate` leave out their migrations, also with `--path` and
`--database`. Horizon and Telescope: see [below](#horizon-and-telescope). Laravel Cashier: see
[Stripe](#stripe-laravel-cashier) below.

### Horizon and Telescope

Their dashboards stay central (`/horizon`, `/telescope`) and show the jobs and entries of every
tenant; Telescope keeps its entries in the central database.

- What a tenant does is recorded in its tenant. A tenant request stays in its tenant until it ends:
  the listeners of `RequestHandled` (where Telescope records the request, with the models of its
  view) and the work after the response run there. A job stays in its tenant until the other
  listeners of its end have run (Telescope and Horizon read it again, models included), whatever the
  order of the service providers.
- The Telescope entries and the Horizon jobs of a tenant are tagged with it, `tenant:acme`: search
  the tag in Telescope, monitor it in Horizon. Their other tags (`Auth:1`, `App\Models\Invoice:1`)
  have ids that repeat from one tenant to another.

**Who can open the dashboards.** In the `local` environment anyone, as without the package.
Elsewhere the gates the install commands added (`viewHorizon` in `HorizonServiceProvider`,
`viewTelescope` in `TelescopeServiceProvider`) decide, with the user of the central session, never
with a user of a tenant:

- the session of a tenant is a cookie of its path (`/acme`), which the browser does not send to
  `/horizon`;
- it would not be safe: the email a gate checks (`in_array($user->email, [...])`) can be registered
  in any tenant by whoever signs up there, and the dashboards show the data of every tenant.

So:

- an app with central users, logging in on a [central route](#central-routes), keeps its gates as
  they are;
- otherwise, run this on the server:

  ```bash
  php artisan tenant:dashboard-link            # lands on Horizon (or Telescope without Horizon)
  php artisan tenant:dashboard-link telescope --minutes=5
  ```

  It prints a link that works once, within 15 minutes by default, and opens both dashboards to the
  browser that follows it, until its central session ends. Only someone who can run Artisan on the
  server gets one, and they can read every database already. The gates of the app are still asked
  for the other browsers.

### Stripe (Laravel Cashier)

Cashier's webhook stays central, at `/stripe/webhook` (route `cashier.webhook`), the URL
`cashier:webhook` registers: a Stripe account has at most 16 webhook endpoints, so one endpoint
serves every tenant. Each event is handled in the tenant of its object:

- the tenant whose billable model has the customer (`stripe_id`): the one named in the metadata of
  the object (`'tenant' => 'acme'`, under the name of the tenant parameter) when it has the
  customer, or else the one found opening the tenant databases one after the other, remembered in
  the central cache. The customer wins over the metadata, which may name a tenant renamed since;
- the tenant named in the metadata, when no tenant has the customer (a checkout of a new customer).

Events of customers of no tenant (created outside the app) look in every tenant database, and are
then handled outside tenants, as the account's own events. Without a webhook secret
(`STRIPE_WEBHOOK_SECRET`) anyone can post them: an unknown customer is then looked for again only
after 10 seconds (not after its `customer.created`, which may arrive before the app saved the
customer). Set the secret: the signature is then checked before any tenant database is read.

With more than a few tenants, put the tenant in the metadata of what the app creates in Stripe, so
that its events are routed opening only the database of their tenant:

```php
$user->createAsStripeCustomer(['metadata' => ['tenant' => Tenant::current()]]);

$user->newSubscription('default', $price)
    ->withMetadata(['tenant' => Tenant::current()])
    ->create($paymentMethod);
```

Invoices and payment intents carry no such metadata: they are found by their customer (remembered
after the first event). With a Stripe account per tenant, register `/acme/stripe/webhook`
(`route('cashier.webhook.tenant')`) for each tenant and set its `cashier.webhook.secret` in a
listener of `TenantIdentified`.

## Testing Your Application

Your existing tests keep passing after installing the package: while PHPUnit or Pest runs, tests
that do not use the package's trait see the app as before, with routes without the tenant segment
and the default database (set `testing.tenants_only_with_trait` to `false` to change this).

To test inside tenants, add the trait to a test class, or to your `TestCase` for every test:

```php
use Bit16\EasyMultitenancy\Testing\InteractsWithTenants;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithTenants;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('acme');
    }
}
```

```php
it('lists the invoices of the tenant', function () {
    Invoice::factory()->create(['number' => 'A-1']);

    $this->get(route('invoices.index'))->assertSee('A-1');   // GET /acme/invoices
});
```

- `actingAsTenant('acme')` creates the tenant when needed and makes it current: models use its
  database and `route()` includes `/acme`.
- Tenant databases are created in a temporary folder and removed after each test, so your real
  tenants are never touched. They are copied from a template that is migrated, and seeded with
  `seeders.on_create`, once per test run.
- Each request runs in the tenant of its own URL, and central URLs run without a tenant, as in
  production. After the request, the tenant the test acts as is current again.
- `createTenant('globex')` adds more tenants, for example to check that data stays separate.
- It works with `RefreshDatabase` and `DatabaseTransactions`, and session assertions
  (`assertSessionHasErrors()`) see the session of the request.
- A disk faked with `Storage::fake()` stays a fake in every tenant, with a folder per tenant: what a
  tenant request stores is where `Storage::disk(...)->assertExists()` looks inside that tenant.
- With the `array` cache store, each context keeps its cache across the requests of the test:
  throttles and rate limiters count as without tenants, also when the test hits them itself.
- It works with `Event::fake()`.
- The app boots once, before the requests of a test, outside tenants: settings a service provider
  reads from the database while booting are those of the test's default database. See
  [Limitations](#limitations).

## Testing

```bash
composer test
```

The Redis tests run only against a Redis server dedicated to them (they write and remove their own
keys):

```bash
EASY_MULTITENANCY_TEST_REDIS=127.0.0.1:6379 composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Security Vulnerabilities

If you discover a security vulnerability, please email Mattia Trapani at mt@16bit.it.

## Credits

- [Mattia Trapani](https://github.com/zupolgec)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
