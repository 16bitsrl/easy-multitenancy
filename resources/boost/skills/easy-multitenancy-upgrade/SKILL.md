---
name: easy-multitenancy-upgrade
description: >
  Upgrade a Laravel app from 16bit/easy-multitenancy 1.x or 0.x to 2.0. Use when bumping the package to
  ^2.0, when tenant routes start receiving the wrong arguments after the upgrade, when tenant files or
  databases seem missing, or when asked to make an app compatible with easy-multitenancy 2.0.
compatibility: Laravel 13, PHP 8.4+.
---

# Upgrading easy-multitenancy to 2.0

Work through these steps in order and re-run the check until it passes. Do not rename tenant databases
or move files without telling the user first: those are their production data.

## 1. Update the dependency

```bash
composer require 16bit/easy-multitenancy:^2.0
```

2.0 requires Laravel 13 and PHP 8.4+, as 1.x. If the config is published, compare it with the
package's `config/easy-multitenancy.php`: a published config keeps the previous defaults (`home` in
`routes.excluded_routes`, `api/*` without `pulse`, `pulse/*` and `.well-known/*` in
`routes.excluded_patterns`) and lacks the new keys (`context`, `schedule`, `broadcasting`, `testing`,
`central.picker_attempts`, `storage.other_local_disks`), which then take their defaults.

## 2. Run the upgrade check

```bash
php artisan tenant:upgrade-check
```

It only reads. It lists, with file and line, everything below and exits with code 1 until nothing is
left; behaviour changes with nothing to fix are listed as notes. On a first install (no tenant yet) it
lists what to review without failing. Use `--path=` (repeatable) for code
outside `app`, `bootstrap`, `routes` and `resources/views`. It speaks the app's language (English and
Italian included).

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

## 4. Behaviour changes to review (from 0.x)

- `queue.strict_mode` (default on) now fails jobs whose tenant no longer exists instead of running them.
- Queues on the `database` driver always use the central connection.
- The default central home is in English and follows the app locale.
- `Tenant::sanitize()` turns spaces and underscores into hyphens.

## From 1.x to 2.0

Every item is in UPGRADE.md ("From 1.x to 2.0") with what to do. Ask the user before choosing for
them where a task, an API or a page belongs (tenant or central), before renaming tenants and before
moving files: those are their production data.

Flagged by the check (fix them):
- **Routes kept central by the previous default config**: a published config still lists `home` in
  `routes.excluded_routes`. Remove it so the app's `/` becomes each tenant's root page and `/` shows
  the tenant picker; if `/` must stay central, register it with `Tenant::centralRoutes()` and make
  sure it links only to central routes.
