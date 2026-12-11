<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

class SearchablePost extends Model
{
    use Searchable;

    protected $table = 'posts';

    protected $guarded = [];

    public $timestamps = false;
}
