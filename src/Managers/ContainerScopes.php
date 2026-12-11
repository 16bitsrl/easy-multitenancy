<?php

namespace Bit16\EasyMultitenancy\Managers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Facade;

/**
 * The instances of the container a process serving many tenants in turn
 * (tenant:run, the scheduler, queue workers) must not carry from one tenant
 * to the next, as Octane does between requests: the scoped instances, and
 * those of the app's own singletons resolved in a tenant (settings read from
 * its database, a client of a library built with its key).
 *
 * @internal
 */
class ContainerScopes
{
    /**
     * The scopes begun: the instances the container had, and the scoped
     * instances set aside.
     *
     * @var array<int, array{instances: array<string, true>, scoped: array<string, mixed>}>
     */
    protected array $scopes = [];

    /**
     * Begin the work done in one tenant (tenant:run, scheduled callbacks), as
     * Octane begins a request: the scoped instances of the caller (a request
     * calling schedule:run, their defer() callbacks) are set aside for end()
     * to put back.
     */
    public function begin(): void
    {
        $app = app();
        $instances = (fn () => $this->instances)->call($app);

        $app->forgetScopedInstances();

        $kept = (fn () => $this->instances)->call($app);

        $this->scopes[] = [
            'instances' => array_fill_keys(array_map('strval', array_keys($kept)), true),
            'scoped' => array_diff_key($instances, $kept),
        ];

        Facade::clearResolvedInstances();
    }

    /**
     * End the work begun with begin(), as a queue worker ends a job and Octane
     * a request: run what it deferred with defer(), then drop the scoped
     * instances it resolved and the instances of the app's own singletons it
     * resolved first, and put back the scoped instances of the caller.
     */
    public function end(bool $successful = true): void
    {
        $app = app();

        if ((fn () => $this->instances[DeferredCallbackCollection::class] ?? null)->call($app) instanceof DeferredCallbackCollection) {
            $app->make(DeferredCallbackCollection::class)->invokeWhen(fn ($callback) => $successful || $callback->always);
        }

        $app->forgetScopedInstances();

        $scope = array_pop($this->scopes);

        if ($scope !== null) {
            $this->forgetInstancesOfTheApp($scope['instances']);

            (function () use ($scope) {
                $this->instances = array_merge($this->instances, $scope['scoped']);
            })->call($app);
        }

        Facade::clearResolvedInstances();
    }

    /**
     * The abstracts the container holds an instance of, for
     * forgetInstancesOfTheApp().
     *
     * @return array<string, true>
     */
    public function instances(): array
    {
        return array_fill_keys(array_map('strval', array_keys((fn () => $this->instances)->call(app()))), true);
    }

    /**
     * Drop the instances of the app's own singletons resolved since
     * instances() gave $kept: built in a tenant, they would serve the next
     * tenant of the process. So are the event listeners they registered on
     * themselves: built again in the next tenant, they register theirs.
     *
     * @param  array<string, true>  $kept
     */
    public function forgetInstancesOfTheApp(array $kept): void
    {
        $app = app();
        $dropped = [];

        foreach ((fn () => $this->instances)->call($app) as $abstract => $instance) {
            if (! isset($kept[$abstract]) && $this->isOfTheApp((string) $abstract, $instance)) {
                $app->forgetInstance((string) $abstract);
                Facade::clearResolvedInstance((string) $abstract);
                $dropped[] = $instance;
            }
        }

        if ($dropped !== [] && ($events = $app->bound('events') ? $app->make('events') : null) instanceof Dispatcher) {
            $this->forgetListenersOf($events, $dropped);
        }
    }

    /**
     * Forget the listeners of the events whose object is one of the instances
     * dropped: closures bound to it, or [instance, method].
     *
     * @param  array<int, object>  $dropped
     */
    protected function forgetListenersOf(Dispatcher $events, array $dropped): void
    {
        $ownedByDropped = function (mixed $listener) use ($dropped): bool {
            $owner = match (true) {
                $listener instanceof Closure => (new \ReflectionFunction($listener))->getClosureThis(),
                is_array($listener) => $listener[0] ?? null,
                default => null,
            };

            return is_object($owner) && in_array($owner, $dropped, true);
        };

        (function () use ($ownedByDropped) {
            foreach (['listeners', 'wildcards'] as $property) {
                foreach ($this->{$property} as $event => $listeners) {
                    if (is_array($listeners)) {
                        $this->{$property}[$event] = array_values(array_filter($listeners, fn ($listener) => ! $ownedByDropped($listener)));
                    }
                }
            }

            $this->wildcardsCache = [];
        })->call($events);
    }

    /**
     * Whether an instance is one of the app's own: the closure binding it is
     * not in vendor/ (a client of a library the app builds from the settings
     * of the tenant), or, bound by class name, its class is not: those of the
     * framework and of the packages are left.
     */
    protected function isOfTheApp(string $abstract, mixed $instance): bool
    {
        if (! is_object($instance) || str_starts_with($instance::class, 'Bit16\\EasyMultitenancy\\')) {
            return false;
        }

        $vendor = dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2).DIRECTORY_SEPARATOR;
        $concrete = (fn () => $this->bindings[$abstract]['concrete'] ?? null)->call(app());
        // A class bound by name is built by a closure of the container.
        $file = $concrete instanceof Closure ? (new \ReflectionFunction($concrete))->getFileName() : false;

        if ($file === false || $file === (new \ReflectionClass(Container::class))->getFileName()) {
            $file = (new \ReflectionClass($instance))->getFileName();
        }

        return is_string($file) && ! str_starts_with($file, $vendor);
    }
}
