<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A model with dates: serializing it needs its connection.
 *
 * @property int $id
 * @property string $title
 */
class Note extends Model
{
    protected $guarded = [];
}
