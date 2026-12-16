<?php

use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Tests\Fixtures\Note;
use Bit16\EasyMultitenancy\Tests\Fixtures\ProcessNote;
use Bit16\EasyMultitenancy\Tests\Fixtures\RecordTenantJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\RedisQueue;

/*
 * An app with the real Laravel Horizon. Its queue needs Redis to push jobs:
 * the payload is made as Horizon makes it, without pushing it.
 */

function horizonPayload(object $job): array
{
    $queue = new RedisQueue(app('redis'), 'default');
    $queue->setContainer(app());
    $queue->setConnectionName('redis');

    $payload = (fn () => $this->createPayload($job, 'default'))->call($queue);

    return (new JobPayload($payload))->prepare($job)->decoded;
}

// R12: the ids of models repeat from one tenant to another.
it('tags the jobs of a tenant with the tenant', function () {
    $this->createTenant('acme');
    $this->createTenant('globex');

    Tenant::identify('acme');
    $acme = horizonPayload(new RecordTenantJob());
    Tenant::identify('globex');
    $globex = horizonPayload(new RecordTenantJob());
    Tenant::forget();
    $central = horizonPayload(new RecordTenantJob());

    expect($acme['tags'])->toBe(['tenant:acme'])
        ->and($acme['tenant_id'])->toBe('acme')
        ->and($globex['tags'])->toBe(['tenant:globex'])
        ->and($central['tags'])->toBe([]);
});

it('keeps the tags Horizon gives to the job', function () {
    $this->createTenant('acme');

    Tenant::identify('acme');
    Schema::connection('tenant')->create('notes', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
    $note = Note::create(['title' => 'tagged']);

    expect(horizonPayload(new ProcessNote($note))['tags'])->toBe(['tenant:acme', Note::class.':'.$note->id]);
});
