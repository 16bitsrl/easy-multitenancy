<?php

namespace Bit16\EasyMultitenancy\Managers;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Events\DatabaseSwitched;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Events\TenantNotFound;
use Bit16\EasyMultitenancy\Exceptions\TenantNotFoundException;
use Bit16\EasyMultitenancy\Support\FilePath;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\SessionStore;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\Filesystem as Files;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Illuminate\Support\Testing\Fakes\Fake;
use Illuminate\Support\Str;
use WeakMap;
use Closure;

class TenantManager
{
    protected ?string $currentTenant = null;

    protected ?string $currentDatabase = null;

    /**
     * Pristine configuration captured before the first tenant switch, so that
     * forget() can fully restore the framework state. This prevents prefixes
     * from accumulating and state from leaking across tenants in long-running
     * workers (queue/Octane).
     *
     * @var array<string, mixed>
     */
    protected array $snapshot = [];

    /**
     * The configuration a tenant changes, as it was before the tenant was
     * entered: put back when the tenant is left or another one is entered, so
     * a key or a sender a tenant reads from its settings does not reach the
     * next context of a process serving many (queue workers, tenant:run, the
     * scheduler). These are the keys the listeners of TenantIdentified and
     * DatabaseSwitched change, and those listed in context.restored_config
     * (the mail configuration by default), for the configuration a tenant
     * changes later. The rest is left as the app set it.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $configuration = null;

    /**
     * A key of the configuration that was not there: removed when put back.
     */
    protected const MISSING_KEY = "\0easy-multitenancy:missing-key";

    /**
     * The disks as the app configured them, before the tenant folders.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $configuredDisks = null;

    /**
     * That configuration and the mail manager as tenants left for a while had
     * them, by tenant: put back when the work of the request or of the job
     * comes back to the tenant (resume()). The most recent ones only.
     *
     * @var array<string, array{config: array<string, mixed>, mail: array{0: MailManager, 1: array<string, mixed>}|null}>
     */
    protected array $suspended = [];

    /**
     * The tenant left for a while with its transaction open
     * (leaveForAWhile()): the work done meanwhile (tenant:run, the scheduler)
     * may enter it and leave it again, the transaction stays open.
     */
    protected ?string $heldTransaction = null;

    /**
     * The singletons of libraries keeping what they read from "the"
     * database, with the method dropping it: what a tenant read is not
     * served to the next one by a process serving many (queue workers,
     * tenant:run, the scheduler, Octane).
     */
    protected const LIBRARY_STATE = [
        // spatie/laravel-permission: the permissions and their roles.
        'Spatie\\Permission\\PermissionRegistrar' => 'clearPermissionsCollection',
    ];

    /**
     * The tenants entered while watched (watchEntries()), or null.
     *
     * @var array<string, true>|null
     */
    protected ?array $entries = null;

    /**
     * The users the guards had when a tenant was left, with that tenant.
     *
     * @var WeakMap<object, array{0: string, 1: mixed}>|null
     */
    protected ?WeakMap $usersOfTenants = null;

    /**
     * The disks replaced with Storage::fake(), in tests.
     */
    protected FakeDisks $fakeDisks;

    /**
     * The mailers, built again in each context.
     */
    protected TenantMailers $mailers;

    /**
     * The context the resolved disks belong to: a tenant, or "" central.
     */
    protected string $diskContext = '';

    /**
     * The context the resolved cache stores belong to: a tenant, or "" central
     * (also for every tenant when cache isolation is disabled).
     */
    protected string $cacheContext = '';

    /**
     * The content set aside of each in-memory cache store, by context.
     *
     * @var WeakMap<ArrayStore, array{context: string, contents: array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>}>|null
     */
    protected ?WeakMap $arrayStores = null;

    /** @var array<int, \Closure(string): void> */
    protected array $identifiedCallbacks = [];

    /**
     * Whether identifying a tenant dispatches its events.
     */
    protected bool $announce = true;

    /**
     * The tenant identified without its events (identifyQuietly()), until
     * they are dispatched (announceIdentification()) or it is left.
     */
    protected ?string $quietTenant = null;

    /**
     * The configuration as identifyQuietly() left it: what differs once the
     * app has booted was set by its providers.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $quietConfiguration = null;

    public function __construct()
    {
        $this->fakeDisks = new FakeDisks();
        $this->mailers = new TenantMailers();
    }

    /**
     * Run a callback each time a tenant is identified, before the
     * TenantIdentified event, even when events are faked.
     *
     * @internal Used by the testing trait.
     *
     * @param  \Closure(string): void  $callback
     */
    public function whenIdentified(\Closure $callback): void
    {
        $this->identifiedCallbacks[] = $callback;
    }

    public function identify(string $tenant): void
    {
        $database = $this->getDatabasePath($tenant);

        if ($database === null || ! file_exists($database)) {
            if ($this->announce) {
                event(new TenantNotFound($tenant));
            }

            throw new TenantNotFoundException($tenant);
        }

        // Refused before anything changes: the current tenant stays active.
        $this->ensureNoTransactionOfAnotherTenant($tenant, $database);

        try {
            $previous = $this->currentTenant;

            $this->currentTenant = $tenant;
            $this->currentDatabase = $database;

            if ($this->entries !== null) {
                $this->entries[$tenant] = true;
            }

            if ($previous !== $tenant) {
                if ($previous !== null) {
                    $this->suspend($previous);
                }

                $this->leaveContextState(fromCentral: $previous === null);

                // Entered from another tenant: start from the configuration
                // from before it, as when entered from the central context.
                if ($previous !== null) {
                    $this->restoreConfiguration();
                    $this->rememberUsersOf($previous);
                }

                // A user authenticated in another tenant (a job or a command
                // acting as one) is not a user of this one.
                $this->forgetUsersOfOtherTenants($tenant);
            }

            $this->switchDatabase($tenant, $database);

            if ($this->announce) {
                $this->quietTenant = null;

                $this->announcing(function () use ($tenant, $database) {
                    foreach ($this->identifiedCallbacks as $callback) {
                        $callback($tenant);
                    }

                    event(new TenantIdentified($tenant, $database));
                });
            }
        } catch (\Throwable $e) {
            // Never leave a half-applied tenant context behind.
            $this->forget();

            throw $e;
        }
    }

    /**
     * Identify the tenant of a web request before the service providers of
     * the app boot, so those reading settings from the database read the
     * tenant's. Without its events: the listeners of the app are not
     * registered yet. The tenant middleware announces it
     * (announceIdentification()).
     *
     * @internal
     */
    public function identifyQuietly(string $tenant): void
    {
        $this->announce = false;

        try {
            $this->identify($tenant);
        } finally {
            $this->announce = true;
        }

        $this->quietTenant = $tenant;
        $this->quietConfiguration = Config::all();
    }

