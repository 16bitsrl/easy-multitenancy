---
name: easy-multitenancy-upgrade
description: >
  Upgrade a Laravel app from 16bit/easy-multitenancy 0.x to 1.0. Use when bumping the package to ^1.0,
  when tenant routes start receiving the wrong arguments after the upgrade, when tenant files or
  databases seem missing, or when asked to make an app compatible with easy-multitenancy v1.
compatibility: Laravel 13, PHP 8.4+.
---

# Upgrading easy-multitenancy to 1.0

Work through these steps in order and re-run the check until it passes. Do not rename tenant databases
or move files without telling the user first: those are their production data.

## 1. Update the dependency

```bash
composer require 16bit/easy-multitenancy:^1.0
```

v1 requires Laravel 13 and PHP 8.4+. If the config is published, compare it with the package's
`config/easy-multitenancy.php` and add the new `storage.disks` key.

## 2. Run the upgrade check

```bash
php artisan tenant:upgrade-check
```

It only reads. It lists, with file and line, everything below and exits with code 1 until nothing is
left. Use `--path=` (repeatable) for code outside `app`, `routes` and `resources/views`.

## 3. Fix each kind of finding

**Route actions that still expect the tenant argument.** Remove the `$tenant` parameter. Where the code
used it, call `Tenant::current()` instead.

```php
// before
public function show($tenant, Invoice $invoice) { ... $tenant ... }
// after
public function show(Invoice $invoice) { ... Tenant::current() ... }
```

Also check Livewire `mount()` methods and closures that took the tenant first.

**Code that reads the tenant from the route** (`$request->route('tenant')`, `->parameter('tenant')`):
replace with `Tenant::current()`.

**The removed `tenant` disk** (`Storage::disk('tenant')`): use the disk the files belong to
(`Storage::disk('local')` or the default disk). Disks listed in `storage.disks` are tenant-scoped.

**Removed `QueueTenantInjector` methods** (`shouldRestoreTenant`, `restoreTenant`, `cleanupTenant`): use
`beginJob($job)` / `endJob($job)`, or drop the custom code, since the package handles the job lifecycle.

**Tenant databases with invalid names**: identifiers must now be 2-63 characters of lowercase letters,
numbers and single hyphens. Propose a new name to the user, then rename the `.sqlite` file and update
anything that stores the old name (links, central records).

**Tenant files in the previous storage location**: files moved from `storage/app/tenants/{tenant}` to a
`tenants/{tenant}` folder in each disk (`storage/app/private/tenants/{tenant}` for the default local
disk). Move them with the command the check prints, and move files meant to be public to the public
disk's `tenants` folder.

**Published views to update**: a view published before 1.0 (usually `central-home.blade.php`) has fixed
Italian texts. If the app did not customise it, delete it so the default, translated view is used;
otherwise port the customisations onto the current package view.

## 4. Behaviour changes to review

- `queue.strict_mode` (default on) now fails jobs whose tenant no longer exists instead of running them.
- Queues on the `database` driver always use the central connection.
- The default central home is in English and follows the app locale.
- `Tenant::sanitize()` turns spaces and underscores into hyphens.

## From 1.1 to 1.2

- **Routes kept central by the previous default config** (flagged by the check): a published config
  still lists `home` in `routes.excluded_routes`. Remove it so the app's `/` becomes each tenant's root
  page and `/` shows the tenant picker; if `/` must stay central, register it with
  `Tenant::centralRoutes()` and make sure it links only to central routes.
- Add `'.well-known/*'` to a published `routes.excluded_patterns`.
- A published `central-home` view needs the hidden `to` field (see UPGRADE.md).
- Tests without `InteractsWithTenants` now run without tenant routes.
- `route()` to a tenant page outside a tenant links the tenant picker instead of throwing (a tenant
  passed positionally still links the page directly).
- Every cache store is tenant-scoped, not only the default one: values written to a store read by name
  before the upgrade are not seen from tenants any more.
- Routes with their own `{tenant}` parameter (Filament panels with tenancy) get the tenant segment as
  `{_tenant}` (noted by the check, nothing to fix: they could not work before).
- Inertia starter kits: run `npm run build` after upgrading (Wayfinder files are regenerated without the
  tenant segment). Only laravel/wayfinder 0.1 is supported; SSR works with Inertia v2 and v3.
- Tenants named like the first segment of an app route (`settings`, `user`, `register`) are listed by the
  check, which fails until they are renamed: in them `url('/settings/x')` and `redirect('/settings/x')`
  miss the tenant. Propose a new name to the user before running `tenant:rename`.
- Broadcasting (breaking, security: tenants shared channels before): channels of a tenant get the
  `tenant@{tenant}.` prefix. Echo in the browser with Pusher or Reverb needs no change (a script of the
  package renames its channels on tenant pages). Other clients (another connection, an authorizer on
  a central path, mobile or server clients) must subscribe to `Tenant::channel(...)` names and authorize at
  `/{tenant}/broadcasting/auth`; the check fails when Echo is used and nothing covers it (a `log` or `null` connection only gets a note). There is no
  setting to share channels between tenants; a published config with `broadcasting.tenant_channels`
  set to `false` is flagged: remove the key.
- Failed seeders are reported with a failure exit code instead of an exception; streamed responses run
  in the tenant; the tenant middleware is a Livewire persistent middleware.
- `api/*` is a tenant route now (`/{tenant}/api/...`). Clients calling `/api/...` must add the tenant;
  Sanctum tokens issued in the central database must be issued again per tenant. To keep an API central,
  ask the user, then use `Tenant::centralRoutes()` or add `'api/*'` to `routes.excluded_patterns`. Fix
  `$request->is('api/*')` checks flagged by the check (`expectsJson()` or `is('*/api/*')`).
- `schedule:run` runs tasks in every tenant; the check fails until each task of the app is marked:
  `->everyTenant()` for tasks on tenant data, `->inCentral()` for tasks on central data or looping the
  tenants themselves. Ask the user when unsure.
- The configuration set by listeners of `TenantIdentified` / `DatabaseSwitched` is now put back when the
  tenant is left (the check notes the keys): code that read it outside the tenant must set it there.
  Besides that only `mail` is put back: if the app sets other keys per tenant elsewhere (`services.*`),
  add them to `context.restored_config`.
- Scout indexes are per tenant: run the `tenant:run "scout:import ..."` commands the check prints.
- Other local disks in `storage/` or with a `url` get tenant folders: move existing files (ask the user
  first, they are production data).
- Jobs queued before installing have no tenant: let the queue drain first.

## 5. Verify

```bash
php artisan tenant:upgrade-check   # must report nothing to upgrade
php artisan test
```

Then open two tenants in the browser: log in on one and check you are a guest on the other, and that
records, uploads and links stay within each tenant.
