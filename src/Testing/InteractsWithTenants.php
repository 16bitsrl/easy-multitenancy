<?php

namespace Bit16\EasyMultitenancy\Testing;

use Bit16\EasyMultitenancy\EasyMultitenancyServiceProvider;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * Tenant helpers for an application's tests.
 *
 * Tenant databases live in a temporary folder for the duration of each test,
 * so the application's real tenants are never touched. They are copied from
 * a template migrated (and seeded with `seeders.on_create`) once per process.
 */
trait InteractsWithTenants
{
    /** @var array<string, string> */
    private static array $tenantTemplates = [];

    protected ?string $tenantTestPath = null;

    /**
     * The session of each context the test made requests in (central, each
     * tenant), by session cookie name.
     *
     * @var array<string, Session>
     */
    private array $tenantTestSessions = [];

    protected function setUpInteractsWithTenants(): void
    {
        $this->tenantTestPath = sys_get_temp_dir().'/easy-multitenancy-'.getmypid().'-'.spl_object_id($this);

        File::ensureDirectoryExists($this->tenantTestPath);
        config()->set('easy-multitenancy.database.path', $this->tenantTestPath);

        // Tests without this trait run the app without tenant routes.
        $provider = app()->getProvider(EasyMultitenancyServiceProvider::class);

        if ($provider instanceof EasyMultitenancyServiceProvider) {
            $provider->enableTenantRoutes();
        }

        $this->leaveTenantBeforeOtherTeardowns();

        // Not an event listener: tests often fake every event.
        Tenant::whenIdentified(fn () => $this->resumeContextSession());
    }

    /**
     * Leave the tenant before any other teardown callback runs. RefreshDatabase
     * and DatabaseTransactions roll back the connections they transact, read
     * from the default connection at teardown: with a tenant still active they
     * would roll back the tenant connection, leave the app's test database
     * inside its transaction and force a fresh migration of it in the next test
     * ("cannot VACUUM from within a transaction" with in-memory SQLite).
     * Laravel runs these callbacks in registration order and RefreshDatabase
     * registers its own first, so this one is put at the front.
     */
    private function leaveTenantBeforeOtherTeardowns(): void
    {
        array_unshift($this->beforeApplicationDestroyedCallbacks, fn () => Tenant::forget());
    }

    protected function tearDownInteractsWithTenants(): void
    {
        Tenant::forget();

        if ($this->tenantTestPath !== null) {
            File::deleteDirectory($this->tenantTestPath);
        }
    }

    /**
     * Create a migrated tenant database for this test.
     */
    protected function createTenant(string $tenant): void
    {
        $database = Tenant::getDatabasePath($tenant);

        if ($database === null) {
            throw new RuntimeException("'{$tenant}' is not a valid tenant identifier.");
        }

        copy($this->tenantTemplate(), $database);
    }

    /**
     * Make the tenant current for the rest of the test (creating it when
     * needed): models use its database and route() includes its segment.
     * Requests made by the test run in the tenant of their own URL.
     */
    protected function actingAsTenant(string $tenant): static
    {
        if (! Tenant::exists($tenant)) {
            $this->createTenant($tenant);
        }

        Tenant::identify($tenant);
        URL::defaults([config('easy-multitenancy.routes.parameter', 'tenant') => $tenant]);

        return $this;
    }

    /**
     * Each request starts without a tenant, as in production, so its URL alone
     * decides the tenant. The tenant the test acts as is current again after it.
     *
     * Each context (the central one, each tenant) keeps its own session, as a
     * browser keeps a session cookie per tenant: a request continues the
     * session of its context, never the one of another.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $server
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $tenant = Tenant::current();

        $this->keepContextSessions();
        Tenant::forget();
        $this->resumeContextSession();

        try {
            $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            if ($tenant !== null) {
                Tenant::identify($tenant);
            }
        }

        $this->keepRequestSession($response->baseRequest);

        return $response;
    }

    /**
     * A tenant request drops its session store once it ends, so that a later
     * request never reuses it. In a test the store is what session assertions
     * read and what the next request of the same context continues (the array
     * driver keeps its data in the store), as without tenants: put it back.
     */
    private function keepRequestSession(?Request $request): void
    {
        if ($request === null || ! $request->hasSession()) {
            return;
        }

        $session = $request->session();

        $this->tenantTestSessions[$session->getName()] = $session;
        $this->useSession($session);
    }

    /**
     * Remember the sessions opened so far (by the test, e.g. withSession(),
     * or by requests), each for its own context.
     */
    private function keepContextSessions(): void
    {
        if (! app()->resolved('session')) {
            return;
        }

        foreach (app('session')->getDrivers() as $session) {
            if ($session instanceof Session) {
                $this->tenantTestSessions[$session->getName()] = $session;
            }
        }
    }

    /**
     * The session the test writes to (withSession(), session(), flushSession())
     * is the one of the context it acts as, even when the last request was
     * made in another one: assertions on that request read its session until
     * then.
     */
    protected function startSession()
    {
        $this->keepContextSessions();
        $this->resumeContextSession();

        return parent::startSession();
    }

    /**
     * Continue the session of the current context, or start a new one.
     */
    private function resumeContextSession(): void
    {
        $session = $this->tenantTestSessions[config('session.cookie')] ?? null;

        if ($session === null) {
            Tenant::flushSessionState();

            return;
        }

        $this->useSession($session);
    }

    /**
     * Make a session the current one: for the session manager, the container
     * and the session guards (keeping their user).
     */
    private function useSession(Session $session): void
    {
        $manager = app('session');

        app()->instance('session.store', $session);
        (fn () => $this->drivers[$this->getDefaultDriver()] = $session)->call($manager);

        if (app()->resolved('auth')) {
            foreach ((fn () => $this->guards)->call(app('auth')) as $guard) {
                if ($guard instanceof SessionGuard) {
                    (fn () => $this->session = $session)->call($guard);
                }
            }
        }
    }

    private function tenantTemplate(): string
    {
        $seeders = config('easy-multitenancy.seeders.on_create', []);
        $key = md5(serialize($seeders));

        if (isset(self::$tenantTemplates[$key]) && file_exists(self::$tenantTemplates[$key])) {
            return self::$tenantTemplates[$key];
        }

        $folder = sys_get_temp_dir().'/easy-multitenancy-template-'.getmypid().'-'.$key;
        $path = config('easy-multitenancy.database.path');

        File::ensureDirectoryExists($folder);
        config()->set('easy-multitenancy.database.path', $folder);

        try {
            $template = (string) Tenant::getDatabasePath('template');
            touch($template);

            if (Artisan::call('tenant:migrate', ['tenant' => 'template']) !== 0) {
                throw new RuntimeException('Could not migrate the tenant template: '.Artisan::output());
            }

            if ($seeders !== []) {
                Tenant::identify('template');

                try {
                    foreach ($seeders as $seeder) {
                        Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
                    }
                } finally {
                    Tenant::forget();
                }
            }
        } finally {
            config()->set('easy-multitenancy.database.path', $path);
        }

        register_shutdown_function(function () use ($template, $folder) {
            @unlink($template);
            @rmdir($folder);
        });

        return self::$tenantTemplates[$key] = $template;
    }
}
