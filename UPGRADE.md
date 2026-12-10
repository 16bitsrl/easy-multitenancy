# Upgrade guide

## From 1.1 to 1.2

Run `php artisan tenant:upgrade-check`: it flags what follows.

### The app's `/` is a tenant page

The default config no longer excludes the route named `home` from tenant prefixing. If you have
not published the config, your `/` route now answers at `/{tenant}` (where `url('/')` and Fortify's
logout already pointed), and `/` shows the package's tenant picker.

If you published the config, `routes.excluded_routes` still lists `home` and nothing changes. Remove
it to get the new behaviour. If your `/` must stay central, register it with
`Tenant::centralRoutes()` instead, and make sure it links only to central routes: `route('login')`
needs a tenant.

### Links to tenant pages outside tenants

`route()` to a tenant page (a GET route) no longer throws outside a tenant: it links the tenant
picker with the page to continue to (`/?to=%2Flogin`). Code that relied on the exception to detect a
missing tenant should check `Tenant::current()` instead. If you published the `central-home` view,
add the hidden field that carries the page, inside the form:

```blade
@if(! empty($to))
    <input type="hidden" name="to" value="{{ $to }}">
@endif
```

### Well-known URLs

`.well-known/*` is now excluded from tenant prefixing. A published config keeps the previous list:
add `'.well-known/*'` to `routes.excluded_patterns`.

### Cookies

Session, `XSRF-TOKEN` and remember-me cookies set in a tenant now use the tenant path (`/acme`).
Nothing to do: browsers keep sending the previous cookies until they are replaced, so users stay
logged in, and logging out also clears the previous remember-me cookie.

### Tests

Tests that do not use `InteractsWithTenants` now run without tenant routes, as the app did before
installing the package. If some of your tests relied on tenant routes without the trait, add the
trait to them, or set `testing.tenants_only_with_trait` to `false`.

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
