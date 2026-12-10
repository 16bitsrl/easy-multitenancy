<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class OrderQueued implements ShouldBroadcast
{
    public function __construct(public int $order)
    {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('orders.'.$this->order);
    }
}
