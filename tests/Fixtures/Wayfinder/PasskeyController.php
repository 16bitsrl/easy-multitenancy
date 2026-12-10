<?php

namespace Bit16\EasyMultitenancy\Tests\Fixtures\Wayfinder;

class PasskeyController
{
    public function options(): string
    {
        return 'options';
    }

    public function destroy(string $passkey): string
    {
        return 'destroyed:'.$passkey;
    }
}
