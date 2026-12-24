<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Signing in: 5 tries a minute for one email from one address slows password guessing;
        // 20 a minute from one address, whatever the email, slows trying many accounts.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('email|'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by('ip|'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(10)->by('m|'.$request->ip()),
            Limit::perHour(30)->by('h|'.$request->ip()),
        ]);

        // Limits per signed-in person. Each Limit needs its own key, or they share one counter.
        $perUser = fn (Request $request, string $window) => $window.'|'.($request->user()?->id ?? $request->ip());

        // Storing PDFs: uploads and replacements.
        RateLimiter::for('uploads', fn (Request $request) => [
            Limit::perMinute(10)->by($perUser($request, 'm')),
            Limit::perDay(60)->by($perUser($request, 'd')),
        ]);

        // Anything that asks the AI service to read a resume or calculate an estimate.
        RateLimiter::for('analysis', fn (Request $request) => [
            Limit::perMinute(20)->by($perUser($request, 'm')),
            Limit::perDay(300)->by($perUser($request, 'd')),
        ]);

        // A baseline for every API request, reads included: far above what the app itself sends
        // (a page makes a handful of requests), low enough to slow down scraping and scripts.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($perUser($request, 'm')));

        // Ordinary changes: job postings, job targets, skill corrections, stages, notes, deletions,
        // withdrawals and edits to AI-written text.
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute(60)->by($perUser($request, 'm')));

        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(120)->by($perUser($request, 'm')));

        // AI writing runs a language model on every request, which is slow on a local model and
        // costs money on a hosted one. Shared by all AI-writing endpoints, per user.
        RateLimiter::for('ai', function (Request $request) {
            $key = 'ai|'.($request->user()?->id ?? $request->ip());
            $message = fn (string $when) => fn () => response()->json(['message' => "You’ve asked for a lot of AI writing. Try again {$when}."], 429);

            return [
                Limit::perMinute(6)->by($key.'|m')->response($message('in a minute')),
                Limit::perDay(60)->by($key.'|d')->response($message('tomorrow')),
            ];
        });

        // API docs (dedoc/scramble, at /docs/api while APP_ENV=local): a relative server, so the
        // exported docs/openapi/backend-api.json fits wherever the app is served.
        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $openApi->servers = [Server::make('/api/v1')->setDescription('The same address as the web app')];
        });
    }
}
