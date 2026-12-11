<?php

namespace Bit16\EasyMultitenancy\Pulse;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Laravel\Pulse\Contracts\ResolvesUsers;

/**
 * The users of Laravel Pulse, kept central, with their tenant: the ids of
 * users repeat from one tenant database to another, so user 1 of acme is
 * "acme:1" and user 1 of globex "globex:1". The dashboard reads each user in
 * the database of its tenant.
 */
class TenantUsers implements ResolvesUsers
{
    /**
     * The users found by load(), by key.
     *
     * @var array<string, object{name: string, extra?: string, avatar?: string}>
     */
    protected array $found = [];

    public function __construct(protected ResolvesUsers $users)
    {
    }

    public function key(Authenticatable $user): int|string|null
    {
        $key = $this->users->key($user);
        $tenant = Tenant::current() ?? Tenant::tenantOfUser($user);

        return $key === null || $tenant === null ? $key : $tenant.':'.$key;
    }

    /**
     * @param  Collection<int, int|string|null>  $keys
     */
    public function load(Collection $keys): self
    {
        $byTenant = [];

        foreach ($keys as $key) {
            [$tenant, $id] = $this->split($key);
            $byTenant[$tenant ?? ''][(string) $key] = $id;
        }

        $this->found = [];

        foreach ($byTenant as $tenant => $ids) {
            $tenant === ''
                ? $this->loadUsers($ids)
                : $this->inTenant($tenant, fn () => $this->loadUsers($ids));
        }

        return $this;
    }

    public function find(int|string|null $key): object
    {
        return $this->found[(string) $key] ?? (object) ['name' => "ID: {$key}"];
    }

    /**
     * Pulse::user(): the fields of the users.
     */
    public function setFieldResolver(callable $resolver): self
    {
        if (method_exists($this->users, 'setFieldResolver')) {
            $this->users->setFieldResolver($resolver);
        }

        return $this;
    }

    /**
     * Load and find users in the current context.
     *
     * @param  array<string, int|string|null>  $ids  the ids by key
     */
    protected function loadUsers(array $ids): void
    {
        $users = (clone $this->users)->load(collect(array_values($ids)));

        foreach ($ids as $key => $id) {
            $this->found[$key] = $users->find($id);
        }
    }

    protected function inTenant(string $tenant, callable $callback): void
    {
        if (! Tenant::exists($tenant)) {
            return;
        }

        $giveBack = Tenant::leaveForAWhile();

        try {
            Tenant::identify($tenant);
            $callback();
        } finally {
            Tenant::forget();
            $giveBack();
        }
    }

    /**
     * @return array{0: ?string, 1: int|string|null}
     */
    protected function split(int|string|null $key): array
    {
        if (is_string($key) && preg_match('/^([^:]+):(.+)$/', $key, $parts) && Tenant::isValid($parts[1])) {
            return [$parts[1], $parts[2]];
        }

        return [null, $key];
    }
}
