<?php

use Bit16\EasyMultitenancy\Events\TenantIdentified;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

use function Illuminate\Support\defer;

/*
 * Work a tenant request leaves for after its response (defer(), jobs
 * dispatched after the response, terminable middleware) runs in its tenant,
 * as it would run in the app without tenants: on the tenant's database.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('runs deferred work and jobs dispatched after the response in the tenant of the request', function () {
    $this->get('/acme/jobs/after-response')->assertOk();

    expect(RecordTenantJob::$seen)->toContain('acme', 'deferred in acme', 'terminated in acme', 'terminating in acme')
        ->and(Tenant::current())->toBeNull();

    Tenant::identify('acme');
    expect(Post::where('title', 'from-job')->count())->toBe(1);
});

it('leaves the tenant once the work after the response is done', function () {
    $this->get('/acme/jobs/after-response')->assertOk();

    expect(Tenant::current())->toBeNull()
        ->and(config('database.default'))->toBe('testing');

    $this->get('/pricing')->assertOk()->assertSee('pricing:none');

    // Later requests do not run it again in their tenant.
    $this->get('/acme/dashboard')->assertOk();
    expect(Tenant::current())->toBeNull();
});

it('leaves the tenant of a request handled without being terminated once the next one starts', function () {
    $response = app(HttpKernel::class)->handle(Request::create('/acme/dashboard'));

    expect($response->getContent())->toBe('tenant:acme');

    $this->get('/pricing')->assertOk()->assertSee('pricing:none');
    $this->get('/acme/dashboard')->assertOk()->assertSee('tenant:acme');

    expect(Tenant::current())->toBeNull();
});

// A central page calling a route of a tenant itself (Route::dispatch()): the
// kernel only terminates the request of the page.
it('leaves the tenant of a request dispatched by a central page once it is answered', function () {
    $cookie = config('session.cookie');

    app('router')->middleware('web')->get('central-sub', function () {
        $inner = Route::dispatch(Request::create('/acme/dashboard'))->getContent();

        return $inner.' then '.(Tenant::current() ?? 'none').' '.config('database.default').' '.config('session.cookie');
    });

    $this->get('/central-sub')->assertOk()->assertSee('tenant:acme then none testing '.$cookie);

    expect(Tenant::current())->toBeNull();
});

it('runs the work after the response of each request in its own tenant', function () {
    $this->createTenant('globex');

    $this->get('/acme/jobs/after-response')->assertOk();
    RecordTenantJob::$seen = [];

    // The app keeps the terminating callbacks of the earlier request.
    $this->get('/globex/jobs/after-response')->assertOk();

    expect(RecordTenantJob::$seen)->toContain('globex', 'deferred in globex', 'terminated in globex', 'terminating in globex')
        ->not->toContain(null)
        ->not->toContain('terminating in none');
});

describe('configuration of the tenant in the work after the response', function () {
    beforeEach(function () {
        config()->set('mail.from.address', 'central@example.com');
        $this->seen = [];
    });

    // The documented way to configure a tenant: a TenantIdentified listener.
    it('keeps what a TenantIdentified listener configured', function () {
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('mail.from.address', "status@{$event->tenant}.example"));

        app('router')->middleware(['web', 'tenant'])->get('{tenant}/work-after-response', function () {
            $this->seen[] = 'request '.config('mail.from.address');
            defer(fn () => $this->seen[] = 'deferred '.Tenant::current().' '.config('mail.from.address'));
            app()->terminating(fn () => $this->seen[] = 'terminating '.Tenant::current().' '.config('mail.from.address'));

            return 'ok';
        });

        $this->get('/acme/work-after-response')->assertOk();

        expect($this->seen)->toBe([
            'request status@acme.example',
            'deferred acme status@acme.example',
            'terminating acme status@acme.example',
        ])->and(config('mail.from.address'))->toBe('central@example.com');
    });

    // Without listeners: a middleware applying the settings of the tenant,
    // App::setLocale() in a SetLocale middleware.
    it('keeps what the request configured', function () {
        app('router')->middleware(['web', 'tenant'])->get('{tenant}/configured-by-request', function () {
            config()->set('mail.from.address', 'request@acme.example');
            app()->setLocale('it');
            defer(fn () => $this->seen[] = config('mail.from.address').' '.app()->getLocale());

            return 'ok';
        });

        $this->get('/acme/configured-by-request')->assertOk();

        expect($this->seen)->toBe(['request@acme.example it']);
    });

    it('sends the mail of the work after the response with the sender of the tenant', function () {
        config()->set('mail.default', 'array');
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('mail.from.address', "status@{$event->tenant}.example"));
        Event::listen(MessageSent::class, fn (MessageSent $event) => $this->seen[] = $event->message->getFrom()[0]->getAddress());

        app('router')->middleware(['web', 'tenant'])->get('{tenant}/mail-after-response', function () {
            defer(fn () => Mail::raw('later', fn ($m) => $m->to('user@example.com')->subject('x')));

            return 'ok';
        });

        $this->get('/acme/mail-after-response')->assertOk();

        expect($this->seen)->toBe(['status@acme.example']);
    });

    // R7-22: what a listener set on the mailer, not in the configuration.
    it('sends the mail of the work after the response with the sender a listener set on the mailer', function () {
        config()->set('mail.default', 'array');
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => Mail::alwaysFrom("status@{$event->tenant}.example"));
        Event::listen(MessageSent::class, fn (MessageSent $event) => $this->seen[] = $event->message->getFrom()[0]->getAddress());

        app('router')->middleware(['web', 'tenant'])->get('{tenant}/mailer-after-response', function () {
            Mail::raw('now', fn ($m) => $m->to('user@example.com')->subject('x'));
            defer(fn () => Mail::raw('later', fn ($m) => $m->to('user@example.com')->subject('x')));

            return 'ok';
        });

        $this->get('/acme/mailer-after-response')->assertOk();
        Mail::raw('central', fn ($m) => $m->to('user@example.com')->subject('x'));

        expect($this->seen)->toBe(['status@acme.example', 'status@acme.example', 'central@example.com']);
    });

    it('keeps the configuration a listener set outside "mail", and puts it back after', function () {
        config()->set('services.stripe.secret', 'sk_platform');
        Event::listen(TenantIdentified::class, fn (TenantIdentified $event) => config()->set('services.stripe.secret', "sk_live_{$event->tenant}"));

        app('router')->middleware(['web', 'tenant'])->get('{tenant}/key-after-response', function () {
            defer(fn () => $this->seen[] = 'deferred '.config('services.stripe.secret'));

            return 'ok';
        });

        $this->get('/acme/key-after-response')->assertOk();

        expect($this->seen)->toBe(['deferred sk_live_acme'])
            ->and(config('services.stripe.secret'))->toBe('sk_platform');
    });
});
