# Upgrade guide

## From 2.0 to the next release

Nothing to change in the code for most apps. Three behaviours change; `php artisan tenant:upgrade-check` notes the first two.

### Database sessions

With `session.use_tenant_db` off (the default) and no central connection (`central.enabled`, off
by default), database sessions went to the tenant database, against what the option says. They are
now kept in the app's database (its default connection, where its `sessions` table is), each tenant
with its own cookie: the users logged in to a tenant sign in again once. To keep them in the tenant
databases, set `TENANT_SESSION_USE_DB=true`.

### Local disks in `public/`

A local disk whose root is in `public/` and that has no `url` (the app links its files itself, as
`url('/uploads/images/...')`) is now shared by every tenant also when listed in `storage.disks`,
such as a `local` disk set to `public_path()`. Its tenant folder moved the files away from the
paths the app links. Files written there by the tenants are in `<root>/tenants/<tenant>` (for a
`local` disk set to `public_path()`, `public/tenants/acme/uploads/...`): move them back to the root
of the disk.

### Providers boot in the tenant of the request

A web request of a tenant is in the tenant before the app's service providers boot, so settings they
read from the database are the tenant's. Nothing to change for most apps. A provider that reads, at
boot and on the default connection, a table only the central database has (a list of plans, a
license) now reads the tenant database in tenant requests: read it on the central connection
(`DB::connection(Tenant::centralConnection())`, or a model with `UsesCentralConnection`), or set
`identify_before_boot` (`TENANT_IDENTIFY_BEFORE_BOOT=false`) to boot every request outside tenants as
in 2.0. Queue workers, `tenant:run` and the scheduler still boot once, outside tenants: see
[Limitations](README.md#limitations).

## From 1.x to 2.0

Requirements do not change (Laravel 13, PHP 8.4). Update the package, then run the upgrade check:

```bash
composer require 16bit/easy-multitenancy:^2.0
php artisan tenant:upgrade-check
```

It reads the code (`app`, `bootstrap`, `routes`, `resources/views`, or the folders given with
`--path=`), the routes, the schedule, the configuration and the tenants, without changing anything.
It fails on what must be fixed and notes, without failing, the changes worth a check. Every
incompatible change is below, with what to do; the [changelog](CHANGELOG.md) lists them in short.

### The app's `/` is a tenant page

The default config no longer excludes the route named `home` from tenant prefixing. If you have
not published the config, your `/` route now answers at `/{tenant}` (where `url('/')` and Fortify's
logout already pointed), and `/` shows the package's tenant picker.

`tenant:upgrade-check` notes it, without failing. If you published the config,
`routes.excluded_routes` still lists `home` and nothing changes. Remove
it to get the new behaviour. If your `/` must stay central, register it with
`Tenant::centralRoutes()` instead, and make sure it links only to central routes: `route('login')`
needs a tenant.

### Links to tenant pages outside tenants

`route()` to a tenant page (a GET route) no longer throws outside a tenant: it links the tenant
picker with the page to continue to (`/?to=%2Flogin`). Code that relied on the exception to detect a
missing tenant should check `Tenant::current()` instead. A tenant passed positionally
(`route('dashboard', 'acme')`) links the page directly, as before. Signed URLs, routes on another
domain and routes whose tenant is not the first segment still throw.

The picker accepts 20 tenant names per minute from one client (each answer tells whether a tenant
exists); change it with `central.picker_attempts` (`TENANT_PICKER_ATTEMPTS`), `0` to turn the limit
off. If you published the `central-home` view, add the hidden field that carries the page, inside the
form (the check flags a view without it):

```blade
@if(! empty($to))
    <input type="hidden" name="to" value="{{ $to }}">
@endif
```

### Well-known URLs

`.well-known/*` is now excluded from tenant prefixing. A published config keeps the previous list:
add `'.well-known/*'` to `routes.excluded_patterns`.

### Cookies

Session, `XSRF-TOKEN` and remember-me cookies set in a tenant now use the tenant path (`/acme`, or
`/myapp/acme` when the app's URLs start with `/myapp`: served from a folder, behind a proxy prefix, or
with `URL::forceRootUrl()`). Other cookies keep their path. Nothing to do: browsers keep sending the
previous cookies until they are replaced, so users stay logged in, and logging out also clears the
previous remember-me cookie.

The recent tenants cookie (`track_recent_tenants`) now uses the app's base path: for an app served
from a folder, the list starts empty once.

### Cache

Every cache store is now scoped to the tenant, not only the default one. A store read by name
(`Cache::store('file')`) or used by the rate limiter no longer shares values between tenants and the
central context: values written there before the upgrade are not seen from tenants any more, as with
the default store. Database stores keep their values and locks in the tenant database even when
`cache.stores.*.connection` or `lock_connection` name another connection.

File stores now keep each tenant under `tenants/` (`storage/framework/cache/data/tenants/acme`
instead of `.../data/acme`): the tenants' file caches start empty once. The old folders are left
behind; `php artisan cache:clear` (central) removes them.

The throttle middleware on Redis (`$middleware->throttleWithRedis()`) now counts per tenant: its
counters start again once.

### Transactions

A global job run synchronously inside a tenant's `DB::transaction()` keeps the transaction (it was
rolled back). Switching to another tenant inside a transaction throws a `LogicException` and leaves
the current tenant active. A transaction left open at the end of a request or job is still rolled
back.

