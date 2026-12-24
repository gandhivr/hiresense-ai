<?php

namespace App\Support\OpenApi;

use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\SecurityScheme;

/**
 * Tells the API docs (dedoc/scramble) how signed-in routes are protected: Sanctum's SPA session
 * cookie, not a bearer token. Routes without `auth:*` middleware are documented as public.
 * A class, not an object in config/scramble.php, so `php artisan config:cache` still works.
 */
class SessionCookieSecurity extends MiddlewareAuthSecurityStrategy
{
    public function __construct()
    {
        parent::__construct(
            ['auth', 'auth:*'],
            SecurityScheme::apiKey('cookie', (string) config('session.cookie'))
                ->as('session')
                ->setDescription('The session cookie Laravel sets after `POST /auth/login`. Browsers send it with every request; see the overview for the CSRF steps.'),
        );
    }
}
