## Easy Multitenancy

This app is multi-tenant with `16bit/easy-multitenancy`: one SQLite database per tenant, the tenant taken from the first URL segment (`/{tenant}/...`). Every web route is prefixed with `{tenant}` automatically, the app's `/` included (it becomes each tenant's root page), except central routes and the excluded patterns in `config/easy-multitenancy.php`. `/` serves the package's tenant picker.

- Read the tenant with `Bit16\EasyMultitenancy\Facades\Tenant::current()`. Never add a `$tenant` parameter to controllers or route closures, and never read `$request->route('tenant')`: the tenant is not passed to actions.
- Declare routes without the tenant segment (`Route::get('invoices/{invoice}', ...)`); generate URLs with `route()` / `url()` without passing the tenant.
- Landlord routes go inside `Tenant::centralRoutes(function () { ... })`. Models that always live in the central database use the `UsesCentralConnection` trait.
- Queued jobs carry the tenant automatically. Jobs that must run without a tenant implement `Bit16\EasyMultitenancy\Contracts\GlobalJob`.
- Files: the disks in `easy-multitenancy.storage.disks` and the app's other local disks in `storage/` (or with a `url`) are already tenant-scoped; do not add the tenant to paths yourself. Scout indexes are per tenant too.
- The API (`api/*`) is a tenant route (`/{tenant}/api/...`), with Sanctum tokens per tenant. In a tenant the request path starts with the tenant: never test it with `$request->is('api/*')`; use `expectsJson()` or route names.
- `schedule:run` runs scheduled tasks in every tenant; commands of the infrastructure (`schedule.central_commands`) and tasks marked `->inCentral()` run once, outside tenants. Mark new tasks with `->everyTenant()` or `->inCentral()` (callbacks looping `Tenant::all()` are central); the mark always wins.
- Tenant migrations live in `database/migrations` and run with `php artisan tenant:migrate {tenant}` or `tenant:migrate-all`. Run any other command in every tenant with `tenant:run "command --options"`.
- Outside a tenant, `route()` to a tenant page links the tenant picker (`/?to=%2Flogin`); forms, endpoints and signed URLs need the tenant (`route('logout', 'acme')`).
- A route with its own `{tenant}` parameter (a Filament panel with tenancy) gets the tenant segment as `{_tenant}`; there `route(..., ['tenant' => $team])` passes the route's own parameter.
- Inertia frontends: Wayfinder routes are generated without the tenant segment and get the tenant of the page at runtime; never add the tenant to Wayfinder calls or hardcode `/acme` in JavaScript. Run `npm run build` after changing routes. Supported: laravel/wayfinder 0.1, SSR with Inertia v2 and v3.
- Broadcasting: inside a tenant, channels get a `tenant@{tenant}.` prefix. Keep `routes/channels.php` callbacks for the unprefixed name. With Pusher or Reverb, Echo in the browser keeps the unprefixed names (`useEcho('orders.1')`): a script of the package renames them on tenant pages. Other clients subscribe to `Tenant::channel('orders.1')` and authorize at `/{tenant}/broadcasting/auth`. Never send tenant data on public channels.
- Tests without the `Bit16\EasyMultitenancy\Testing\InteractsWithTenants` trait run the app without tenants. To test inside a tenant, use the trait and `$this->actingAsTenant('acme')`; `Storage::fake()` works inside tenants.
- Activate the `easy-multitenancy` skill for details, and `easy-multitenancy-upgrade` when upgrading from 1.x or 0.x to 2.0.
