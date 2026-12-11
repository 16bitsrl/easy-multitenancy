<?php

namespace Bit16\EasyMultitenancy\Scheduling;

use Bit16\EasyMultitenancy\Console\CommandLine;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Closure;
use Composer\Autoload\ClassLoader;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ProcessUtils;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use Throwable;
use WeakMap;

/**
 * Runs the scheduled tasks in every tenant. In the app before the package
 * they worked on its database, which is now the database of each tenant:
 * tasks registered by the app or by its libraries (Cachet's notifications,
 * model:prune, sanctum:prune-expired) would otherwise run on the central
 * database only. Artisan commands run through tenant:run, in one process for
 * all the tenants; callbacks and jobs run in each tenant in turn.
 *
 * Tasks of the infrastructure (queue:*, horizon:*, backup:*...: see
 * schedule.central_commands), shell commands, global jobs and tasks marked
 * with ->inCentral() run once, outside tenants. ->everyTenant() runs a task
 * listed as central in every tenant.
 */
class TenantSchedule
{
    public const CENTRAL = 'central';

    public const TENANTS = 'tenants';

    /**
     * Where each event was marked to run, and the events already set up.
     *
     * @var WeakMap<Event, string>|null
     */
    protected static ?WeakMap $marks = null;

    /** @var WeakMap<Event, bool>|null */
    protected static ?WeakMap $prepared = null;

    public static function registerMacros(): void
    {
        Event::macro('inCentral', function () {
            /** @var Event $this */
            TenantSchedule::mark($this, TenantSchedule::CENTRAL);

            return $this;
        });

        Event::macro('everyTenant', function () {
            /** @var Event $this */
            TenantSchedule::mark($this, TenantSchedule::TENANTS);

            return $this;
        });
    }

    public static function mark(Event $event, string $where): void
    {
        $marks = static::$marks ??= new WeakMap();
        $marks[$event] = $where;
    }

    /**
     * Where the event was marked to run (CENTRAL, TENANTS), if it was.
     */
    public static function markOf(Event $event): ?string
    {
        return static::$marks[$event] ?? null;
    }

    /**
     * Set up every event of the schedule to run in the tenants, once.
     */
    public function prepare(Schedule $schedule): void
    {
        $prepared = static::$prepared ??= new WeakMap();

        foreach ($schedule->events() as $event) {
            if (isset($prepared[$event])) {
                continue;
            }

            $prepared[$event] = true;

            if ($event instanceof CallbackEvent) {
                $this->prepareCallback($event);
            } else {
                $this->prepareCommand($event);
            }
        }
    }

    protected function prepareCommand(Event $event): void
    {
        if (! $this->runsInEveryTenant($event)) {
            return;
        }

        $artisan = (string) $this->artisanCommand($event);

        $event->command = Application::formatCommandString('tenant:run '.ProcessUtils::escapeArgument($artisan));
    }

    /**
     * Whether schedule:run runs the event in every tenant.
     */
    public function runsInEveryTenant(Event $event): bool
    {
        $mark = static::$marks[$event] ?? null;

        if ($mark !== null) {
            return $mark === self::TENANTS;
        }

        if ($event instanceof CallbackEvent) {
            // Scheduled jobs are named after their class, unless named
            // otherwise (->name(), ->description()).
            $job = $this->scheduledJob($event) ?? $event->description;

            return ! ((is_object($job) || (is_string($job) && class_exists($job))) && $this->isGlobalJob($job));
        }

        $artisan = $this->artisanCommand($event);

        // A shell command, not an Artisan one, cannot enter a tenant.
        if ($artisan === null) {
            return false;
        }

        $name = CommandLine::split($artisan)[0] ?? '';

        // Sessions are shared by the tenants (central database, files),
        // unless kept in the tenant databases.
        if ($name === 'session:garbage-collect') {
            return (bool) config('easy-multitenancy.session.use_tenant_db', false);
        }

        $patterns = array_values(array_filter((array) config('easy-multitenancy.schedule.central_commands', []), 'is_string'));

        return ! Str::is($patterns, $name);
    }

    /**
     * The job of an event of Schedule::job(): an instance or a class name.
     */
    protected function scheduledJob(CallbackEvent $event): object|string|null
    {
        $function = $this->callbackFunction($event);

        if ($function instanceof ReflectionFunction && $function->getClosureScopeClass()?->getName() === Schedule::class) {
            $job = $function->getStaticVariables()['job'] ?? null;

            return is_object($job) || is_string($job) ? $job : null;
        }

        return null;
    }

    /**
     * The function an event calls, as the app scheduled it.
     */
    protected function callbackFunction(CallbackEvent $event): ?ReflectionFunctionAbstract
    {
        $callback = (fn () => $this->callback)->call($event);

        try {
            // Run in the tenants: the callback of the app is inside.
            while ($callback instanceof Closure) {
                $function = new ReflectionFunction($callback);

                if ($function->getClosureScopeClass()?->getName() !== self::class) {
                    break;
                }

                $callback = $function->getStaticVariables()['callback'] ?? null;
            }

            return match (true) {
                $callback instanceof Closure => new ReflectionFunction($callback),
                is_object($callback) && method_exists($callback, '__invoke') => new ReflectionMethod($callback, '__invoke'),
                is_string($callback) && str_contains($callback, '@') => new ReflectionMethod(...explode('@', $callback, 2)),
                is_string($callback) && method_exists($callback, '__invoke') => new ReflectionMethod($callback, '__invoke'),
                is_array($callback) && count($callback) === 2 && (is_object($callback[0]) || is_string($callback[0])) && is_string($callback[1]) => new ReflectionMethod($callback[0], $callback[1]),
                default => null,
            };
        } catch (\ReflectionException) {
            return null;
        }
    }