    /**
     * The tenant identified by identifyQuietly() and not announced yet.
     *
     * @internal
     */
    public function identifiedQuietly(): ?string
    {
        return $this->quietTenant === $this->currentTenant ? $this->quietTenant : null;
    }

    /**
     * Identify again the tenant identified quietly, now that the app has
     * booted, with its events: as when a tenant is identified once the app
     * has booted, what depends on the configuration the app set while
     * booting (its disks, the root of its URLs) is set again, and the
     * listeners of the app run.
     *
     * @internal
     */
    public function announceIdentification(): void
    {
        if (($tenant = $this->identifiedQuietly()) !== null) {
            $this->adoptBootConfiguration();
            $this->identify($tenant);
        }
    }

    /**
     * What the providers of the app set while booting in the tenant
     * identified quietly, in the configuration the package scopes to the
     * tenant (a disk they add, the URL of a disk or the session cookie they
     * set), is the app's configuration: scoped to the tenant again from it,
     * as when the app boots before the tenant is identified.
     */
    protected function adoptBootConfiguration(): void
    {
        $quiet = $this->quietConfiguration;
        $this->quietConfiguration = null;

        if ($quiet === null || empty($this->snapshot)) {
            return;
        }

        foreach ($this->snapshot as $key => $value) {
            if (($now = config($key)) !== ($then = Arr::get($quiet, $key))) {
                $this->snapshot[$key] = $this->withChanges($value, $then, $now);
            }
        }

        $disks = (array) ($this->configuredDisks ?? []);
        $quietDisks = (array) Arr::get($quiet, 'filesystems.disks', []);
        $current = (array) config('filesystems.disks');

        foreach ($current as $name => $disk) {
            if (! array_key_exists($name, $quietDisks)) {
                $disks[$name] = $disk;
            } elseif ($disk !== $quietDisks[$name]) {
                $disks[$name] = $this->withChanges($disks[$name] ?? null, $quietDisks[$name], $disk);
            }
        }

        $this->configuredDisks = array_intersect_key($disks, $current);
    }

    /**
     * A value with the changes made to it from $then to $now: a key of an
     * array changed takes its new value, the others stay as in $value.
     */
    protected function withChanges(mixed $value, mixed $then, mixed $now): mixed
    {
        if (! is_array($value) || ! is_array($then) || ! is_array($now) || array_is_list($now)) {
            return $now;
        }

        foreach ($now + $then as $key => $unused) {
            if (! array_key_exists($key, $now)) {
                unset($value[$key]);
            } elseif (! array_key_exists($key, $then)) {
                $value[$key] = $now[$key];
            } elseif ($now[$key] !== $then[$key]) {
                $value[$key] = $this->withChanges($value[$key] ?? null, $then[$key], $now[$key]);
            }
        }

        return $value;
    }

    public function switchDatabase(string $tenant, string $database): void
    {
        $this->ensureNoTransactionOfAnotherTenant($tenant, $database);

        $this->captureSnapshot();

        $connection = config('easy-multitenancy.database.connection', 'tenant');

        $this->configureConnection($connection, $database);

        // A connection kept open with its transaction belongs to this tenant
        // (e.g. back from a job run synchronously outside it): reuse it.
        if (! $this->inTransaction($connection)) {
            DB::purge($connection);
            DB::reconnect($connection);
        }

        DB::setDefaultConnection($connection);

        // Database sessions: keep them in the tenant DB, or on the central
        // (landlord) connection so the landlord retains a shared session.
        if (config('easy-multitenancy.session.use_tenant_db', false)) {
            Config::set('session.driver', 'database');
            Config::set('session.connection', $connection);
        } elseif (config('session.driver') === 'database') {
            $central = $this->centralConnection();

            // Without one, they stay in the tenant database: their rows have
            // user ids, which repeat from one tenant database to another.
            if (config("database.connections.{$central}") !== null) {
                Config::set('session.connection', $central);
            }
        }

        $this->pinDatabaseQueuesToCentral();

        $this->pinPulseToCentral();

        $this->prefixDavPath($tenant);

        $this->scopeCacheStores($tenant, $connection);

        $this->scopeSearchIndexes($tenant);

        if (config('easy-multitenancy.session.suffix_enabled', true)) {
            $this->setSessionSuffix($tenant);
            $this->setCookiePath($tenant);
        }

        if (config('easy-multitenancy.storage.suffix_enabled', true)) {
            $this->setStorageSuffix($tenant);
        }

        $this->refreshUnstartedSession();

        if ($this->announce) {
            $this->announcing(fn () => event(new DatabaseSwitched($tenant, $database, $connection)));
        }
    }

    /**
     * Announce the tenant entered, remembering the configuration its listeners
     * change: put back when the tenant is left. A key of the first level
     * appearing while a service provider is loaded is left: the configuration
     * of that provider, merged once for the process.
     */
    protected function announcing(Closure $announce): void
    {
        $before = Config::all();
        $providers = count(app()->getLoadedProviders());

        try {
            $announce();
        } finally {
            if ($this->configuration !== null) {
                $after = Config::all();
                $keys = $this->changedKeys($before, $after);

                if (count(app()->getLoadedProviders()) === $providers) {
                    array_push($keys, ...array_map('strval', array_keys(array_diff_key($after, $before))));
                }

                foreach ($keys as $key) {
                    // A key under one remembered already is put back with it:
                    // its value before this announcement may be the tenant's.
                    $remembered = array_any(array_keys($this->configuration), fn ($known) => str_starts_with($key, $known.'.'));

                    if (! $remembered && ! array_key_exists($key, $this->configuration)) {
                        $this->configuration[$key] = Arr::has($before, $key) ? Arr::get($before, $key) : self::MISSING_KEY;
                    }
                }
            }
        }
    }

