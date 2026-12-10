<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\Seeders;

use Bit16\EasyMultitenancy\Tests\Fixtures\Post;
use Illuminate\Database\Seeder;

/**
 * Stores a link to a tenant page, generated as Filament resources do: the
 * tenant parameter is passed, empty when the panel has no tenancy of its own.
 */
class LinkingPostSeeder extends Seeder
{
    public function run(): void
    {
        Post::create(['title' => route('legacy', ['tenant' => null, 'item' => 5], false)]);
    }
}
