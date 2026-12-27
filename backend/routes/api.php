<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\OverviewController;
use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\AiGenerationController;
use App\Http\Controllers\Api\V1\AnalysisController;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AssessmentAiController;
use App\Http\Controllers\Api\V1\AssessmentController;
use App\Http\Controllers\Api\V1\AssessmentRoundController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\JobPostingController;
use App\Http\Controllers\Api\V1\JobTargetController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\PreparedQuestionController;
use App\Http\Controllers\Api\V1\QuestionBankController;
use App\Http\Controllers\Api\V1\QuestionDraftController;
use App\Http\Controllers\Api\V1\RecruiterApplicationController;
use App\Http\Controllers\Api\V1\RecruiterAssessmentController;
use App\Http\Controllers\Api\V1\RecruiterJobController;
use App\Http\Controllers\Api\V1\RoundDraftController;
use App\Http\Controllers\Api\V1\ResumeController;
use App\Http\Controllers\Api\V1\ResumeSkillController;
use App\Http\Controllers\Api\V1\SiteController;
use App\Http\Controllers\Api\V1\SkillController;
use Illuminate\Support\Facades\Route;

/*
| HireSense API v1. All routes are prefixed with /api (by Laravel) + /v1 (here).
| Auth is Sanctum SPA session auth: the React app calls GET /sanctum/csrf-cookie first.
| Role middleware is a coarse gate; ownership is enforced by Policies in the controllers.
| 'active' signs out a suspended account on its next request.
| Every route has the 'api' baseline limit; changes also have a named one (login, register,
| email-links, email-tokens, account, export, uploads, analysis, writes, answers, ai, admin), all defined
| in AppServiceProvider. A 429 answers with how long to wait (bootstrap/app.php).
| tests/Feature/Hardening/RateLimitTest checks the coverage.
*/

