<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * An app serving clients other than its pages, as Monica does: an API whose
 * errors are JSON (shouldRenderJsonWhen() comparing the path, as in
 * bootstrap/app.php), the OAuth discovery of an MCP server (laravel/mcp,
 * Passport) and a CardDAV server (monicahq/laravel-sabre).
 */
class ApiClientsTestCase extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // As withExceptions() in bootstrap/app.php does.
        $app->afterResolving(ExceptionHandler::class, function ($handler) {
            $handler->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->is('mcp'));
        });

        // The configuration of monicahq/laravel-sabre.
        config()->set('laravelsabre.path', 'dav');
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('api')->prefix('api')->group(function (Router $router) {
            $router->middleware('auth')->get('contacts', fn () => 'contacts');
            $router->post('contacts', fn (Request $request) => $request->validate(['name' => 'required']));
            $router->get('contacts/{contact}', fn () => abort(404));
        });

        // As laravel/mcp and Passport register them.
        $metadata = fn () => [
            'issuer' => url('/'),
            'authorization_endpoint' => route('oauth.authorize'),
            'token_endpoint' => route('oauth.token'),
        ];

        $router->get('.well-known/oauth-authorization-server', $metadata);
        $router->get('.well-known/oauth-authorization-server/{path}', $metadata)->where('path', '.*');
        $router->get('.well-known/oauth-protected-resource/{path}', fn (string $path) => [
            'resource' => url('/'.$path),
            'authorization_servers' => [url('/')],
        ])->where('path', '.*');

        $router->middleware('web')->get('oauth/authorize', fn () => 'authorize:'.Tenant::current())->name('oauth.authorize');
        $router->middleware('api')->post('oauth/token', fn () => 'token:'.Tenant::current())->name('oauth.token');
        $router->middleware('api')->post('mcp', fn () => 'mcp:'.Tenant::current());

        // As monicahq/laravel-sabre: the base URI of the DAV server is read
        // from its configuration, and every request must be below it.
        $router->prefix(config('laravelsabre.path'))->group(function (Router $router) {
            $router->match(['GET', 'POST'], '{path?}', function (Request $request) {
                $base = Str::start(Str::finish((string) config('laravelsabre.path'), '/'), '/');

                if (! str_starts_with('/'.$request->path().'/', $base)) {
                    throw new \LogicException('Requested uri (/'.$request->path().') is out of base uri ('.$base.')');
                }

                return 'base:'.$base;
            })->name('sabre.dav')->where('path', '(.)*');
        });
    }
}
