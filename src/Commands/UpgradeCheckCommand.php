<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Console\CommandLine;
use Bit16\EasyMultitenancy\Events\DatabaseSwitched;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Scheduling\TenantSchedule;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\FileViewFinder;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Lists what an application has to change when upgrading to v1. It only
 * reads: nothing is modified. Exits with a failure code while anything is
 * left to fix, so it can run in CI. Behaviour changes that need no fix, only
 * a check, are listed as notes and do not fail it.
 */
class UpgradeCheckCommand extends Command
{
    protected $signature = 'tenant:upgrade-check
        {--path=* : Directories to scan for code (default: app, bootstrap, routes, resources/views)}';

    protected $description = 'Find code and data that need changes for easy-multitenancy v1';

    /** @var array<string, array<int, string>> */
    protected array $findings = [];

    /** @var array<int, string> */
    protected array $notes = [];

    public function handle(): int
    {
        // The command object is reused when called again in one process.
        $this->findings = [];
        $this->notes = [];

        $this->checkRouteActions();
        $this->checkSourceCode();
        $this->checkTenantNames();
        $this->checkStorageLocation();
        $this->checkPublishedViews();
        $this->checkCentralAppRoot();
        $this->checkTenantAppRoot();
        $this->checkBroadcastChannels();
        $this->checkApiRoutes();
        $this->checkPulseRoutes();
        $this->checkSchedule();
        $this->checkConfigurationOfTenants();
        $this->checkSearchIndexes();
        $this->checkLocalDisks();
        $this->checkQueuedJobs();
        $this->checkEcho();

        if ($this->notes !== []) {
            $this->components->warn('Behaviour changes to check (nothing to fix)');

            foreach ($this->notes as $note) {
                $this->line('  • '.$note);
            }

            $this->newLine();
        }

        if ($this->findings === []) {
            $this->components->info('Nothing to upgrade: this application is ready for easy-multitenancy v1.');

            return self::SUCCESS;
        }

        foreach ($this->findings as $section => $items) {
            $this->components->warn($section);

            // Plain lines: paths and commands must stay copyable, unwrapped.
            foreach ($items as $item) {
                $this->line('  • '.$item);
            }

            $this->newLine();
        }

        $this->components->error('Fix the items above, then run this command again.');

        return self::FAILURE;
    }

    /**
     * Tenant routes no longer pass the tenant to the action, so an action
     * declaring it would receive the next route parameter in its place.
     */
    protected function checkRouteActions(): void
    {
        $renamed = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $names = $route->parameterNames();
            // The tenant segment of a route with its own parameter named like
            // it has another name: the action receives its own parameter.
            // Other routes (central, excluded) keep all their parameters.
            $parameter = TenantParameter::of($route);

            if ($parameter === null) {
                continue;
            }

            if ($parameter !== TenantParameter::name()) {
                $renamed[] = '/'.$route->uri();
            }

            if (! in_array($parameter, $names, true) || ! ($function = $this->reflectAction($route))) {
                continue;
            }

            $scalar = array_filter($function->getParameters(), function ($argument) {
                $type = $argument->getType();

                return ! ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) && ! $argument->isVariadic();
            });

            $declaresTenant = in_array($parameter, array_map(fn ($argument) => $argument->getName(), $scalar), true);
            // An optional argument is not the tenant, which a route of a
            // tenant always has.
            $required = array_filter($scalar, fn ($argument) => ! $argument->isOptional());

