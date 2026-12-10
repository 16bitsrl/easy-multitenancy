<?php

namespace Bit16\EasyMultitenancy\Tests;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Wayfinder\PasskeyController;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Laravel\Wayfinder\WayfinderServiceProvider;

/**
 * An app shaped like the Inertia starter kits, with Wayfinder generating its
 * TypeScript routes. Artisan events are dispatched as in a real console run.
 */
class WayfinderTestCase extends TestCase
{
    use WithConsoleEvents;

    protected const PAGE = '<!DOCTYPE html><html lang="en"><head>'."\n".'<meta charset="utf-8"><title>Page</title></head><body>Page</body></html>';

    protected string $generatedPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->generatedPath = $this->tenantPath.'/js';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->generatedPath);

        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        // Wayfinder 1.0 (the "next" branch) builds on Surveyor and Ranger.
        $next = array_filter(['Laravel\Surveyor\SurveyorServiceProvider', 'Laravel\Ranger\RangerServiceProvider'], 'class_exists');

        return [
            ...parent::getPackageProviders($app),
            ...$next,
            WayfinderServiceProvider::class,
        ];
    }

    protected function defineRoutes($router)
    {
        $router->middleware('web')->group(function (Router $router) {
            $router->get('/', fn () => 'home')->name('home');
            $router->get('login', fn () => 'login')->name('login');
            $router->post('login', fn () => 'logged in')->name('login.store');
            $router->get('settings/profile', fn () => 'profile')->name('profile.edit');
            $router->patch('settings/profile', fn () => 'updated')->name('profile.update');
            $router->get('user/passkeys/options', [PasskeyController::class, 'options'])->name('passkey.registration-options');
            $router->delete('user/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->name('passkey.destroy');
            $router->get('.well-known/passkey-endpoints', fn () => [])->name('well-known.passkeys');
            $router->get('posts/{post:slug}', fn () => 'post')->name('posts.show');
            $router->get('up', fn () => 'up')->name('health');
            $router->get('page', fn () => response(static::PAGE))->name('page');
            $router->get('data', fn () => ['page' => 'data'])->name('data');
            $router->get('view-page', fn () => view('page', ['title' => 'Page']))->name('view-page');
            $router->get('mentions-meta', fn () => response(str_replace('<body>Page', '<body><p>name="easy-multitenancy-tenant"</p>', static::PAGE)))->name('mentions-meta');
            // Rendered on the server without the SSR gateway of the package.
            $router->get('ssr-page', fn () => response(str_replace('<body>Page', '<body><a href="/__em_tenant__/login">Login</a><script>{"url":"\\/__em_tenant__\\/login"}</script>Page', static::PAGE)))->name('ssr-page');
            // Paths of central pages too: another method, the same method.
            $router->post('pricing', fn () => 'subscribed')->name('subscribe');
            $router->get('about', fn () => 'about the team')->name('team.about');
        });

        Tenant::centralRoutes(function (Router $router) {
            $router->middleware('web')->get('pricing', fn () => 'pricing')->name('pricing');
            $router->middleware('web')->get('about', fn () => response(static::PAGE))->name('about');
        });
    }

    /**
     * Run generated TypeScript with Node: each call is an expression on the
     * module exported by a generated file. The tenant is read from the page
     * (a meta tag) in a browser, and a placeholder during server-side rendering.
     *
     * @param  array<string, array{0: string, 1: string}>  $calls
     * @return array<string, mixed>
     */
    protected function runGenerated(array $calls, ?string $tenant, bool $browser = true): array
    {
        $input = json_encode([
            'browser' => $browser,
            'tenant' => $tenant,
            'calls' => array_map(fn (array $call) => ['file' => $this->generatedPath.'/'.$call[0], 'expr' => $call[1]], $calls),
        ]);

        $process = proc_open(['node', __DIR__.'/Wayfinder/run-generated.mjs'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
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

    public static function nodeIsAvailableForTests(): bool
    {
        exec('node --version 2>/dev/null', $output, $code);

        return $code === 0 && preg_match('/^v(\d+)/', $output[0] ?? '', $m) === 1 && (int) $m[1] >= 23;
    }
}
