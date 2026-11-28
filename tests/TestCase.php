<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests render real pages but do not need compiled CSS and JS.
        $this->withoutVite();

        // No test may reach a real gateway (or anything else). A request nobody faked fails loudly.
        Http::preventStrayRequests();
    }
}
