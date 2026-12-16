<?php

return [
    'notes' => 'Behaviour changes to check (nothing to fix)',
    'ready' => 'Nothing to upgrade: this application is ready for easy-multitenancy 2.0.',
    'fix' => 'Fix the items above, then run this command again.',
    'more' => ':list and :count more',

    'sections' => [
        'route_actions' => 'Route actions that still expect the tenant argument (remove it and use Tenant::current())',
        'code' => 'Code to update',
        'invalid_names' => 'Tenant databases with a name that is no longer valid (rename the file to a valid identifier)',
        'reserved_names' => 'Tenants named like a path the app serves (rename them with tenant:rename)',
        'views' => 'Published views to update',
        'previous_config' => 'Routes kept central by the previous default config',
        'default_config' => 'Routes kept central by the default config',
        'config_gone' => 'Configuration that no longer applies',
        'echo' => 'Echo listens to channels without the tenant',
        'schedule' => 'Scheduled tasks of the app now run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant). In 1.x they ran once, on the central database. Mark each one with ->everyTenant() to run it in every tenant, or with ->inCentral() to run it once outside tenants (a task working on central data, or entering the tenants itself)',
        'storage' => 'Tenant files in the previous storage location',
    ],

    'route_action' => ':uri → :action declares $:parameter',
    'closure' => 'closure in :location',
    'renamed_routes' => 'These routes have their own ":name" parameter (a Filament panel with tenancy, for instance), which they keep: the tenant segment takes another name there, the first one below, and route() fills it with the current tenant: :routes',

    'code' => [
        'route_tenant' => 'reads the tenant from the route: use Tenant::current()',
        'tenant_disk' => 'uses the removed "tenant" disk: use the disks listed in storage.disks, they are tenant-scoped',
        'queue_methods' => 'calls a removed QueueTenantInjector method: use beginJob() / endJob()',
        'begin_job' => 'calls QueueTenantInjector::beginJob(), which no longer fails a job whose tenant is gone: call failJobWithoutTenant() right after it',
        'overrides' => 'overrides :method(), whose signature changed in 2.0: :signature',
        'overrides_removed' => 'overrides :method(), which 2.0 no longer has nor calls: move what it does elsewhere',
        'path_comparison' => 'compares the request path, which in a tenant starts with the tenant ("acme/api/users"): use $request->expectsJson() or routeIs()',
    ],

    'path_comparison_note' => ':line compares the request path with patterns of no route: in a tenant the path starts with the tenant ("acme/api/users"). If this code runs in tenants, use $request->expectsJson() or routeIs()',
    'reserved_name' => ':name (:file): its pages are still served and route() links them, but URLs built from a path of the app starting with its name miss the tenant: in it, url(\'/:name/x\') and redirect(\'/:name/x\') give /:name/x instead of /:name/:name/x',
    'view_texts' => ':view has fixed texts: compare it with :default, or delete it to use the default view, which follows the app language.',
    'view_to' => ':view has no "to" field: links to tenant pages made outside tenants land on the tenant root instead of the page. Add the field from :default, or delete the view to use the default one.',
    'home_excluded' => 'routes.excluded_routes keeps the route "home" (/:uri) central: remove "home" from config/easy-multitenancy.php so it becomes each tenant\'s page ("/" then shows the tenant picker), or register it with Tenant::centralRoutes() if it must stay central and links only to central routes.',
    'home_tenant' => 'The route "home" is now the page of each tenant at /:uri, and "/" shows the tenant picker: in 1.x it stayed central. If it must stay central, register it with Tenant::centralRoutes() (it must then link only to central routes).',

    'channels' => 'Events broadcast in a tenant now go to the channels of that tenant ("private-orders.1" becomes ":example"), authorized at /{tenant}/broadcasting/auth only. Clients other than the pages of the app (mobile apps, other services) subscribe to the name given by Tenant::channel(\'orders.1\'), with the authorization endpoint of the tenant.',
    'tenant_channels' => 'broadcasting.tenant_channels (TENANT_BROADCASTING_CHANNELS) :how: each tenant broadcasts on its own channels. Remove it from :where; broadcast what every tenant shares from outside tenants (a job marked as global), on central channels.',
    'tenant_channels_false' => 'is set to false, which no longer shares the channels of every tenant',
    'tenant_channels_listener' => 'is set by a listener of TenantIdentified or DatabaseSwitched, but the option is gone and no longer shares the channels of a tenant',
    'tenant_channels_config' => 'config/easy-multitenancy.php and .env',
    'tenant_channels_listeners' => 'the listeners',
    'echo_script' => 'Echo keeps the channel names of the app on tenant pages (:packages in package.json): a script the package adds to them gives the tenant to the channels of the :driver connection and sends their authorizations to the tenant (/{tenant}/broadcasting/auth, or the app\'s own authorization endpoint of tenants, such as /{tenant}/api/broadcasting/auth). With a Content-Security-Policy the script needs Vite::useCspNonce(). An authEndpoint or authorizer other than Laravel\'s broadcasting routes (a path that is not a tenant route, or a controller of the app), central channels listened to from tenant pages and Pusher\'s transports other than WebSocket (xhr_streaming, xhr_polling) need the names of Tenant::channel().',
    'echo_frontend' => 'Echo is used (:packages in package.json) and the frontend names the channels of the tenant itself: check that every channel it listens to in a tenant has the tenant, as Tenant::channel() gives it, and that it is authorized at /{tenant}/broadcasting/auth.',
    'echo_silent' => 'Echo is in package.json (:packages), but the app broadcasts nothing (:connection). Once it broadcasts with Pusher or Reverb, a script the package adds to tenant pages gives the tenant to the channels of Echo; with another connection, listen to the names given by Tenant::channel() with authEndpoint /{tenant}/broadcasting/auth.',
    'echo_connection' => 'the :driver connection',
    'echo_no_connection' => 'no broadcasting connection',
    'echo' => ':packages in package.json: in a tenant, events go to the channels of the tenant ("orders.1" is ":example" in acme). Echo\'s private and presence channels are refused (403) and its public channels receive nothing, without errors. Broadcast with a Pusher or Reverb connection (the package then renames the channels of Echo on tenant pages), or listen to the name given by Tenant::channel(\'orders.1\') with authEndpoint /{tenant}/broadcasting/auth.',

    'api_tenant' => 'The routes of the app\'s API are now served in each tenant, at /{tenant}/api/... (in 1.x "api/*" was excluded from tenants, and they read the central database): :routes. API clients call them with the tenant in the URL and authenticate with the tokens of that tenant (Sanctum keeps them in the tenant database), or, from the pages of the app, with the session of the tenant. Cross-origin requests are answered there too: each path of cors.paths also holds right after the segment of a tenant ("acme/api/*"), and so does each path left out of the CSRF check (validateCsrfTokens(except: [...])). To keep an API central, register it with Tenant::centralRoutes() or add \'api/*\' to routes.excluded_patterns.',
    'api_central' => 'routes.excluded_patterns keeps "api/*" central (the default in 1.x): :routes read the central database, also when a tenant page calls them, and url(\'/\') in a tenant page has the tenant (/acme/api/... answers 404). Remove \'api/*\' from config/easy-multitenancy.php to serve the API in each tenant.',
    'csrf' => 'The paths left out of the CSRF check (:files) now also hold right after the segment of a tenant: "webhooks/*" also leaves out /acme/webhooks/.... Check that they leave out no form of the tenants by mistake.',
    'well_known' => 'Well-known URLs are served in each tenant (:routes), where clients never look for them: add \'.well-known/*\' to routes.excluded_patterns in config/easy-multitenancy.php.',
    'cashier' => ':files link route(\'cashier.webhook\'): it is now the central /stripe/webhook in every context (in 1.x, inside a tenant, it was the webhook of the tenant). Each event is handled in the tenant of its customer. For a Stripe account per tenant, link route(\'cashier.webhook.tenant\').',

    'enters_tenants' => ':task (enters the tenants itself: mark it ->inCentral())',
    'tasks' => ':task (:count tasks)',
    'schedule_libraries' => 'Scheduled tasks of libraries now run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant): :tasks. In 1.x they ran once, on the central database. Keep a command central by adding it to schedule.central_commands.',
    'schedule_locks' => 'Scheduled commands run in every tenant now run through tenant:run (schedule:list shows them as tenant:run "..."), so the locks of withoutOverlapping() and onOneServer() take new names: :tasks. A run of the previous release still going during the deploy is not seen: deploy when none is running.',

    'config_listeners' => 'The configuration the listeners of TenantIdentified and DatabaseSwitched set for a tenant (:keys) is now put back when the tenant is left. In 1.x it stayed for the next tenant served by the same process (queue workers, tenant:run, the scheduler) and for the central context: code reading it after leaving the tenant gets the configuration of the app.',
    'once' => ':files use once(): the values it keeps are now forgotten when the tenant changes, so a queue worker, Octane or tenant:run no longer give the next tenant the values of the previous one. The users kept by the authentication guards are forgotten too.',
    'scout' => 'Search indexes are now kept for each tenant (Scout\'s prefix gets the tenant: "acme_posts"); in 1.x the tenants shared them. Import the indexes of every tenant: :commands. With index settings in config/scout.php, sync them in every tenant too: php artisan tenant:run scout:sync-index-settings. The old shared indexes can then be flushed.',
    'disks_added' => 'The local disks :disks now have a folder for each tenant (tenants/{tenant}); in 1.x the tenants shared them. Files the tenants wrote there before stay at the root of the disk, where tenants no longer find them: move each tenant\'s files into its folder, or set storage.other_local_disks to false.',
    'disks_shared_config' => 'These local disks are shared by every tenant, because storage.other_local_disks is false: :disks. If tenants keep files there, list them in storage.disks.',
    'disks_shared' => 'These local disks are shared by every tenant: :disks. They are outside storage/ and do not build the URLs of their files (no "url" option). If tenants keep files there, give the disk a "url", build its URLs with Storage::disk()->url(), and list it in storage.disks.',
    'disks_public' => 'These local disks are in public/ and do not build the URLs of their files (no "url" option): the web server serves their files at the paths the app links itself (url(\'/uploads/x.png\')), which a folder for each tenant would break. They stay shared by every tenant, also when listed in storage.disks: :disks. Their files are public, and tenant:delete --files leaves them. To give each tenant its own folder, give the disk a "url" and build its URLs with Storage::disk()->url().',
    'migrations_sql' => 'These migrations run SQL that SQLite does not understand (written for MySQL or PostgreSQL): :lines. Each tenant has a SQLite database, migrated with the app\'s migrations, so tenant:create fails on them. Write them with the schema builder, or run that SQL only on its database (check DB::getDriverName()).',
    'sessions_central' => 'Database sessions of the tenants are now kept in the database of the app (the :connection connection), as session.use_tenant_db (off) says: until 2.0.1 they went to the tenant database. The users logged in to a tenant sign in again once. To keep them in the tenant databases, set session.use_tenant_db to true (TENANT_SESSION_USE_DB=true).',
    'jobs_waiting' => '{1} 1 job waiting in the queue ":queue" has no tenant: queued before the package was installed, or outside tenants, it runs outside tenants, on the central database. Let the queue empty with the previous release before installing, or check that it needs no tenant.|[2,*] :count jobs waiting in the queue ":queue" have no tenant: queued before the package was installed, or outside tenants, they run outside tenants, on the central database. Let the queue empty with the previous release before installing, or check that they need no tenant.',
    'csp' => 'The app sets a Content Security Policy (:files) and does not call Vite::useCspNonce(): the small scripts the package adds to tenant pages (Echo channels, passkeys) carry that nonce, and the policy blocks them without it.',
    'tests' => 'These tests use tenants without the InteractsWithTenants trait: :files. Tests without it now see the app without tenant routes, as before installing the package: add the trait to them, or set testing.tenants_only_with_trait to false.',
    'storage_move' => 'Move the contents of :old to :new (e.g. rsync -a :old/ :new/), then remove the old folder once checked. Files meant to be public belong in the :folder folder of the public disk.',

    'first_install' => 'This is a first install, not an upgrade: no tenant exists yet. The items above are what to review for the app to work in tenants; nothing has to change before creating them.',

    // A first install (no tenant yet): the same messages, without 1.x.
    'first' => [
        'notes' => 'What changes for the app in tenants (nothing to fix)',
        'sections' => [
            'code' => 'Code to review',
            'schedule' => 'Scheduled tasks of the app run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant). Mark a task with ->inCentral() to run it once outside tenants (a task working on central data, or entering the tenants itself), or with ->everyTenant() to keep it in every tenant',
        ],
        'home_tenant' => 'The route "home" is the page of each tenant at /:uri, and "/" shows the tenant picker. If it must stay central, register it with Tenant::centralRoutes() (it must then link only to central routes).',
        'api_tenant' => 'The routes of the app\'s API are served in each tenant, at /{tenant}/api/...: :routes. API clients call them with the tenant in the URL and authenticate with the tokens of that tenant (Sanctum keeps them in the tenant database), or, from the pages of the app, with the session of the tenant. Cross-origin requests are answered there too: each path of cors.paths also holds right after the segment of a tenant ("acme/api/*"), and so does each path left out of the CSRF check. To keep an API central, register it with Tenant::centralRoutes() or add \'api/*\' to routes.excluded_patterns.',
        'cashier' => ':files link route(\'cashier.webhook\'): it is the central /stripe/webhook in every context. Each event is handled in the tenant of its customer. For a Stripe account per tenant, link route(\'cashier.webhook.tenant\').',
        'schedule_libraries' => 'Scheduled tasks of libraries run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant): :tasks. Keep a command central by adding it to schedule.central_commands.',
        'disks_added' => 'The local disks :disks have a folder for each tenant (tenants/{tenant}), as the local and public disks do. The files already there stay at the root of the disk, where tenants do not see them.',
    ],
];
