<?php

namespace Bit16\EasyMultitenancy\Scheduling;

use Bit16\EasyMultitenancy\Console\CommandLine;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Support\ProcessUtils;
use Illuminate\Support\Str;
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
            // Scheduled jobs are named after their class.
            $job = $event->description;

            return ! (is_string($job) && class_exists($job) && $this->isGlobalJob($job));
        }

        $artisan = $this->artisanCommand($event);

        // A shell command, not an Artisan one, cannot enter a tenant.
        if ($artisan === null) {
            return false;
        }

        $patterns = array_values(array_filter((array) config('easy-multitenancy.schedule.central_commands', []), 'is_string'));

        return ! Str::is($patterns, CommandLine::split($artisan)[0] ?? '');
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

        $inTenants = function (Container $container) use ($callback, $parameters) {
            $result = null;
            $errors = [];

            foreach (Tenant::all() as $tenant) {
                Tenant::identify($tenant);

                try {
                    // As CallbackEvent calls it.
                    $response = is_object($callback)
                        ? $container->call([$callback, '__invoke'], $parameters) // @phpstan-ignore argument.type
                        : $container->call($callback, $parameters);

                    if ($response === false) {
                        $result = false;
                    }
                } catch (Throwable $e) {
                    $errors[] = $e;
                } finally {
                    Tenant::forget();
                }
            }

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

    protected function isGlobalJob(string $job): bool
    {
        $interface = config('easy-multitenancy.queue.exclusion_interface');

        if (is_string($interface) && is_subclass_of($job, $interface)) {
            return true;
        }

        if (in_array($job, (array) config('easy-multitenancy.queue.excluded_jobs', []), true)) {
            return true;
        }

        return Str::is(array_filter((array) config('easy-multitenancy.queue.excluded_patterns', []), 'is_string'), $job);
    }
}
