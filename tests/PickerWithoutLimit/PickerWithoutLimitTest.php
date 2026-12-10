<?php

it('does not limit the tenant picker when its attempts are set to 0', function () {
    $this->createTenant('acme');

    for ($attempt = 1; $attempt <= 25; $attempt++) {
        $this->post('/', ['tenant' => 'guess-'.$attempt])->assertRedirect('/');
    }

    $this->post('/', ['tenant' => 'acme'])->assertRedirect('/acme');
});