    /**
     * The keys of the configuration changed, in dot notation: the key changed,
     * or the one holding a key added or removed. Keys added at the first
     * level are left to announcing().
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array<int, string>
     */
    protected function changedKeys(array $before, array $after, string $parent = ''): array
    {
        $keys = [];

        foreach (array_keys($before + $after) as $key) {
            $had = array_key_exists($key, $before);
            $has = array_key_exists($key, $after);

            if ($had && $has && $before[$key] === $after[$key]) {
                continue;
            }

            $path = $parent === '' ? (string) $key : $parent.'.'.$key;

            if ($parent === '' && ! $had) {
                continue;
            }

            if ($had && $has && is_array($before[$key]) && is_array($after[$key]) && ! array_is_list($before[$key]) && ! str_contains((string) $key, '.')) {
                array_push($keys, ...$this->changedKeys($before[$key], $after[$key], $path));
            } else {
                // Added or removed: the key holding it is put back whole.
                $keys[] = $parent === '' || ($had && $has && ! str_contains((string) $key, '.')) ? $path : $parent;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Enter a tenant left for a while again as it was left: with the
     * configuration its listeners and the request set, and its mail manager
     * (what the listeners set on its mailers). Without its events: its
     * listeners ran when it was entered. A tenant not left for a while (or
     * left long ago) is identified. Used for the work a request leaves for
     * after its response, and to come back to the tenant of a request or of a
     * job from a job run synchronously or from tenant:run.
     *
     * @internal
     */
    public function resume(string $tenant): void
    {
        $suspended = $this->suspended[$tenant] ?? null;
        unset($this->suspended[$tenant]);

        if ($suspended === null) {
            $this->identify($tenant);

            return;
        }

        $this->announce = false;

        try {
            $this->identify($tenant);
        } finally {
            $this->announce = true;
        }

        foreach (array_keys($suspended['config']) as $key) {
            if ($this->configuration !== null && ! array_key_exists($key, $this->configuration)) {
                $this->configuration[$key] = $this->configurationValue($key);
            }
        }

        $this->applyConfiguration($suspended['config']);

        if ($suspended['mail'] !== null) {
            $this->mailers->giveBack($suspended['mail']);
        }
    }

    /**
     * Leave the current tenant for a while, keeping its transaction open:
     * the closure returned gives it back as it was, even if the work done
     * meanwhile entered and left it again (tenant:run, schedule:run called
     * from a tenant).
     *
     * @internal
     *
     * @return Closure(): void
     */
    public function leaveForAWhile(): Closure
    {
        if (($tenant = $this->currentTenant) === null) {
            return function () {
            };
        }

        $held = $this->heldTransaction;

        if ($this->inTransaction(config('easy-multitenancy.database.connection', 'tenant'))) {
            $this->heldTransaction = $tenant;
        }

        $this->forget(keepOpenTransaction: true);

        $suspended = $this->suspended[$tenant] ?? null;
        unset($this->suspended[$tenant]);

        return function () use ($tenant, $suspended, $held) {
            if ($suspended !== null) {
                $this->suspended[$tenant] = $suspended;
            }

            try {
                $this->resume($tenant);
            } finally {
                $this->heldTransaction = $held;
            }
        };
    }

    /**
     * Keep the configuration and the mail manager of a tenant being left,
     * for resume().
     */
    protected function suspend(string $tenant): void
    {
        if ($this->configuration === null) {
            return;
        }

        unset($this->suspended[$tenant]);

        $this->suspended[$tenant] = [
            'config' => array_combine(
                array_keys($this->configuration),
                array_map(fn (string $key) => $this->configurationValue($key), array_keys($this->configuration)),
            ),
            'mail' => $this->mailers->current(),
        ];

        // Work comes back to the tenants left last: keep a few.
        if (count($this->suspended) > 8) {
            array_shift($this->suspended);
        }
    }

    /**
     * Watch the tenants entered from now on, until enteredTenants().
     *
     * @internal Used by the scheduler to find the tasks entering the tenants themselves.
     */
    public function watchEntries(): void
    {
        $this->entries = [];
    }

    /**
     * The tenants entered since watchEntries(), ending the watch.
     *
     * @internal
     *
     * @return array<int, string>
     */
    public function enteredTenants(): array
    {
        $entries = array_keys($this->entries ?? []);
        $this->entries = null;

        return array_map('strval', $entries);
    }

    /**
     * Drop what the app memoized in the context being left: values of once()
     * computed there would be served to the next tenant by a process serving
     * many (queue workers, Octane, tenant:run).
     */
    protected function leaveContextState(bool $fromCentral = false): void
    {
        Once::flush();

        $this->mailers->forget($fromCentral);

        foreach (static::LIBRARY_STATE as $abstract => $method) {
            if (app()->resolved($abstract) && method_exists($instance = app($abstract), $method)) {
                $instance->{$method}();
            }
        }
    }

    /**
     * Remember that the users the guards have were authenticated in a tenant
     * being left.
     */
    protected function rememberUsersOf(string $tenant): void
    {
        foreach ($this->resolvedGuards() as $guard) {
            if (($user = (fn () => $this->user ?? null)->call($guard)) !== null) {
                $this->usersOfTenants ??= new WeakMap();
                $this->usersOfTenants[$guard] = [$tenant, $user];
            }
        }
    }

    /**
     * The tenant a user the guards have was authenticated in, once the
     * tenant was left (the work after the response of its request).
     *
     * @internal Used for the users of Laravel Pulse.
     */
    public function tenantOfUser(object $user): ?string
    {
        foreach ($this->usersOfTenants ?? [] as [$tenant, $known]) {
            if ($known === $user) {
                return $tenant;
            }
        }

        return null;
    }

    /**
     * Forget the users the guards still have from another tenant (their
     * session stays with the session store of that tenant). A user set
     * outside tenants (actingAs() in tests) is kept.
     */
    protected function forgetUsersOfOtherTenants(string $tenant): void
    {
        foreach ($this->resolvedGuards() as $guard) {
            [$owner, $user] = $this->usersOfTenants[$guard] ?? [null, null];

            if ($owner !== null && $owner !== $tenant && (fn () => $this->user ?? null)->call($guard) === $user && method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }

            unset($this->usersOfTenants[$guard]);
        }
    }

    /**
     * @return array<int, object>
     */
    protected function resolvedGuards(): array
    {
        $auth = $this->resolvedInstance('auth');

        return is_object($auth) ? array_values(array_filter((array) (fn () => $this->guards ?? [])->call($auth), 'is_object')) : [];
    }

    /**
     * The instance the container holds for an abstract, without resolving it.
     */
    protected function resolvedInstance(string $abstract): mixed
    {
        return (fn () => $this->instances[$abstract] ?? null)->call(app());
    }

    /**
     * The value of a configuration key, or MISSING_KEY when there is none.
     */
    protected function configurationValue(string $key): mixed
    {
        return Config::has($key) ? Config::get($key) : self::MISSING_KEY;
    }

    /**
     * Put back the configuration from before the tenant was entered.
     */
    protected function restoreConfiguration(): void
    {
        $this->applyConfiguration($this->configuration ?? []);
    }

    /**
     * Set configuration keys, giving the translator the locale they set.
     *
     * @param  array<string, mixed>  $values
     */
    protected function applyConfiguration(array $values): void
    {
        $locale = config('app.locale');

        // A key holding others first: remembered after them, it may hold
        // their values in the tenant ("services.stripe" with the secret of
        // the tenant, after "services.stripe.secret").
        uksort($values, fn ($a, $b) => substr_count((string) $a, '.') <=> substr_count((string) $b, '.'));

        foreach ($values as $key => $value) {
            if ($value !== self::MISSING_KEY) {
                Config::set($key, $value);
            } else {
                // Config::set() cannot remove a key.
                (fn () => Arr::forget($this->items, $key))->call(app('config'));
            }
        }

        if (is_string($current = config('app.locale')) && $current !== $locale && app()->resolved('translator')) {
            app()->setLocale($current);
        }
    }

    /**
     * Snapshot the pristine framework state once, before any mutation.
     */
    protected function captureSnapshot(): void
    {
        if (! empty($this->snapshot)) {
            return;
        }

        $connection = config('easy-multitenancy.database.connection', 'tenant');

        $this->configuration = [];

        foreach ((array) config('easy-multitenancy.context.restored_config', ['mail']) as $key) {
            if (is_string($key) && $key !== '') {
                $this->configuration[$key] = $this->configurationValue($key);
            }
        }

        $this->configuredDisks = (array) config('filesystems.disks');

        $this->snapshot = [
            'database.default' => config('database.default'),
            "database.connections.{$connection}" => config("database.connections.{$connection}"),
            'queue.connections' => config('queue.connections'),
            'cache.prefix' => config('cache.prefix'),
            'session.cookie' => config('session.cookie'),
            'session.path' => config('session.path'),
            'session.driver' => config('session.driver'),
            'session.connection' => config('session.connection'),
            'cache.stores' => config('cache.stores'),
        ];

        if (is_array(config('scout'))) {
            $this->snapshot['scout.prefix'] = config('scout.prefix');
        }
    }

    /**
     * Build the tenant connection config, merging any user-defined connection
     * and forcing the tenant database path. Sensible SQLite defaults (WAL +
     * busy timeout) improve concurrency for the database-per-tenant model.
     */
    protected function configureConnection(string $connection, string $database): void
    {
        $existing = config("database.connections.{$connection}");
        $existing = is_array($existing) ? $existing : [];

        // A connection URL (or read/write overrides, or the "direct" block
        // used for migrations) would replace the tenant database path when the
        // connection is parsed, pointing every tenant at the same database.
        unset($existing['url'], $existing['read'], $existing['write'], $existing['direct']);

        Config::set("database.connections.{$connection}", array_merge([
            'driver' => 'sqlite',
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
        ], $existing, [
            'driver' => 'sqlite',
            'database' => $database,
        ]));
    }

    /**
     * Scope every cache store to the tenant: the configuration, for stores
     * resolved from now on, and the stores already resolved, in place. Those
     * are kept by long-running processes (queue workers, Octane) and by the
     * services holding them (the cache repository, the rate limiter), so
     * replacing them would leave these on the previous context.
     *
     * Database stores use the tenant database; with cache.prefix_enabled the
     * keys of every store get the tenant prefix, file stores a tenant folder
     * and in-memory stores the content of the tenant.
     */
    protected function scopeCacheStores(string $tenant, string $connection): void
    {
        $isolate = (bool) config('easy-multitenancy.cache.prefix_enabled', true);

        if ($isolate) {
            Config::set('cache.prefix', $this->snapshot['cache.prefix'].$tenant.'_');
        }

        foreach ((array) $this->snapshot['cache.stores'] as $name => $store) {
            if (! is_array($store)) {
                continue;
            }

            if (($store['driver'] ?? null) === 'database') {
                $store['connection'] = $connection;
                $store['lock_connection'] = $connection;
            }

            if ($isolate) {
                if (isset($store['prefix'])) {
                    $store['prefix'] .= $tenant.'_';
                }

                // Under "tenants/": the store keeps its entries in folders
                // named after two hexadecimal characters, which a tenant ("de")
                // may be named too, and would clear with its own entries.
                if (($store['driver'] ?? null) === 'file' && isset($store['path'])) {
                    $store['path'] = rtrim((string) $store['path'], '/').'/tenants/'.$tenant;

                    if (isset($store['lock_path'])) {
                        $store['lock_path'] = rtrim((string) $store['lock_path'], '/').'/tenants/'.$tenant;
                    }
                }
            }

            Config::set("cache.stores.{$name}", $store);
        }

        $this->realignResolvedCacheStores($isolate ? $tenant : null);
    }

    /**
     * Apply the current cache configuration to the stores already resolved.
     */
    protected function realignResolvedCacheStores(?string $tenant): void
    {
        $previous = $this->cacheContext;
        $context = $this->cacheContext = $tenant ?? '';

        if (! app()->resolved('cache')) {
            return;
        }

        $manager = app('cache');
        $repositories = (fn () => $this->stores)->call($manager);

        foreach ($repositories as $name => $repository) {
            // Memoized values were read in the previous context.
            app()->forgetInstance("cache.__memoized:{$name}");

            if (! $repository instanceof Repository) {
                continue;
            }

            $config = (array) config("cache.stores.{$name}");
            $store = $repository->getStore();

            if ($store instanceof FileStore) {
                if (isset($config['path'])) {
                    $store->setDirectory($config['path']);
                    $store->setLockDirectory($config['lock_path'] ?? null);
                }
            } elseif ($store instanceof ArrayStore) {
                $this->switchArrayStore($store, $previous, $context);
            } elseif ($store instanceof DatabaseStore) {
                $store->setConnection(DB::connection($config['connection'] ?? null));
                $store->setLockConnection(DB::connection($config['lock_connection'] ?? $config['connection'] ?? null));
                $store->setPrefix($config['prefix'] ?? config('cache.prefix'));
            } elseif (method_exists($store, 'setPrefix')) {
                $store->setPrefix($config['prefix'] ?? config('cache.prefix'));
            } elseif ($tenant !== null && ! $store instanceof NullStore && ! $store instanceof FailoverStore && ! $store instanceof SessionStore) {
                Log::warning('Cache store does not support setPrefix, tenant cache isolation may not work', [
                    'store' => get_class($store),
                    'tenant' => $tenant,
                ]);
            }
        }
    }

    /**
     * An in-memory store has no key prefix: it holds the content of one
     * context at a time. Set aside the content of the context being left and
     * bring back the one of the context entered, so each context finds what
     * it stored, as a process without tenants would (a test and its requests
     * share the store: throttles and rate limiters keep counting).
     */
    protected function switchArrayStore(ArrayStore $store, string $previous, string $context): void
    {
        $this->arrayStores ??= new WeakMap();

        // A store resolved since the last change belongs to the context left.
        $state = $this->arrayStores[$store] ?? ['context' => $previous, 'contents' => []];

        if ($state['context'] !== $context) {
            $state['contents'][$state['context']] = (fn () => [$this->storage, $this->locks])->call($store);

            [$storage, $locks] = $state['contents'][$context] ?? [[], []];
            unset($state['contents'][$context]);

            (function () use ($storage, $locks) {
                $this->storage = $storage;
                $this->locks = $locks;
            })->call($store);

            $state['context'] = $context;
        }

        $this->arrayStores[$store] = $state;
    }

    /**
     * Give each tenant its own search indexes (Laravel Scout): the index
     * names get the tenant after the app's prefix ("acme_posts"), so engines
     * keeping indexes by name, on a server or in files, keep each tenant's
     * apart. Engines already created read their settings in the previous
     * context: they are created again.
     */
    protected function scopeSearchIndexes(string $tenant): void
    {
        if (! array_key_exists('scout.prefix', $this->snapshot)) {
            return;
        }

        Config::set('scout.prefix', $this->snapshot['scout.prefix'].$tenant.'_');

        $this->forgetSearchEngines();
    }

    protected function forgetSearchEngines(): void
    {
        $manager = 'Laravel\Scout\EngineManager';

        if (app()->resolved($manager)) {
            app($manager)->forgetEngines();
        }
    }

    /**
     * Keep queues backed by the database on the central connection. A queue
     * connection without an explicit database connection would otherwise
     * follow the default connection into the tenant database, where workers
     * never look for jobs.
     */
    protected function pinDatabaseQueuesToCentral(): void
    {
        foreach ((array) config('queue.connections') as $name => $queue) {
            if (is_array($queue) && ($queue['driver'] ?? null) === 'database' && empty($queue['connection'])) {
                Config::set("queue.connections.{$name}.connection", $this->snapshot['database.default']);
            }
        }
    }

    /**
     * Keep the entries of Laravel Pulse on the central connection. Pulse
     * without a connection of its own writes on the default one, which is the
     * tenant's in a tenant request: its tables are in the central database,
     * where the dashboard reads them.
     */
    protected function pinPulseToCentral(): void
    {
        if (is_array(config('pulse.storage.database')) && empty(config('pulse.storage.database.connection'))) {
            // Given back when the tenant is left.
            $this->snapshot['pulse.storage.database.connection'] = config('pulse.storage.database.connection');

            Config::set('pulse.storage.database.connection', $this->snapshot['database.default']);
        }
    }

    /**
     * The DAV server of monicahq/laravel-sabre (CardDAV, CalDAV) takes the
     * base URI of its requests and of the links it answers from its path
     * ("dav"), the prefix of its routes: once these are tenant routes, the
     * base URI of a tenant has the tenant ("acme/dav").
     */
    protected function prefixDavPath(string $tenant): void
    {
        if (! array_key_exists('laravelsabre.path', $this->snapshot)) {
            if (! is_string(config('laravelsabre.path'))) {
                return;
            }

            // Given back when the tenant is left.
            $this->snapshot['laravelsabre.path'] = config('laravelsabre.path');
        }

        $route = app('router')->getRoutes()->getByName('sabre.dav');

        if ($route !== null && TenantParameter::of($route) !== null) {
            Config::set('laravelsabre.path', $tenant.'/'.trim((string) $this->snapshot['laravelsabre.path'], '/'));
        }
    }

    /**
     * Drop session stores that have not been started yet or that belong to
     * another context, so the session is opened with the tenant's cookie name
     * and connection. A started store of the same tenant (e.g. when a sync
     * job restores the request's tenant) is left alone.
     */
    protected function refreshUnstartedSession(): void
    {
        if (! app()->resolved('session')) {
            return;
        }

        $drivers = app('session')->getDrivers();

        // A started store of this same tenant is the current request's session
        // (e.g. a sync job restoring the request's tenant): keep it.
        $inUse = $drivers !== [];

        foreach ($drivers as $store) {
            if (! $store->isStarted() || $store->getName() !== config('session.cookie')) {
                $inUse = false;
            }
        }

        if (! $inUse) {
            $this->flushSessionState();
        }
    }

    /**
     * Drop the resolved session stores. They are bound to the tenant they were
     * opened for (cookie name, database connection), so they must not be
     * reused by a later request in the same process.
     */
    public function flushSessionState(): void
    {
        if (app()->resolved('session')) {
            $manager = app('session');
            $manager->forgetDrivers();

            // The manager keeps the configuration repository it was created
            // with. Octane gives every request a copy of the configuration, so
            // point the manager at the current one, where the tenant cookie
            // name and connection are set. The manager itself must stay: the
            // StartSession middleware is a singleton holding it.
            $config = app('config');
            (fn () => $this->config = $config)->call($manager);
        }

        app()->forgetInstance('session.store');

        $this->repointSessionGuards();
    }

    /**
     * Point already resolved session guards at the current session store. The
     * guards are kept (with their user, e.g. from actingAs() in tests); they
     * just must not write to a store that belongs to another context.
     */
    protected function repointSessionGuards(): void
    {
        if (! app()->resolved('auth')) {
            return;
        }

        $guards = (fn () => $this->guards)->call(app('auth'));

        foreach ($guards as $guard) {
            if ($guard instanceof SessionGuard) {
                $store = app('session.store');
                (fn () => $this->session = $store)->call($guard);
            }
        }
    }

    protected function setSessionSuffix(string $tenant): void
    {
        $base = $this->snapshot['session.cookie'] ?? config('session.cookie');

        Config::set('session.cookie', $base.'_'.$tenant);
    }

    /**
     * Scope the session and XSRF-TOKEN cookies of a tenant request to the
     * tenant's path, so a browser keeps one of each per tenant. With a single
     * "/" path, opening a second tenant replaced the first one's XSRF-TOKEN
     * (requests sent by axios or Inertia then failed with 419). Remember-me
     * cookies follow at the end of the request (scopeQueuedRememberCookies());
     * the app's own cookies keep their path.
     */
    protected function setCookiePath(string $tenant): void
    {
        Config::set('session.path', rtrim($this->baseCookiePath(), '/').'/'.$tenant);
    }

    /**
     * The path cookies use outside tenants: the configured one or, when that
     * is left at "/", the path of the URLs the app generates: the folder it is
     * served from, a prefix set by a trusted proxy or a forced root URL.
     */
    public function baseCookiePath(): string
    {
        $path = (string) ($this->snapshot['session.path'] ?? config('session.path') ?? '/');

        if (in_array($path, ['', '/'], true)) {
            $root = app('url')->formatRoot('http://');
            $path = '/'.trim((string) parse_url($root, PHP_URL_PATH), '/');
        }

        return $path;
    }

    /**
     * Move the remember-me cookies queued by the session guards during a
     * tenant request to the tenant's path, so a browser keeps one per tenant.
     * A cookie cleared on logout is cleared on the tenant's path and on the
     * one it had before cookies were scoped to tenants, so a remember-me
     * cookie left from then cannot log the user back in.
     */
    public function scopeQueuedRememberCookies(): void
    {
        if ($this->currentTenant === null
            || ! config('easy-multitenancy.session.suffix_enabled', true)
            || ! app()->resolved('auth')
            || ! app()->resolved('cookie')) {
            return;
        }

        $jar = app('cookie');
        $path = (string) config('session.path');
        $recallers = [];

        foreach ((fn () => $this->guards)->call(app('auth')) as $guard) {
            if ($guard instanceof SessionGuard) {
                $recallers[] = $guard->getRecallerName();
            }
        }

        foreach ($jar->getQueuedCookies() as $cookie) {
            if (! in_array($cookie->getName(), $recallers, true) || $cookie->getPath() === $path) {
                continue;
            }

            if (! $cookie->isCleared()) {
                $jar->unqueue($cookie->getName(), $cookie->getPath());
            }

            $jar->queue($cookie->withPath($path));
        }
    }

    /**
     * Scope every configured disk to the tenant: local disks get a tenant
     * folder (and matching public URL), remote disks such as S3 a tenant
     * object prefix. The default disk setting is left untouched.
     */
    protected function setStorageSuffix(string $tenant): void
    {
        $segment = $this->storageSegment($tenant);

        foreach ($this->tenantDisks() as $disk) {
            $key = "filesystems.disks.{$disk}";
            $config = array_key_exists($key, $this->snapshot) ? $this->snapshot[$key] : config($key);

            if (! is_array($config)) {
                continue;
            }

            $this->snapshot[$key] = $config;

            if (($config['driver'] ?? null) === 'local') {
                $config['root'] = rtrim($config['root'] ?? storage_path('app'), '/').'/'.$segment;

                if (isset($config['url'])) {
                    $config['url'] = rtrim($config['url'], '/').'/'.$segment;
                }
            } else {
                // Remote adapters already include the root in generated URLs.
                $config['root'] = ltrim(trim($config['root'] ?? '', '/').'/'.$segment, '/');
            }

            Config::set($key, $config);

            if (! $this->fakeDisks->switch($disk, $this->diskContext, $tenant, $segment)) {
                Storage::forgetDisk($disk);
            }
        }

        $this->forgetWrappingDisks();

        $this->diskContext = $tenant;
    }

    /**
     * Disks wrapping a disk with a tenant folder, directly or through another
     * one (Laravel's "scoped" driver, read-only or not, and drivers built the
     * same way, with a "disk" option): they are built from the configuration
     * of the disk they wrap, so they must be built again in each context.
     */
    protected function forgetWrappingDisks(): void
    {
        $wrapped = $this->tenantDisks();
        $wrapping = [];

        do {
            $found = false;

            foreach ((array) ($this->configuredDisks ?? config('filesystems.disks')) as $name => $disk) {
                if (is_string($name) && is_array($disk) && is_string($disk['disk'] ?? null)
                    && ! in_array($name, $wrapped, true) && in_array($disk['disk'], $wrapped, true)) {
                    $wrapped[] = $wrapping[] = $name;
                    $found = true;
                }
            }
        } while ($found);

        $manager = Storage::getFacadeRoot();

        foreach ($wrapping as $disk) {
            $resolved = (fn () => $this->disks[$disk] ?? null)->call($manager);

            if (! $resolved instanceof FilesystemAdapter || ! $this->fakeDisks->isFake($disk, $resolved)) {
                Storage::forgetDisk($disk);
            }
        }
    }

    /**
     * Switching database inside a transaction would leave it behind: what
     * follows would be written to the other tenant, outside the transaction.
     *
     * @throws \LogicException
     */
    protected function ensureNoTransactionOfAnotherTenant(string $tenant, string $database): void
    {
        $connection = config('easy-multitenancy.database.connection', 'tenant');

        if ($this->inTransaction($connection) && DB::connection($connection)->getDatabaseName() !== $database) {
            throw new \LogicException("Cannot switch to tenant '{$tenant}' inside a database transaction of another tenant.");
        }
    }

    /**
     * Whether a connection is open with a transaction in progress.
     */
    protected function inTransaction(string $connection): bool
    {
        $open = DB::getConnections()[$connection] ?? null;

        return $open !== null && $open->transactionLevel() > 0;
    }

    /**
     * The name of a broadcasting channel of the current tenant, for the
     * frontend: "orders.1" is "tenant@acme.orders.1" in the tenant "acme"
     * (Echo.private(name) adds the "private-" itself). Outside tenants the
     * name is returned as it is.
     */
    public function channel(string $name): string
    {
        $tenant = $this->current();

        return $tenant === null ? $name : TenantBroadcaster::channelOf($tenant, $name);
    }

    public function current(): ?string
    {
        return $this->currentTenant;
    }

    /**
     * The connection name for the central (landlord) database.
     */
    public function centralConnection(): string
    {
        return config('easy-multitenancy.central.connection', 'central');
    }

    /**
     * Register routes that must NOT be tenant-prefixed (landlord/central routes).
     * Routes declared inside the callback are marked with a temporary prefix that
     * is stripped during auto-prefixing, leaving them on the default connection.
     */
    public function centralRoutes(\Closure $callback): void
    {
        app('router')->prefix('__central-route__')->group($callback);
    }

    /**
     * Recently visited tenants for the current browser (newest first),
     * read from the shared cookie maintained by the TrackRecentTenant
     * middleware. Returns a map of tenant => last-visit unix timestamp.
     *
     * @return array<string, int>
     */
    public function getRecentTenants(): array
    {
        $cookie = config('easy-multitenancy.recent_tenants.cookie', 'em_recent_tenants');

        $value = request()->cookie($cookie);

        if (! is_string($value)) {
            return [];
        }

        $decoded = json_decode($value, true);

        if (! is_array($decoded)) {
            return [];
        }

        // The cookie outlives tenants and may carry anything: keep only
        // tenants that still exist, with a usable timestamp.
        $recent = array_filter(
            $decoded,
            fn ($timestamp, $name) => is_int($timestamp) && $this->exists((string) $name),
            ARRAY_FILTER_USE_BOTH
        );

        arsort($recent);

        return $recent;
    }

    public function id(): ?string
    {
        return $this->currentTenant;
    }

    public function database(): ?string
    {
        return $this->currentDatabase;
    }

    public function exists(string $tenant): bool
    {
        $database = $this->getDatabasePath($tenant);

        return $database ? file_exists($database) : false;
    }

    /**
     * Whether a name is a well-formed tenant identifier (does not check existence).
     */
    /**
     * Tenant identifiers are 2 to 63 characters of lowercase letters, numbers
     * and single hyphens, neither leading nor trailing (like a DNS label).
     */
    public const NAME_PATTERN = '/^(?=.{2,63}$)[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    public function isValid(string $name): bool
    {
        return (bool) preg_match(self::NAME_PATTERN, $name);
    }

    /**
     * Whether a name would collide with a path the application already serves
     * outside tenants: an excluded pattern (e.g. "api/*", "up"), the first
     * segment of a route left unprefixed (central routes, assets such as
     * "flux/flux.js" or "livewire-<hash>/livewire.js") or a file or folder of
     * public/ (e.g. "build", "storage"), which a web server serves before
     * the app. Such a tenant would be unreachable, at least in part. The
     * first segment of the app's own routes ("settings", "user") is reserved
     * as well: its paths would be ambiguous.
     */
    public function isReserved(string $name): bool
    {
        foreach (config('easy-multitenancy.routes.excluded_patterns', []) as $pattern) {
            if (is_string($pattern) && (Str::is($pattern, $name) || Str::is($pattern, $name.'/'))) {
                return true;
            }
        }

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $segments = explode('/', ltrim($route->uri(), '/'));

            // A tenant route starts with the tenant placeholder: its next
            // segment is reserved too. A tenant named "settings" would make
            // "/settings/profile" read as the "profile" page of "settings",
            // and the frontend could not tell its paths apart.
            $first = TenantParameter::of($route) !== null ? ($segments[1] ?? '') : $segments[0];

            if ($first === $name) {
                return true;
            }
        }

        return file_exists(public_path($name));
    }

    public function getDatabasePath(string $tenant): ?string
    {
        try {
            $tenant = $this->sanitizeTenantName($tenant);
        } catch (TenantNotFoundException $e) {
            return null;
        }

        $path = config('easy-multitenancy.database.path', database_path('tenants'));
        $extension = config('easy-multitenancy.database.extension', '.sqlite');

        return $path.'/'.$tenant.$extension;
    }

    /**
     * Normalize a user-supplied tenant name into a valid identifier
     * (lowercase letters, numbers and hyphens only).
     */
    public function sanitize(string $name): string
    {
        $name = strtolower(trim($name));
        $name = trim(preg_replace(['/[\s_]+/', '/[^a-z0-9-]/', '/-+/'], ['-', '', '-'], $name) ?? '', '-');

        if (! $this->isValid($name)) {
            throw new \InvalidArgumentException("Cannot turn the given name into a valid tenant identifier ('{$name}').");
        }

        return $name;
    }

    protected function sanitizeTenantName(string $tenant): string
    {
        if (! $this->isValid($tenant)) {
            throw new TenantNotFoundException('Invalid tenant identifier.');
        }

        return $tenant;
    }

    /** @return array<int, string> */
    public function all(): array
    {
        $path = config('easy-multitenancy.database.path', database_path('tenants'));
        $extension = config('easy-multitenancy.database.extension', '.sqlite');

        if (! is_dir($path)) {
            return [];
        }

        $files = glob($path.'/*'.$extension) ?: [];

        $names = array_map(fn ($file) => basename($file, $extension), $files);

        // Files whose name is not a valid identifier are not reachable tenants.
        return array_values(array_filter($names, fn ($name) => $this->isValid($name)));
    }

    /**
     * Copy a tenant database into the `backups` folder next to the tenant
     * databases. The copy is consistent even while the tenant is in use.
     */
    public function backup(string $tenant): string
    {
        $database = $this->existingDatabase($tenant);
        $folder = dirname($database).'/backups';

        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        $backup = $folder.'/'.$tenant.'-'.date('Ymd-His').'.sqlite';

        for ($i = 2; file_exists($backup); $i++) {
            $backup = $folder.'/'.$tenant.'-'.date('Ymd-His').'-'.$i.'.sqlite';
        }

        $pdo = new \PDO('sqlite:'.$database);
        $pdo->exec('VACUUM INTO '.$pdo->quote($backup));

        return $backup;
    }

    /**
     * Delete a tenant database and, when asked, its folder on every scoped disk.
     */
    public function delete(string $tenant, bool $withFiles = false): void
    {
        $database = $this->existingDatabase($tenant);

        $this->release($tenant);

        foreach ($this->databaseFiles($database) as $file) {
            unlink($file);
        }

        if ($withFiles) {
            foreach ($this->scopedDisks() as $disk) {
                $this->centralDisk($disk)->deleteDirectory($this->storageSegment($tenant));
            }
        }
    }

    /**
     * Rename a tenant: its database and its folder on every scoped disk.
     */
    public function rename(string $from, string $to): void
    {
        $database = $this->existingDatabase($from);
        $target = $this->getDatabasePath($to);

        if ($target === null) {
            throw new \InvalidArgumentException("'{$to}' is not a valid tenant identifier.");
        }

        // The tenant would be unreachable, at least in part.
        if ($this->isReserved($to)) {
            throw new \InvalidArgumentException("The tenant name '{$to}' is reserved by the application.");
        }

        // Claim the new name first, so a tenant created meanwhile is never overwritten.
        $handle = @fopen($target, 'x');

        if ($handle === false) {
            throw new \InvalidArgumentException("Tenant '{$to}' already exists.");
        }

        fclose($handle);

        $this->release($from);

        foreach ($this->databaseFiles($database) as $file) {
            rename($file, $target.substr($file, strlen($database)));
        }

        foreach ($this->scopedDisks() as $disk) {
            $storage = $this->centralDisk($disk);
            $old = $this->storageSegment($from);
            $new = $this->storageSegment($to);

            foreach ($storage->allFiles($old) as $file) {
                $storage->move($file, $new.substr($file, strlen($old)));
            }

            $storage->deleteDirectory($old);
        }
    }

    protected function existingDatabase(string $tenant): string
    {
        $database = $this->getDatabasePath($tenant);

        if ($database === null || ! file_exists($database)) {
            throw new TenantNotFoundException($tenant);
        }

        return $database;
    }

    /**
     * Leave the tenant and close this process's connection to its database.
     */
    protected function release(string $tenant): void
    {
        if ($this->currentTenant === $tenant) {
            $this->forget();
        }

        // The connection of another tenant still active stays open.
        if ($this->currentTenant === null) {
            DB::purge(config('easy-multitenancy.database.connection', 'tenant'));
        }
    }

    /**
     * A disk as configured outside tenants, where the tenant folders are,
     * also while another tenant is active.
     */
    protected function centralDisk(string $disk): Filesystem
    {
        if ($this->currentTenant === null) {
            return Storage::disk($disk);
        }

        if (($fake = $this->fakeDisks->central($disk)) !== null) {
            return $fake;
        }

        $key = "filesystems.disks.{$disk}";

        return Storage::build((array) (array_key_exists($key, $this->snapshot) ? $this->snapshot[$key] : config($key)));
    }

    /**
     * The database file and the SQLite side files (WAL, shared memory, journal) next to it.
     *
     * @return array<int, string>
     */
    protected function databaseFiles(string $database): array
    {
        return array_values(array_filter(
            [$database, $database.'-wal', $database.'-shm', $database.'-journal'],
            'file_exists'
        ));
    }

    /** @return array<int, string> */
    protected function scopedDisks(): array
    {
        if (! config('easy-multitenancy.storage.suffix_enabled', true)) {
            return [];
        }

        return array_values(array_filter(
            $this->tenantDisks(),
            fn ($disk) => is_array(config("filesystems.disks.{$disk}"))
        ));
    }

    /**
     * The disks with a folder for each tenant: those listed in storage.disks
     * and, unless storage.other_local_disks is off, the other local disks
     * holding the app's files: in storage/, or building the URLs of their
     * files (a "url" option). Other local disks hold files shipped with the
     * code, or files in public/ whose URLs the app builds itself, which would
     * not find them in a tenant folder: tenant:upgrade-check lists them.
     * Those in public/ stay shared also when listed (an app whose "local"
     * disk is public/ itself).
     *
     * @return array<int, string>
     */
    public function tenantDisks(): array
    {
        // As configured by the app, before any tenant folder.
        $configured = (array) ($this->configuredDisks ?? config('filesystems.disks'));

        $disks = array_values(array_filter(
            (array) config('easy-multitenancy.storage.disks', ['local', 'public']),
            fn ($disk) => is_string($disk) && ! (is_array($configured[$disk] ?? null) && $this->linkedByTheApp($configured[$disk]))
        ));

        if (! config('easy-multitenancy.storage.other_local_disks', true)) {
            return $disks;
        }

        foreach ($configured as $name => $disk) {
            if (is_string($name) && is_array($disk) && ! in_array($name, $disks, true) && $this->holdsAppFiles($disk)) {
                $disks[] = $name;
            }
        }

        return $disks;
    }

    /**
     * Whether a disk is a local disk holding files of the app (see tenantDisks()).
     *
     * @param  array<string, mixed>  $disk
     */
    public function holdsAppFiles(array $disk): bool
    {
        if (($disk['driver'] ?? null) !== 'local') {
            return false;
        }

        return FilePath::isWithin((string) ($disk['root'] ?? storage_path('app')), storage_path()) || ! empty($disk['url']);
    }

    /**
     * Whether a disk is a local disk in public/ without a "url": the web
     * server serves its files at the paths the app builds itself
     * (url('/uploads/x.png')), which a tenant folder would break.
     *
     * @param  array<string, mixed>  $disk
     */
    public function linkedByTheApp(array $disk): bool
    {
        return ($disk['driver'] ?? null) === 'local'
            && empty($disk['url'])
            && FilePath::isWithin((string) ($disk['root'] ?? storage_path('app')), public_path());
    }

    protected function storageSegment(string $tenant): string
    {
        return trim(config('easy-multitenancy.storage.path', 'tenants'), '/').'/'.$tenant;
    }

    /**
     * Leave the tenant and put the central context back.
     *
     * The tenant connection is closed, rolling back any transaction left open:
     * this is where a request, a job or an Octane task ends, and a long-running
     * process must not carry a forgotten transaction (and its lock on the
     * database) into the next one. Leaving the tenant only for a while, to come
     * back to it (e.g. around a job run synchronously inside DB::transaction()),
     * pass $keepOpenTransaction to keep the transaction and its connection.
     */
    public function forget(bool $keepOpenTransaction = false): void
    {
        $this->leave($keepOpenTransaction, restoreConfiguration: true);
    }

    /**
     * Leave the tenant as forget() does, keeping the configuration the app
     * changed in it: only what the package set is put back. The testing trait
     * leaves the tenant a test acts as around each request, and the test's
     * config() calls must still hold in the request and after it.
     *
     * @internal
     */
    public function forgetKeepingConfiguration(): void
    {
        $this->leave(false, restoreConfiguration: false);
    }

    protected function leave(bool $keepOpenTransaction, bool $restoreConfiguration): void
    {
        $keepOpenTransaction = $keepOpenTransaction || ($this->heldTransaction !== null && $this->heldTransaction === $this->currentTenant);

        if ($this->currentTenant !== null) {
            if ($restoreConfiguration) {
                $this->suspend($this->currentTenant);
            }

            $this->leaveContextState();
        }

        if (! empty($this->snapshot)) {
            $connection = config('easy-multitenancy.database.connection', 'tenant');

            if ($this->currentTenant !== null) {
                $this->rememberUsersOf($this->currentTenant);
            }

            if ($restoreConfiguration) {
                $this->restoreConfiguration();
            }

            foreach ($this->snapshot as $key => $value) {
                Config::set($key, $value);
            }

            DB::setDefaultConnection($this->snapshot['database.default']);

            if (! ($keepOpenTransaction && $this->inTransaction($connection))) {
                DB::purge($connection);
            }

            // The configuration is back to the central one: so are the stores.
            $this->realignResolvedCacheStores(null);
            $this->forgetSearchEngines();

            foreach (array_keys($this->snapshot) as $key) {
                if (str_starts_with($key, 'filesystems.disks.')) {
                    $disk = substr($key, strlen('filesystems.disks.'));

                    if (! $this->fakeDisks->switch($disk, $this->diskContext, '', 'central')) {
                        Storage::forgetDisk($disk);
                    }
                }
            }

            $this->forgetWrappingDisks();

            $this->diskContext = '';

            $this->snapshot = [];
            $this->configuration = null;
            $this->configuredDisks = null;
        }

        $this->currentTenant = null;
        $this->currentDatabase = null;
        $this->quietTenant = null;
        $this->quietConfiguration = null;
    }
}
