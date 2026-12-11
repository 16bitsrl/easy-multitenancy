<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Laravel\Sanctum\HasApiTokens;

class ApiUser extends User
{
    use HasApiTokens;

    protected $table = 'users';

    protected $guarded = [];
}
