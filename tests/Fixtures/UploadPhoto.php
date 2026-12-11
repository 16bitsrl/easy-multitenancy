<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Livewire\Component;
use Livewire\WithFileUploads;

class UploadPhoto extends Component
{
    use WithFileUploads;

    public $photo;

    public function render(): string
    {
        return <<<'BLADE'
            <div>@if ($photo) <img src="{{ $photo->temporaryUrl() }}"> @endif</div>
            BLADE;
    }
}
