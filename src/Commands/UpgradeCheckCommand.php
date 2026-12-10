<?php

namespace Bit16\EasyMultitenancy\Commands;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Routing\TenantParameter;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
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
        {--path=* : Directories to scan for code (default: app, routes, resources/views)}';

    protected $description = 'Find code and data that need changes for easy-multitenancy v1';

    /** @var array<string, array<int, string>> */
    protected array $findings = [];

    /** @var array<int, string> */
    protected array $notes = [];

    public function handle(): int
    {
        $this->checkRouteActions();
        $this->checkSourceCode();
        $this->checkTenantNames();
        $this->checkStorageLocation();
        $this->checkPublishedViews();
        $this->checkCentralAppRoot();
        $this->checkTenantAppRoot();
        $this->checkBroadcastChannels();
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

            if ($declaresTenant || count($scalar) > count($names) - 1) {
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
            "/getDefaultParameters\\(\\s*\\)\\s*\\[\\s*['\"]{$parameter}['\"]\\s*\\]/" => 'reads the tenant from the URL defaults, which no longer hold it: use Tenant::current()',
            "/disk\\(\\s*['\"]tenant['\"]\\s*\\)/" => 'uses the removed "tenant" disk: use the disks listed in storage.disks, they are tenant-scoped',
            '/\b(shouldRestoreTenant|restoreTenant|cleanupTenant)\s*\(/' => 'calls a removed QueueTenantInjector method: use beginJob() / endJob()',
        ];

        foreach ($this->scanPaths() as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                foreach (file($file->getPathname()) ?: [] as $index => $line) {
                    foreach ($patterns as $pattern => $message) {
                        if (preg_match($pattern, $line)) {
                            $this->findings['Code to update'][] = $this->relativePath($file->getPathname()).':'.($index + 1).' '.$message;
                        }
                    }
                }
            }
        }
    }

    /**
     * @return array<int, string>
     */
    protected function scanPaths(): array
    {
        $paths = $this->option('path') ?: [base_path('app'), base_path('routes'), resource_path('views')];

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
        if (! file_exists(base_path('routes/channels.php')) || ! config('easy-multitenancy.broadcasting.tenant_channels', true)) {
            return;
        }

        $this->notes[] = 'Events broadcast in a tenant now go to the channels of that tenant ("private-orders.1" becomes "'.TenantBroadcaster::channelOf('acme', 'private-orders.1').'"), authorized at /{tenant}/broadcasting/auth only. Clients other than the pages of the app (mobile apps, other services) subscribe to the name given by Tenant::channel(\'orders.1\'), with the authorization endpoint of the tenant.';
    }

    /**
     * Echo subscribes to the names of the app without tenants. On tenant
     * pages, a script of the package gives them the tenant on the socket of
     * a Pusher or Reverb connection; otherwise private channels are refused
     * and public ones receive nothing, silently.
     */
    protected function checkEcho(): void
    {
        if (! config('easy-multitenancy.broadcasting.tenant_channels', true) || ($packages = $this->echoPackages()) === []) {
            return;
        }

        $connection = config('broadcasting.connections.'.config('broadcasting.default'));
        $renamed = config('easy-multitenancy.broadcasting.echo_script', true)
            && is_array($connection)
            && in_array($connection['driver'] ?? null, ['pusher', 'reverb'], true)
            && is_string($connection['key'] ?? null) && $connection['key'] !== '';

        if ($renamed) {
            $this->notes[] = 'Echo keeps the channel names of the app on tenant pages ('.implode(', ', $packages).' in package.json): a script the package adds to them gives the tenant to the channels of the '.$connection['driver'].' connection and sends their authorizations to /{tenant}/broadcasting/auth. With a Content-Security-Policy the script needs Vite::useCspNonce(). An authEndpoint or authorizer on another path (such as /api/broadcasting/auth), central channels listened to from tenant pages and Pusher\'s transports other than WebSocket (xhr_streaming, xhr_polling) need the names of Tenant::channel().';

            return;
        }

        if ($this->frontendNamesTenantChannels()) {
            $this->notes[] = 'Echo is used ('.implode(', ', $packages).' in package.json) and the frontend names the channels of the tenant itself: check that every channel it listens to in a tenant has the tenant, as Tenant::channel() gives it, and that it is authorized at /{tenant}/broadcasting/auth.';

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

                if (str_contains($content, 'Tenant::channel(') || str_contains($content, WayfinderIntegration::META)) {
                    return true;
                }
            }
        }

        return false;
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
