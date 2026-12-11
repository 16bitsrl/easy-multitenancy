<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Engines\NullEngine;

/**
 * A search engine keeping its indexes in memory, by name. Like engines that
 * keep files (TNTSearch), it reads where they are when it is created.
 */
class RecordingSearchEngine extends NullEngine
{
    /** @var array<string, array<int, string>> */
    public static array $indexes = [];

    public function __construct(public string $createdWithPrefix)
    {
    }

    public function update($models)
    {
        foreach ($models as $model) {
            static::$indexes[$this->createdWithPrefix.'|'.$model->searchableAs()][] = $model->getAttribute('title');
        }
    }

    public function flush($model)
    {
        /** @var Model $model */
        unset(static::$indexes[$this->createdWithPrefix.'|'.$model->searchableAs()]);
    }
}
