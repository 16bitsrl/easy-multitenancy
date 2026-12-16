<?php

namespace Bit16\EasyMultitenancy\Http;

use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Throwable;

/**
 * The callback of the app deciding which errors are answered with JSON
 * ($exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*'))),
 * written for the app without tenants. Laravel asks only that callback when
 * there is one, and in a tenant the path starts with the tenant
 * ("acme/api/users"): the API of a tenant would answer its errors with
 * redirects and pages. Under a tenant the callback is also asked with the
 * path the request has in the app without tenants ("api/users").
 */
class TenantJsonErrors
{
    /** @var callable */
    protected $callback;

    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    /**
     * Wrap the callback of the handler, once, when it has one. Called before
     * the handler asks it: the app may set it after the package booted.
     */
    public static function wrap(object $handler): void
    {
        if (! $handler instanceof Handler) {
            return;
        }

        (function () {
            if ($this->shouldRenderJsonWhenCallback !== null && ! $this->shouldRenderJsonWhenCallback instanceof TenantJsonErrors) {
                $this->shouldRenderJsonWhenCallback = new TenantJsonErrors($this->shouldRenderJsonWhenCallback);
            }
        })->call($handler);
    }

    public function __invoke(Request $request, Throwable $e): bool
    {
        if (call_user_func($this->callback, $request, $e)) {
            return true;
        }

        $withoutTenant = TenantPaths::withoutTenant($request);

        return $withoutTenant !== null && (bool) call_user_func($this->callback, $withoutTenant, $e);
    }
}
