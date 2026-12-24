<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Kunci data pribadi diisi acak, supaya tes modul lain tidak perlu mengaturnya sendiri. */
    protected function setUp(): void
    {
        parent::setUp();

        config(['pii' => array_map(
            fn () => 'base64:'.base64_encode(random_bytes(32)),
            ['key' => 0, 'previous_keys' => 0, 'index_key' => 0],
        )]);
    }
}
