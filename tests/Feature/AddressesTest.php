<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\TestCase;

class AddressesTest extends TestCase
{
    /** An address written outside of the group for people who have signed in would be open to anybody. */
    public function test_every_address_but_these_asks_who_is_there(): void
    {
        $open = collect(Routes::getRoutes()->getRoutes())
            ->reject(fn (Route $route) => in_array('auth', $route->gatherMiddleware(), true))
            ->map(fn (Route $route) => $route->uri())->unique()->sort()->values()->all();
        // The assistant asks for its key, see McpController.
        $this->assertSame(['giris', 'mcp', 'qurasdirma', 'up'], $open);
    }
}
