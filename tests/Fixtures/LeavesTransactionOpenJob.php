<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Opens a transaction and fails before committing it: an application bug a
 * worker must survive.
 */
class LeavesTransactionOpenJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        DB::beginTransaction();
        Post::create(['title' => 'never committed']);

        throw new \RuntimeException('failed before commit');
    }
}
