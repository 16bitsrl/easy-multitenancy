<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\Seeders;

use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Database\Seeder;
use RuntimeException;

class FailingPostSeeder extends Seeder
{
    public function run(): void
    {
        Post::create(['title' => 'Written before the error']);

        throw new RuntimeException('The seeder broke.');
    }
}
