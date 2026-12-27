<?php

it('menjawab 200 di rute kesehatan /up', function () {
    $this->get('/up')->assertOk();
});

it('mengalihkan halaman awal ke panel admin', function () {
    $this->get('/')->assertRedirect('/admin');
});
