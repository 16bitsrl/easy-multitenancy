<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

/**
 * A full-page component with a property named like the tenant parameter, as
 * the tenant registration page of Filament ("public ?Model $tenant").
 */
class RegisterTeam extends Component
{
    public ?Model $tenant = null;

    public string $savedIn = '';

    public function save(): void
    {
        $this->savedIn = (string) Tenant::current();
    }

    public function render(): string
    {
        return '<div>Register a team, saved in: {{ $savedIn }}</div>';
    }
}