            if ($declaresTenant || count($required) > count($names) - 1) {
                $this->findings['Route actions that still expect the tenant argument (remove it and use Tenant::current())'][] =
                    "{$route->uri()} → {$this->describeAction($route, $function)} declares \${$parameter}";
            }
        }

        if ($renamed !== []) {
            $name = TenantParameter::name();

            $this->notes[] = "These routes have their own \"{$name}\" parameter (a Filament panel with tenancy, for instance), which they keep: the tenant segment takes another name there, the first one below, and route() fills it with the current tenant: ".implode(', ', array_slice($renamed, 0, 5)).(count($renamed) > 5 ? ' and '.(count($renamed) - 5).' more' : '');
        }
    }

    protected function reflectAction(Route $route): ?ReflectionFunctionAbstract
    {
        $uses = $route->getAction('uses');

        if ($uses instanceof Closure) {
            return new ReflectionFunction($uses);
        }

        if (is_string($uses) && str_contains($uses, '@')) {
            [$class, $method] = explode('@', $uses, 2);

            if (method_exists($class, $method)) {
                return new ReflectionMethod($class, $method);
            }
        }

        return null;
    }

    protected function describeAction(Route $route, ReflectionFunctionAbstract $function): string
    {
        if ($function instanceof ReflectionMethod) {
            return $function->class.'@'.$function->getName();
        }

        return 'closure in '.$this->relativePath((string) $function->getFileName()).':'.$function->getStartLine();
    }

    protected function checkSourceCode(): void
    {
        $parameter = preg_quote(config('easy-multitenancy.routes.parameter', 'tenant'), '/');

        $patterns = [
            "/route\\(\\s*['\"]{$parameter}['\"]\\s*\\)|->parameter\\(\\s*['\"]{$parameter}['\"]/" => 'reads the tenant from the route: use Tenant::current()',
            "/disk\\(\\s*['\"]tenant['\"]\\s*\\)/" => 'uses the removed "tenant" disk: use the disks listed in storage.disks, they are tenant-scoped',
            '/\b(shouldRestoreTenant|restoreTenant|cleanupTenant)\s*\(/' => 'calls a removed QueueTenantInjector method: use beginJob() / endJob()',
        ];

        foreach ($this->scanPaths() as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = $this->relativePath($file->getPathname());
                $content = (string) file_get_contents($file->getPathname());

                foreach (preg_split('/\R/', $content) ?: [] as $index => $line) {
                    foreach ($patterns as $pattern => $message) {
                        if (preg_match($pattern, $line)) {
                            $this->findings['Code to update'][] = $relative.':'.($index + 1).' '.$message;
                        }
                    }
                }

                $this->checkPathComparisons($relative, $content);
            }
        }
    }

    /**
     * The comparisons of the request path ($request->is(), on one line or
     * several) with patterns none of which allows a segment before them, as
     * the tenant one: in a tenant the path starts with the tenant
     * ("acme/api/users"). To fix when a pattern is the path of a route of the
     * tenants; only noted when it is the path of no route; left alone when it
     * is the path of central routes only.
     */
    protected function checkPathComparisons(string $relative, string $content): void
    {
        if (! preg_match_all('/(?:\brequest\(\)\s*->|\$request\s*->|\bRequest::)\s*is\(((?:[^()]|\((?1)\))*)\)/', $content, $calls, PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($calls[1] as [$arguments, $offset]) {
            preg_match_all('/[\'"]([^\'"]*)[\'"]/', $arguments, $patterns);

            if ($patterns[1] === [] || array_filter($patterns[1], fn ($pattern) => str_starts_with($pattern, '*')) !== []) {
                continue;
            }

            $line = $relative.':'.(substr_count($content, "\n", 0, $offset) + 1);
            $routes = $this->routesOfPatterns($patterns[1]);

            if ($routes['tenant']) {
                $this->findings['Code to update'][] = $line.' compares the request path, which in a tenant starts with the tenant ("acme/api/users"): add the pattern with the tenant segment ("api/*", "*/api/*"), or use routeIs()';
            } elseif (! $routes['central']) {
                $this->notes[] = $line.' compares the request path with patterns of no route: in a tenant the path starts with the tenant ("acme/api/users"). If this code runs in tenants, add the pattern with the tenant segment ("*/api/*"), or use routeIs()';
            }
        }
    }

    /**
     * Whether the patterns match the paths of routes of the tenants (their
     * path after the tenant segment) and of central routes.
     *
     * @param  array<int, string>  $patterns
     * @return array{tenant: bool, central: bool}
     */
    protected function routesOfPatterns(array $patterns): array
    {
        $found = ['tenant' => false, 'central' => false];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $parameter = TenantParameter::of($route);
            $uri = trim($route->uri(), '/');

            if ($parameter !== null) {
                $uri = (string) preg_replace('#^\{'.preg_quote($parameter, '#').'\}/?#', '', $uri);
            }

            foreach ($patterns as $pattern) {
                $pattern = trim($pattern, '/');

                if (Str::is($pattern === '' ? '/' : $pattern, $uri === '' ? '/' : $uri)) {
                    $found[$parameter !== null ? 'tenant' : 'central'] = true;
                }
            }
        }

        return $found;
    }

    /**
     * @return array<int, string>
     */
    protected function scanPaths(): array
    {
        $paths = $this->option('path') ?: [base_path('app'), base_path('bootstrap'), base_path('routes'), resource_path('views')];

        return array_values(array_filter($paths, fn ($path) => is_string($path) && is_dir($path)));
    }

    protected function checkTenantNames(): void
    {
        $path = config('easy-multitenancy.database.path', database_path('tenants'));
        $extension = config('easy-multitenancy.database.extension', '.sqlite');

        foreach (glob($path.'/*'.$extension) ?: [] as $file) {
            $name = basename($file, $extension);

            if (! Tenant::isValid($name)) {
                $this->findings['Tenant databases with a name that is no longer valid (rename the file to a valid identifier)'][] =
                    "{$name} ({$file})";
            } elseif (Tenant::isReserved($name)) {
                $this->findings['Tenants named like a path the app serves (rename them with tenant:rename)'][] =
                    "{$name} ({$file}): its pages are still served and route() links them, but URLs built from a path of the app starting with its name miss the tenant: in it, url('/{$name}/x') and redirect('/{$name}/x') give /{$name}/x instead of /{$name}/{$name}/x";
            }
        }
    }

    /**
     * Views published before v1 have fixed (Italian) texts instead of the
     * translations the package views use now. A tenant picker published
     * before v1.2 drops the page it was asked to continue to ("to").
     */
    protected function checkPublishedViews(): void
    {
        $package = realpath(__DIR__.'/../../resources/views');
        $finder = app('view')->getFinder();
        $hints = $finder instanceof FileViewFinder ? $finder->getHints()['easy-multitenancy'] ?? [] : [];

        foreach ($hints as $folder) {
            if (! is_dir($folder) || realpath($folder) === $package) {
                continue;
            }

            foreach (File::allFiles($folder) as $file) {
                $original = $package.'/'.$file->getRelativePathname();

                if (! is_file($original)) {
                    continue;
                }

                $source = (string) file_get_contents($original);
                $published = $file->getContents();

                if (str_contains($source, 'easy-multitenancy::') && ! str_contains($published, 'easy-multitenancy::')) {
                    $this->findings['Published views to update'][] =
                        "{$this->relativePath($file->getPathname())} has fixed texts: compare it with {$this->relativePath($original)}, or delete it to use the default view, which follows the app language.";
                }

                if (str_contains($source, 'name="to"') && ! str_contains($published, 'name="to"')) {
                    $this->findings['Published views to update'][] =
                        "{$this->relativePath($file->getPathname())} has no \"to\" field: links to tenant pages made outside tenants land on the tenant root instead of the page. Add the field from {$this->relativePath($original)}, or delete the view to use the default one.";
                }
            }
        }
    }

    /**
     * Until v1.2 the default config excluded the route named "home" from
     * tenant prefixing. Laravel's starter kits name their "/" welcome page
     * "home" and link it to tenant routes (login, register), so it failed
     * outside a tenant. A published config still carries that exclusion.
     */
    protected function checkCentralAppRoot(): void
    {
        $route = app('router')->getRoutes()->getByName('home');

        if ($route === null
            || $route->getAction('central') === true
            || ! in_array('home', (array) config('easy-multitenancy.routes.excluded_routes', []), true)) {
            return;
        }

        $uri = trim($route->uri(), '/');

        $this->findings['Routes kept central by the previous default config'][] =
            "routes.excluded_routes keeps the route \"home\" (/{$uri}) central: remove \"home\" from config/easy-multitenancy.php so it becomes each tenant's page (\"/\" then shows the tenant picker), or register it with Tenant::centralRoutes() if it must stay central and links only to central routes.";
    }

    /**
     * Until v1.2 the default config kept the route named "home" central. With
     * the config not published, it now becomes each tenant's page and "/"
     * shows the tenant picker, with nothing to fix: worth a check.
     */
    protected function checkTenantAppRoot(): void
    {
        $route = app('router')->getRoutes()->getByName('home');

        if ($route === null
            || file_exists(config_path('easy-multitenancy.php'))
            || TenantParameter::of($route) === null) {
            return;
        }

        $this->notes[] = "The route \"home\" is now the page of each tenant at /{$route->uri()}, and \"/\" shows the tenant picker: until v1.2 it stayed central. If it must stay central, register it with Tenant::centralRoutes() (it must then link only to central routes).";
    }

    /**
     * Each tenant now broadcasts on its own channels: the frontend
     * subscribes to the names with the tenant, under the tenant URL.
     */
    protected function checkBroadcastChannels(): void
    {
        // The option sharing the channels of every tenant is gone: it opened
        // the private channels of a tenant to the users of the others.
        if (config('easy-multitenancy.broadcasting.tenant_channels') === false) {
            $this->flagTenantChannels('is set to false, which no longer shares the channels of every tenant', 'config/easy-multitenancy.php and .env');
        }

        if (! file_exists(base_path('routes/channels.php'))) {
            return;
        }

        $this->notes[] = 'Events broadcast in a tenant now go to the channels of that tenant ("private-orders.1" becomes "'.TenantBroadcaster::channelOf('acme', 'private-orders.1').'"), authorized at /{tenant}/broadcasting/auth only. Clients other than the pages of the app (mobile apps, other services) subscribe to the name given by Tenant::channel(\'orders.1\'), with the authorization endpoint of the tenant.';
    }

    protected function flagTenantChannels(string $how, string $where): void
    {
        $this->findings['Configuration that no longer applies'][] =
            "broadcasting.tenant_channels (TENANT_BROADCASTING_CHANNELS) {$how}: each tenant broadcasts on its own channels. Remove it from {$where}; broadcast what every tenant shares from outside tenants (a job marked as global), on central channels.";
    }

    /**
     * Echo subscribes to the names of the app without tenants. On tenant
     * pages, a script of the package gives them the tenant on the socket of
     * a Pusher or Reverb connection; otherwise private channels are refused
     * and public ones receive nothing, silently.
     */
    protected function checkEcho(): void
    {
        if (($packages = $this->echoPackages()) === []) {
            return;
        }

        $connection = config('broadcasting.connections.'.config('broadcasting.default'));
        $renamed = config('easy-multitenancy.broadcasting.echo_script', true)
            && is_array($connection)
            && in_array($connection['driver'] ?? null, ['pusher', 'reverb'], true)
            && is_string($connection['key'] ?? null) && $connection['key'] !== '';

        if ($renamed) {
            $this->notes[] = 'Echo keeps the channel names of the app on tenant pages ('.implode(', ', $packages).' in package.json): a script the package adds to them gives the tenant to the channels of the '.$connection['driver'].' connection and sends their authorizations to the tenant (/{tenant}/broadcasting/auth, or the app\'s own authorization endpoint of tenants, such as /{tenant}/api/broadcasting/auth). With a Content-Security-Policy the script needs Vite::useCspNonce(). An authEndpoint or authorizer on a path that is not a tenant route, central channels listened to from tenant pages and Pusher\'s transports other than WebSocket (xhr_streaming, xhr_polling) need the names of Tenant::channel().';

            return;
        }

        if ($this->frontendNamesTenantChannels()) {
            $this->notes[] = 'Echo is used ('.implode(', ', $packages).' in package.json) and the frontend names the channels of the tenant itself: check that every channel it listens to in a tenant has the tenant, as Tenant::channel() gives it, and that it is authorized at /{tenant}/broadcasting/auth.';

            return;
        }

        // Nothing reaches Echo while the app broadcasts with the log or null
        // driver (Koel unless Pusher is set up), or has no connection (no
        // config/broadcasting.php, nor BROADCAST_CONNECTION): nothing breaks.
        if (! is_array($connection) || in_array($connection['driver'] ?? null, ['log', 'null'], true)) {
            $this->notes[] = 'Echo is in package.json ('.implode(', ', $packages).'), but the app broadcasts nothing ('.(is_array($connection) ? 'the '.$connection['driver'].' connection' : 'no broadcasting connection').'). Once it broadcasts with Pusher or Reverb, a script the package adds to tenant pages gives the tenant to the channels of Echo; with another connection, listen to the names given by Tenant::channel() with authEndpoint /{tenant}/broadcasting/auth.';

            return;
        }

        $this->findings['Echo listens to channels without the tenant'][] =
            implode(', ', $packages).' in package.json: in a tenant, events go to the channels of the tenant ("orders.1" is "'.TenantBroadcaster::channelOf('acme', 'orders.1').'" in acme). Echo\'s private and presence channels are refused (403) and its public channels receive nothing, without errors. Broadcast with a Pusher or Reverb connection (the package then renames the channels of Echo on tenant pages), or listen to the name given by Tenant::channel(\'orders.1\') with authEndpoint /{tenant}/broadcasting/auth.';
    }

    /**
     * @return array<int, string> the Echo and Pusher packages the frontend requires
     */
    protected function echoPackages(): array
    {
        $manifest = json_decode((string) @file_get_contents(base_path('package.json')), true);

        if (! is_array($manifest)) {
            return [];
        }

        $required = array_keys([...(array) ($manifest['dependencies'] ?? []), ...(array) ($manifest['devDependencies'] ?? [])]);

        return array_values(array_intersect(['@laravel/echo-react', '@laravel/echo-vue', 'laravel-echo', 'pusher-js'], $required));
    }

    /**
     * Whether the frontend reads the tenant of the page, or gets channel
     * names from Tenant::channel().
     */
    protected function frontendNamesTenantChannels(): bool
    {
        foreach ([resource_path('js'), resource_path('views')] as $folder) {
            if (! is_dir($folder)) {
                continue;
            }

            foreach (File::allFiles($folder) as $file) {
                $content = $file->getContents();

                // The routes generated by Wayfinder read the tenant of the page
                // for their URLs, not for channels.
                if (str_contains($content, 'Tenant::channel(')
                    || str_contains(WayfinderIntegration::unpatched($content), WayfinderIntegration::META)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Before v1.2 the default config excluded "api/*" from tenant prefixing:
     * the app's API answered outside tenants, on the central database, while
     * url('/') in a tenant page, from which a frontend builds the API URLs,
     * has the tenant. It is now served in each tenant.
     */
    protected function checkApiRoutes(): void
    {
        $tenant = [];
        $central = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            $parameter = TenantParameter::of($route);

            if ($parameter !== null) {
                $rest = (string) preg_replace('#^\{'.preg_quote($parameter, '#').'\}/?#', '', $uri);

                if ($rest === 'api' || str_starts_with($rest, 'api/')) {
                    $tenant[] = '/'.$uri;
                }
            } elseif ($route->getAction('central') !== true && ($uri === 'api' || str_starts_with($uri, 'api/'))) {
                $central[] = '/'.$uri;
            }
        }

        if ($tenant !== []) {
            $this->notes[] = 'The routes of the app\'s API are now served in each tenant, at /{tenant}/api/... (before v1.2 "api/*" was excluded from tenants, and they read the central database): '.$this->listOf($tenant).'. API clients call them with the tenant in the URL and authenticate with the tokens of that tenant (Sanctum keeps them in the tenant database), or, from the pages of the app, with the session of the tenant. Cross-origin requests are answered there too: each path of cors.paths also holds right after the segment of a tenant ("acme/api/*"), and so does each path left out of the CSRF check (validateCsrfTokens(except: [...])). To keep an API central, register it with Tenant::centralRoutes() or add \'api/*\' to routes.excluded_patterns.';
        }

        $patterns = (array) config('easy-multitenancy.routes.excluded_patterns', []);

        if ($central !== [] && array_intersect(['api/*', 'api*'], $patterns) !== []) {
            $this->notes[] = 'routes.excluded_patterns keeps "api/*" central (the default before v1.2): '.$this->listOf($central).' read the central database, also when a tenant page calls them, and url(\'/\') in a tenant page has the tenant (/acme/api/... answers 404). Remove \'api/*\' from config/easy-multitenancy.php to serve the API in each tenant.';
        }
    }

    /**
     * The default config keeps the dashboard of Laravel Pulse central since
     * v1.2. A config published before serves it in each tenant, where it
     * reads the tenant database, which has none of the tables of Pulse.
     */
    protected function checkPulseRoutes(): void
    {
        $path = trim((string) config('pulse.path', 'pulse'), '/');
        $prefixed = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $parameter = TenantParameter::of($route);

            if ($parameter === null || $route->getName() !== 'pulse') {
                continue;
            }

            $prefixed[] = '/'.ltrim($route->uri(), '/');
        }

        if ($prefixed !== []) {
            $this->findings['Routes kept central by the default config'][] =
                'The dashboard of Laravel Pulse is served in each tenant ('.$this->listOf($prefixed)."), where it reads the tenant database: add '{$path}' and '{$path}/*' to routes.excluded_patterns in config/easy-multitenancy.php to keep it at /{$path}.";
        }
    }

    /**
     * Before v1.2 schedule:run ran every task once, on the central database.
     * The package cannot tell whether a task of the app works on the data of
     * a tenant or on central data (renewals, invoices), or enters the tenants
     * itself, as tasks written before v1.2 did: run once in every tenant,
     * these would repeat their effects. Each one must be marked. Tasks of
     * libraries (the app cannot mark them) worked on the app's data, now in
     * each tenant: noted.
     */
    protected function checkSchedule(): void
    {
        if (! config('easy-multitenancy.schedule.tenant_aware', true)) {
            return;
        }

        $placement = app(TenantSchedule::class);
        $prefix = Application::formatCommandString('');
        $tasks = [];
        $libraries = [];
        $scheduledByTheApp = $this->commandsScheduledInCode();

        foreach (app(Schedule::class)->events() as $event) {
            if (! $placement->runsInEveryTenant($event) || TenantSchedule::markOf($event) !== null) {
                continue;
            }

            $summary = (string) ($event->description ?? $event->command ?? $event->getSummaryForDisplay());
            $summary = str_starts_with($summary, $prefix) ? substr($summary, strlen($prefix)) : $summary;

            // A command of a library (model:prune) the app schedules itself
            // is a task of the app.
            $line = is_string($event->command) && str_starts_with($event->command, $prefix) ? substr($event->command, strlen($prefix)) : '';

            if ($placement->isOfLibrary($event) && ! $this->isScheduledByTheApp($line, $scheduledByTheApp)) {
                $libraries[] = $summary;
            } else {
                $tasks[] = $placement->entersTenants($event) ? $summary.' (enters the tenants itself: mark it ->inCentral())' : $summary;
            }
        }

        foreach ($this->countedTasks($tasks) as $task) {
            $this->findings['Scheduled tasks of the app now run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant). Before v1.2 they ran once, on the central database. Mark each one with ->everyTenant() to run it in every tenant, or with ->inCentral() to run it once outside tenants (a task working on central data, or entering the tenants itself)'][] = $task;
        }

        if ($libraries !== []) {
            $this->notes[] = 'Scheduled tasks of libraries now run in every tenant (schedule:run runs Artisan commands through tenant:run, callbacks and jobs in each tenant): '.$this->listOf($this->countedTasks($libraries)).'. Before v1.2 they ran once, on the central database. Keep a command central by adding it to schedule.central_commands.';
        }
    }

    /**
     * The commands scheduled in the code of the app (Schedule::command(),
     * $schedule->command()), by name and by class name.
     *
     * @return array<string, true>
     */
    protected function commandsScheduledInCode(): array
    {
        $commands = [];

        foreach ($this->scanPaths() as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() === 'php' && preg_match_all('/(?:::|->)\s*command\(\s*(?:[\'"]([^\'"\s]+)|\\\\?([\w\\\\]+)::class)/', $file->getContents(), $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $commands[($match[1] ?? '') !== '' ? $match[1] : class_basename($match[2] ?? '')] = true;
                    }
                }
            }
        }

        return $commands;
    }

    /**
     * @param  array<string, true>  $scheduled
     */
    protected function isScheduledByTheApp(string $line, array $scheduled): bool
    {
        $name = CommandLine::split($line)[0] ?? '';
        $command = Artisan::all()[$name] ?? null;

        return isset($scheduled[$name]) || ($command !== null && isset($scheduled[class_basename($command)]));
    }

    /**
     * Before v1.2 the configuration a listener of TenantIdentified or
     * DatabaseSwitched set for a tenant stayed when the tenant was left: the
     * next tenant served by the same process, and the central context, got
     * it. It is now put back.
     */
    protected function checkConfigurationOfTenants(): void
    {
        $keys = [];
        $events = app('events');

        foreach ([TenantIdentified::class, DatabaseSwitched::class] as $event) {
            $listeners = $events->getRawListeners()[$event] ?? [];

            foreach (is_array($listeners) && ! is_callable($listeners) ? $listeners : [$listeners] as $listener) {
                $function = $this->listenerFunction($listener);
                $file = $function?->getFileName();

                if ($function === null || ! is_string($file) || ! is_file($file) || ($start = $function->getStartLine()) === false || ($end = $function->getEndLine()) === false) {
                    continue;
                }

                $source = implode('', array_slice(file($file) ?: [], $start - 1, $end - $start + 1));

                preg_match_all('/(?:Config::set|config\(\)\s*->\s*set)\(\s*[\'"]([^\'"]+)[\'"]/', $source, $set);
                preg_match_all('/\bconfig\(\s*\[(.*?)\]\s*\)/s', $source, $arrays);
                preg_match_all('/[\'"]([^\'"]+)[\'"]\s*=>/', implode("\n", $arrays[1]), $assigned);

                array_push($keys, ...$set[1], ...$assigned[1]);
            }
        }

        // Not configuration put back: an option that is gone.
        $removed = array_filter($keys, fn (string $key) => str_starts_with($key, 'easy-multitenancy.broadcasting.tenant_channels'));

        if ($removed !== [] && config('easy-multitenancy.broadcasting.tenant_channels') !== false) {
            $this->flagTenantChannels('is set by a listener of TenantIdentified or DatabaseSwitched, but the option is gone and no longer shares the channels of a tenant', 'the listeners');
        }

        $keys = array_diff($keys, $removed);

        if ($keys !== []) {
            $this->notes[] = 'The configuration the listeners of TenantIdentified and DatabaseSwitched set for a tenant ('.$this->listOf(array_values(array_unique($keys))).') is now put back when the tenant is left. Before v1.2 it stayed for the next tenant served by the same process (queue workers, tenant:run, the scheduler) and for the central context: code reading it after leaving the tenant gets the configuration of the app.';
        }
    }

    protected function listenerFunction(mixed $listener): ?ReflectionFunctionAbstract
    {
        try {
            return match (true) {
                $listener instanceof Closure => new ReflectionFunction($listener),
                is_string($listener) && str_contains($listener, '@') => new ReflectionMethod(...explode('@', $listener, 2)),
                is_string($listener) && method_exists($listener, 'handle') => new ReflectionMethod($listener, 'handle'),
                is_string($listener) && method_exists($listener, '__invoke') => new ReflectionMethod($listener, '__invoke'),
                is_array($listener) && count($listener) === 2 && is_string($listener[1]) && (is_object($listener[0]) || is_string($listener[0])) => new ReflectionMethod($listener[0], $listener[1]),
                default => null,
            };
        } catch (\ReflectionException) {
            return null;
        }
    }

    /**
     * Jobs are named after their class: several of a class read as one.
     *
     * @param  array<int, string>  $tasks
     * @return array<int, string>
     */
    protected function countedTasks(array $tasks): array
    {
        $counts = array_count_values($tasks);

        return array_map(
            fn (string $task, int $count) => $count > 1 ? $task.' ('.$count.' tasks)' : $task,
            array_keys($counts),
            $counts,
        );
    }

    /**
     * Before v1.2 every tenant wrote to the same search indexes of Laravel
     * Scout; they now have the tenant in their name.
     */
    protected function checkSearchIndexes(): void
    {
        if (! is_array(config('scout')) || in_array(config('scout.driver'), [null, 'null', 'database', 'collection'], true)) {
            return;
        }

        $models = [];

        foreach ($this->scanPaths() as $directory) {
            foreach (File::allFiles($directory) as $file) {
                $code = $file->getExtension() === 'php' ? $file->getContents() : '';

                if (str_contains($code, 'Laravel\\Scout\\Searchable')
                    && preg_match('/^namespace\s+([^;]+);/m', $code, $namespace)
                    && preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $code, $class)) {
                    $models[] = $namespace[1].'\\'.$class[1];
                }
            }
        }

        $import = $models === []
            ? 'php artisan tenant:run "scout:import \'App\\Models\\Post\'"'
            : implode(', ', array_map(fn ($model) => 'php artisan tenant:run "scout:import \''.$model.'\'"', $models));

        $this->notes[] = 'Search indexes are now kept for each tenant (Scout\'s prefix gets the tenant: "acme_posts"); before v1.2 the tenants shared them. Import the indexes of every tenant: '.$import.'. The old shared indexes can then be flushed.';
    }

    /**
     * Before v1.2 only the disks listed in storage.disks had a folder for
     * each tenant; the other local disks holding the app's files have one too.
     */
    protected function checkLocalDisks(): void
    {
        if (! config('easy-multitenancy.storage.suffix_enabled', true)) {
            return;
        }

        $listed = (array) config('easy-multitenancy.storage.disks', ['local', 'public']);
        $scoped = Tenant::tenantDisks();
        $added = [];
        $shared = [];

        foreach ((array) config('filesystems.disks') as $name => $disk) {
            if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local' || in_array($name, $listed, true)) {
                continue;
            }

            if (in_array($name, $scoped, true)) {
                $added[] = $name;
            } else {
                $shared[] = $name;
            }
        }

        if ($added !== []) {
            $this->notes[] = 'The local disks '.implode(', ', $added).' now have a folder for each tenant (tenants/{tenant}); before v1.2 the tenants shared them. Files the tenants wrote there before stay at the root of the disk, where tenants no longer find them: move each tenant\'s files into its folder, or set storage.other_local_disks to false.';
        }

        if ($shared !== [] && ! config('easy-multitenancy.storage.other_local_disks', true)) {
            $this->notes[] = 'These local disks are shared by every tenant, because storage.other_local_disks is false: '.implode(', ', $shared).'. If tenants keep files there, list them in storage.disks.';
        } elseif ($shared !== []) {
            $this->notes[] = 'These local disks are shared by every tenant: '.implode(', ', $shared).'. They are outside storage/ and do not build the URLs of their files (no "url" option). If tenants keep files there, give the disk a "url", build its URLs with Storage::disk()->url(), and list it in storage.disks.';
        }
    }

    /**
     * Jobs queued before the package was installed carry no tenant: they run
     * outside tenants, on the central database, and fail when they need a
     * tenant (a signed URL of a tenant route). Only the database queue can be
     * read here.
     */
    protected function checkQueuedJobs(): void
    {
        $name = config('queue.default');
        $queue = is_string($name) ? config("queue.connections.{$name}") : null;

        if (! is_array($queue) || ($queue['driver'] ?? null) !== 'database') {
            return;
        }

        try {
            $count = DB::connection($queue['connection'] ?? null)
                ->table($queue['table'] ?? 'jobs')
                ->where('payload', 'not like', '%"tenant_id"%')
                ->count();
        } catch (\Throwable) {
            return;
        }

        if ($count > 0) {
            $this->notes[] = ($count === 1 ? '1 job waiting in the queue "'.$name.'" has' : $count.' jobs waiting in the queue "'.$name.'" have').' no tenant: queued before the package was installed, or outside tenants, they run outside tenants, on the central database. Let the queue empty with the previous release before installing, or check that they need no tenant.';
        }
    }

    /**
     * @param  array<int, string>  $items
     */
    protected function listOf(array $items): string
    {
        return implode(', ', array_slice($items, 0, 5)).(count($items) > 5 ? ' and '.(count($items) - 5).' more' : '');
    }

    /**
     * Tenant files used to live in storage/app/{path}/{tenant}; they now live
     * in a tenant folder inside each scoped disk.
     */
    protected function checkStorageLocation(): void
    {
        $folder = trim(config('easy-multitenancy.storage.path', 'tenants'), '/');
        $old = storage_path('app/'.$folder);
        $localRoot = config('filesystems.disks.local.root', storage_path('app/private'));
        $new = rtrim($localRoot, '/').'/'.$folder;

        if (! is_dir($old) || realpath($old) === realpath($new) || File::allFiles($old) === []) {
            return;
        }

        $this->findings['Tenant files in the previous storage location'][] =
            "Move the contents of {$old} to {$new} (e.g. rsync -a {$old}/ {$new}/), then remove the old folder once checked. Files meant to be public belong in the {$folder} folder of the public disk.";
    }

    protected function relativePath(string $path): string
    {
        return str_starts_with($path, base_path().'/') ? substr($path, strlen(base_path()) + 1) : $path;
    }
}
