<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Note;
use Bit16\EasyMultitenancy\Tests\Fixtures\ProcessNote;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Telescope;

/*
 * An app with the real Laravel Telescope: it records the requests and jobs of
 * the tenants in the central database, with what they did in their tenant.
 */

function createTelescopeTables(): void
{
    (require dirname(__DIR__, 2).'/vendor/laravel/telescope/database/migrations/2018_08_08_100000_create_telescope_entries_table.php')->up();
}

function addNotes(string $tenant): void
{
    Tenant::identify($tenant);
    Schema::connection('tenant')->create('notes', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
    Note::create(['title' => "first of {$tenant}"]);
    Tenant::forget();
}

function telescopeTags(string $type): array
{
    return DB::connection('testing')->table('telescope_entries')
        ->where('type', $type)
        ->orderBy('sequence')
        ->get()
        ->map(fn ($entry) => DB::connection('testing')->table('telescope_entries_tags')
            ->where('entry_uuid', $entry->uuid)
            ->orderBy('tag')
            ->pluck('tag')
            ->all())
        ->all();
}

function telescopeEntries(string $type)
{
    return DB::connection('testing')->table('telescope_entries')->where('type', $type)->orderBy('sequence')->get();
}

beforeEach(function () {
    createTelescopeTables();
    $this->createTenant('acme');
    addNotes('acme');

    app('router')->middleware(['web', 'tenant'])->get('{tenant}/notes', fn () => view('fixtures::notes', ['notes' => Note::all()]));
});

// R12: Telescope records the request once the response is ready
// (RequestHandled), with the models of its view.
it('serves the pages of tenants showing models while Telescope records the request', function () {
    $this->get('/acme/notes')->assertOk()->assertSee('first of acme');

    $entry = telescopeEntries('request')->sole();

    expect(json_decode($entry->content, true)['uri'])->toBe('/acme/notes')
        ->and(Tenant::current())->toBeNull();
});

it('leaves the tenant at the end of the request, before the next one', function () {
    $seen = [];
    Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$seen) {
        $seen[] = $event->request->path().': '.(Tenant::current() ?? 'none');
    });

    $this->get('/acme/notes')->assertOk();
    expect(Tenant::current())->toBeNull();

    $this->get('/pricing')->assertOk()->assertSee('pricing:none');

    expect($seen)->toBe(['acme/notes: acme', 'pricing: none'])
        ->and(Tenant::current())->toBeNull()
        ->and(config('database.default'))->toBe('testing');
});

// R12: the ids of users and models repeat from one tenant to another.
it('tags the entries of a tenant request with the tenant', function () {
    // What the test recorded while it set up the tenant.
    Telescope::flushEntries();

    $this->get('/acme/notes')->assertOk();
    $this->get('/pricing')->assertOk();

    expect(telescopeTags('request'))->toBe([['tenant:acme'], []])
        ->and(telescopeTags('query'))->toBe([['tenant:acme']]);
});

describe('in a queue worker', function () {
    beforeEach(function () {
        Schema::connection('testing')->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        config()->set('queue.default', 'database');
        config()->set('queue.connections.database.connection', null);
        config()->set('queue.failed.driver', 'null');

        $this->createTenant('globex');
        addNotes('globex');
    });

    // R12: Telescope reads the job again once it is done, models included,
    // and stopped recording in the worker when it could not.
    it('records every job of the tenants', function () {
        foreach (['acme', 'globex', 'acme'] as $tenant) {
            Tenant::identify($tenant);
            ProcessNote::dispatch(Note::firstOrFail());
            Tenant::forget();
        }

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--memory' => 4096,
        ]);

        $statuses = telescopeEntries('job')->map(fn ($entry) => json_decode($entry->content, true)['status']);

        expect($statuses->all())->toBe(['processed', 'processed', 'processed'])
            ->and(telescopeTags('job'))->toBe([
                [Note::class.':1', 'tenant:acme'],
                [Note::class.':1', 'tenant:globex'],
                [Note::class.':1', 'tenant:acme'],
            ]);

        Tenant::identify('acme');
        expect(Note::firstOrFail()->title)->toBe('first of acme processed processed');
    });
});
