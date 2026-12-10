<?php

namespace Bit16\EasyMultitenancy\Frontend;

use Bit16\EasyMultitenancy\Wayfinder\WayfinderIntegration;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Http\Request;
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
 *
 * Inertia visits reaching another tenant without reloading the page are
 * turned into full visits, so the page never keeps the previous tenant.
 */
class TenantPage
{
    protected static ?string $passkeysScript = null;

    /**
     * A 409 making Inertia load the page in full, as when the assets change,
     * for a visit from a page of another tenant (or outside tenants).
     */
    public function guardInertiaVisit(Request $request, string $tenant): ?Response
    {
        if (! $request->isMethod('GET') || ! $request->headers->has('X-Inertia')) {
            return null;
        }

        // Without a referer (Referrer-Policy: no-referrer) the generated routes
        // check the page on the client.
        $referer = (string) $request->headers->get('referer');
        $referer = $referer === '' ? null : (parse_url($referer) ?: null);
        $referer = $referer === null ? null : ($referer['path'] ?? '/');

        if (! is_string($referer)) {
            return null;
        }

        $base = rtrim($request->getBasePath(), '/');

        if ($base !== '' && str_starts_with($referer, $base.'/')) {
            $referer = substr($referer, strlen($base));
        }

        if (explode('/', ltrim($referer, '/'))[0] === $tenant) {
            return null;
        }

        return new \Illuminate\Http\Response('', 409, ['X-Inertia-Location' => $request->fullUrl()]);
    }

    public function decorate(Request $request, Response $response, string $tenant): Response
    {
        if (! $this->isPage($response)) {
            return $response;
        }

        $tags = '';

        if (app()->providerIsLoaded('Laravel\Wayfinder\WayfinderServiceProvider')) {
            $tags .= '<meta name="'.WayfinderIntegration::META.'" content="'.e($tenant).'">';
        }

        if (app()->providerIsLoaded('Laravel\Passkeys\PasskeysServiceProvider')) {
            $tags .= $this->passkeysScript($request, $tenant);
        }

        $content = (string) $response->getContent();

        if ($tags === '' || str_contains($content, 'name="'.WayfinderIntegration::META.'"')) {
            return $response;
        }

        // First in the head, before the scripts of the page.
        $content = preg_replace('/<head\b[^>]*>/i', '$0'.str_replace(['\\', '$'], ['\\\\', '\\$'], $tags), $content, 1, $count);

        if (is_string($content) && $count === 1) {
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

    protected function isPage(Response $response): bool
    {
        return ! $response instanceof StreamedResponse
            && ! $response instanceof BinaryFileResponse
            && ! $response->isRedirection()
            && str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'text/html')
            && ! $response->headers->has('X-Inertia');
    }

    protected function passkeysScript(Request $request, string $tenant): string
    {
        static::$passkeysScript ??= trim((string) file_get_contents(__DIR__.'/../../resources/js/passkeys-fetch.js'));

        $arguments = json_encode([$tenant, rtrim($request->getBasePath(), '/')], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $nonce = Vite::cspNonce();

        return '<script'.($nonce ? ' nonce="'.e($nonce).'"' : '').'>'
            .static::$passkeysScript.'(window, '.substr((string) $arguments, 1, -1).');'
            .'</script>';
    }
}