- **Routes kept central by the default config**: with a published config, add `'.well-known/*'` to
  `routes.excluded_patterns` (Pulse's dashboard stays central with any config).
- A published `central-home` view needs the hidden `to` field (see UPGRADE.md).
- Tenants named like the first segment of an app route (`settings`, `user`, `register`): in them
  `url('/settings/x')` and `redirect('/settings/x')` miss the tenant. Propose a new name to the user
  before running `tenant:rename`.
- Broadcasting (security: tenants shared channels before): channels of a tenant get the
  `tenant@{tenant}.` prefix. Echo in the browser with Pusher or Reverb needs no change (a script of the
  package renames its channels on tenant pages). Other clients (another connection, an authorizer
  other than Laravel's broadcasting routes, mobile or server clients) must subscribe to
  `Tenant::channel(...)` names and authorize at `/{tenant}/broadcasting/auth`; the check fails when
  Echo is used and nothing covers it (a `log` or `null` connection only gets a note). A published
  `broadcasting.tenant_channels` set to `false` is flagged: remove the key, there is no setting to
  share channels between tenants.
- `$request->is('api/*')` and `str_starts_with($request->path(), ...)` checks of tenant routes: use
  `expectsJson()` or `routeIs()` (those inside `shouldRenderJsonWhen()` keep working and are not listed).
- `schedule:run` runs tasks in every tenant; the check fails until each task of the app is marked:
  `->everyTenant()` for tasks on tenant data, `->inCentral()` for tasks on central data or looping the
  tenants themselves.
- App classes overriding package methods that changed (`TenantManager::forget()`,
  `setCachePrefix()`, `QueueTenantInjector::leaveTenant()`, `TenantUrlGenerator::resolveTenant()`,
  `prefixGeneratedUrl()`, `CreateTenantCommand::createDefaultUser()`): align the signature (the
  check asks PHP whether it is compatible with the 2.0 one).
- Direct calls to `QueueTenantInjector::beginJob()`: call `failJobWithoutTenant()` right after.

Noted by the check (review them):
- `api/*` is a tenant route (`/{tenant}/api/...`). Clients calling `/api/...` must add the tenant;
  Sanctum tokens issued in the central database must be issued again per tenant. To keep an API
  central use `Tenant::centralRoutes()` or add `'api/*'` to `routes.excluded_patterns`.
- The paths left out of the CSRF check and the paths of `config/cors.php` also hold after the tenant
  segment (`webhooks/*` covers `/acme/webhooks/...`).
- Scheduled commands run in every tenant become `tenant:run "..."` (also in `schedule:list`): the
  locks of `withoutOverlapping()` and `onOneServer()` take new names. Deploy when none is running.
  Tasks registered by libraries run in every tenant too: keep one central with
  `schedule.central_commands`.
- Configuration set by listeners of `TenantIdentified` / `DatabaseSwitched` is put back when the
  tenant is left: code that read it outside the tenant must set it there. Besides that only `mail` is
  put back: add other keys the app sets per tenant (`services.*`) to `context.restored_config`.
- `once()` values and the users of the authentication guards are forgotten when the tenant changes;
  the app's own singletons resolved in a job are dropped when it ends.
- Scout indexes are per tenant: run the `tenant:run "scout:import ..."` commands the check prints, and
  `tenant:run scout:sync-index-settings` when `config/scout.php` has index settings.
- Other local disks in `storage/` or with a `url` get tenant folders: move existing files.
- Cashier: `route('cashier.webhook')` is the central `/stripe/webhook`, which handles each event in the
  tenant whose database has its customer (the one of metadata `tenant` when it has it, or else
  looked up in every tenant database), or in the tenant of the metadata when none has it. Suggest putting the tenant in the metadata of customers and
  subscriptions. `cashier.webhook.tenant` is the webhook of a tenant (a Stripe account per tenant).
- With a Content Security Policy, call `Vite::useCspNonce()`: the package adds small scripts to tenant
  pages.
- Tests without `InteractsWithTenants` run without tenant routes: add the trait (with
  `createTenant()` or `actingAsTenant()`: its tenant databases start empty) where tests need
  tenants.
- Jobs queued before installing have no tenant: let the queue drain first.

Not detected:
- `route()` to a tenant page outside a tenant links the tenant picker instead of throwing.
- Every cache store is tenant-scoped, not only the default one; file stores keep each tenant under
  `tenants/`.
- Session, `XSRF-TOKEN` and remember-me cookies use the tenant path.
- Inertia starter kits: run `npm run build` after upgrading (Wayfinder files are regenerated without
  the tenant segment). Only laravel/wayfinder 0.1 is supported; SSR works with Inertia v2 and v3.
- Switching tenant inside a transaction throws a `LogicException`.
- Failed seeders are reported with a failure exit code instead of an exception; streamed responses and
  work after the response run in the tenant; the tenant middleware is a Livewire persistent
  middleware.

## 5. Verify

```bash
php artisan tenant:upgrade-check   # must report nothing to upgrade
php artisan test
```

Then open two tenants in the browser: log in on one and check you are a guest on the other, and that
records, uploads and links stay within each tenant.
