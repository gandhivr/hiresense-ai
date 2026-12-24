<?php

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Sanctum SPA auth: session cookies + CSRF for requests from the React app's origin.
        $middleware->statefulApi();

        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'active' => EnsureActiveAccount::class,
        ]);

        // Behind a reverse proxy (nginx in Docker), trust it for the client's IP address, which
        // rate limits and the activity log use. Read from the real environment: set
        // TRUSTED_PROXIES only where Laravel can't be reached except through that proxy.
        $proxies = getenv('TRUSTED_PROXIES');
        if (is_string($proxies) && trim($proxies) !== '') {
            $middleware->trustProxies(at: trim($proxies) === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // There is no server-rendered login page. A signed-out API request (for example a PDF
        // link opened without a session) gets a JSON 401, not a redirect to a missing route.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The API always answers in JSON (401/403/404/422), never with HTML or redirects.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // An email link (confirm your address) that is too old or was cut short when copied.
        $exceptions->render(fn (InvalidSignatureException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'This link has expired or isn’t complete. Ask for a new one from your account page.'], 403)
            : null);

        // 429: say how long to wait, in words, instead of "Too Many Attempts.".
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $headers = $e->getHeaders();
            $seconds = max(1, (int) ($headers['Retry-After'] ?? 60));
            $wait = match (true) {
                $seconds <= 90 => 'a minute',
                $seconds <= 3600 => ((int) ceil($seconds / 60)).' minutes',
                default => 'a few hours',
            };
            $message = $request->is('api/v1/auth/login')
                ? "Too many sign-in attempts. Wait {$wait}, then try again."
                : "Too many requests. Wait {$wait}, then try again.";

            return response()->json(['message' => $message, 'retry_after' => $seconds], 429, $headers);
        });
    })->create();
