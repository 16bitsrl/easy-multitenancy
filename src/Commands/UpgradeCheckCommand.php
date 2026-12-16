<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Console\CommandLine;
use Bit16\EasyMultitenancy\Events\DatabaseSwitched;
use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Scheduling\TenantSchedule;
use Bit16\EasyMultitenancy\Support\FilePath;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\View\FileViewFinder;
use Composer\Autoload\ClassLoader;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Lists what an application has to change when upgrading from 0.x or 1.x to
 * 2.0. It only reads: nothing is modified. Exits with a failure code while anything is
 * left to fix, so it can run in CI. Behaviour changes that need no fix, only
 * a check, are listed as notes and do not fail it.
 */
class UpgradeCheckCommand extends Command
{
    protected $signature = 'tenant:upgrade-check
        {--path=* : Directories to scan for code (default: app, bootstrap, routes, resources/views)}';

    protected $description = 'Find code and data that need changes for easy-multitenancy 2.0';

    /** @var array<string, array<int, string>> */
    protected array $findings = [];

    /** @var array<int, string> */
    protected array $notes = [];

    /**
     * The files of the app using what changed in 2.0 without anything to fix,
     * by use (see readCode()).
     *
     * @var array<string, array<int, string>>
     */
    protected array $uses = [];

    /**
     * Whether the package is installed for the first time: no tenant exists
     * yet, as after any use of an earlier release. The items are then what
     * to review for the app to work in tenants, worded without 1.x, and do
     * not fail the command.
     */
    protected bool $firstInstall = false;

    /**
     * The methods of the package that changed in 2.0 (their signature, or
     * null when removed), by class: an app class overriding them breaks.
     */
    protected const CHANGED_METHODS = [
        'TenantManager' => ['forget' => 'forget(bool $keepOpenTransaction = false): void', 'setCachePrefix' => null],
        'QueueTenantInjector' => ['leaveTenant' => 'leaveTenant(bool $keepOpenTransaction = false): void'],
        'TenantUrlGenerator' => ['resolveTenant' => 'resolveTenant(): ?string', 'prefixGeneratedUrl' => 'prefixGeneratedUrl(string $url, string $tenant, bool $absolute): string'],
        'CreateTenantCommand' => ['createDefaultUser' => 'createDefaultUser(string $tenant, string $email, ?string $password = null): array|string'],
    ];

    public function handle(): int
    {
        // The command object is reused when called again in one process.
        $this->findings = [];
        $this->notes = [];
        $this->uses = [];
        // Any database file counts, also one named as 1.x allowed.
        $this->firstInstall = (glob(config('easy-multitenancy.database.path', database_path('tenants')).'/*'.config('easy-multitenancy.database.extension', '.sqlite')) ?: []) === [];

        $this->checkRouteActions();
        $this->checkSourceCode();
        $this->checkTenantNames();
        $this->checkStorageLocation();
        $this->checkPublishedViews();
        $this->checkCentralAppRoot();
        $this->checkTenantAppRoot();
        $this->checkBroadcastChannels();
        $this->checkApiRoutes();
        $this->checkWellKnownRoutes();
        $this->checkSchedule();
        $this->checkConfigurationOfTenants();
        $this->checkSearchIndexes();
        $this->checkLocalDisks();
        $this->checkQueuedJobs();
        $this->checkMigrations();
        $this->checkSessions();
        $this->checkEcho();
        $this->checkTests();

        if ($this->notes !== []) {
            $this->components->warn($this->t('notes'));

            foreach ($this->notes as $note) {
                $this->line('  • '.$note);
            }

            $this->newLine();
        }

        if ($this->findings === []) {
            $this->components->info($this->t('ready'));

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

        if ($this->firstInstall) {
            $this->components->info($this->t('first_install'));

            return self::SUCCESS;
        }

        $this->components->error($this->t('fix'));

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
                $this->findings[$this->t('sections.route_actions')][] = $this->t('route_action', [
                    'uri' => $route->uri(),
                    'action' => $this->describeAction($function),
                    'parameter' => $parameter,
                ]);
            }
        }

