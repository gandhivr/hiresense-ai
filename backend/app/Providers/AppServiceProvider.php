<?php

namespace App\Providers;

use App\Models\User;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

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

        // Assessment answers save as the candidate types or clicks (Phase 10): generous, but a limit.
        RateLimiter::for('answers', fn (Request $request) => Limit::perMinute(180)->by($perUser($request, 'ans')));
        // What a monitored test page noticed, sent in small batches (Phase 10b).
        RateLimiter::for('monitoring', fn (Request $request) => Limit::perMinute(60)->by($perUser($request, 'mon')));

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

        // Emails that send a link: "forgot my password" and "send the confirmation link again".
        // Per address and per person, so nobody can fill one inbox; per IP, so one machine can't
        // spray many addresses. Laravel adds its own minute between two reset emails to one account.
        RateLimiter::for('email-links', function (Request $request) {
            $email = Str::lower((string) ($request->user()?->email ?? $request->input('email')));

            return [
                Limit::perHour(5)->by('to|'.$email),
                Limit::perMinute(5)->by('ip-m|'.$request->ip()),
                Limit::perHour(30)->by('ip-h|'.$request->ip()),
            ];
        });
        // Using a link from an email: a reset token or a confirmation link. Per IP: the visitor
        // isn't signed in, and tokens are long random strings, so this only blunts scripts.
        RateLimiter::for('email-tokens', fn (Request $request) => Limit::perMinute(10)->by('t|'.$request->ip()));
        // Account changes that need the current password (new password, deleting the account), so
        // also a brake on guessing it from a session left open.
        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(6)->by($perUser($request, 'acct')));
        // "Download my data" builds a zip of everything the account holds.
        RateLimiter::for('export', fn (Request $request) => Limit::perMinutes(10, 3)->by($perUser($request, 'exp')));

        // One rule for every new password: registering, changing it and resetting it.
        Password::defaults(fn () => Password::min(8)->max(255));

        // Links in emails open the React app, which calls the API (routes/api.php).
        ResetPassword::createUrlUsing(fn (User $user, string $token) => config('hiresense.frontend_url')
            .'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]));
        VerifyEmail::createUrlUsing(function (User $user) {
            // Signed without the host: the app may sit behind a proxy that reaches Laravel under
            // another name. The API checks it with the `signed:relative` middleware.
            $signed = URL::temporarySignedRoute('verification.verify', now()->addMinutes((int) config('auth.verification.expire', 1440)), [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
            ], absolute: false);
            parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

            return config('hiresense.frontend_url').'/verify-email?'.http_build_query([
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
                'expires' => $query['expires'] ?? '',
                'signature' => $query['signature'] ?? '',
            ]);
        });

        // API docs (dedoc/scramble, at /docs/api while APP_ENV=local): a relative server, so the
        // exported docs/openapi/backend-api.json fits wherever the app is served.
        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $openApi->servers = [Server::make('/api/v1')->setDescription('The same address as the web app')];
        });
    }
}
