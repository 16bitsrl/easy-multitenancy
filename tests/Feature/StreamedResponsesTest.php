<?php

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/*
 * A streamed response writes its body while it is sent, once the request has
 * gone through the middleware (in tests, even after the kernel terminated):
 * it still reads the files and the database of its tenant.
 */

beforeEach(function () {
    config()->set('filesystems.disks.local.root', $this->tenantPath.'/storage/private');

    $this->createTenant('acme');

    Tenant::identify('acme');
    Storage::disk('local')->put('report.csv', 'acme-report');
    Post::create(['title' => 'First']);
    Post::create(['title' => 'Second']);
    Tenant::forget();
});

it('streams a download from the files and the database of the tenant', function () {
    $response = $this->get('/acme/stream/download')->assertOk();

    expect($response->streamedContent())->toBe('acme-report posts:2')
        ->and(Tenant::current())->toBeNull();
});

it('streams in its tenant while another tenant is active, then returns to it', function () {
    $this->createTenant('globex');
    $response = $this->get('/acme/stream/download')->assertOk();

    Tenant::identify('globex');

    expect($response->streamedContent())->toBe('acme-report posts:2')
        ->and(Tenant::current())->toBe('globex');
});

it('streams without identifying its tenant again when it is active', function () {
    $response = $this->get('/acme/stream/download')->assertOk();

    Tenant::identify('acme');
    $identified = 0;
    Event::listen(TenantIdentified::class, function () use (&$identified) {
        $identified++;
    });

    expect($response->streamedContent())->toBe('acme-report posts:2')
        ->and($identified)->toBe(0)
        ->and(Tenant::current())->toBe('acme');
});

it('streams json from the database of the tenant', function () {
    $response = $this->get('/acme/stream/json')->assertOk();

    expect(json_decode($response->streamedContent(), true))->toBe(['posts' => ['First', 'Second']]);
});

it('downloads a file of the tenant', function (string $uri) {
    $response = $this->get($uri)->assertOk();

    $content = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
        ? $response->streamedContent()
        : file_get_contents($response->baseResponse->getFile()->getPathname());

    expect($content)->toBe('acme-report');
})->with(['storage download' => '/acme/stream/file', 'file download' => '/acme/stream/binary']);

// A streamed response written once the request has left its tenant gets the
// tenant back as the request left it, without running the listeners again.
it('streams with what the request configured, and gives the active tenant back as it was', function () {
    $this->createTenant('globex');
    config()->set('mail.from.address', 'central@example.com');

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/stream/configured', function () {
        config()->set('mail.from.address', 'request@acme.example');

        return response()->streamDownload(function () {
            echo Tenant::current().' '.config('mail.from.address');
        }, 'sender.txt');
    });

    $response = $this->get('/acme/stream/configured')->assertOk();

    // Sent while a job of globex runs, with the sender the job set.
    Tenant::identify('globex');
    config()->set('mail.from.address', 'job@globex.example');

    $identified = [];
    Event::listen(TenantIdentified::class, function (TenantIdentified $event) use (&$identified) {
        $identified[] = $event->tenant;
    });

    $content = $response->streamedContent();
    $after = [Tenant::current(), config('mail.from.address')];
    Tenant::forget();

    expect($content)->toBe('acme request@acme.example')
        ->and($after)->toBe(['globex', 'job@globex.example'])
        ->and($identified)->toBe([]);
});
