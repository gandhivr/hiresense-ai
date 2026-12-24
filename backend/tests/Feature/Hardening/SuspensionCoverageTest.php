<?php

namespace Tests\Feature\Hardening;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Suspending an account leaves its sessions in place: EnsureActiveAccount ends each one on its
 * next request. That only holds if every signed-in route runs it, so this fails the moment one
 * doesn't, for example a route added outside the authenticated group.
 */
class SuspensionCoverageTest extends TestCase
{
    /** Signing out ends the session anyway, so it has to work for a suspended account too. */
    private const EXEMPT = ['api/v1/auth/logout'];

    public function test_every_signed_in_route_refuses_suspended_accounts(): void
    {
        $signedIn = 0;
        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $authenticated = collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth'));

            if (! $authenticated || in_array($route->uri(), self::EXEMPT, true)) {
                continue;
            }
            $signedIn++;

            if (! in_array('active', $middleware, true)) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertGreaterThan(30, $signedIn, 'The route list looks incomplete.');
        $this->assertSame([], $missing, 'These signed-in routes skip the suspension check: '.implode(', ', $missing));
    }
}
