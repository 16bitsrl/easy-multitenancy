<?php

namespace Bit16\EasyMultitenancy\Broadcasting;

/**
 * The user authorized on a presence channel of a tenant, as the driver signs
 * it: with the id of its tenant ("tenant@acme.1"). Everything else is the
 * user's.
 *
 * @internal
 */
class TenantMember
{
    public function __construct(protected object $user, protected string $prefix)
    {
    }

    public function getAuthIdentifierForBroadcasting(): string
    {
        $id = method_exists($this->user, 'getAuthIdentifierForBroadcasting')
            ? $this->user->getAuthIdentifierForBroadcasting()
            : (method_exists($this->user, 'getAuthIdentifier') ? $this->user->getAuthIdentifier() : null);

        return $this->prefix.(is_scalar($id) ? $id : '');
    }

    public function getAuthIdentifier(): string
    {
        return $this->getAuthIdentifierForBroadcasting();
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->user->{$method}(...$arguments);
    }

    public function __get(string $name): mixed
    {
        return $this->user->{$name};
    }

    public function __isset(string $name): bool
    {
        return isset($this->user->{$name});
    }
}