### URL defaults

The package no longer keeps the tenant of a request in the URL default of the `tenant` parameter.
`route()` fills the tenant as before, also after the tenant middleware has left the tenant (Livewire's
update URL), and `URL::getDefaultParameters()['tenant']` still gives the tenant inside a tenant
(prefer `Tenant::current()`). A URL default the app sets itself for `tenant` belongs to the app: it
is what `getDefaultParameters()` gives, on routes with their own `{tenant}` parameter it fills that
parameter, and it is no longer replaced or cleared at the end of each request or on Octane events.

### Work after the response

Callbacks of `defer()`, jobs dispatched with `dispatchAfterResponse()` and the `terminate()` of
middleware now run in the tenant of the request (they ran in the central context, on the central
database). The tenant's events (`TenantIdentified`) are not dispatched again for them.

### Tests

Tests that do not use `InteractsWithTenants` now run without tenant routes, as the app did before
installing the package. If some of your tests relied on tenant routes without the trait, add the
trait to them, or set `testing.tenants_only_with_trait` to `false`. The trait keeps the tenant
databases of the tests in a temporary folder, empty at each test: a test reading tenants created
outside it (`Tenant::exists('acme')`, `GET /acme/login`) creates them with `$this->createTenant('acme')`
or `$this->actingAsTenant('acme')` (which also creates it).

With the trait, each context (central, each tenant) keeps its own session across the requests of a
test, as a browser does: a central request no longer sees the session of the previous tenant
request. `withSession()` writes to the session of the tenant the test acts as.

With the `array` cache store (the default of `phpunit.xml`), the test and its requests share the
cache of each context, as without tenants: `RateLimiter::increment()` in the test, a `throttle`
reached over several requests and `Cache::put()` before a request work as before.

A disk faked with `Storage::fake()` stays a fake in tenants, with a folder per tenant next to the
fake's own: what a tenant request stores is in the fake, not in the app's storage, and the context
where the disk was faked sees only its own files.

`route()` and `URL::getDefaultParameters()` include the tenant the test acts as
(`actingAsTenant()`), as before.

### Routes with their own `tenant` parameter

A route that already has a parameter named like the tenant one (`routes.parameter`, `tenant` by
default), such as a Filament panel with tenancy (`app/{tenant}/settings`), gets the tenant segment as
`{_tenant}`: `{_tenant}/app/{tenant}/settings`. Until now it got `{tenant}/app/{tenant}/settings`,
which could not work (500, and `route:cache` failed), so there is nothing to migrate. On these routes
`route('...', ['tenant' => $team])` passes the route's own parameter and the tenant segment is the
current tenant; pass `_tenant` to link another tenant. Other routes keep `{tenant}`, and
`route('dashboard', ['tenant' => 'acme'])` works as before. `tenant:upgrade-check` lists these
routes.

### Seeding

`tenant:seed`, `tenant:seed-all` and `tenant:migrate --seed` no longer stop with an exception when a
seeder fails: they print the error and exit with a failure code, as before. The rows written before
the error stay in the tenant database; the command prints how to seed it again from an empty one.

