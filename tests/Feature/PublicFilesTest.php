<?php

use Bit16\EasyMultitenancy\Http\TenantPathRecovery;
use Illuminate\Http\Request;

/*
 * The files of public/ served under the segment of a tenant ("/acme/sw.js"):
 * the static files of the frontend only, never what the web server would
 * keep from the visitors at the root.
 */

beforeEach(function () {
    $this->createTenant('acme');
    $this->app->usePublicPath($this->tenantPath.'/app/public');
    mkdir(public_path('js'), 0755, true);
    mkdir(public_path('reports'), 0755, true);
    mkdir(public_path('icons'), 0755, true);
    file_put_contents(public_path('sw.js'), 'sw');
    file_put_contents(public_path('manifest.webmanifest'), '{}');
    file_put_contents(public_path('icons/192.png'), 'png');
    file_put_contents(public_path('js/app.js'), 'app');
    file_put_contents($this->tenantPath.'/app/secret.js', 'APP_KEY=base64:secret');
    file_put_contents(public_path('reports/.htaccess'), "Require all denied\n");
    file_put_contents(public_path('reports/summary.json'), '{"customers":1}');
    file_put_contents(public_path('export.csv'), 'name,email');
    file_put_contents(public_path('adminer.phtml'), '<?php $password = "secret";');
    file_put_contents(public_path('old.php5'), '<?php');
    file_put_contents(public_path('tool.phar'), '<?php');
});

it('serves the static files of the frontend', function (string $path, string $type) {
    expect($this->get('/acme/'.$path)->assertOk()->headers->get('Content-Type'))->toContain($type);
})->with([
    ['sw.js', 'text/javascript'],
    ['manifest.webmanifest', 'application/manifest+json'],
    ['icons/192.png', 'image/png'],
    ['js/app.js', 'text/javascript'],
]);

it('never serves the source of scripts, nor other files than those of the frontend', function (string $path) {
    $this->get('/acme/'.$path)->assertNotFound();
})->with(['adminer.phtml', 'old.php5', 'tool.phar', 'export.csv']);

it('does not serve what a folder keeps from visitors with its own .htaccess', function () {
    $this->get('/acme/reports/summary.json')->assertNotFound();
});

it('does not leave public/ through ".." segments, backslashes or links', function (string $path) {
    symlink($this->tenantPath.'/app', public_path('linked'));
    symlink($this->tenantPath.'/app/secret.js', public_path('linked.js'));

    expect(app(TenantPathRecovery::class)->recover(Request::create($path, 'GET')))->toBeNull();
})->with([
    '/acme/js/../../secret.js',
    '/acme/../secret.js',
    '/acme/js/..%2F..%2Fsecret.js',
    '/acme/js%5C..%5C..%5Csecret.js',
    '/acme/linked/secret.js',
    '/acme/linked.js',
]);

it('serves the files linked into public/ by the storage links of the app', function () {
    mkdir($this->tenantPath.'/app/storage-public', 0755, true);
    file_put_contents($this->tenantPath.'/app/storage-public/logo.svg', '<svg/>');
    symlink($this->tenantPath.'/app/storage-public', public_path('storage'));
    config()->set('filesystems.links', [public_path('storage') => $this->tenantPath.'/app/storage-public']);

    $this->get('/acme/storage/logo.svg')->assertOk();
});

// Single page apps answer every path of the tenant with a route of their
// own, often Route::get('/{any}', ...)->where('any', '.*').
it('serves the files of public/ past a catch-all route of the tenant', function (Closure $action) {
    app('router')->get('{tenant}/{any}', $action)->where('any', '.*')->middleware(['web', 'tenant']);
    app('router')->getRoutes()->refreshNameLookups();

    expect($this->get('/acme/sw.js')->assertOk()->baseResponse)->toBeInstanceOf(Symfony\Component\HttpFoundation\BinaryFileResponse::class);
    $this->get('/acme/adminer.phtml')->assertDontSee('secret');
})->with([
    'answering 404' => fn () => fn () => abort(404),
    'rendering the app' => fn () => fn () => '<html>app</html>',
]);
