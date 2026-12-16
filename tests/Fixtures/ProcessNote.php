<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A job carrying a model of the tenant, restored when the job runs.
 */
class ProcessNote implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public Note $note)
    {
    }

    public function handle(): void
    {
        $this->note->update(['title' => $this->note->title.' processed']);
    }
}
