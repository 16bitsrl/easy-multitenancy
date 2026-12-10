<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Bit16\EasyMultitenancy\Facades\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Sends a mail and a mail notification from the tenant it runs in.
 */
class SendTenantMail implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        $context = Tenant::current() ?? 'central';

        Mail::raw('Hello', fn ($message) => $message->to("mail-{$context}@example.com"));
        Notification::route('mail', "notification-{$context}@example.com")->notify(new TenantMailNotification());
    }
}