### Streamed responses

Streamed responses (`streamDownload()`, `stream()`, `streamJson()`, `eventStream()`,
`Storage::download()`) now write their body in the tenant of the request, with its disks and
database, instead of the central context.

### Livewire

The tenant middleware is now one of Livewire's persistent middleware, so it also runs when Livewire
replays the middleware of a page in an update request. An update request of a tenant carrying the
snapshot of a page of another tenant answers 404. Central pages have their own update, upload and
preview endpoints, also with an update route set by the app (`Livewire::setUpdateRoute()`).

### Queue strict mode

`QueueTenantInjector::beginJob()` no longer fails a job whose tenant is gone: it records it, and
`failJobWithoutTenant()` fails it. Only code that calls `beginJob()` directly is affected: call
`failJobWithoutTenant()` right after it.

### Inertia starter kits (Wayfinder, SSR, passkeys)

Apps built on Laravel's Inertia starter kits (React, Vue) now work in tenants, frontend included. Run
`npm run build` (or restart `npm run dev`) after upgrading: Wayfinder's generated files are written
again without the tenant segment, and the package adds the tenant of the page to their URLs. The
files are gitignored by the kits, so nothing changes in the repository.

- Only laravel/wayfinder 0.1 is supported. With a version whose generated files the package does not
  know (1.0 / `next`), `wayfinder:generate` fails with an explicit error instead of producing URLs
  without the tenant.
- Server-side rendering is supported with Inertia v2 and v3.
- An Inertia visit to a page of another tenant (a link from one tenant to another, or between a
  tenant and a central page) answers 409 and the browser loads the page in full. The package ties
  Inertia's asset version to the tenant (`{version}-tenant-acme`); an app whose Inertia
  `ResponseFactory` is its own subclass keeps its version, and such visits are not detected. Tests
  that send the `X-Inertia` header themselves to a tenant page get a 409 unless they also send
  `X-Inertia-Version` with the version of the tenant (`Inertia::getVersion()` inside it); Inertia's
  own assertions (`assertInertia()`, `reloadOnly()`) need nothing.
- Central and tenant routes with the same path keep one function each in the generated files. If
  `wayfinder:generate` fails with "the tenant route ... and the central route ... have the same
  domain, methods and path", give one of them another path or name.
- With a Content Security Policy, call `Vite::useCspNonce()` (as for the app's own scripts): the small
  script that sends `@laravel/passkeys` requests to the tenant carries that nonce.

### Tenant names

`tenant:create` and `tenant:rename` now also reject the first segment of the app's own routes
(`register`, `settings`, `user`, `passkeys`, `dashboard`...): `/settings/profile` would be the
profile page of every tenant and also a page of the tenant `settings`. The same holds for the first
segment of every route the app adds later.

Existing tenants with such a name keep their pages, and `route()` links them, but in such a tenant
URLs built from a path of the app starting with its name miss the tenant: in the tenant `settings`,
`url('/settings/profile')` and `redirect('/settings/profile')` give `/settings/profile`, the page
`profile` of the tenant, instead of `/settings/settings/profile`. `tenant:upgrade-check` lists them
and fails until they are renamed: `php artisan tenant:rename settings settings-team` (users log in
again, links change).

### Broadcasting (breaking, security)

**Security.** Until now every tenant broadcast on the same channels: an event of the tenant `globex`
on `private-orders.1` reached the users that the tenant `acme` had authorized for its own
`orders.1`, because channel callbacks run in the tenant of the authorization and cannot tell. Inside
a tenant, events are now broadcast on channels of that tenant: a channel `orders.1` becomes
`tenant@acme.orders.1` (`private-tenant@acme.orders.1`, `presence-tenant@acme.room.1`), also for
events broadcast after the response. Channel callbacks in `routes/channels.php` stay as they are:
they receive the name without the tenant. `/{tenant}/broadcasting/auth` authorizes only the channels
of that tenant and answers 403 to the others; channels with their own `guards` authorize the user of
those guards.

**Breaking.** The names on the WebSocket change, so every client has to use them:

- **Echo with Pusher or Reverb in the browser: nothing to change.** Tenant pages get a small script
  that, on the WebSocket of the app's key only, adds the tenant to the channels Echo subscribes to
  (`Echo.private('orders.1')`, `useEcho('orders.1')`), removes it from the messages received and
  sends the authorizations posted to `/broadcasting/auth` to `/{tenant}/broadcasting/auth` (and those
  posted to the app's own authorization endpoint when it is a tenant route, such as
  `/api/broadcasting/auth` registered with the API, to `/{tenant}/api/broadcasting/auth`). With a
  Content Security Policy, call `Vite::useCspNonce()`: the script carries the nonce. Turn it off with
  `TENANT_BROADCASTING_ECHO_SCRIPT=false`.
- **Everything else uses the names of the tenant:** Echo with another connection (Ably, a custom
  broadcaster), an `authEndpoint` or authorizer other than Laravel's broadcasting routes (a path that
  is not a tenant route, or a controller of the app), Pusher's
  transports other than WebSocket, mobile apps and server-side clients. Give them the name from the
  server and authorize at the tenant:

  ```blade
  <script>
      window.tenantOrdersChannel = @json(Tenant::channel('orders.'.$order->id)); // "tenant@acme.orders.1"
  </script>
  ```

  ```js
  new Echo({ /* ... */ authEndpoint: `/${tenant}/broadcasting/auth` });
  Echo.private(window.tenantOrdersChannel).listen('OrderShipped', (e) => { /* ... */ });
  ```

