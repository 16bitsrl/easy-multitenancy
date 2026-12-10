# Upgrade guide

## From 1.1 to 1.2

Run `php artisan tenant:upgrade-check`: it flags what follows.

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
exists); change it with `central.picker_attempts` (`TENANT_PICKER_ATTEMPTS`). If you published the
`central-home` view, add the hidden field that carries the page, inside the form (the check flags a
view without it):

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

### Transactions

A global job run synchronously inside a tenant's `DB::transaction()` keeps the transaction (it was
rolled back). Switching to another tenant inside a transaction throws a `LogicException` and leaves
the current tenant active. A transaction left open at the end of a request or job is still rolled
back.

### Tests

Tests that do not use `InteractsWithTenants` now run without tenant routes, as the app did before
installing the package. If some of your tests relied on tenant routes without the trait, add the
trait to them, or set `testing.tenants_only_with_trait` to `false`.

With the trait, each context (central, each tenant) keeps its own session across the requests of a
test, as a browser does: a central request no longer sees the session of the previous tenant
request.

A disk faked with `Storage::fake()` stays a fake in tenants, with a folder per tenant: what a tenant
request stores is in the fake, not in the app's storage.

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
snapshot of a page of another tenant answers 404.

### Queue strict mode

`QueueTenantInjector::beginJob()` no longer fails a job whose tenant is gone: it records it, and
`failJobWithoutTenant()` fails it. Only code that calls `beginJob()` directly is affected: call
`failJobWithoutTenant()` right after it.

## From 0.x to 1.0

Start by running the upgrade check in your application. It only reads your code and data, and lists
what still needs changing (it exits with a failure code until the list is empty, so it can also run
in CI):

```bash
php artisan tenant:upgrade-check
```

Use `--path=` (repeatable) to scan directories other than `app`, `routes` and `resources/views`.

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
