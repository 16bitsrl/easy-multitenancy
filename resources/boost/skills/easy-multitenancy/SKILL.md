---
name: easy-multitenancy
description: >
  Build features in a Laravel app that uses 16bit/easy-multitenancy (one SQLite database per tenant,
  tenant from the first URL segment). Use when adding routes, controllers, Livewire components, models,
  migrations, queued jobs, file storage, cache or tests in such an app, when creating or migrating
  tenants, or when something reads or writes the wrong tenant's data.
compatibility: Requires 16bit/easy-multitenancy ^2.0 on Laravel 13.
---

# Easy Multitenancy

## How a request becomes tenant-scoped

- Every route is prefixed with `{tenant}` at boot (`dashboard` becomes `{tenant}/dashboard`, the app's
  `/` becomes the tenant root `{tenant}`), unless it is a central route or matches
  `routes.excluded_routes` / `routes.excluded_patterns` (`up`, `.well-known/*`, assets...). The API
  (`api/*`) is a tenant route: `/{tenant}/api/...`, Sanctum tokens stored in the tenant database.
- In a tenant the request path includes the tenant (`acme/api/users`): `$request->is('api/*')` and
  `str_starts_with($request->path(), 'api/')` do not match; use `expectsJson()` or route names
  (`routeIs()`). The callback of `$exceptions->shouldRenderJsonWhen()` is also asked with the path
  without the tenant, so API errors stay JSON. OAuth discovery of an MCP server works per tenant:
  `/.well-known/oauth-protected-resource/acme/mcp` and `/.well-known/oauth-authorization-server/acme`
  are answered in acme. CardDAV/CalDAV of `monicahq/laravel-sabre` answers at `/{tenant}/dav`. SPAs on the session
  (`statefulApi()`) use the tenant's session at `/{tenant}/api/...`; `config/cors.php` paths and CSRF
  exceptions (`validateCsrfTokens(except: ...)`) also hold right after the tenant segment.
- Pulse, Horizon and Telescope stay central (`/pulse`, `/horizon`, `/telescope`); Pulse writes on the
  central connection, with users keyed by tenant (`acme:1`), and `tenant:migrate` (and
  `tenant:run migrate`, also with `--path` or `--database`) skips migrations naming another connection
  than the tenant one. Telescope entries and Horizon jobs of a tenant are tagged `tenant:acme`.
  Outside `local` the gates `viewHorizon` / `viewTelescope` get the central user, never a tenant
  user (the same email can sign up in any tenant): do not open the dashboards to tenant users; without
  central users run `php artisan tenant:dashboard-link` (single use link, 15 minutes) on the server.
- A tenant request stays in its tenant until it is terminated (`RequestHandled` listeners, terminable
  middleware, `defer()`); a queued job until the listeners of its end have run.
  Cashier's webhook stays at `/stripe/webhook` (what `cashier:webhook` registers): each event runs in
  the tenant whose billable model has its customer (the one named by `metadata.tenant` of the
  Stripe object when it has it, or else found by opening the tenant databases in turn), or in the
  tenant of the metadata when no tenant has the customer. Set that metadata on the
  customers and subscriptions the app creates in Stripe (`createAsStripeCustomer()`,
  `withMetadata()`).
  `/` serves the package's tenant picker unless the app declares a central `/`.
- The `tenant` middleware runs before the session starts. It switches the default database connection to
  the tenant's SQLite file, scopes cache keys, the session, `XSRF-TOKEN` and remember-me cookies (tenant
  name and `/{tenant}` path) and the configured disks, then removes the tenant from the route parameters.
- Identifiers are 2-63 characters of lowercase letters, numbers and single hyphens (`acme`, `acme-corp`).

## Routes, controllers and URLs

```php
// routes/web.php: no tenant segment, no tenant argument
Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');

public function show(Invoice $invoice) // bound from the tenant database
{
    $tenant = Tenant::current(); // 'acme'
}

route('invoices.show', $invoice); // /acme/invoices/42 inside a tenant request
route('invoices.show', ['tenant' => 'contoso', 'invoice' => 42]); // another tenant
```

Do not add `$tenant` to action signatures and do not read `$request->route('tenant')`: both have been wrong
since 1.0 (the action would receive the next parameter, the route value is `null`).

A route that already has its own `{tenant}` parameter, such as a Filament panel with tenancy
(`app/{tenant}/settings`), keeps it: its tenant segment is `{_tenant}`
(`{_tenant}/app/{tenant}/settings`). There `tenant` is the route's own parameter (the team) in
`route()` and `$request->route('tenant')`; the tenant segment is filled with the current tenant (pass
`_tenant` to link another tenant).

`Route::redirect('old', 'new')` (relative destination) stays inside the tenant; streamed responses
(`streamDownload()`, `Storage::download()`) write their body in the tenant of the request.

