<?php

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