        if ($renamed !== []) {
            $this->notes[] = $this->t('renamed_routes', ['name' => TenantParameter::name(), 'routes' => $this->listOf($renamed)]);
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

    protected function describeAction(ReflectionFunctionAbstract $function): string
    {
        if ($function instanceof ReflectionMethod) {
            return $function->class.'@'.$function->getName();
        }

        return $this->t('closure', ['location' => FilePath::relativeTo((string) $function->getFileName(), base_path()).':'.$function->getStartLine()]);
    }

    protected function checkSourceCode(): void
    {
        $parameter = preg_quote(config('easy-multitenancy.routes.parameter', 'tenant'), '/');

        $patterns = [
            "/route\\(\\s*['\"]{$parameter}['\"]\\s*\\)|->parameter\\(\\s*['\"]{$parameter}['\"]/" => $this->t('code.route_tenant'),
            "/disk\\(\\s*['\"]tenant['\"]\\s*\\)/" => $this->t('code.tenant_disk'),
            '/\b(shouldRestoreTenant|restoreTenant|cleanupTenant)\s*\(/' => $this->t('code.queue_methods'),
        ];

        foreach ($this->scanPaths() as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = FilePath::relativeTo($file->getPathname(), base_path());
                $content = (string) file_get_contents($file->getPathname());

                foreach (preg_split('/\R/', $content) ?: [] as $index => $line) {
                    foreach ($patterns as $pattern => $message) {
                        if (preg_match($pattern, $line)) {
                            $this->findings[$this->t('sections.code')][] = $relative.':'.($index + 1).' '.$message;
                        }
                    }
                }

                $this->checkPathComparisons($relative, $content);
                $this->readCode($relative, $content, $file->getPathname());
            }
        }

        foreach (['once', 'csrf', 'cashier'] as $use) {
            if (isset($this->uses[$use])) {
                $this->notes[] = $this->t($use, ['files' => $this->listOf($this->uses[$use])]);
            }
        }

        if (isset($this->uses['csp']) && ! isset($this->uses['nonce'])) {
            $this->notes[] = $this->t('csp', ['files' => $this->listOf($this->uses['csp'])]);
        }
    }

