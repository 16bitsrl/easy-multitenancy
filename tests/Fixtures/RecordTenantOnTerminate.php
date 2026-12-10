<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A terminable middleware recording the tenant active once the response is sent.
 */
class RecordTenantOnTerminate
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        RecordTenantJob::$seen[] = 'terminated in '.(Tenant::current() ?? 'none');
    }
}
