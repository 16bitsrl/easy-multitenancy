<?php

namespace Bit16\EasyMultitenancy\Frontend;

use Bit16\EasyMultitenancy\Broadcasting\TenantBroadcaster;
use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the frontend of a tenant page needs to stay in its tenant, added only
 * for the packages that need it:
 *
 * - laravel/wayfinder: a meta tag with the tenant, read by the generated
 *   routes to prefix their URLs (see WayfinderIntegration);
 * - laravel/passkeys: a small script sending the fixed paths of its
 *   JavaScript client to the tenant (resources/js/passkeys-fetch.js).
 */
class TenantPage
{
    /**
     * The request attribute telling that the SSR gateway of the package
     * rendered the page (see TenantSsrGateway).
     */
    public const SSR_RENDERED = 'easy-multitenancy.ssr-rendered';

    /**
     * The scripts of resources/js, once read.
     *
     * @var array<string, string>
     */
    protected static array $scripts = [];

    /**
     * Whether a page rendered without the SSR gateway was logged.
     */
    protected static bool $warned = false;

    public function decorate(Request $request, Response $response, string $tenant): Response
    {
        if (! $this->isPage($response)) {
            return $response;
        }

        $sent = (string) $response->getContent();
        $content = $this->withTenantRendered($request, $sent, $tenant);
        $head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $content, $match) === 1 ? $match[1] : '';

        // Each one once: the layout may have the meta tag (a frontend reading
        // the tenant), or the page be decorated already.
        $tags = '';

        if (app()->providerIsLoaded('Laravel\Wayfinder\WayfinderServiceProvider') && ! str_contains($head, 'name="'.WayfinderIntegration::META.'"')) {
            $tags .= '<meta name="'.WayfinderIntegration::META.'" content="'.e($tenant).'">';
        }

        if (app()->providerIsLoaded('Laravel\Passkeys\PasskeysServiceProvider') && ! $this->hasScript($head, 'passkeys-fetch')) {
            $tags .= $this->script('passkeys-fetch', [$tenant, rtrim($request->getBasePath(), '/')]);
        }

        if (($key = $this->broadcastingKey()) !== null && ! $this->hasScript($head, 'echo-channels')) {
            $tags .= $this->script('echo-channels', [$tenant, rtrim($request->getBasePath(), '/'), $key, TenantBroadcaster::prefix(''), TenantBroadcaster::authorizationPaths()]);
        }

        if ($tags !== '') {
            // First in the head, before the scripts of the page.
            $content = preg_replace('/<head\b[^>]*>/i', '$0'.str_replace(['\\', '$'], ['\\\\', '\\$'], $tags), $content, 1) ?? $content;
        }

        if ($content !== $sent) {
            // Keep what the response was made from (the view, whose data the
            // assertions of tests read, as Inertia's assertInertia() does):
            // only the HTML sent changes.
            $original = $response instanceof IlluminateResponse ? $response->original : null;

            $response->setContent($content);

            if ($response instanceof IlluminateResponse) {
                $response->original = $original;
            }
        }

        return $response;
    }

    /**
     * The tenant in the links of a page rendered on the server without the
     * SSR gateway of the package (another Inertia version, or a gateway of
     * the app), where the generated routes wrote a placeholder for it.
     */
    protected function withTenantRendered(Request $request, string $content, string $tenant): string
    {
        $placeholder = WayfinderIntegration::SSR_PLACEHOLDER;

        if ($request->attributes->get(self::SSR_RENDERED) === true || ! str_contains($content, '/'.$placeholder)) {
            return $content;
        }

        if (! static::$warned) {
            static::$warned = true;

            Log::warning('easy-multitenancy: a tenant page was rendered on the server (Inertia server-side rendering) without the SSR gateway of the package, which this Inertia version or a gateway of the app replaces. The tenant was put in its links, but the page URL seen during rendering keeps the tenant: the active state of links may differ until the page is hydrated.', [
                'tenant' => $tenant,
                'url' => $request->fullUrl(),
            ]);
        }

        return (string) preg_replace('#(?<=/)'.preg_quote($placeholder, '#').'(?=[/?\#"\'\\\\<\s]|$)#', $tenant, $content);
    }

    protected function hasScript(string $head, string $name): bool
    {
        return str_contains($head, 'data-easy-multitenancy="'.$name.'"');
    }

    protected function isPage(Response $response): bool
    {
        return ! $response instanceof StreamedResponse
            && ! $response instanceof BinaryFileResponse
            && ! $response->isRedirection()
            && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && ! $response->headers->has('X-Inertia');
    }

    /**
     * The key of the Pusher or Reverb connection the app broadcasts with,
     * whose channels the script of tenant pages renames for Echo; null when
     * the channels are not renamed.
     */
    protected function broadcastingKey(): ?string
    {
        if (! config('easy-multitenancy.broadcasting.tenant_channels', true) || ! config('easy-multitenancy.broadcasting.echo_script', true)) {
            return null;
        }

        $connection = config('broadcasting.connections.'.config('broadcasting.default'));

        if (! is_array($connection) || ! in_array($connection['driver'] ?? null, ['pusher', 'reverb'], true)) {
            return null;
        }

        return is_string($connection['key'] ?? null) && $connection['key'] !== '' ? $connection['key'] : null;
    }

    /**
     * An inline script of resources/js, called with the given arguments.
     *
     * @param  array<int, string|array<int, string>>  $arguments
     */
    protected function script(string $name, array $arguments): string
    {
        static::$scripts[$name] ??= trim((string) file_get_contents(__DIR__.'/../../resources/js/'.$name.'.js'));

        $arguments = json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $nonce = Vite::cspNonce();

        return '<script'.($nonce ? ' nonce="'.e($nonce).'"' : '').' data-easy-multitenancy="'.$name.'">'
            .static::$scripts[$name].'(window, '.substr((string) $arguments, 1, -1).');'
            .'</script>';
    }
}