    /**
     * What a file of the app uses that changed in 2.0: calls and overrides
     * to fix, and uses to note (once(), the paths left out of the CSRF check,
     * the route of Cashier's webhook, a Content Security Policy).
     */
    protected function readCode(string $relative, string $content, string $path): void
    {
        $line = fn (int $offset) => $relative.':'.(substr_count($content, "\n", 0, $offset) + 1);

        if (preg_match('/(?<![\w$>:])once\(\s*(?:fn|function|static)\b/', $content)) {
            $this->uses['once'][] = $relative;
        }

        if (preg_match('/validateCsrfTokens\(\s*except\s*:/', $content)
            || (preg_match('/VerifyCsrfToken|ValidateCsrfToken|PreventRequestForgery/', $content) && preg_match('/\$except\s*=\s*\[\s*[\'"]/', $content))) {
            $this->uses['csrf'][] = $relative;
        }

        if (preg_match('/[\'"]cashier\.webhook[\'"]/', $content)) {
            $this->uses['cashier'][] = $relative;
        }

        if (preg_match('/Content-Security-Policy|Spatie\\\\Csp\\\\/i', $content)) {
            $this->uses['csp'][] = $relative;
        }

        if (str_contains($content, 'useCspNonce(')) {
            $this->uses['nonce'][] = $relative;
        }

        if (preg_match('/->beginJob\s*\(/', $content, $call, PREG_OFFSET_CAPTURE) && ! str_contains($content, 'failJobWithoutTenant(')) {
            $this->findings[$this->t('sections.code')][] = $line($call[0][1]).' '.$this->t('code.begin_job');
        }

        $refused = false;

        foreach (self::CHANGED_METHODS as $class => $methods) {
            if (! preg_match('/\bextends\s+\\\\?(?:[\w\\\\]+\\\\)?'.$class.'\b/', $content)) {
                continue;
            }

            foreach ($methods as $method => $signature) {
                if (! preg_match('/function\s+'.$method.'\s*\(/', $content, $definition, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                $where = $line($definition[0][1]);

                if ($signature !== null) {
                    // PHP itself tells whether the override is compatible.
                    $refused = $refused === false ? $this->refusedByPhp($path) : $refused;
                    $named = fn (string $name) => $refused !== null && str_contains($refused['error'], '::'.$name.'(');

                    // Taken, or refused for another method: checked once that one is fixed.
                    if ($refused === null || (! $named($method) && array_filter(array_keys($methods), $named) !== [])) {
                        continue;
                    }

                    $where = $named($method) ? $relative.':'.$refused['line'] : $where;
                }

                $this->findings[$this->t('sections.code')][] = $where.' '.($signature === null
                    ? $this->t('code.overrides_removed', ['method' => $class.'::'.$method])
                    : $this->t('code.overrides', ['method' => $class.'::'.$method, 'signature' => $signature]));
            }
        }
    }

    /**
     * What PHP says declaring the classes of a file of the app, in a process
     * of its own: an override incompatible with the method of the package is
     * a fatal error. Null when PHP takes them; when PHP cannot declare them
     * for another reason, an error naming no method.
     *
     * @return array{error: string, line: int}|null
     */
    protected function refusedByPhp(string $path): ?array
    {
        $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';

        try {
            $process = new Process([
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0',
                '-r', 'require $argv[1]; require $argv[2]; echo "declared";', '--', $autoload, $path,
            ]);
            $process->run();
        } catch (Throwable) {
            return ['error' => '', 'line' => 0];
        }

        if ($process->isSuccessful() && str_ends_with($process->getOutput(), 'declared')) {
            return null;
        }

        preg_match('/Fatal error: (.*) in .* on line (\d+)/', $process->getErrorOutput().$process->getOutput(), $error);

        return ['error' => $error[1] ?? '', 'line' => (int) ($error[2] ?? 0)];
    }

    /**
     * Tests without the InteractsWithTenants trait now see the app without
     * tenant routes, as before the package was installed.
     */
    protected function checkTests(): void
    {
        $folder = base_path('tests');

        if (! config('easy-multitenancy.testing.tenants_only_with_trait', true) || ! is_dir($folder)) {
            return;
        }

        foreach (['TestCase.php', 'Pest.php'] as $base) {
            if (str_contains((string) @file_get_contents($folder.'/'.$base), 'InteractsWithTenants')) {
                return;
            }
        }

        $files = [];

        foreach (File::allFiles($folder) as $file) {
            $content = $file->getExtension() === 'php' ? $file->getContents() : '';

            if (str_contains($content, 'Tenant::') && ! str_contains($content, 'InteractsWithTenants')) {
                $files[] = FilePath::relativeTo($file->getPathname(), base_path());
            }
        }

        if ($files !== []) {
            $this->notes[] = $this->t('tests', ['files' => $this->listOf($files)]);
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
        $request = '(?:\brequest\(\)\s*->|\$request\s*->|\bRequest::)\s*';
        $path = $request.'path\(\s*\)';
        $string = '[\'"]([^\'"]*)[\'"]';
        $comparisons = [];

        // $request->is('api/*', ...), the patterns as they are.
        preg_match_all('/'.$request.'is\(((?:[^()]|\((?1)\))*)\)/', $content, $calls, PREG_OFFSET_CAPTURE);

        foreach ($calls[1] as [$arguments, $offset]) {
            preg_match_all('/'.$string.'/', $arguments, $patterns);
            $comparisons[] = [$offset, $patterns[1]];
        }

        // str_starts_with($request->path(), 'api/'), Str::startsWith() (with
        // one prefix or several): the paths starting with the prefix.
        preg_match_all('/(?:\bstr_starts_with|\bStr::startsWith)\(\s*'.$path.'\s*,\s*(\[[^\]]*\]|'.$string.')/', $content, $calls, PREG_OFFSET_CAPTURE);

        foreach ($calls[1] as [$arguments, $offset]) {
            preg_match_all('/'.$string.'/', $arguments, $prefixes);
            $comparisons[] = [$offset, array_map(fn ($prefix) => ltrim($prefix, '/').'*', array_filter($prefixes[1], fn ($prefix) => trim($prefix, '/') !== ''))];
        }

        // $request->path() === 'api/users' (either side), Str::is('api/*', $request->path()).
        preg_match_all('/'.$path.'\s*={2,3}\s*'.$string.'|'.$string.'\s*={2,3}\s*'.$path.'|\bStr::is\(\s*'.$string.'\s*,\s*'.$path.'/', $content, $calls, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        foreach ($calls[0] as $index => [, $offset]) {
            $pattern = $calls[1][$index][0] ?? $calls[2][$index][0] ?? $calls[3][$index][0];
            $comparisons[] = [$offset, $pattern === null ? [] : [$pattern]];
        }

        $json = $this->shouldRenderJsonWhenCalls($content);
        $seen = [];

        usort($comparisons, fn ($a, $b) => $a[0] <=> $b[0]);

        foreach ($comparisons as [$offset, $patterns]) {
            // Asked with the path without the tenant too (see TenantJsonErrors).
            if (array_filter($json, fn ($call) => $offset >= $call[0] && $offset < $call[1]) !== []) {
                continue;
            }

            if ($patterns === [] || array_filter($patterns, fn ($pattern) => str_starts_with($pattern, '*')) !== []) {
                continue;
            }

            $line = $relative.':'.(substr_count($content, "\n", 0, $offset) + 1);
            $routes = $this->routesOfPatterns($patterns);

            if (isset($seen[$line])) {
                continue;
            }

            $seen[$line] = true;

            if ($routes['tenant']) {
                $this->findings[$this->t('sections.code')][] = $line.' '.$this->t('code.path_comparison');
            } elseif (! $routes['central']) {
                $this->notes[] = $this->t('path_comparison_note', ['line' => $line]);
            }
        }
    }

    /**
     * Where the arguments of the calls to shouldRenderJsonWhen() start and end.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    protected function shouldRenderJsonWhenCalls(string $content): array
    {
        preg_match_all('/shouldRenderJsonWhen(\((?:[^()]|(?1))*\))/', $content, $calls, PREG_OFFSET_CAPTURE);

        return array_map(fn ($call) => [$call[1], $call[1] + strlen($call[0])], $calls[1]);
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
            $uri = TenantParameter::uriWithout($route) ?? trim($route->uri(), '/');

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
                $this->findings[$this->t('sections.invalid_names')][] = "{$name} ({$file})";
            } elseif (Tenant::isReserved($name)) {
                $this->findings[$this->t('sections.reserved_names')][] = $this->t('reserved_name', ['name' => $name, 'file' => $file]);
            }
        }
    }

    /**
     * Views published before 1.0 have fixed (Italian) texts instead of the
     * translations the package views use now. A tenant picker published
     * before 2.0 drops the page it was asked to continue to ("to").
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
                $view = FilePath::relativeTo($file->getPathname(), base_path());
                $default = FilePath::relativeTo($original, base_path());

                if (str_contains($source, 'easy-multitenancy::') && ! str_contains($published, 'easy-multitenancy::')) {
                    $this->findings[$this->t('sections.views')][] = $this->t('view_texts', ['view' => $view, 'default' => $default]);
                }

                if (str_contains($source, 'name="to"') && ! str_contains($published, 'name="to"')) {
                    $this->findings[$this->t('sections.views')][] = $this->t('view_to', ['view' => $view, 'default' => $default]);
                }
            }
        }
    }

    /**
     * In 1.x the default config excluded the route named "home" from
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

        $this->findings[$this->t('sections.previous_config')][] = $this->t('home_excluded', ['uri' => trim($route->uri(), '/')]);
    }

    /**
     * In 1.x the default config kept the route named "home" central. With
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

        $this->notes[] = $this->t('home_tenant', ['uri' => $route->uri()]);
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
            $this->flagTenantChannels($this->t('tenant_channels_false'), $this->t('tenant_channels_config'));
        }

        if (! file_exists(base_path('routes/channels.php'))) {
            return;
        }

        $this->notes[] = $this->t('channels', ['example' => TenantBroadcaster::channelOf('acme', 'private-orders.1')]);
    }

    protected function flagTenantChannels(string $how, string $where): void
    {
        $this->findings[$this->t('sections.config_gone')][] = $this->t('tenant_channels', ['how' => $how, 'where' => $where]);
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

        $list = implode(', ', $packages);

        if ($renamed) {
            $this->notes[] = $this->t('echo_script', ['packages' => $list, 'driver' => $connection['driver']]);

            return;
        }

        if ($this->frontendNamesTenantChannels()) {
            $this->notes[] = $this->t('echo_frontend', ['packages' => $list]);

            return;
        }

        // Nothing reaches Echo while the app broadcasts with the log or null
        // driver (Koel unless Pusher is set up), or has no connection (no
        // config/broadcasting.php, nor BROADCAST_CONNECTION): nothing breaks.
        if (! is_array($connection) || in_array($connection['driver'] ?? null, ['log', 'null'], true)) {
            $this->notes[] = $this->t('echo_silent', [
                'packages' => $list,
                'connection' => is_array($connection) ? $this->t('echo_connection', ['driver' => $connection['driver']]) : $this->t('echo_no_connection'),
            ]);

            return;
        }

        $this->findings[$this->t('sections.echo')][] = $this->t('echo', ['packages' => $list, 'example' => TenantBroadcaster::channelOf('acme', 'orders.1')]);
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
     * In 1.x the default config excluded "api/*" from tenant prefixing:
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
            $rest = TenantParameter::uriWithout($route);

            if ($rest !== null) {
                if ($rest === 'api' || str_starts_with($rest, 'api/')) {
                    $tenant[] = '/'.$uri;
                }
            } elseif ($route->getAction('central') !== true && ($uri === 'api' || str_starts_with($uri, 'api/'))) {
                $central[] = '/'.$uri;
            }
        }

        if ($tenant !== []) {
            $this->notes[] = $this->t('api_tenant', ['routes' => $this->listOf($tenant)]);
        }

        $patterns = (array) config('easy-multitenancy.routes.excluded_patterns', []);

        if ($central !== [] && array_intersect(['api/*', 'api*'], $patterns) !== []) {
            $this->notes[] = $this->t('api_central', ['routes' => $this->listOf($central)]);
        }
    }

    /**
     * The default config keeps the well-known URLs central since 2.0. A
     * config published before serves them in each tenant, where clients never
     * look for them. (The dashboard of Laravel Pulse stays central with any
     * config: its path is always left out of tenants.)
     */
    protected function checkWellKnownRoutes(): void
    {
        $wellKnown = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (($rest = TenantParameter::uriWithout($route)) !== null && str_starts_with($rest, '.well-known/')) {
                $wellKnown[] = '/'.ltrim($route->uri(), '/');
            }
        }

        if ($wellKnown !== []) {
            $this->findings[$this->t('sections.default_config')][] = $this->t('well_known', ['routes' => $this->listOf($wellKnown)]);
        }
    }

    /**
     * In 1.x schedule:run ran every task once, on the central database.
     * The package cannot tell whether a task of the app works on the data of
     * a tenant or on central data (renewals, invoices), or enters the tenants
     * itself, as tasks written for 1.x did: run once in every tenant,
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
        $locked = [];
        $scheduledByTheApp = $this->commandsScheduledInCode();

        foreach (app(Schedule::class)->events() as $event) {
            if (! $placement->runsInEveryTenant($event)) {
                continue;
            }

            $summary = (string) ($event->description ?? $event->command ?? $event->getSummaryForDisplay());
            $summary = str_starts_with($summary, $prefix) ? substr($summary, strlen($prefix)) : $summary;

            // The name of the lock comes from the command, now tenant:run.
            if (! $event instanceof CallbackEvent && ($event->withoutOverlapping || $event->onOneServer)) {
                $locked[] = $summary;
            }

            if (TenantSchedule::markOf($event) !== null) {
                continue;
            }

            // A command of a library (model:prune) the app schedules itself
            // is a task of the app.
            $line = is_string($event->command) && str_starts_with($event->command, $prefix) ? substr($event->command, strlen($prefix)) : '';

            if ($placement->isOfLibrary($event) && ! $this->isScheduledByTheApp($line, $scheduledByTheApp)) {
                $libraries[] = $summary;
            } else {
                $tasks[] = $placement->entersTenants($event) ? $this->t('enters_tenants', ['task' => $summary]) : $summary;
            }
        }

        foreach ($this->countedTasks($tasks) as $task) {
            $this->findings[$this->t('sections.schedule')][] = $task;
        }

        if ($libraries !== []) {
            $this->notes[] = $this->t('schedule_libraries', ['tasks' => $this->listOf($this->countedTasks($libraries))]);
        }

        // The locks of a previous release.
        if ($locked !== [] && ! $this->firstInstall) {
            $this->notes[] = $this->t('schedule_locks', ['tasks' => $this->listOf(array_values(array_unique($locked)))]);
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
     * In 1.x the configuration a listener of TenantIdentified or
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
            $this->flagTenantChannels($this->t('tenant_channels_listener'), $this->t('tenant_channels_listeners'));
        }

        $keys = array_diff($keys, $removed);

        if ($keys !== []) {
            $this->notes[] = $this->t('config_listeners', ['keys' => $this->listOf(array_values(array_unique($keys)))]);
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
            fn (string $task, int $count) => $count > 1 ? $this->t('tasks', ['task' => $task, 'count' => $count]) : $task,
            array_keys($counts),
            $counts,
        );
    }

    /**
     * In 1.x every tenant wrote to the same search indexes of Laravel
     * Scout; they now have the tenant in their name.
     */
    protected function checkSearchIndexes(): void
    {
        // Indexes of tenants that do not exist yet.
        if ($this->firstInstall || ! is_array(config('scout')) || in_array(config('scout.driver'), [null, 'null', 'database', 'collection'], true)) {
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

        $this->notes[] = $this->t('scout', ['commands' => $import]);
    }

    /**
     * In 1.x only the disks listed in storage.disks had a folder for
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
        $public = [];

        foreach ((array) config('filesystems.disks') as $name => $disk) {
            if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local') {
                continue;
            }

            if (Tenant::linkedByTheApp($disk)) {
                $public[] = $name;
            } elseif (in_array($name, $listed, true)) {
                continue;
            } elseif (in_array($name, $scoped, true)) {
                $added[] = $name;
            } else {
                $shared[] = $name;
            }
        }

        if ($added !== []) {
            $this->notes[] = $this->t('disks_added', ['disks' => implode(', ', $added)]);
        }

        if ($shared !== [] && ! config('easy-multitenancy.storage.other_local_disks', true)) {
            $this->notes[] = $this->t('disks_shared_config', ['disks' => implode(', ', $shared)]);
        } elseif ($shared !== []) {
            $this->notes[] = $this->t('disks_shared', ['disks' => implode(', ', $shared)]);
        }

        if ($public !== []) {
            $this->notes[] = $this->t('disks_public', ['disks' => implode(', ', $public)]);
        }
    }

    /**
     * Until 2.0.1, without a central connection, database sessions went to
     * the tenant database even with session.use_tenant_db off. They are now
     * kept in the app's database: the users of the tenants sign in again.
     */
    protected function checkSessions(): void
    {
        if ($this->firstInstall || config('session.driver') !== 'database' || config('easy-multitenancy.session.use_tenant_db', false)
            || config('database.connections.'.Tenant::centralConnection()) !== null || ! empty(config('session.connection'))) {
            return;
        }

        $this->notes[] = $this->t('sessions_central', ['connection' => config('database.default')]);
    }

    /**
     * SQL written by hand in the app's migrations that only MySQL or
     * PostgreSQL run: every tenant database is SQLite. Only what SQLite
     * never accepts is looked for, outside migrations that check the driver
     * (DB::getDriverName()); the schema builder writes SQL for SQLite, and
     * other differences (a NOT NULL column added without a default) only
     * show when the migrations run: tenant:create then tells why it failed.
     */
    protected function checkMigrations(): void
    {
        $folder = database_path('migrations');

        if (! is_dir($folder)) {
            return;
        }

        $sql = '/\b(?:ENGINE\s*=|FULLTEXT\b|AUTO_INCREMENT\s*=|FOREIGN_KEY_CHECKS\b|CHARACTER\s+SET\b|ON\s+UPDATE\s+CURRENT_TIMESTAMP\b|ALTER\s+TABLE\s+\S+\s+(?:MODIFY|CHANGE)\b|ALTER\s+COLUMN\b|DROP\s+FOREIGN\s+KEY\b|CREATE\s+EXTENSION\b|USING\s+(?:GIN|GIST)\b)|::\s*(?:jsonb|regclass)\b/i';
        $lines = [];

        foreach (File::allFiles($folder) as $file) {
            $content = $file->getExtension() === 'php' ? $this->migrationUp($file->getContents()) : '';

            if (preg_match('/getDriverName\s*\(|[\'"](?:mysql|mariadb|pgsql|sqlite)[\'"]/', $content)) {
                continue;
            }

            preg_match_all('/(?:DB::|->)(?:statement|unprepared)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $content, $calls, PREG_OFFSET_CAPTURE);

            foreach ($calls[2] as [$statement, $offset]) {
                if (preg_match($sql, $statement)) {
                    $lines[] = FilePath::relativeTo($file->getPathname(), base_path()).':'.(substr_count($content, "\n", 0, $offset) + 1);
                }
            }
        }

        if ($lines !== []) {
            $this->notes[] = $this->t('migrations_sql', ['lines' => $this->listOf($lines)]);
        }
    }

    /**
     * The code of a migration that runs when migrating, and fails it: without
     * its comments, its down() method and what it tries (try { ... }),
     * blanked with their lines kept.
     */
    protected function migrationUp(string $code): string
    {
        $kept = '';
        $depth = null;
        $function = false;
        // Entering a block to leave out.
        $down = false;

        foreach (token_get_all($code) as $token) {
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;

            if ($depth === null && ! in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $down = $down || ($function && $id === T_STRING && strtolower($text) === 'down') || $id === T_TRY;
                $function = $id === T_FUNCTION;

                if ($down && $text === '{') {
                    $depth = 0;
                }
            }

            if ($depth !== null) {
                $depth += match (true) {
                    $text === '{', $id === T_DOLLAR_OPEN_CURLY_BRACES => 1,
                    $text === '}' => -1,
                    default => 0,
                };
            }

            $blank = $depth !== null || in_array($id, [T_COMMENT, T_DOC_COMMENT], true);
            $kept .= $blank ? str_repeat("\n", substr_count($text, "\n")) : $text;

            if ($depth === 0) {
                $depth = null;
                $down = false;
            }
        }

        return $kept;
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
            $this->notes[] = (string) trans_choice('easy-multitenancy::upgrade-check.jobs_waiting', $count, ['count' => $count, 'queue' => $name]);
        }
    }

    /**
     * @param  array<int, string>  $items
     */
    protected function listOf(array $items): string
    {
        $list = implode(', ', array_slice($items, 0, 5));

        return count($items) > 5 ? $this->t('more', ['list' => $list, 'count' => count($items) - 5]) : $list;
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

        $this->findings[$this->t('sections.storage')][] = $this->t('storage_move', ['old' => $old, 'new' => $new, 'folder' => $folder]);
    }

    /**
     * A message of the check, in the language of the app.
     *
     * @param  array<string, mixed>  $replace
     */
    protected function t(string $key, array $replace = []): string
    {
        // Worded for a first install, when the message speaks of 1.x.
        if ($this->firstInstall && Lang::has('easy-multitenancy::upgrade-check.first.'.$key)) {
            $key = 'first.'.$key;
        }

        return (string) __('easy-multitenancy::upgrade-check.'.$key, $replace);
    }
}
