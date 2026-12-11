<?php

namespace Bit16\EasyMultitenancy\Managers;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

/**
 * Stands in for an event listener of a singleton of the app that
 * ContainerScopes dropped (a closure bound to it, [instance, method], or the
 * instance itself, invokable): calls it on the singleton of the moment, built
 * again when needed in a tenant (outside tenants, built by the stand-in, it
 * would stay for the process and serve the tenants that follow). Unless that
 * singleton registered the listener itself, as one registering its listeners
 * in its constructor does: then it is left to hear the event, once.
 *
 * @internal
 */
final class ListenerStandIn
{
    /**
     * @param  Closure(object, array<int, mixed>): mixed  $call
     */
    public function __construct(
        public readonly string $abstract,
        public readonly string $shape,
        protected readonly Closure $call,
        protected readonly Dispatcher $events,
        protected readonly string $property,
        protected readonly string $event,
    ) {
    }

    public function __invoke(mixed ...$arguments): mixed
    {
        $app = Container::getInstance();
        $abstract = $this->abstract;
        $arguments = array_values($arguments);
        $instance = (fn () => $this->instances[$abstract] ?? null)->call($app);

        if (is_object($instance)) {
            return $this->registeredBy($instance) ? null : ($this->call)($instance, $arguments);
        }

        if (Tenant::current() === null) {
            return null;
        }

        // Built now: the listeners it registers are heard from the next
        // event on. For this one, the stand-ins leaving them to it (as they
        // will from now on) are heard here.
        $instance = $app->make($abstract);
        $result = ($this->call)($instance, $arguments);

        foreach ($this->listeners() as $listener) {
            if ($listener instanceof self && $listener !== $this && $listener->abstract === $abstract && $listener->registeredBy($instance)) {
                ($listener->call)($instance, $arguments);
            }
        }

        return $result;
    }

    /**
     * Whether the instance registered the same listener for the event itself.
     */
    protected function registeredBy(object $instance): bool
    {
        foreach ($this->listeners() as $listener) {
            if (ContainerScopes::ownerOf($listener) === [$instance, $this->shape]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The listeners of the event in the dispatcher, this one among them.
     *
     * @return array<int, mixed>
     */
    protected function listeners(): array
    {
        [$property, $event] = [$this->property, $this->event];

        return (fn () => $this->{$property}[$event] ?? [])->call($this->events);
    }
}
