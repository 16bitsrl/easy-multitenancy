# Changelog

## Unreleased

### Changed
- The route named `home` is no longer excluded from tenant prefixing by default. Laravel's starter kits name their `/` welcome page `home` and link it to `login`, `register` and `dashboard`: it answered 500 outside a tenant, and `/{tenant}` (where logout redirects) answered 404. Now the app's `/` is each tenant's root page (`/acme`) and `/` shows the package's tenant picker. A published config that still lists `home` keeps the old behaviour; `tenant:upgrade-check` flags it.
- Generating the URL of a tenant page (a GET route) outside any tenant (a central page linking `route('login')`, a job without tenant) no longer throws: it links the tenant picker at `/` with the page to continue to (`/?to=%2Flogin`), and the picker sends the user to `/{tenant}/login` once the tenant is chosen. Other routes (forms, endpoints), signed URLs, routes on another domain and routes whose tenant is not the first segment still require the tenant; a tenant passed positionally (`route('dashboard', 'acme')`, `URL::signedRoute('invite', ['acme'])`) links the page directly. The picker ignores destinations with `.` or `..` segments, which would leave the chosen tenant, and limits the tenant names one client can try (`central.picker_attempts`, 20 per minute). A published `central-home` view needs the new hidden `to` field to continue to the page. Applies only while the package's tenant picker serves `/`.
- **Breaking. Security.** Broadcasting: inside a tenant, events are sent on channels of that tenant. Until now every tenant used the same channels: an event of the tenant `globex` on `private-orders.1` reached the users the tenant `acme` had authorized for its own `orders.1` (the channel callbacks run in the tenant of the authorization, so they cannot tell). A channel `orders.1` now becomes `tenant@acme.orders.1` (`private-tenant@acme.orders.1` for a private channel, `presence-tenant@acme.room.1` for a presence channel), also for events broadcast after the response. Public channels get the prefix too, but stay public: anyone who knows the name can listen. Channel authorization (`/{tenant}/broadcasting/auth`) answers only for the channels of the tenant of the URL, with the callbacks of `routes/channels.php` written for the unprefixed name; it answers 403 to the channels of other tenants, to names without the tenant (logged as a warning, with the tenant and the channel) and, outside tenants, to every tenant channel. A channel authorization sent to `/broadcasting/auth` outside tenants (404, as the app authorizes no channel there), or to the app's own authorization endpoint of tenants without the tenant (`/api/broadcasting/auth`), is logged as a warning too. Channels with their own `guards` authorize the user of those guards (they answered 500 in a tenant). On tenant pages of apps broadcasting with Pusher or Reverb, a script lets Echo keep the names of the app (see Added); other clients subscribe to `Tenant::channel('orders.1')` and authorize at `/{tenant}/broadcasting/auth`. The start of the names is `broadcasting.channel_prefix` (`TENANT_BROADCASTING_CHANNEL_PREFIX`, `tenant@`: a channel of the app such as `tenant.5` cannot be taken for one of a tenant). No setting brings back the channels shared by every tenant: `tenant:upgrade-check` flags a `broadcasting.tenant_channels` set to `false` in a published config, which no longer applies.
- `tenant:create` and `tenant:rename` also reject the first segment of the app's own routes (`register`, `settings`, `user`, `passkeys`, `dashboard`...): `/settings/profile` would be both a page of every tenant and a page of the tenant `settings`, and the frontend could not tell them apart. Every first segment of a route the app adds later becomes a reserved name too. Existing tenants named like one keep their pages and `route()` links them, but in such a tenant URLs built from a path of the app starting with its name miss the tenant: in the tenant `settings`, `url('/settings/profile')` and `redirect('/settings/profile')` give `/settings/profile` (the page `profile` of the tenant) instead of `/settings/settings/profile`. `tenant:upgrade-check` lists them and fails until they are renamed (`tenant:rename`).
- The package no longer stores the tenant of a request as the URL default of the `tenant` parameter (`URL::defaults()`): `route()` still fills the tenant, during the request and in its response phase, from `Tenant::current()` and the tenant of the request kept by the URL generator. The URL defaults are left to the app: a default the app sets for its own `tenant` parameter (a team, in a Filament-like panel with tenancy) fills that parameter, is never taken for the tenant and is no longer cleared or replaced at the end of the request, nor on Octane events. `URL::getDefaultParameters()['tenant']` still gives the tenant inside a tenant (a request, `Tenant::identify()`, the testing trait's `actingAsTenant()`), unless the app set its own default for `tenant`; `Tenant::current()` is the way to read it.
- File cache stores keep each tenant under `{path}/tenants/{tenant}` (and `{lock_path}/tenants/{tenant}`) instead of `{path}/{tenant}`: a tenant named with two hexadecimal characters (`de`, `be`, `fa`, `01`...) shared its folder with central entries, and clearing its cache removed them. The tenants' file caches start empty once.
- `central.picker_attempts` set to `0` turns off the limit of the tenant picker. It blocked every attempt.
- A route of the app starting with its own `{tenant}` parameter (without the tenant middleware) can be kept out of tenants with `routes.excluded_routes` or `routes.excluded_patterns`. It was prefixed anyway.
- **Breaking.** `api/*` is no longer excluded from tenant prefixing: the app's API answers at `/{tenant}/api/...` and works on the data of the tenant, like the pages that call it. A frontend building its API URLs from `url('/')` or from the page's path called `/{tenant}/api/...` and got 404 (Koel could not log in), and an API called at `/api/...` read the central database (Cachet). Sanctum's personal access tokens are in the tenant database, so a token works only in its own tenant. A published config that lists `api/*` keeps the API central, as does `Tenant::centralRoutes()`. `api` stays a reserved tenant name when the app has API routes, as the first segment of an app route. `tenant:upgrade-check` notes the API routes that moved and flags code comparing the request path (`$request->is('api/*')`), which in a tenant starts with the tenant.
- **Breaking.** `schedule:run` runs the app's scheduled tasks in every tenant: Artisan commands through `tenant:run`, callbacks and jobs in each tenant in turn. They ran only in the central context, on the app's database, where a multitenant app has no data. Commands of the infrastructure (`schedule.central_commands`: `tenant:*`, `queue:*`, `horizon:*`, `backup:*`, `optimize`, `config:*`...), shell commands and jobs kept out of tenants (`GlobalJob`, `queue.excluded_jobs`, `queue.excluded_patterns`) still run once, outside tenants. `->inCentral()` keeps any task central, `->everyTenant()` runs one of the listed commands in every tenant. `schedule.tenant_aware` (`TENANT_SCHEDULE_AWARE`) set to `false` restores the previous behaviour. A task's filters (`when()`, `skip()`, `environments()`) are checked once, outside tenants. Jobs that are not tenant aware (`public $tenantAware = false`) run once too, also when the task has a `name()` or `description()`. A callback that enters the tenants itself (`Tenant::all()`, `Tenant::identify()`) runs once, with a warning in the log asking to mark it `->inCentral()`. Tasks also run in every tenant when `schedule:run` is called from a web request (`Artisan::call('schedule:run')` on hosting without cron). `tenant:upgrade-check` fails until each task of the app now run in every tenant is marked with `->everyTenant()` or `->inCentral()`; tasks of libraries are only noted.
- **Breaking.** Laravel Scout: inside a tenant, the search indexes get the tenant in their prefix (`scout.prefix` followed by `acme_`), so a tenant searches and indexes only its own models. Every tenant shared one index (Koel's TNTSearch index of songs): `scout:flush` or `scout:import` in one tenant emptied or filled the index of all of them. Existing indexes must be imported again in each tenant (`php artisan tenant:run "scout:import 'App\Models\Song'"`): `tenant:upgrade-check` prints the commands for the app's searchable models.
- **Breaking.** The app's other local disks get a tenant folder too, not only `local` and `public`: every disk with the `local` driver whose root is in `storage/` or that builds the URLs of its files (`url`). They were shared by every tenant, and `tenant:delete --files` left their files behind. Local disks elsewhere (files shipped with the code, files in `public/` whose URLs the app builds itself, such as Koel's `images`) stay shared: add them to `storage.disks` once their URLs go through the disk. `storage.other_local_disks` (`TENANT_STORAGE_LOCAL_DISKS`) set to `false` restores the previous behaviour. `tenant:upgrade-check` lists the disks given a tenant folder, whose files must be moved, and those left shared.
- **Breaking.** Mail configuration changed while a tenant is active (`config(['mail.from.address' => ...])`, as Cachet does from each tenant's settings) no longer carries over to the next tenant served by the same worker or Octane process: when the tenant is left or another tenant takes over, the `mail` configuration as it was before entering the tenant is put back. Only `mail` is put back, by default: the rest of the configuration is left as the app sets it (the request's `app.locale`, values set by `TenantIdentified` listeners or merged by a provider loaded in a tenant stay for the rest of the request or job). `context.restored_config` lists the keys put back (`['mail']`): add the ones the app sets per tenant (`services.stripe`, `broadcasting`), or set it to `[]` to keep the previous behaviour. Work after the response, streamed responses and the end of a synchronous job dispatched in a tenant get the tenant's mail configuration back. Mailers, the Markdown renderer and notification channels are built again in each tenant, so they read the tenant's settings; transports added with `Mail::extend()` and global addresses set with `Mail::alwaysTo()` / `alwaysFrom()` / `alwaysReplyTo()` outside tenants are kept, and so are fakes (`Mail::fake()`, `Notification::fake()`). In tests with the trait, configuration set by the test still applies to its requests.
- Laravel Pulse stays central: `pulse` and `pulse/*` are in `routes.excluded_patterns`, so its dashboard is at `/pulse` instead of in each tenant (where it read the tenant database), and its entries are written on the central connection while a tenant is active, when `pulse.storage.database.connection` is not set (the setting is given back when the tenant is left): from the requests of tenants Pulse wrote on the tenant database, which has none of its tables ("no such table: pulse_aggregates"). A config published before needs the two patterns: `tenant:upgrade-check` flags it. Cashier's webhook stays in each tenant (`/acme/stripe/webhook`), where the tenant's customers are: register one endpoint per tenant in Stripe.
- Pusher's user authentication (`/broadcasting/user-auth`, `signin()`): inside a tenant the id of the user sent to Pusher gets the tenant (`tenant@acme.1`), and so do the ids of its `watchlist`. Users with the same id in two tenants were the same user for Pusher: an event sent to user 1 of `acme` reached user 1 of `globex`. Send to `Tenant::channel((string) $user->id)`. The members of the presence channels of a tenant get the same id (`user_id`), so a user has one id on the socket; the data the channel callback returns for them (what Echo's `here()` and `joining()` give) is unchanged.
- `broadcasting.channel_prefix` set to an empty string falls back to `tenant@`: the channels of a tenant would have had the names of the app's own channels.
- **Security.** Files of `public/` requested under a tenant (`/acme/build/app.js`) are served only when they are static files of a known type (scripts, styles, JSON, manifests, images, fonts, audio, video, subtitles, PDF, WebAssembly, text), with their content type, also when their name has spaces or accents (`/acme/docs/Price%20list.pdf`). Source maps are not served under a tenant: they give the sources of the app. Any other file was sent, PHP sources included (`.phtml`, `.php5`, `.phar`, as text), and so were hidden files and folders, files in folders with their own `.htaccess` or `web.config`, and files reached through a link out of `public/`. Links of `filesystems.links` (`public/storage`) are followed.

### Added
- Laravel's Inertia starter kits (React and Vue) work without changes, frontend included:
  - Wayfinder: `wayfinder:generate` (run by `npm run build` and `npm run dev`) writes the routes without the tenant segment, and the generated files add the tenant of the page at runtime, read from a `<meta name="easy-multitenancy-tenant">` tag the package adds to the `<head>` of tenant pages (unless it is already there). Works with cached routes. A central route and a tenant route with the same methods and path (a central and a tenant `/pricing`) both stay in the generated files, each with its own URL; if Wayfinder could not tell them apart (the tenant route has its own domain), the command fails with an explicit error. Generated files whose content does not change are left as they are, so `npm run dev` does not reload the page at each generation. If the generated files have a layout the package does not know (laravel/wayfinder 1.0 / `next`), the command fails with an explicit error instead of producing URLs without the tenant. Supported: laravel/wayfinder 0.1.
  - Inertia visits from a page of one tenant (or a central page) to a page of another tenant (or a central page) load the page in full, so the frontend never keeps the previous tenant's context: the package ties Inertia's asset version to the tenant (`{version}-tenant-acme` in `acme`), and Inertia answers 409 with `X-Inertia-Location`. Visits within a tenant are left alone, whatever the `Referrer-Policy`. An app whose Inertia `ResponseFactory` is its own subclass keeps its version, and visits between tenants are not detected.
  - Server-side rendering (Inertia v2 and v3): pages are rendered with a placeholder for the tenant, which the package replaces in the HTML Node returns, so the SSR server keeps no tenant state. Tenant URLs in the page props are rendered like the page URL (active links match it during rendering), and text of the page that contains the placeholder is kept as it is. A page rendered without the package's SSR gateway (replaced by the app) still gets the tenant in its links, and a warning is logged once.
  - Laravel Echo with Pusher or Reverb (`laravel-echo`, `@laravel/echo-react`, `@laravel/echo-vue`): tenant pages get a small script that lets Echo keep the channel names of the app (`Echo.private('orders.1')`, `useEcho('orders.1')`). On the WebSocket connections of the app's key only (not Vite's, not other sites'), the channels the page subscribes to, leaves or whispers on get the tenant and the messages received lose it; channel authorizations posted to `/broadcasting/auth` (as a form or as JSON) go to `/{tenant}/broadcasting/auth`, for the channel with the tenant, and so do those posted to the app's own authorization endpoints that are tenant routes (`/api/broadcasting/auth`, registered with the API, goes to `/{tenant}/api/broadcasting/auth`). Names that already have the tenant of the page (`Tenant::channel()`) are sent as they are: a page can listen to a channel under both names, subscribed once, and each listener gets its events. Each WebSocket connection keeps its own channels. A channel of another tenant is never reached: it gets the tenant of the page, and its authorization fails. It carries the CSP nonce of `Vite::useCspNonce()`. Pusher's cache channels (`cache-`, `private-cache-`, `presence-cache-`, `private-encrypted-cache-`) get the tenant like the others. A page reached by a client-side navigation to a central page or to another tenant's (an SPA) leaves the names alone, a channel is left under the name it was subscribed with, and the events of the previous tenant's channels keep their full name. Works for apps served from a folder (also one named like a tenant), and with `fetch()` given a `Request` (form data included). Not covered: an `authEndpoint` or authorizer on a path that is not a tenant route, central channels listened to from tenant pages (they get the tenant), Pusher's transports other than WebSocket, clients outside the browser. `broadcasting.echo_script` (`TENANT_BROADCASTING_ECHO_SCRIPT`) set to `false` leaves it out.
  - `@laravel/passkeys`: its fixed paths (`/user/passkeys`, `/passkeys/login`, ...) are sent to the tenant of the page by a small script added to tenant pages only when `laravel/passkeys` is installed. It changes only those same-origin requests, can run more than once and carries the CSP nonce of `Vite::useCspNonce()`.
- `Tenant::channel('orders.1')` gives the name of a broadcasting channel in the current tenant, for the frontend.
- `tenant:upgrade-check` lists tenants named like the first segment of an app route (and fails until they are renamed), and notes (without failing) that broadcasting channels are now per tenant when the app has `routes/channels.php`. When the frontend uses Echo it notes that the package's script covers it (Pusher or Reverb connection), or that the frontend names the tenant channels itself, and otherwise (another connection, or the script turned off) fails, unless the app broadcasts nothing (`log` or `null` connection, as Koel unless Pusher is set up): Echo would listen to channels without the tenant.
- `Tenant::forget(keepOpenTransaction: true)` leaves a tenant for a while without rolling back its open transaction.
- `tenant:upgrade-check` notes (without failing) that the route `home` became each tenant's page when the config is not published, and flags a published tenant picker view without the `to` field.
- `tenant:upgrade-check` notes (without failing) the routes whose tenant segment takes another name because they have their own parameter named like it.
- An app's existing tests keep passing after installing the package. While PHPUnit or Pest runs, only tests using `InteractsWithTenants` get tenant routes; the other tests see the app as before (routes without the tenant segment, default database). `testing.tenants_only_with_trait` (default `true`) turns this off.
- `->inCentral()` and `->everyTenant()` on scheduled tasks (see above).
- A tenant page linked without the tenant (a fixed `href="/dashboard"` in a tenant page, as Cachet's header has) no longer answers 404: a GET from a page of a tenant of the same site is redirected to that tenant's page (`/acme/dashboard`), JSON requests included, other GET requests to the tenant picker, which continues to the page (`/?to=%2Fdashboard`; an Inertia visit loads it in full); JSON requests from elsewhere get 404. Also for an app served from a folder (`/myapp/dashboard`). Files of `public/` requested under a tenant (`/acme/sw.js`, `/acme/manifest.webmanifest`, from a frontend whose base URL is the tenant's) are served, also when a catch-all route of the tenant (a single page app's, as Koel's) answers 404 to them. Forms posted to a path without the tenant still fail: build their URL with `url()` or `route()`.
- `tenant:upgrade-check` notes (without failing) the API routes now in tenants, the scheduled tasks of libraries now run in every tenant, the search indexes to import in each tenant, the local disks given a tenant folder and those left shared, and the jobs waiting in a `database` queue without a tenant (queued before installing the package, they run in the central context). It flags code comparing the request path with `is()`.

### Fixed
- Ziggy (`@routes`, `new Ziggy()`): inside a tenant its `url` no longer contains the tenant, so the URLs it builds from tenant routes (`/{tenant}/...`) have the tenant once.
- `composer analyse` passes again with Larastan 3.16 / PHPStan 2.4.
- Testing trait: with `RefreshDatabase` (or `DatabaseTransactions`) on Laravel's base TestCase, every test after the first failed with "cannot VACUUM from within a transaction". The tenant is now left before the database is rolled back.
- The session, `XSRF-TOKEN` and remember-me cookies of a tenant now have the tenant's path (`/acme`), so a browser keeps one of each per tenant. With two tenants open, the second one replaced the first one's `XSRF-TOKEN`, and requests sent with it (axios, Inertia) failed with 419; logging in with "remember me" in a tenant dropped the remember-me cookie of the others. The path follows the app's URLs: `/myapp/acme` for an app served from a folder, behind a proxy prefix or with a forced root URL. On logout the remember-me cookie of the previous versions (on the configured session path, `/` by default) is cleared too. The app's own cookies keep their path. Existing sessions carry on.
- `tenant:create` and `tenant:rename` reject names taken by any route left unprefixed (such as Flux's `flux/flux.js` or Livewire's `livewire-<hash>/livewire.js`) or by a file or folder of `public/` (`build`, `storage`), not only by central routes.
- `/.well-known/*` URLs (such as the starter kits' `/.well-known/passkey-endpoints`) stay at the root of the site instead of moving under each tenant, where clients never look for them.
- The worker output shows the real duration of a job failed by strict mode (it showed the time since 1970, such as "61yrs 10mos ... FAIL"). The failure now happens after the worker's own "before job" listener: `QueueTenantInjector::beginJob()` only records a missing tenant, and `failJobWithoutTenant()` fails the job. Code calling `beginJob()` directly should call both.
- Every cache store is the tenant's, not only the default one. Stores read by name (`Cache::store('file')`, `Cache::store('database')`) or used by the rate limiter (`cache.limiter`) were shared by every tenant and the central context. Database stores, whatever their name, keep values and locks in the tenant database, also with `lock_connection` set (it pointed locks at the central database); file stores use a tenant folder; other stores get the tenant key prefix; in-memory (`array`) stores keep the content of each context apart (a context finds again what it stored, so throttles and rate limiters keep counting across the requests of a test), and memoized values (`Cache::memo()`) start empty in each context. Stores resolved before a tenant (queue workers, Octane, an injected `Illuminate\Contracts\Cache\Repository`, the rate limiter) follow the current tenant in place: cache values, rate limits and unique job locks were shared by every tenant.
- A global job dispatched synchronously inside a tenant's `DB::transaction()` no longer rolls back what the transaction had written before it: the tenant's connection and transaction are kept while the job runs. At the end of a request, a job or an Octane task the connection is still closed, rolling back a transaction left open, so a forgotten transaction cannot block the next requests or jobs of the process. Switching to another tenant inside a transaction throws a `LogicException` and leaves the current tenant active.
- Testing trait: session assertions (`assertSessionHas`, `assertSessionHasErrors`) after a tenant request now see the session that request wrote. Each context (central, each tenant) keeps its own session from one request to the next, and the session guards use it, also with `Event::fake()`. `withSession()` writes to the session of the tenant the test acts as, even right after a request to another context.
- Octane: the reset at each request, task and tick now applies to the request's application sandbox. With cached routes it did nothing, leaving the previous request's tenant connection as default.
- A central catch-all route registered after the tenant routes (such as `{page}` for CMS pages) no longer takes every tenant: only central routes starting with a fixed segment are moved ahead of tenant routes.
- Inside a tenant, `url('/acme?tab=1')` no longer repeats the tenant (`/acme/acme?tab=1`).
- The recent tenants cookie is set on the app's base path (the folder it is served from) instead of the site root.
- `Tenant::rename()` refuses reserved names, as `tenant:rename` does.
- The strict-mode listener ignores other events whose name starts with `JobProcessing`.
- The tenant connection drops a `direct` block, like `url`, `read` and `write`: it would point migrations of every tenant at the same database.
- Routes that already have a parameter named like the tenant one keep it, such as the panels of Filament with tenancy (`app/{tenant}/settings`). Prefixing them produced `{tenant}/app/{tenant}/settings`: the panel answered 500, so did every unknown URL of a tenant (instead of 404), and `route:cache` / `optimize` failed. Their tenant segment is now `{_tenant}` (`{_tenant}/app/{tenant}/settings`): the route's own parameter keeps its name and value, `route()` fills the tenant segment with the current tenant, and the tenant is never used as the value of the route's own parameter. Other routes keep `{tenant}`. A route declared with `{tenant}` and the tenant middleware, also through a middleware group, is a tenant route as it is.
- Inside a tenant, `route()` fills a tenant parameter passed as `null` or empty, as Filament's `Resource::getUrl()` does for panels without tenancy: in seeders, commands and jobs (without the request's URL default) it threw "Missing required parameter", so `tenant:seed` failed on Filament's demo.
- `tenant:seed`, `tenant:seed-all` and `tenant:migrate --seed` report a failed seeder with its error and location, say that the rows written before the error are still in the tenant database, and print the commands to seed it again from an empty database, instead of stopping with an exception. Seeders are not run in a transaction, as with `db:seed`: what they queue or store elsewhere could not be undone.
- Streamed responses (`response()->streamDownload()`, `stream()`, `streamJson()`, `eventStream()`, `Storage::download()`) write their body in the tenant of the request. They are sent after the tenant middleware has left the tenant, so they read the central disks and database: Filament's CSV export downloads were empty.
- With routes cached (`php artisan optimize`), the URL generator no longer keeps an empty route collection when it is resolved before the cache is loaded (a panel provider calling `url()` while booting): pages generating named routes answered 500 ("Route [...] not defined").
- `Route::redirect()` with a destination relative to the page (`Route::redirect('login-redirect', 'login')`, or another site) no longer adds the tenant twice (`/acme/acme/login`). The "Login URL" printed by `tenant:create` uses such a redirect in Filament's demo.
- Livewire update requests replay the persistent middleware of the page, without the tenant middleware: the tenant parameter was still there, and a component property named `tenant` (Filament's tenant registration and profile pages) was bound to it (500). The tenant middleware is now persistent: it drops the parameter, keeps the tenant of the update request and answers 404 to the snapshot of a page of another tenant (Livewire versions that do not tie the snapshot to the update URL ran it in the other tenant).
- Testing trait: a disk faked with `Storage::fake()` stays a fake when the test enters a tenant or makes a request, with a folder of its own for each tenant, next to the fake's folder (the context where it was faked uses the fake's folder and sees only its own files). Temporary URLs and temporary upload URLs work in every context. It became the real disk again, so uploads landed in the app's storage and `assertExists()` failed.
- `{post:slug}`: routes with a model binding on another field than the key (`posts/{post:slug}`, `{team:uuid}`), tenant or central, looked the model up by its key and answered 404: prefixing the route dropped the field. Wayfinder's generated routes keep it too.
- Work a tenant request leaves for after its response runs in its tenant: callbacks of `defer()`, jobs dispatched with `dispatchAfterResponse()` and the `terminate()` of middleware. They ran in the central context, on the central database. The tenant's events are not dispatched again for it.
- `throttleWithRedis()`: the Redis keys of the throttle middleware get the tenant, so user 1 of one tenant and user 1 of another (or two guests behind the same IP address in two tenants) no longer share a counter. Counters start again once. `Redis::throttle()` and `Redis::funnel()` called by the app keep their keys as given.
- Inside a tenant, `route('dashboard', 'acme')` and `route('legacy', ['acme', 5])` link the tenant given positionally (they produced `/globex/dashboard?acme` and `/globex/legacy/acme?5` inside `globex`). Outside tenants, `route('dashboard', ['tenant' => null])` links the tenant picker instead of throwing.
- `Route::redirect()` to a central page (`Route::redirect('old-pricing', '/pricing')`) leaves it central instead of adding the tenant (404), and with `URL::forceRootUrl('https://example.com/app')` the tenant goes after the path of the root URL (`/app/acme/account`, not `/acme/app/account`).
- The tenant picker link (`/?to=...`) from an app served from a folder named like the start of `tenant-placeholder` (`/t`, `/ten`, `/tenant`) lost the start of the destination (`?to=%2Fashboard`).
- The tenant picker answers a tenant sent as a list (`tenant[]=acme`) as an unknown tenant instead of 500.
- Octane: the tenant is also left when a task or a tick ends (`TaskTerminated`, `TickTerminated`), not only when the next one starts.
- Tenant pages that get the tenant meta tag (Wayfinder) or the passkeys script keep the view they were made from: in tests with the testing trait, `assertViewHas()` and Inertia's `assertInertia()` failed on them ("Not a valid Inertia response"), as on the starter kits' security and password confirmation pages.
- `tenant:upgrade-check` no longer reports the actions of routes that are not tenant routes (central or excluded ones with their own `{tenant}` parameter) as expecting the tenant argument.
- `once()`: values memoized in a tenant are forgotten when the tenant changes. A worker or Octane process gave the next tenant the values of the previous one (Koel's settings, `tenant:run "koel:init"` in every tenant).
- `tenant:run` gives each tenant a fresh command object and fresh scoped services (`scoped()`): properties the command set in the first tenant (a cached list of models) and scoped instances carried over to the next tenants. Callbacks deferred by the command (`defer()`) run at the end of each tenant.
- Disks wrapping a tenant disk (the `scoped` driver over `local`, read-only disks) are built again in each tenant: they kept the folder of the first tenant that used them.
- `Tenant::delete()` and `Tenant::rename()` called while another tenant is active move or remove the files of the right tenant, and leave the active tenant connected.
- A user kept by an authentication guard in one tenant (a worker running jobs of several tenants, Octane) is forgotten in the next tenant: `auth()->user()` gave the user of the previous tenant. A user set outside tenants (`actingAs()` in tests) is kept.
- `session:garbage-collect` scheduled by the app runs once, outside tenants, where the sessions are (central database, files), and in every tenant only when sessions are kept in the tenant databases (`session.use_tenant_db`).
- `tenant:run` reads its command as a shell does: `tenant:run 'scout:flush "App\Models\Song"'` keeps the backslashes of the class name, which became `AppModelsSong`.
- `tenant:create` creates the default user with the columns the app's `users` table has: without `email_verified_at` (Koel) it failed and left the tenant without users. When the table cannot take the user (no table, no `email` or `password` column, other required columns such as Koel's `organization_id`), the tenant is created and the command says why, without the query and its values, and how to add a user with the app's own command, through `tenant:run`.
- Livewire components on central pages (`Tenant::centralRoutes()`) answered 500, since the only update endpoint was the tenants' one. They now post to a central update endpoint, which refuses the snapshot of a component of a tenant page; with the routes cached, tenant pages keep the tenant endpoint.
- Testing trait: test suites with different migration paths no longer share the migrated tenant template.
- Sanctum's stateful API (`$middleware->statefulApi()`, for SPAs and Inertia pages calling the API with the session): the API of a tenant opened the session before the tenant was known, so requests from a logged-in tenant page answered 500 with database sessions ("Database connection [tenant] not configured") or 401 with the others. They now use the tenant's session and CSRF token, and a "remember me" login through the API gets the tenant's cookie path.
- Cross-origin requests to the API of a tenant (`/acme/api/...`) are answered with `config/cors.php`: each path of `cors.paths` (`api/*`) also holds right after the segment of an existing tenant (`acme/api/...`), also in lists per host. Preflight requests got no CORS headers. Other first segments are not covered (`/build/api/...`, `/anything/api/...`), and `config('cors.paths')` is left as the app set it.
- The paths the app leaves out of the CSRF check (`validateCsrfTokens(except: ['webhooks/*'])`, the `$except` of its own middleware) also hold right after the segment of an existing tenant (`/acme/webhooks/...`). They answered 419 in tenants.
- `tenant:upgrade-check` also reads `bootstrap/app.php` (where Laravel apps render the JSON errors of their API with `$request->is('api/*')`), no longer flags comparisons that have a pattern with the tenant segment (`is('*/api/*', 'api/*')`), does not take the files generated by Wayfinder for a frontend naming the tenant channels, notes Echo without failing in apps without a broadcasting connection, says when the local disks are shared because of `storage.other_local_disks`, and starts each run afresh (a second run in the same process repeated the findings of the first).
- Tenant pages whose `<head>` already has the tenant meta tag get the Echo and passkeys scripts too, and a page decorated twice gets each tag once. The scripts carry `data-easy-multitenancy="echo-channels"` (or `"passkeys-fetch"`).
- Paths without the tenant: a Referer of another app of the same site (outside the app's folder) is ignored, and API paths (`/api/...`, routes with the `api` middleware) are no longer redirected to the tenant picker: they answer 404 unless a tenant page sent them. The catch-all route of a tenant (a single page app's `{any}`) no longer takes the files of `public/` requested under the tenant. Tenant pages on a domain are found too.
- Livewire on central pages: file uploads (`WithFileUploads`) and their previews work, an update route set by the app (`Livewire::setUpdateRoute()`) is used with its own middleware, and the central endpoint also refuses the components of tenant pages of an app served from a folder or of tenant routes with a domain.
- `tenant:create` no longer deletes the new tenant when the URL of its login page cannot be built (a `login` route with other required parameters): it creates the tenant and leaves out the link.
- Wayfinder: the generated files are patched again from what Wayfinder wrote when a route leaves the tenants or the app moves to a folder. They kept the previous patch.
- `tenant:migrate` (run by `tenant:create` and `tenant:migrate-all`) and `migrate` run in every tenant with `tenant:run` (`tenant:run migrate`, `tenant:run migrate:fresh`) leave out the migrations that name a connection other than the tenant one, such as those of Pulse and Telescope (on the central connection): they ran in each tenant on that connection and failed from the second tenant on ("table already exists").

## v1.1.0 - 2026-10-19

### Added
- `Bit16\EasyMultitenancy\Testing\InteractsWithTenants` for application tests: `actingAsTenant()` and `createTenant()`, with tenant databases in a temporary folder, migrated and seeded once per run.
- `php artisan tenant:run "command"` runs an Artisan command in every tenant (or the ones given with `--tenant`), also from the scheduler.
- `php artisan tenant:delete` (confirmation, database backup, optional `--files`) and `php artisan tenant:rename`.
- `Tenant::backup()`, `Tenant::delete()` and `Tenant::rename()`.
- `tenant:upgrade-check` flags published views that predate the translatable texts.

## v1.0.1 - 2026-10-19

### Fixed
- The recent tenants list (central home, `Tenant::getRecentTenants()`) skips deleted tenants and malformed cookie entries instead of linking to them or failing.
- `tenant:create` skips the default user when `auth.providers.users.model` is not an Eloquent model, instead of stopping with an error.
- Static analysis raised to PHPStan level 8.

## v1.0.0 - 2026-10-18

See [UPGRADE.md](UPGRADE.md) and run `php artisan tenant:upgrade-check` to find what your app needs to change.

### Breaking changes
- Requires Laravel 13 and PHP 8.4 or later.
- The tenant parameter is no longer passed to controllers and route closures: `{tenant}/posts/{post}` calls `function (Post $post)`. Read the tenant with `Tenant::current()`; `$request->route('tenant')` now returns `null`.
- Tenant identifiers must be 2-63 characters of lowercase letters, numbers and single hyphens, not starting or ending with a hyphen. Databases with other names are no longer listed or reachable.
- Storage isolation scopes the disks listed in `storage.disks` (default `local` and `public`) instead of switching the default disk to a `tenant` disk. Tenant files move from `storage/app/tenants/{tenant}` to a `tenants/{tenant}` folder inside each disk. Remote disks such as S3 can be listed too and get a `tenants/{tenant}` object prefix.
- `QueueTenantInjector::shouldRestoreTenant()`, `restoreTenant()` and `cleanupTenant()` are replaced by `beginJob()` / `endJob()`.
- The central home is in English by default and translatable (English and Italian included).
- `Tenant::sanitize()` turns spaces and underscores into hyphens and throws when the result is not a valid identifier.

### Added
- `php artisan tenant:upgrade-check` lists the routes, code, tenant databases and files to update for v1.
- `Tenant::isReserved()` and `Tenant::flushSessionState()`.
- `storage.disks` option.
- Translations for the central home (`lang/vendor/easy-multitenancy` to override).

### Fixed
- Sessions are now isolated per tenant: the tenant is identified before the session starts, so the tenant cookie name (and `session.use_tenant_db`) actually apply. Previously a session, including the logged-in user id, was shared across tenants.
- Queued jobs now carry the tenant: injection reads the job object Laravel passes to payload hooks (it never matched before, so every job ran in the central context).
- A worker no longer leaks a tenant into the next job after a released attempt, and sync jobs no longer change the tenant of the request that dispatched them.
- `queue.strict_mode` now fails jobs whose tenant no longer exists instead of running them in the central context.
- Queues on the `database` driver stay on the central connection instead of following the default connection into the tenant database.
- Route model bindings resolve against the tenant database.
- Grouped routes with a prefix keep their tenant segment when loaded from the route cache.
- An app root route (prefixed to `{tenant}`) no longer shadows central routes registered after it, such as `/pricing`.
- `route()`/`url()` no longer add the tenant to central routes; `url()` leaves `mailto:`, `tel:` and `#fragment` links alone and checks the tenant segment exactly.
- The tenant URL default is cleared after each request and on Octane lifecycle events.
- `routes.parameter` is honoured everywhere (it was hardcoded to `tenant` in several places).
- `Tenant::centralRoutes()` works with `routes.auto_prefix` disabled.
- `file` and `array` cache stores are isolated per tenant.
- A `url` (or `read`/`write`) on the tenant connection no longer overrides the tenant database path.
- `Tenant::forget()` restores the tenant connection configuration; a failed `Tenant::identify()` no longer leaves a partial tenant context.
- `tenant:create` creates the database exclusively, rejects names reserved by the application (excluded paths, central routes), no longer deletes the new tenant when the app has no `login` route, hides the admin password while typing, and creates the admin with the app's configured user model.
- The not-found response for an unknown tenant no longer echoes the requested name.
- Under Octane, sessions and logins no longer carry over from a tenant request to the next request in the same worker, and the session uses the tenant cookie name.


## v0.3.1 - 2026-05-31

### Fixed
- Fixed PHPStan on fresh installs by avoiding Larastan's strict `view-string` helper check in the default central home controller.
- Removed duplicate tenant identification on auto-prefixed web routes and clear the tenant context after each HTTP request.
- Ensure tenant migrate/seed commands clean up tenant context and fail when underlying Artisan commands fail.
- Avoid unserializing queued jobs when payload class metadata is enough to apply configured class or pattern exclusions.
- Reject invalid `tenant:create` identifiers instead of silently stripping characters.

### Changed
- Run tests and PHPStan on pull requests, and update GitHub metadata links to the current repository.

## v0.3.0 - 2026-05-31

### Added
- Default central home: a tenant-picker landing page served at `/` when the host app has no root route of its own. Opt out via `central.default_home`, or publish the view (`easy-multitenancy-views`) to customize it.
- The picker validates the submitted identifier (POST) and shows a "Tenant non trovato" message, redirecting to the tenant on success (case-insensitive); the app's own central `/` always takes precedence.
- `Tenant::isValid()` to check whether a name is a well-formed tenant identifier.

## v0.2.0 - 2026-05-30

### Added
- Laravel 13 support (now requires Laravel 12 or 13, PHP 8.3+)
- Optional `central` (landlord) connection, reachable while a tenant is active, plus the `UsesCentralConnection` trait
- `Tenant::centralRoutes()` to register landlord routes that are never tenant-prefixed
- Automatic tenant injection for queued jobs (`QueueTenantInjector`), with opt-out via the `GlobalJob` interface, class/pattern exclusions or a `tenantAware = false` property
- Recent-tenants tracking in a shared cookie, readable via `Tenant::getRecentTenants()`
- `session.use_tenant_db` option to store database sessions in the tenant database
- Octane support: the tenant context is flushed on each request/task lifecycle event
- SQLite WAL + busy timeout defaults on the tenant connection, merged with any user-defined `tenant` connection
- Integration test suite covering isolation, identification, route prefixing, central connection/routes, queue injection and recent tenants

### Fixed
- `forget()` now snapshots and fully restores cache prefix, session cookie/driver, storage disk and the default connection — fixing state leaking across tenants in queue workers / Octane
- Cache prefix and session cookie no longer accumulate across consecutive tenant switches

### Changed
- Config: `session.prefix_enabled` / `storage.prefix_enabled` renamed to `suffix_enabled` (the value is appended, not prepended); `cache.prefix_enabled` is unchanged
- Storage isolation now routes the default filesystem disk to a per-tenant directory (and registers a `tenant` disk) instead of overriding the `local` disk

### Removed
- The `TenantAware` job trait — superseded by automatic queue tenant injection

## v0.1.1 - 2025-11-25

### Fixed

- Improved `SeedTenantCommand` to use `$this->call()` instead of `Artisan::call()` for better console integration

### Improved

- Update README with seeders configuration documentation

## v0.1.0 - 2024-11-24

### Added

- Initial release
- Multi-tenancy support based on URL routing
- SQLite database per tenant
- Automatic route prefixing with `{tenant}` parameter
- Tenant identification middleware
- Artisan commands:
  - `tenant:list` - List all tenants
  - `tenant:create` - Create a new tenant
  - `tenant:migrate` - Migrate a specific tenant
  - `tenant:migrate-all` - Migrate all tenants
  - `tenant:seed` - Seed a specific tenant
  - `tenant:seed-all` - Seed all tenants
  
- Tenant-aware session, cache, storage, and queue management
- Custom URL generator for tenant-aware route generation
- Configuration options for excluded routes and patterns
