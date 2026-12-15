<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /** What the leaked-password service answers in tests ("SUFFIX:count" lines); empty = no password is known to be leaked. */
    protected string $pwnedResponse = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Tests never call the real leaked-password service.
        Http::fake(['api.pwnedpasswords.com/*' => fn () => Http::response($this->pwnedResponse)]);
    }
}
