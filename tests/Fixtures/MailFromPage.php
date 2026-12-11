<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Support\Facades\Mail;
use Livewire\Component;

class MailFromPage extends Component
{
    public function save(): void
    {
        Mail::raw('From '.(Tenant::current() ?? 'central'), fn ($message) => $message->to('customer@example.com')->subject('x'));
    }

    public function render(): string
    {
        return '<div>Mail</div>';
    }
}
