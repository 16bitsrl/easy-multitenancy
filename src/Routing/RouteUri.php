<?php

namespace Bit16\EasyMultitenancy\Routing;

use Illuminate\Routing\Route;

/**
 * Change the URI of a declared route without losing the fields of its model
 * bindings ("posts/{post:slug}"). Laravel reads them from the URI given to
 * setUri() and prefix(), but keeps the URI without them ("posts/{post}"): the
 * route would look the model up by its key and answer 404.
 */
final class RouteUri
{
    public static function set(Route $route, string $uri): void
    {
        $fields = $route->bindingFields();

        $route->setUri($uri);
        $route->setBindingFields($fields);
    }

    public static function prefix(Route $route, string $prefix): void
    {
        $fields = $route->bindingFields();

        $route->prefix($prefix);
        $route->setBindingFields($fields);
    }
}
