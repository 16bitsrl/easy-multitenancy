<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Livewire\Component;

class SaveInTenant extends Component
{
    public string $savedIn = '';

    public function save(): void
    {
        $this->savedIn = (string) Tenant::current();
    }

    public function render(): string
    {
        return '<div>Saved in: {{ $savedIn }}</div>';
    }
}