## Inertia frontends (Wayfinder, SSR, passkeys, Ziggy)

- `wayfinder:generate` writes routes without the tenant segment; the generated files add the tenant of
  the page (from `<meta name="easy-multitenancy-tenant">`, added by the package to tenant pages). Call
  `login.url()`, `dashboard()` and the actions as usual: no tenant argument, no `/acme` hardcoded.
  Regenerate with `npm run build` / `npm run dev` after changing routes.
- Only laravel/wayfinder 0.1 is supported: with 1.0 / `next` the command fails with "could not add the
  tenant". Do not work around the error by editing generated files.
- SSR works with Inertia v2 and v3; one SSR server serves every tenant.
- An Inertia visit to another tenant (or between a tenant and a central page) answers 409 and loads
  the page in full, through an Inertia asset version tied to the tenant: link other tenants as usual,
  nothing to handle in the frontend. In tests that send `X-Inertia` by hand to a tenant page, also
  send `X-Inertia-Version` with `Inertia::getVersion()` read inside the tenant.
- A central and a tenant route may share a path; if `wayfinder:generate` says it cannot tell them
  apart, change one of them, never the generated files.
- `@laravel/passkeys` requests, and the fixed paths of single page apps (`axios.post('/login')`,
  `fetch('/api/v1/items')`, any method), are sent to the tenant by a script on tenant pages; routers
  reading the `<base>` (vue-router's `createWebHistory()`, Angular) start at `/{tenant}/`. Keep fixed
  paths in the frontend as they are; do not add a `<base>` element or hardcode `/acme`. React Router
  needs a `basename`. With a CSP, use `Vite::useCspNonce()`. Off with `frontend.tenant_paths`.
- Tenant names cannot be the first segment of an app route (`settings`, `user`, `register`): when
  adding a route with a new first segment, check `php artisan tenant:list` for a tenant named like it.
  In such a tenant `url('/settings/x')` and `redirect('/settings/x')` miss the tenant; propose a
  rename (`tenant:rename`) to the user.

## Broadcasting

- Inside a tenant, events go to `tenant@{tenant}.`-prefixed channels (`private-tenant@acme.orders.1`).
  Write `routes/channels.php` callbacks for the unprefixed name (`orders.{order}`); they run in the
  tenant and are reached through `/{tenant}/broadcasting/auth`, which refuses other tenants' channels
  and names without the tenant (logged as a warning).
- Echo in the browser with Pusher or Reverb: keep the unprefixed names (`Echo.private('orders.1')`,
  `useEcho('orders.1')`) and the default `authEndpoint` (or the app's API one, a tenant route); a script of the package on tenant pages adds
  the tenant on the app's WebSocket and sends authorizations to the tenant. Do not add the tenant
  yourself (names already with the tenant are sent as they are, so it is harmless).
- Pusher's user authentication: in a tenant the user id on the socket is `tenant@acme.1`; send to
  `Tenant::channel((string) $user->id)`.
- Other clients (another connection, an authorizer on a central path or in a controller of the app,
  mobile or server clients) subscribe
  to `Tenant::channel('orders.1')` (pass it from the server) and authorize at
  `/{tenant}/broadcasting/auth`. Central channels must be listened to from central pages.
- Public channels are prefixed but public: never broadcast tenant data on them.

## Central (landlord) code

```php
Tenant::centralRoutes(function () {
    Route::middleware('web')->get('pricing', PricingController::class)->name('pricing');
});
```

- Central routes keep their URI and run without a tenant. `route('pricing')` is never tenant-prefixed.
- Inside a tenant, `url('/')` is the tenant root page; link the central home with a named central route.
- Outside a tenant, `route('login')` links the tenant picker (`/?to=%2Flogin`), which continues to
  `/{tenant}/login` once a tenant is chosen. Forms, endpoints and signed URLs still need the tenant:
  pass it explicitly (`route('logout', ['tenant' => 'acme'])` or `route('logout', 'acme')`).
- Models stored in the central database: `use UsesCentralConnection;` (requires
  `easy-multitenancy.central.enabled`).

## Data, cache, files

- Tenant tables come from the app's normal migrations, run per tenant:
  `php artisan tenant:migrate acme`, `tenant:migrate-all`, `tenant:seed acme`, `tenant:seed-all`.
- `tenant:create acme` creates the database, migrates, runs `seeders.on_create` and an admin user.
- Seeders run in the tenant without a request; `route()` still includes the tenant. A failed seeding
  leaves the rows written before the error: start again with `tenant:migrate acme --fresh --seed`.
- Every cache store is scoped per tenant, also when read by name (`Cache::store('file')`): keys are
  prefixed (Redis, Memcached), database stores use the tenant database, `file` stores a tenant folder.
- Disks in `storage.disks` (default `local`, `public`) store under `tenants/{tenant}`; S3-like disks get an
  object prefix. The app's other `local` disks in `storage/` or with a `url` do too
  (`storage.other_local_disks`); local disks elsewhere stay shared, and so does a local disk in `public/`
  without a `url`, even when listed. Use `Storage::disk(...)` normally and
  never build tenant paths by hand.
- Laravel Scout indexes are per tenant (`scout.prefix` gets `acme_`): import with
  `php artisan tenant:run "scout:import 'App\Models\Post'"`.
- Configuration set by listeners of `TenantIdentified` or `DatabaseSwitched` is put back when the tenant
  is left, and the keys they add are removed (not the configuration of a service provider they load).
  Mail configuration changed anywhere in a tenant is put back too, and
  mailers and `Mail::extend()` transports are rebuilt per tenant: set tenant-specific mail config inside
  the tenant, not once at boot. Other keys set per tenant outside those listeners are put back only when
  listed in `context.restored_config`.
- A web request of a tenant is in the tenant before the service providers boot (`identify_before_boot`):
  settings a provider reads from the database in `boot()` are the tenant's on the web. Queue workers,
  `tenant:run`, the scheduler and tests boot once, outside tenants: apply such settings again in a
  `TenantIdentified` listener. A provider reading a central-only table at boot must use the central
  connection. Never add a central route whose first segment is the name of an existing tenant: it
  would boot in that tenant (`tenant:upgrade-check` lists such tenants).

## Queues

- Jobs dispatched inside a tenant carry it and run in that tenant; nothing to add to the job. The
  app's singletons a job resolves in its tenant are dropped when it ends.
- Jobs for all tenants or the landlord: implement `GlobalJob`, list them in `queue.excluded_jobs` /
  `queue.excluded_patterns`, or set `public bool $tenantAware = false;`.
- To run an Artisan command in every tenant, use `php artisan tenant:run "reports:send --daily"`
  (`--tenant=acme` to pick tenants). It keeps going when one tenant fails and exits with a failure
  listing them. Quote class names as in a shell: `tenant:run "scout:import 'App\Models\Post'"`.
  Each tenant gets its own instances of the app's singletons; started from a tenant, it gives that
  tenant back at the end.

## Scheduler

- `schedule:run` runs every scheduled task in every tenant (commands through `tenant:run`, callbacks and
  jobs in each tenant in turn); no `tenant:run` needed in `routes/console.php`.
- Once, outside tenants: commands in `schedule.central_commands` (`tenant:*`, `queue:*`, `backup:*`,
  `db:monitor`, `health:*`, `optimize`...), shell commands, `GlobalJob` or `$tenantAware = false` jobs and tasks marked
  `->inCentral()`. `->everyTenant()` runs a central-listed command in every tenant.
  `TENANT_SCHEDULE_AWARE=false` turns it off.
- Mark callbacks that loop `Tenant::all()` themselves, or work on central data, with `->inCentral()`.
  An unmarked task that enters other tenants and does not come back to its own (or enters all of them)
  runs in the first tenant only, with a warning; a
  mark always wins.

## Running code for a tenant outside a request

```php
Tenant::identify('acme');
try {
    // default connection, cache, session settings and disks are acme's
} finally {
    Tenant::forget();
}
```

## Managing tenants

- `tenant:create`, `tenant:list`, `tenant:migrate(-all)`, `tenant:seed(-all)`.
- `tenant:delete acme` asks for confirmation and keeps a copy of the database in
  `database/tenants/backups`; `--files` also deletes the tenant folder on the scoped disks.
- `tenant:rename acme acme-corp` moves the database and files. URLs change and users log in again;
  let the queue drain first. Both commands are destructive: ask the user before running them.

## Tests

Tests that do not use the package's trait run the app without tenants (routes without the tenant
segment, default database), so the tests written before installing the package keep passing. To test
inside tenants, use the trait in a test class or in the app's `TestCase`:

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

- `actingAsTenant('acme')` creates the tenant if needed (migrated, seeded with
  `seeders.on_create`) and makes it current for the test body, so `route()` includes `/acme`.
  Tenant databases live in a temporary folder and are removed after each test.
- Each request made by the test runs in the tenant of its URL (central URLs run without a tenant);
  the tenant the test acts as is current again afterwards.
- `createTenant('globex')` adds more tenants; assert isolation by writing in one and reading from another.
- Works with `RefreshDatabase`; session assertions see the session of the request, and each context
  (central, each tenant) keeps its own session from one request to the next.
- `Storage::fake('public')` stays a fake inside tenants, with a folder per tenant: assert on
  `Storage::disk('public')` while acting as the tenant that stored the file.
- With the `array` cache store each context keeps its cache across requests: throttles,
  `RateLimiter::increment()` in the test and `Cache::put()` before a request work as without tenants.
