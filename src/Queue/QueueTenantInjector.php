<?php

namespace Bit16\EasyMultitenancy\Queue;

use Bit16\EasyMultitenancy\Managers\ContainerScopes;
use Bit16\EasyMultitenancy\Exceptions\TenantNotFoundException;
use Bit16\EasyMultitenancy\Facades\Tenant;
use Bit16\EasyMultitenancy\Monitoring\TenantTags;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionClass;

class QueueTenantInjector
{
    /**
     * Tenant that was active before each job in progress started, keyed by the
     * job instance, so it can be restored once the job is done. This keeps a
     * worker from leaking a tenant into the next job, and a sync job from
     * dropping the tenant of the request that dispatched it.
     *
     * @var array<int, string|null>
     */
    protected array $previousTenants = [];

    /**
     * Tenant of each job in progress whose tenant no longer exists, keyed by
     * the job instance, until strict mode fails it.
     *
     * @var array<int, string>
     */
    protected array $missingTenants = [];

    /**
     * The instances the container had before a job entered its tenant, by
     * job (see ContainerScopes::forgetInstancesOfTheApp()).
     *
     * @var array<int, array<string, true>>
     */
    protected array $instancesBefore = [];

    /**
     * Determine if the current tenant should be injected into the job payload.
     *
     * Runs from the queue's payload hook, before the job is serialized: the
     * payload's "command" is still the job object at this point.
     *
     * @param  array<string, mixed>  $payload
     */
    public function shouldInjectTenant(array $payload): bool
    {
        if (! config('easy-multitenancy.queue.tenant_aware', true)) {
            return false;
        }

        if (! Tenant::current()) {
            return false;
        }

        $command = $payload['data']['command'] ?? null;

        if (! is_object($command)) {
            return false;
        }

        foreach ($this->jobTargets($command) as $target) {
            if ($this->isExcluded($target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a job is kept out of tenants: listed in queue.excluded_jobs or
     * queue.excluded_patterns, implementing queue.exclusion_interface
     * (GlobalJob), or with $tenantAware = false. A class name (a scheduled
     * job, a queued listener) is judged by its default $tenantAware.
     */
    public function isExcluded(object|string $job): bool
    {
        $interface = config('easy-multitenancy.queue.exclusion_interface');

        if ($this->isJobClassExcluded(is_object($job) ? $job::class : $job)
            || (is_string($interface) && $interface !== '' && is_a($job, $interface, true))) {
            return true;
        }

        $tenantAware = match (true) {
            is_object($job) => property_exists($job, 'tenantAware') ? $job->tenantAware : null,
            class_exists($job) => (new ReflectionClass($job))->getDefaultProperties()['tenantAware'] ?? null,
            default => null,
        };

        return $tenantAware === false;
    }

    /**
     * The job itself plus what it wraps: queued mailables, notifications,
     * listeners and broadcast events are pushed inside framework job classes,
     * so exclusions must also apply to the wrapped class.
     *
     * @return array<int, object|string>
     */
    protected function jobTargets(object $command): array
    {
        $inner = match (true) {
            $command instanceof SendQueuedMailable => $command->mailable,
            $command instanceof SendQueuedNotifications => $command->notification,
            $command instanceof CallQueuedListener => $command->class,
            $command instanceof BroadcastEvent => $command->event,
            default => null,
        };

        return $inner === null ? [$command] : [$command, $inner];
    }

    protected function isJobClassExcluded(string $jobClass): bool
    {
        return in_array($jobClass, (array) config('easy-multitenancy.queue.excluded_jobs', []), true)
            || Str::is(array_filter((array) config('easy-multitenancy.queue.excluded_patterns', []), 'is_string'), $jobClass);
    }

    /**
     * Inject the current tenant id into the job payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function injectTenant(array $payload): array
    {
        $tenantId = Tenant::current();
        $payload['tenant_id'] = $tenantId;
        $payload = TenantTags::addToPayload($payload);

        if (config('easy-multitenancy.queue.debug_logging', false)) {
            Log::debug('Injected tenant into job payload', [
                'tenant_id' => $tenantId,
                'job' => $payload['displayName'] ?? 'unknown',
                'queue' => $payload['queue'] ?? 'default',
            ]);
        }

        return $payload;
    }

    /**
     * Set up the tenant context before a job runs: the job's tenant when it
     * carries one, the central context otherwise.
     *
     * In strict mode a job whose tenant no longer exists is failed before its
     * body runs (see failJobWithoutTenant()); otherwise it runs in the central
     * context.
     */
    public function beginJob(Job $job): void
    {
        $this->previousTenants[spl_object_id($job)] = Tenant::current();

        $payload = $job->payload();
        $tenantId = config('easy-multitenancy.queue.tenant_aware', true)
            ? ($payload['tenant_id'] ?? null)
            : null;

        // The tenant is left only for the job: a sync job comes back to it,
        // into the transaction it may have been dispatched from.
        if (empty($tenantId)) {
            $this->leaveTenant(keepOpenTransaction: true);

            return;
        }

        if (! Tenant::exists($tenantId)) {
            Log::warning('Job queued for non-existent tenant', [
                'tenant_id' => $tenantId,
                'job' => $payload['displayName'] ?? 'unknown',
            ]);

            $this->leaveTenant(keepOpenTransaction: true);

            if (config('easy-multitenancy.queue.strict_mode', true)) {
                $this->missingTenants[spl_object_id($job)] = $tenantId;
            }

            return;
        }

        if (Tenant::current() !== $tenantId) {
            // The app's singletons the job resolves in its tenant are its
            // tenant's: dropped once it ends (see endJob()).
            $this->instancesBefore[spl_object_id($job)] = app(ContainerScopes::class)->instances();

            Tenant::identify($tenantId);
        }

        if (config('easy-multitenancy.queue.debug_logging', false)) {
            Log::debug('Restored tenant context for job', [
                'tenant_id' => $tenantId,
                'job' => $payload['displayName'] ?? 'unknown',
            ]);
        }
    }

    /**
     * Strict mode: fail a job whose tenant no longer exists, before its body
     * runs. Called after every other "before job" listener, so the worker has
     * already recorded when the job started: it reports how long the job ran
     * when it fails.
     *
     * @throws TenantNotFoundException
     */
    public function failJobWithoutTenant(Job $job): void
    {
        $key = spl_object_id($job);

        if (! isset($this->missingTenants[$key])) {
            return;
        }

        $exception = new TenantNotFoundException($this->missingTenants[$key]);
        unset($this->missingTenants[$key]);

        $job->fail($exception);

        throw $exception;
    }

    /**
     * Restore the tenant context that was active before the job started. Safe
     * to call for every outcome event of the same job: only the first call
     * does anything.
     */
    public function endJob(Job $job): void
    {
        $key = spl_object_id($job);

        unset($this->missingTenants[$key]);

        if (isset($this->instancesBefore[$key])) {
            app(ContainerScopes::class)->forgetInstancesOfTheApp($this->instancesBefore[$key]);
            unset($this->instancesBefore[$key]);
        }

        if (! array_key_exists($key, $this->previousTenants)) {
            return;
        }

        $previous = $this->previousTenants[$key];
        unset($this->previousTenants[$key]);

        if (Tenant::current() === $previous) {
            return;
        }

        if ($previous === null) {
            $this->leaveTenant();
        } else {
            // Back to the tenant of the request (or job) that ran this one
            // synchronously, with what it configured.
            Tenant::resume($previous);
        }
    }

    protected function leaveTenant(bool $keepOpenTransaction = false): void
    {
        if (! Tenant::current()) {
            return;
        }

        if (config('easy-multitenancy.queue.debug_logging', false)) {
            Log::debug('Cleaned up tenant context around job', [
                'tenant_id' => Tenant::current(),
            ]);
        }

        Tenant::forget($keepOpenTransaction);
    }
}
