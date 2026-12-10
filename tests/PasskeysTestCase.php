<?php

namespace Bit16\EasyMultitenancy\Tests;

use Laravel\Passkeys\PasskeysServiceProvider;

/**
 * An app with laravel/passkeys, whose JavaScript client calls fixed paths
 * ("/passkeys/login/options") from tenant pages.
 */
class PasskeysTestCase extends TestCase
{
    protected const PAGE = '<!DOCTYPE html><html><head><title>Login</title></head><body>Login</body></html>';

    protected function getPackageProviders($app)
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
        ];
    }

    protected function defineRoutes($router)
    {
        parent::defineRoutes($router);

        $router->middleware('web')->get('passkey-page', fn () => response(static::PAGE));
    }

    /**
     * Run the script of a page with Node, in a window at the given URL, then
     * call fetch() with each input. Returns the URL each call reached.
     *
     * @param  array<int, string>  $scripts
     * @param  array<string, string|array{request: string}>  $calls
     * @return array<string, string>
     */
    protected function runFetchShim(array $scripts, string $href, array $calls): array
    {
        $input = json_encode(['scripts' => $scripts, 'href' => $href, 'calls' => $calls]);

        $process = proc_open(['node', __DIR__.'/Passkeys/run-fetch-shim.mjs'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], (string) $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);

        $result = json_decode((string) $output, true);

        if (! is_array($result)) {
            throw new \RuntimeException('Node failed: '.$errors.$output);
        }

        return $result;
    }

    /**
     * The inline scripts of an HTML page.
     *
     * @return array<int, string>
     */
    protected static function scriptsOf(string $html): array
    {
        preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $matches);

        return $matches[1];
    }

    public static function nodeIsAvailableForTests(): bool
    {
        return WayfinderTestCase::nodeIsAvailableForTests();
    }
}