    /**
     * The file defining what an event runs (its callback, its job, its
     * Artisan command), to tell the tasks of the app from those of its
     * libraries. Null when unknown (a command not registered).
     */
    public function definedIn(Event $event): ?string
    {
        try {
            if ($event instanceof CallbackEvent) {
                $job = $this->scheduledJob($event);

                $file = $job !== null && (is_object($job) || class_exists($job))
                    ? (new ReflectionClass($job))->getFileName()
                    : $this->callbackFunction($event)?->getFileName();

                return is_string($file) ? $file : null;
            }

            $name = CommandLine::split((string) $this->artisanCommand($event))[0] ?? '';
            $command = Artisan::all()[$name] ?? null;

            if ($command instanceof \Illuminate\Foundation\Console\ClosureCommand) {
                $file = (new ReflectionFunction((fn () => $this->callback)->call($command)))->getFileName();
            } else {
                $file = $command === null ? false : (new ReflectionClass($command))->getFileName();
            }

            return is_string($file) ? $file : null;
        } catch (\ReflectionException) {
            return null;
        }
    }

    /**
     * Whether an event's task is one of a library, installed with Composer.
     */
    public function isOfLibrary(Event $event): bool
    {
        $file = $this->definedIn($event);
        $vendor = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2);

        return $file !== null && str_starts_with($file, $vendor.DIRECTORY_SEPARATOR);
    }

    /**
     * Whether the callback of an event enters the tenants itself, as tasks
     * written before v1.2 did to run in every tenant.
     */
    public function entersTenants(Event $event): bool
    {
        if (! $event instanceof CallbackEvent || ! ($function = $this->callbackFunction($event))) {
            return false;
        }

        $file = $function->getFileName();

        if (! is_string($file) || ! is_file($file) || ($start = $function->getStartLine()) === false || ($end = $function->getEndLine()) === false) {
            return false;
        }

        $source = implode('', array_slice(file($file) ?: [], $start - 1, $end - $start + 1));

        return preg_match('/\bTenant::(all|identify|forget)\s*\(/', $source) === 1;
    }

    /**
     * The Artisan command line of an event ("cachet:publish-scheduled
     * --force"), or null for a shell command.
     */
    protected function artisanCommand(Event $event): ?string
    {
        $prefix = Application::formatCommandString('');

        return is_string($event->command) && str_starts_with($event->command, $prefix)
            ? substr($event->command, strlen($prefix))
            : null;
    }

    protected function prepareCallback(CallbackEvent $event): void
    {
        if (! $this->runsInEveryTenant($event)) {
            return;
        }

        [$callback, $parameters] = (fn () => [$this->callback, $this->parameters])->call($event);

        $inTenants = function (Container $container) use ($callback, $parameters, $event) {
            $result = null;
            $errors = [];

            // Called from a tenant (schedule:run in a page of a tenant): it
            // is left for a while, and given back as it was.
            $giveBack = Tenant::leaveForAWhile();

            foreach (Tenant::all() as $tenant) {
                $successful = false;
                $entered = [];

                Tenant::beginScope();

                try {
                    Tenant::identify($tenant);
                    Tenant::watchEntries();

                    // As CallbackEvent calls it.
                    $response = is_object($callback)
                        ? $container->call([$callback, '__invoke'], $parameters) // @phpstan-ignore argument.type
                        : $container->call($callback, $parameters);

                    $successful = true;

                    if ($response === false) {
                        $result = false;
                    }
                } catch (Throwable $e) {
                    $errors[] = $e;
                } finally {
                    $entered = array_diff(Tenant::enteredTenants(), [$tenant]);

                    Tenant::endScope($successful);
                    Tenant::forget();
                }

                // Entered the other tenants itself: a task looping over the
                // tenants, written before v1.2. Marked to run in every tenant,
                // it is run in every tenant all the same.
                if ($entered !== [] && static::markOf($event) !== self::TENANTS) {
                    Log::warning('A scheduled task entered the tenants itself: it was run once, instead of once in every tenant. Mark it with ->inCentral() to run it outside tenants.', [
                        'task' => $event->description ?? $event->getSummaryForDisplay(),
                    ]);

                    break;
                }
            }

            $giveBack();

            // The others are reported here, the first by the scheduler.
            foreach (array_slice($errors, 1) as $error) {
                report($error);
            }

            if ($errors !== []) {
                throw $errors[0];
            }

            return $result;
        };

        (function () use ($inTenants) {
            $this->callback = $inTenants;
            $this->parameters = [];
        })->call($event);
    }

    /**
     * Whether a job is kept out of tenants, as QueueTenantInjector decides.
     */
    protected function isGlobalJob(object|string $job): bool
    {
        $class = is_object($job) ? $job::class : $job;
        $interface = config('easy-multitenancy.queue.exclusion_interface');

        if (is_string($interface) && is_a($job, $interface, true)) {
            return true;
        }

        if (in_array($class, (array) config('easy-multitenancy.queue.excluded_jobs', []), true)) {
            return true;
        }

        $tenantAware = match (true) {
            is_object($job) => property_exists($job, 'tenantAware') ? $job->tenantAware : null,
            class_exists($job) => (new ReflectionClass($job))->getDefaultProperties()['tenantAware'] ?? null,
            default => null,
        };

        if ($tenantAware === false) {
            return true;
        }

        return Str::is(array_filter((array) config('easy-multitenancy.queue.excluded_patterns', []), 'is_string'), $class);
    }
}
