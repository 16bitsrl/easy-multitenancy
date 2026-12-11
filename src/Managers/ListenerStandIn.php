<?php

namespace Bit16\EasyMultitenancy\Managers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

/**
 * Stands in for an event listener of a singleton of the app that
 * ContainerScopes dropped (a closure bound to it, [instance, method], or the
 * instance itself, invokable): calls it on the singleton of the moment, built
 * again when needed. Unless that singleton registered the listener itself, as
 * one registering its listeners in its constructor does: then it is left to
 * hear the event, once.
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
        $instance = (fn () => $this->instances[$abstract] ?? null)->call($app);

        if (is_object($instance) && $this->registeredBy($instance)) {
            return null;
        }

        return ($this->call)(is_object($instance) ? $instance : $app->make($abstract), array_values($arguments));
    }

    /**
     * Whether the instance registered the same listener for the event itself.
     */
    protected function registeredBy(object $instance): bool
    {
        [$property, $event] = [$this->property, $this->event];

        foreach ((fn () => $this->{$property}[$event] ?? [])->call($this->events) as $listener) {
            if (ContainerScopes::ownerOf($listener) === [$instance, $this->shape]) {
                return true;
            }
        }

        return false;
    }
}