- **Central channels** (events broadcast outside tenants) listened to from a tenant page get the
  tenant from the script: listen to them from central pages.
- **Public channels** get the prefix too, but stay public: anyone who knows the name can listen.
- **Users signed in on the socket** (Pusher's user authentication, `/broadcasting/user-auth`): in a
  tenant their id gets the tenant (`tenant@acme.1`), so user 1 of two tenants are two users for
  Pusher. Server code sending to a user (`$pusher->sendToUser()`) passes
  `Tenant::channel((string) $user->id)`. The members of presence channels get the same id (the
  `user_id` of Pusher's members); the user data of `here()` and `joining()` does not change.

What goes wrong is logged as a warning: an authorization in a tenant for a name without the tenant
(refused with 403), and an authorization sent without the tenant to `/broadcasting/auth`, or to the
app's own authorization endpoint of tenants (404).
`tenant:upgrade-check` notes the change when the app has `routes/channels.php`, and, when
`package.json` requires Echo or pusher-js, says whether the script covers it; it fails when nothing
gives the tenant to Echo's channels, unless the app broadcasts nothing (`log` or `null` connection).

The start of the names is `broadcasting.channel_prefix` (`TENANT_BROADCASTING_CHANNEL_PREFIX`,
`tenant@`): outside tenants, channels starting with it are refused. No setting keeps the channels
shared by every tenant.

### Ziggy

Inside a tenant, Ziggy's `url` no longer contains the tenant, so `route('dashboard')` in JavaScript
gives `/acme/dashboard` instead of `/acme/acme/dashboard`. Nothing to change.

### API routes (breaking)

`api/*` is no longer excluded from tenant prefixing: the app's API answers at `/{tenant}/api/...`
and works on the tenant's database, like the pages that call it. A frontend that builds the API URL
from the page (`url('/api')`, a base URL read from the page) needs no change. Clients calling
`/api/...` without the tenant (mobile apps, integrations) must add it: `/acme/api/...`.

- **Sanctum.** Personal access tokens are stored in the tenant database (`personal_access_tokens`
  must be among the migrations run in tenants, as it is in a default app): a token works only in the
  tenant that issued it, and tokens issued in the central database before the upgrade are not seen
  by tenants. Issue them again in each tenant.
- **Keeping an API central.** Register it with `Tenant::centralRoutes()`, or publish the config and
  add `'api/*'` to `routes.excluded_patterns` (a config published from 1.x still lists it and
  nothing changes).
- **Request path checks.** In a tenant the request path starts with the tenant: `$request->is('api/*')`
  (used to render JSON errors, for example) no longer matches `acme/api/users`. Use
  `$request->expectsJson()` or the route name (`routeIs()`); a pattern such as `*/api/*` also
  matches central paths whose second segment is `api`.
  `tenant:upgrade-check` flags the comparisons with the paths of tenant routes, notes those with
  patterns of no route, and notes the API routes that moved.
- `api` stays a reserved tenant name when the app has API routes (the first segment of an app route).
- **SPAs on the session** (`$middleware->statefulApi()`): the API of a tenant uses the session of the
  tenant, so a page of `acme` calls `/acme/api/...` (and `/acme/sanctum/csrf-cookie`). Nothing to
  change when the URLs come from the page.
- **CORS and CSRF.** The paths of `config/cors.php` and the paths left out of the CSRF check
  (`validateCsrfTokens(except: [...])`, the `$except` of the app's own middleware) also hold right
  after the segment of a tenant (`api/*` covers `acme/api/...`, not `anything/api/...`;
  `webhooks/*` covers `/acme/webhooks/...`). Usually nothing to change; check that no form of the
  tenants is left out of the CSRF check by a pattern meant for central paths.
  `tenant:upgrade-check` notes the files that leave paths out.

### Scheduled tasks (breaking)

`schedule:run` now runs the app's scheduled tasks in every tenant: Artisan commands through
`tenant:run`, callbacks and jobs in each tenant in turn. Until now they ran once on the central
database, which in a multitenant app holds no tenant data, so they did nothing useful. Nothing to
change in the crontab; the tasks in `routes/console.php` are to be marked (see below).

These still run once, outside tenants:

- commands of the infrastructure, listed in `schedule.central_commands` (`tenant:*`, `queue:*`,
  `horizon:*`, `backup:*`, `db:monitor`, `health:*`, `optimize`, `config:*`, `route:*`...);
- shell commands (`Schedule::exec()`) and jobs kept out of tenants (`GlobalJob`,
  `queue.excluded_jobs`, `queue.excluded_patterns`);
- tasks marked with `->inCentral()`.

```php
Schedule::command('reports:send')->daily();                 // in every tenant
Schedule::command('sitemap:generate')->daily()->inCentral(); // once, outside tenants
Schedule::command('backup:clean')->daily()->everyTenant();   // listed as central, run in every tenant
```

A task already written as `Schedule::command('tenant:run "reports:send"')` keeps working (`tenant:*`
is central). Filters (`when()`, `skip()`, `environments()`) and `withoutOverlapping()` apply to the
task as a whole, checked once outside tenants. To go back to the previous behaviour, set
`TENANT_SCHEDULE_AWARE=false` (`schedule.tenant_aware`).

The Artisan commands run in every tenant become `tenant:run "..."` commands: `schedule:list`
shows them so, and the locks of `withoutOverlapping()` and `onOneServer()`, named after the command,
take new names. A run of the previous release still going during the deploy is not seen by the new
one: deploy when no such task is running (`tenant:upgrade-check` lists these tasks).

`tenant:upgrade-check` fails until each task of the app now run in every tenant is marked: with
`->everyTenant()` when it works on the data of each tenant, with `->inCentral()` when it works on
central data or enters the tenants itself (a callback looping `Tenant::all()`, which would otherwise
run once per tenant in every tenant). Commands of libraries the app schedules itself
(`Schedule::command('model:prune')` in `routes/console.php`) are tasks of the app. Tasks the
libraries register are listed without failing: keep one central with `schedule.central_commands`.
A task not marked that enters other tenants itself and does not come back to its own (a loop of
1.x, also over some of the tenants or failing in one), or that enters every other tenant, is run
once anyway, with a warning in the log; a task leaving its tenant for a moment (to write on the central database), deleting it, or
reading another tenant and coming back is not taken for one (with two tenants, entering the other
one is: mark such a task `->everyTenant()`), and a task marked `->everyTenant()` always runs in every tenant. Jobs that are not tenant
aware (`public $tenantAware = false`) run once, outside tenants, as `GlobalJob` ones.
`schedule:run` called from a web request (`Artisan::call('schedule:run')` on hosting without cron)
now runs the tasks in every tenant too; called from a page of a tenant, the request gets its tenant
back as it was.

`tenant:run` and the scheduled callbacks serve the tenants from one process, as a queue worker does:
each tenant gets its own command object, its own scoped services and its own instances of the app's
singletons resolved in it (`$this->app->singleton(Settings::class, ...)` reading the settings from
the database, a `StripeClient` the app builds with the tenant's key), as with Octane each request
does. Singletons the framework and the packages bind, and
those resolved before the first tenant, are shared. `tenant:run` called from a tenant (a job, a page)
gives the caller its tenant back as it was.

### Search indexes (breaking)

With Laravel Scout, each tenant now has its own indexes: inside a tenant `scout.prefix` gets the
tenant (`acme_`). Import the searchable models again in each tenant; `tenant:upgrade-check` prints
the commands:

```bash
php artisan tenant:run "scout:import 'App\Models\Post'"
php artisan tenant:run scout:sync-index-settings   # with index settings in config/scout.php
```

`scout:sync-index-settings` run outside tenants syncs only the indexes without the tenant. The
indexes shared until now (without the tenant in their name) can then be flushed from the central
context.

### Other local disks (breaking)

Every disk of the app with the `local` driver now gets a tenant folder when its root is in
`storage/` or it has a `url`, not only `local` and `public`. Move the files of each tenant into
`<root>/tenants/<tenant>`; `tenant:upgrade-check` lists the disks. Local disks elsewhere (files
shipped with the code, files in `public/` whose URLs the app builds itself) stay shared; the check
lists them too. To keep every other disk shared, set `TENANT_STORAGE_LOCAL_DISKS=false`
(`storage.other_local_disks`).

### Configuration changed by a tenant (breaking)

Configuration a tenant changes is put back when the tenant is left or another tenant takes over:

- the keys the listeners of `TenantIdentified` and `DatabaseSwitched` change, as the README shows
  (`config(['services.stripe.secret' => $settings->stripe_secret])`, `App::setLocale()`), without
  listing them anywhere, also keys of its own (`config(['branding.color' => ...])`), which are
  removed. The configuration a service provider merges when a listener loads it for the first time
  stays, with any new top-level key set while it is loaded;
- the keys listed in `context.restored_config`, by default `mail`: the mail configuration changed
  later in the tenant (Cachet reads the sender from the tenant's settings when the mail manager is
  resolved).

Before, a queue worker, `tenant:run` or the scheduler kept the first tenant's values for the next
tenants and for the central context: a tenant without a key of its own used the previous tenant's,
a global job read the last tenant's. Code that read configuration a listener set after leaving the
tenant now reads the app's. `tenant:upgrade-check` lists the keys the listeners set.

The rest of the configuration stays as the app sets it (the request's `app.locale`, configuration
set in a middleware or a job). If the app sets keys per tenant outside the listeners, list them in
`context.restored_config`:

```php
// config/easy-multitenancy.php
'context' => [
    'restored_config' => ['mail', 'services.stripe'],
],
```

The mailers, the Markdown renderer and the notification channels are built again in each tenant.
Transports added with `Mail::extend()` and addresses set with `Mail::alwaysTo()` (or `alwaysFrom()`,
`alwaysReplyTo()`, `alwaysReturnPath()`) outside tenants are kept, also in every request of Octane;
a transport registered in a tenant (with that tenant's key) is the tenant's own. Work after the
response, streamed responses, the end of a synchronous job dispatched in a tenant and a tenant
calling `tenant:run` or `schedule:run` get the tenant back as it was left: its configuration and its
mail manager, with what its listeners set on the mailers. Its listeners do not run again (streamed
responses ran them again before).

### Jobs queued before installing

Jobs queued before installing the package have no tenant: they run in the central context, where
tenant routes (signed URLs, `route()` to forms) and data are missing. Let the queue drain before
installing, or retry them per tenant. `tenant:upgrade-check` counts the jobs without a tenant in
`database` queues.

### Links without the tenant

A GET request to a tenant page without the tenant (`/dashboard`) coming from a tenant page is now
redirected to that tenant's page; other GET requests go to the tenant picker (an Inertia visit loads
it in full). API paths (`/api/...`) are not sent to the picker: they answer 404 unless a tenant page
sent them. Files of `public/` requested under a tenant (`/acme/sw.js`) are served when they are
static files of a known type (scripts, styles, JSON, manifests, images, fonts, audio, video,
subtitles, PDF, WebAssembly, text); other files (source maps too), hidden ones and folders with their
own `.htaccess` are not. Nothing
to change, but forms posted to a fixed path still need `url()` or `route()`.

### Laravel Pulse and other tools

Pulse stays central: its dashboard is at `/pulse` (`pulse` and `pulse/*` are now in
`routes.excluded_patterns`; a dashboard moved with `PULSE_PATH` stays central at its path), and its entries go to the central connection when
`pulse.storage.database.connection` is not set. The path of the dashboard (`pulse.path`) stays central
also with a config published from 1.x, which does not list the two patterns. The users of the tenants get
their tenant in Pulse (`acme:1`), since their ids repeat from one tenant to another: the entries
recorded before show the users of all tenants under the bare id. `tenant:migrate` and
`tenant:run migrate` (also with `--path` or `--database`) leave out the migrations of Pulse and
Telescope, which name the central connection; run them with `php artisan migrate`.

Horizon and Telescope stay central as before. Nova was not tested: its frontend calls
`/nova-api/...` from a fixed path, which misses the tenant. Keep it central (add `'nova*'` to
`routes.excluded_patterns`).

### Laravel Cashier

The webhook route `cashier.webhook` is central again, at `/stripe/webhook`, the URL Stripe already
calls and the one `cashier:webhook` registers (in 1.x it was moved into the tenants, answered 404 at
`/stripe/webhook`, and `route('cashier.webhook')` gave the webhook of the tenant). Nothing to change
in Stripe. Each event is handled in the tenant of its object:

- the tenant whose billable model has the customer (`stripe_id`): the one named in the metadata of
  the object (`'tenant' => 'acme'`, under the name of the tenant parameter) when it has the
  customer, or else the one found opening the tenant databases one after the other, remembered in
  the central cache. The customer wins over metadata naming another tenant (a tenant renamed since,
  whose name another tenant took). Invoices and payment intents are found by their customer;
- the tenant named in the metadata, when no tenant has the customer;
- events of no tenant (of the account, of customers created outside the app) are handled outside
  tenants, after looking in every tenant database (for unsigned events, without
  `STRIPE_WEBHOOK_SECRET`, at most once every 10 seconds for the same customer, unless the event
  is its `customer.created`, which may arrive before the app saved the customer).

With many tenants, put the tenant in the metadata of the customers and subscriptions the app
creates (`createAsStripeCustomer(['metadata' => ['tenant' => Tenant::current()]])`,
`newSubscription(...)->withMetadata(['tenant' => Tenant::current()])`): those events then open only
the database of their tenant. With a
Stripe account per tenant, register `/acme/stripe/webhook` (`route('cashier.webhook.tenant')`) for
each and set the `cashier.webhook.secret` of each tenant in a listener of `TenantIdentified`. Code
linking `route('cashier.webhook')` now gets the central URL (`tenant:upgrade-check` notes it).

### State between tenants in workers, Octane and `tenant:run`

A process serving many tenants in turn no longer carries state of one tenant to the next:

- values memoized with `once()` are forgotten when the tenant changes;
- the users kept by the authentication guards in one tenant are forgotten in the next one
  (`auth()->user()` gave the user of the previous tenant); a user set outside tenants is kept;
- the instances of the app's own singletons a job resolved in its tenant are dropped at the end of
  the job, as `tenant:run` and the scheduled callbacks do (see Scheduled tasks). Their event
  listeners (closures bound to them, `[$this, 'method']`, the instance itself) are then called on
  the singleton of the tenant, built again if needed (outside tenants, only once the app resolves
  it again): a singleton listening to events from its constructor hears each event once, and a
  listener registered once for the process (`static::created([app(Recorder::class), 'record'])` in
  the `booted()` of a model) keeps working. What such a singleton collects goes with it: one keeping
  lines to write when the worker stops (`WorkerStopping`) writes none. Resolve it before the first
  tenant (in the `boot()` of a service provider) to keep it for the process;
- the permissions of `spatie/laravel-permission` (its `PermissionRegistrar`) are read again in each
  tenant: a worker judged a tenant with the roles of the previous one.

Code that counted on these values surviving a change of tenant (a value computed once per worker,
read in every tenant) computes them again in each tenant: keep such values outside tenants, in a
property of a singleton bound by a package or resolved before the first tenant. Not with `once()`:
its values are forgotten at each change of tenant wherever it is called. `tenant:upgrade-check`
notes the files using `once()`.

### Classes of the package extended by the app

Methods an app class may override changed:

- `TenantManager::forget(bool $keepOpenTransaction = false)`; `TenantManager::setCachePrefix()` is
  gone (every cache store is scoped by the package);
- `QueueTenantInjector::leaveTenant(bool $keepOpenTransaction = false)`;
- `TenantUrlGenerator::resolveTenant()` takes no argument;
  `TenantUrlGenerator::prefixGeneratedUrl(string $url, string $tenant, bool $absolute)`;
- `CreateTenantCommand::createDefaultUser()` returns `array|string` (the user created, or why not).

The broadcast manager is now `TenantBroadcastManager`: an app binding its own subclass of
`BroadcastManager` extends `TenantBroadcastManager` instead, or the package replaces it.
`tenant:upgrade-check` flags the overrides whose signature PHP refuses against the one of 2.0 (it
declares each of those classes in a PHP process of its own).

## From 0.x to 1.0

Start by running the upgrade check in your application. It only reads your code and data, and lists
what still needs changing (it exits with a failure code until the list is empty, so it can also run
in CI):

```bash
php artisan tenant:upgrade-check
```

Use `--path=` (repeatable) to scan directories other than `app`, `bootstrap`, `routes` and
`resources/views`.

### Requirements

Laravel 13 and PHP 8.4 or later.

### Route actions no longer receive the tenant

Tenant routes used to pass the tenant as the first argument to the controller or closure, because
Laravel passes route parameters by position. Actions now receive only their own parameters, and
route model binding runs against the tenant database:

```php
// Before
Route::get('posts/{post}', fn ($tenant, $post) => /* ... */);

// After
Route::get('posts/{post}', fn (Post $post) => /* ... */);
```

Wherever you need the tenant, use `Tenant::current()`. `$request->route('tenant')` now returns `null`.

### Tenant identifiers

Identifiers must be 2-63 characters of lowercase letters, numbers and single hyphens, not starting
or ending with a hyphen (`acme`, `acme-corp`). A tenant database with another name (for example
`-acme.sqlite` or `a.sqlite`) is no longer listed or reachable: rename the file to a valid
identifier. The upgrade check lists them.

`tenant:create` also rejects names that collide with paths the app already serves (`api`, `up`,
`horizon`, the first segment of a central route, ...).

### Storage

Storage isolation no longer switches the default disk to a `tenant` disk. Every disk listed in
`storage.disks` (default `local` and `public`) gets a `tenants/{tenant}` folder, and remote disks
such as S3 a `tenants/{tenant}` object prefix:

```php
'storage' => [
    'suffix_enabled' => env('TENANT_STORAGE_SUFFIX', true),
    'path' => env('TENANT_STORAGE_PATH', 'tenants'),
    'disks' => ['local', 'public', 's3'],
],
```

- Replace `Storage::disk('tenant')` with the disk you mean (`Storage::disk('local')`, or the default).
- Move existing files from `storage/app/tenants` into the `tenants` folder of the local disk
  (`storage/app/private/tenants` on a default Laravel 13 app). The upgrade check prints the exact
  paths.
- If you published the config file, add the `disks` key.

### Queue internals

If you call `QueueTenantInjector` yourself, `shouldRestoreTenant()`, `restoreTenant()` and
`cleanupTenant()` are replaced by `beginJob($job)` and `endJob($job)`. Apps that only dispatch jobs
need no change.

Note the behaviour changes:

- with `queue.strict_mode` (default on), a job whose tenant no longer exists is now marked as failed
  instead of running without a tenant;
- queues on the `database` driver always store jobs on the central connection.

### Central home

The default central home is now in English and follows the application locale (English and Italian
are included). To change the texts, publish the translations:

```bash
php artisan vendor:publish --tag="easy-multitenancy-translations"
```
