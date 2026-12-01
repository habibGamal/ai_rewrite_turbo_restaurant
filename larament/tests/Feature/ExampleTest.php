<?php

it('redirects home to admin panel', function () {
    $response = $this->get('/');

    $response->assertRedirect('/admin');
});