Route::prefix('v1')->middleware('throttle:api')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

        // Links from emails, used without signing in (Phase 9). Answers never say whether an
        // account uses an address.
        Route::post('forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:email-links');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:email-tokens');
        Route::post('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->whereNumber('id')->where('hash', '[0-9a-f]{40}')
            ->middleware(['throttle:email-tokens', 'signed:relative'])
            ->name('verification.verify');
    });

    // For the privacy page: contact, retention, where AI writing runs. Nothing about any account.
    Route::get('site', SiteController::class);

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('me', [AuthController::class, 'me']);

        // Your own account, for every role (Phase 9).
        Route::get('account', [AccountController::class, 'show']);
        Route::patch('account', [AccountController::class, 'update'])->middleware('throttle:writes');
        Route::put('account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:account');
        Route::post('account/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:email-links');
        Route::get('account/export', [AccountController::class, 'export'])->middleware('throttle:export');
        Route::delete('account', [AccountController::class, 'destroy'])->middleware('throttle:account');

        // Shared reads
        Route::get('skills', [SkillController::class, 'index'])->middleware('throttle:60,1');
        Route::get('jobs', [JobPostingController::class, 'index']);
        Route::get('jobs/{job}', [JobPostingController::class, 'show'])->whereNumber('job');

        // Candidate
        Route::middleware('role:candidate')->group(function () {
            Route::get('candidate/dashboard', [DashboardController::class, 'candidate']);

            Route::get('resumes', [ResumeController::class, 'index']);
            Route::post('resumes', [ResumeController::class, 'store'])->middleware('throttle:uploads');
            Route::get('resumes/{resume}', [ResumeController::class, 'show'])->whereNumber('resume');
            Route::get('resumes/{resume}/file', [ResumeController::class, 'file'])->whereNumber('resume');
            Route::post('resumes/{resume}/replace', [ResumeController::class, 'replace'])->whereNumber('resume')->middleware('throttle:uploads');
            Route::post('resumes/{resume}/parse', [ResumeController::class, 'parse'])->whereNumber('resume')->middleware('throttle:analysis');
            Route::delete('resumes/{resume}', [ResumeController::class, 'destroy'])->whereNumber('resume')->middleware('throttle:writes');

            // Reviewing the skills read from a resume. scopeBindings: the skill must belong to that resume.
            Route::scopeBindings()->group(function () {
                Route::post('resumes/{resume}/skills', [ResumeSkillController::class, 'store'])->whereNumber('resume')->middleware('throttle:writes');
                Route::post('resumes/{resume}/skills/restore', [ResumeSkillController::class, 'restoreAll'])->whereNumber('resume')->middleware('throttle:writes');
                Route::patch('resumes/{resume}/skills/{skill}', [ResumeSkillController::class, 'update'])->whereNumber(['resume', 'skill'])->middleware('throttle:writes');
                Route::delete('resumes/{resume}/skills/{skill}', [ResumeSkillController::class, 'destroy'])->whereNumber(['resume', 'skill'])->middleware('throttle:writes');
            });

            Route::get('job-targets', [JobTargetController::class, 'index']);
            Route::post('job-targets', [JobTargetController::class, 'store'])->middleware('throttle:writes');
            Route::delete('job-targets/{job}', [JobTargetController::class, 'destroy'])->whereNumber('job')->middleware('throttle:writes');

            Route::get('analyses', [AnalysisController::class, 'index']);
            Route::post('analyses', [AnalysisController::class, 'store'])->middleware('throttle:analysis');
            Route::get('analyses/{analysis}', [AnalysisController::class, 'show'])->whereNumber('analysis');
            Route::delete('analyses/{analysis}', [AnalysisController::class, 'destroy'])->whereNumber('analysis')->middleware('throttle:writes');

            Route::post('jobs/{job}/applications', [ApplicationController::class, 'store'])->whereNumber('job')->middleware('throttle:analysis');
            Route::get('applications', [ApplicationController::class, 'index']);
            Route::get('applications/{application}', [ApplicationController::class, 'show'])->whereNumber('application');
            Route::post('applications/{application}/withdraw', [ApplicationController::class, 'withdraw'])->whereNumber('application')->middleware('throttle:writes');

            // AI writing (Phase 6). Throttled tightly: each request runs a language model.
            Route::post('analyses/{analysis}/interview-questions', [AiGenerationController::class, 'storeInterview'])->whereNumber('analysis')->middleware('throttle:ai');
            Route::post('analyses/{analysis}/suggestions', [AiGenerationController::class, 'storeSuggestions'])->whereNumber('analysis')->middleware('throttle:ai');
            Route::get('analyses/{analysis}/ai', [AiGenerationController::class, 'forAnalysis'])->whereNumber('analysis');
            Route::get('interview-sets', [AiGenerationController::class, 'interviewSets']);
            Route::patch('ai/generations/{generation}', [AiGenerationController::class, 'update'])->whereNumber('generation')->middleware('throttle:writes');
            Route::delete('ai/generations/{generation}', [AiGenerationController::class, 'destroy'])->whereNumber('generation')->middleware('throttle:writes');
            Route::patch('ai/generations/{generation}/questions/{question}', [AiGenerationController::class, 'practice'])
                ->whereNumber(['generation', 'question'])->scopeBindings()->middleware('throttle:writes');

            // Assessments (Phase 10): invitations, and taking one against the server's timer.
            Route::get('assessments', [AssessmentController::class, 'index']);
            Route::get('assessments/{attempt}', [AssessmentController::class, 'show'])->whereNumber('attempt');
            Route::post('assessments/{attempt}/start', [AssessmentController::class, 'start'])->whereNumber('attempt')->middleware('throttle:writes');
            Route::put('assessments/{attempt}/answers/{position}', [AssessmentController::class, 'saveAnswer'])->whereNumber(['attempt', 'position'])->middleware('throttle:answers');
            Route::post('assessments/{attempt}/open', [AssessmentController::class, 'open'])->whereNumber('attempt')->middleware('throttle:monitoring');
            Route::post('assessments/{attempt}/events', [AssessmentController::class, 'events'])->whereNumber('attempt')->middleware('throttle:monitoring');
            // The interview round gives one question at a time.
            Route::post('assessments/{attempt}/next', [AssessmentController::class, 'next'])->whereNumber('attempt')->middleware('throttle:answers');
            Route::post('assessments/{attempt}/submit', [AssessmentController::class, 'submit'])->whereNumber('attempt')->middleware('throttle:writes');
        });

        // AI writing: status for every signed-in user; a generation for whoever may see it (AiGenerationPolicy).
        Route::get('ai/status', [AiGenerationController::class, 'status'])->middleware('throttle:60,1');
        Route::get('ai/generations/{generation}', [AiGenerationController::class, 'show'])->whereNumber('generation');

        // Applications, for the candidate who sent one or the job's hiring team (ApplicationPolicy).
        Route::get('applications/{application}/resume', [ApplicationController::class, 'resume'])->whereNumber('application');
        Route::post('applications/{application}/analysis', [ApplicationController::class, 'retryAnalysis'])->whereNumber('application')->middleware('throttle:analysis');

        // Recruiter
        Route::middleware('role:recruiter')->group(function () {
            Route::get('recruiter/dashboard', [DashboardController::class, 'recruiter']);
            Route::get('recruiter/jobs', [RecruiterJobController::class, 'index']);

            Route::middleware('throttle:writes')->group(function () {
                Route::post('jobs', [RecruiterJobController::class, 'store']);
                Route::put('jobs/{job}', [RecruiterJobController::class, 'update'])->whereNumber('job');
                Route::post('jobs/{job}/publish', [RecruiterJobController::class, 'publish'])->whereNumber('job');
                Route::post('jobs/{job}/close', [RecruiterJobController::class, 'close'])->whereNumber('job');
                Route::delete('jobs/{job}', [RecruiterJobController::class, 'destroy'])->whereNumber('job');
            });

            Route::get('recruiter/jobs/{job}/applications', [RecruiterApplicationController::class, 'index'])->whereNumber('job');
            Route::get('recruiter/applications/{application}', [RecruiterApplicationController::class, 'show'])->whereNumber('application');
            Route::patch('applications/{application}/status', [RecruiterApplicationController::class, 'updateStage'])->whereNumber('application')->middleware('throttle:writes');
            Route::post('applications/{application}/notes', [RecruiterApplicationController::class, 'storeNote'])->whereNumber('application')->middleware('throttle:writes');
            Route::post('recruiter/applications/{application}/summary', [AiGenerationController::class, 'storeSummary'])->whereNumber('application')->middleware('throttle:ai');

            // AI help with a submitted assessment (Phase 10c): suggested marks, and notes on how it went.
            Route::post('recruiter/assessments/{attempt}/suggest-marks', [AssessmentAiController::class, 'suggestMarks'])->whereNumber('attempt')->middleware('throttle:ai');
            Route::post('recruiter/assessments/{attempt}/summary', [AssessmentAiController::class, 'summary'])->whereNumber('attempt')->middleware('throttle:ai');

            // Drafted questions (Phase 10d), for the bank or for one applicant's interview. A person adds each one.
            Route::get('recruiter/questions/drafts', [QuestionDraftController::class, 'latest']);
            Route::post('recruiter/questions/drafts', [QuestionDraftController::class, 'storeForBank'])->middleware('throttle:ai');
            Route::post('recruiter/applications/{application}/rounds/{round}/drafts', [QuestionDraftController::class, 'storeForInterview'])
                ->whereNumber(['application', 'round'])->middleware('throttle:ai');
            Route::patch('recruiter/drafts/{generation}', [QuestionDraftController::class, 'update'])->whereNumber('generation')->middleware('throttle:writes');

            // Whole rounds drafted from the job (Phase 11). A person approves each one.
            Route::get('recruiter/jobs/{job}/round-drafts', [RoundDraftController::class, 'index'])->whereNumber('job');
            Route::post('recruiter/jobs/{job}/round-drafts', [RoundDraftController::class, 'store'])->whereNumber('job')->middleware('throttle:ai');
            Route::middleware('throttle:writes')->group(function () {
                Route::put('recruiter/round-drafts/{generation}/questions/{index}', [RoundDraftController::class, 'updateQuestion'])->whereNumber(['generation', 'index']);
                Route::post('recruiter/round-drafts/{generation}/approve', [RoundDraftController::class, 'approve'])->whereNumber('generation');
                Route::delete('recruiter/round-drafts/{generation}', [RoundDraftController::class, 'destroy'])->whereNumber('generation');
            });

            // Assessments (Phase 10): the question bank, a job's rounds, invitations and marking.
            Route::get('recruiter/questions', [QuestionBankController::class, 'index']);
            Route::get('recruiter/jobs/{job}/rounds', [AssessmentRoundController::class, 'index'])->whereNumber('job');
            Route::get('recruiter/applications/{application}/assessments', [RecruiterAssessmentController::class, 'forApplication'])->whereNumber('application');
            Route::get('recruiter/assessments/{attempt}', [RecruiterAssessmentController::class, 'show'])->whereNumber('attempt');
            Route::get('recruiter/applications/{application}/rounds/{round}/questions', [PreparedQuestionController::class, 'index'])->whereNumber(['application', 'round']);
            Route::middleware('throttle:writes')->group(function () {
                Route::post('recruiter/questions', [QuestionBankController::class, 'store']);
                Route::post('recruiter/questions/samples', [QuestionBankController::class, 'samples']);
                Route::put('recruiter/questions/{question}', [QuestionBankController::class, 'update'])->whereNumber('question');
                Route::delete('recruiter/questions/{question}', [QuestionBankController::class, 'destroy'])->whereNumber('question');
                Route::post('recruiter/jobs/{job}/rounds', [AssessmentRoundController::class, 'store'])->whereNumber('job');
                Route::put('recruiter/jobs/{job}/rounds/order', [AssessmentRoundController::class, 'reorder'])->whereNumber('job');
                Route::put('recruiter/rounds/{round}', [AssessmentRoundController::class, 'update'])->whereNumber('round');
                Route::delete('recruiter/rounds/{round}', [AssessmentRoundController::class, 'destroy'])->whereNumber('round');
                Route::post('recruiter/applications/{application}/rounds/{round}/questions', [PreparedQuestionController::class, 'store'])->whereNumber(['application', 'round']);
                Route::put('recruiter/applications/{application}/rounds/{round}/questions/order', [PreparedQuestionController::class, 'reorder'])->whereNumber(['application', 'round']);
                Route::put('recruiter/prepared-questions/{question}', [PreparedQuestionController::class, 'update'])->whereNumber('question');
                Route::delete('recruiter/prepared-questions/{question}', [PreparedQuestionController::class, 'destroy'])->whereNumber('question');
                Route::post('recruiter/applications/{application}/assessments', [RecruiterAssessmentController::class, 'invite'])->whereNumber('application');
                Route::delete('recruiter/assessments/{attempt}', [RecruiterAssessmentController::class, 'cancel'])->whereNumber('attempt');
                Route::put('recruiter/assessments/{attempt}/answers/{position}/marks', [RecruiterAssessmentController::class, 'mark'])->whereNumber(['attempt', 'position']);
            });
        });

        // Admin: health, accounts and the activity log. Admins never see resumes, analyses or notes.
        Route::middleware(['role:admin', 'throttle:admin'])->prefix('admin')->group(function () {
            Route::get('overview', OverviewController::class);
            Route::get('users', [AdminUserController::class, 'index']);
            Route::patch('users/{user}', [AdminUserController::class, 'update'])->whereNumber('user');
            Route::get('audit-logs', [AuditLogController::class, 'index']);
        });
    });
});
