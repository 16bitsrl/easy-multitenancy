<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Billable;

class BillableUser extends Model
{
    use Billable;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}
