<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        // Loading photos and speech gives its request a minute. All tests run in one process, and theirs is not over then.
        set_time_limit(0);
    }
}
