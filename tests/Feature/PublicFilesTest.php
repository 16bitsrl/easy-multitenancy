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

// Neon V4: browsers encode the names ("my logo.png" is "my%20logo.png").
it('serves the files with spaces and other encoded characters in their names', function (string $name, string $path) {
    file_put_contents(public_path($name), 'png');

    $this->get('/acme/'.$path)->assertOk();
})->with([
    ['my logo.png', 'my%20logo.png'],
    ['café.png', 'caf%C3%A9.png'],
]);

it('serves the media and the documents of public/', function (string $path, string $type) {
    file_put_contents(public_path($path), 'content');

    expect($this->get('/acme/'.$path)->assertOk()->headers->get('Content-Type'))->toContain($type);
})->with([
    ['ping.mp3', 'audio/mpeg'],
    ['ping.wav', 'audio/wav'],
    ['ping.ogg', 'audio/ogg'],
    ['ping.m4a', 'audio/mp4'],
    ['intro.mp4', 'video/mp4'],
    ['intro.webm', 'video/webm'],
    ['intro.vtt', 'text/vtt'],
    ['manual.pdf', 'application/pdf'],
    ['legacy.eot', 'application/vnd.ms-fontobject'],
]);

// The type is the one of the extension, in any case.
it('serves the files whose extension is written in capitals', function () {
    file_put_contents(public_path('icons/LOGO.PNG'), 'png');

    expect($this->get('/acme/icons/LOGO.PNG')->assertOk()->headers->get('Content-Type'))->toContain('image/png');
});

// Source maps give away the sources the build minified: a web server is
// often set up to keep them from the visitors, which the package cannot see.
it('does not serve the source maps of public/', function () {
    file_put_contents(public_path('js/app.js.map'), '{"sources":["app.ts"]}');

    $this->get('/acme/js/app.js.map')->assertNotFound();
});

it('does not serve what a folder keeps from visitors with its own web.config', function () {
    mkdir(public_path('private'), 0755, true);
    file_put_contents(public_path('private/web.config'), '<configuration/>');
    file_put_contents(public_path('private/data.json'), '{"customers":1}');

    $this->get('/acme/private/data.json')->assertNotFound();
});

it('does not serve hidden files and the files of hidden folders', function (string $path) {
    mkdir(public_path('.git'), 0755, true);
    file_put_contents(public_path('.git/config.json'), '{}');
    file_put_contents(public_path('.secrets.json'), '{}');

    $this->get('/acme/'.$path)->assertNotFound();
})->with(['.git/config.json', '.secrets.json', 'js/..%2F.secrets.json']);

// On Windows a backslash separates folders; ":" names a stream or a drive.
it('does not serve a path with a backslash, a colon or a null byte', function (string $name, string $path) {
    file_put_contents(public_path($name), 'app');

    $this->get('/acme/'.$path)->assertNotFound();
})->with([
    ['js\\app.js', 'js%5Capp.js'],
    ['js:app.js', 'js%3Aapp.js'],
]);

// Only the links of filesystems.links that are in public/ are followed.
it('does not follow into a folder linked by a storage link outside public/', function () {
    mkdir($this->tenantPath.'/app/private', 0755, true);
    file_put_contents($this->tenantPath.'/app/private/backup.json', '{"customers":1}');
    symlink($this->tenantPath.'/app/private', public_path('leak'));
    config()->set('filesystems.links', [$this->tenantPath.'/app/elsewhere' => $this->tenantPath.'/app/private']);
    symlink($this->tenantPath.'/app/private', $this->tenantPath.'/app/elsewhere');

    $this->get('/acme/leak/backup.json')->assertNotFound();
});

// A route of the tenant that is not a catch-all keeps its paths, even where
// a file of public/ has the same path.
it('leaves the paths of the other routes of the tenant to them', function () {
    mkdir(public_path('exports'), 0755, true);
    file_put_contents(public_path('exports/data.json'), '{"static":true}');
    app('router')->middleware(['web', 'tenant'])->get('{tenant}/exports/{name}', fn (string $name) => 'generated '.$name);
    app('router')->getRoutes()->refreshNameLookups();

    $this->get('/acme/exports/data.json')->assertOk()->assertSee('generated data.json');
});
