<?php

namespace App\Enums;

/** Everything the activity log records. The value is stored; the label is what an admin reads. */
enum AuditAction: string
{
    case Registered = 'auth.registered';
    case LoggedIn = 'auth.login';
    case LoginFailed = 'auth.login_failed';
    case LoggedOut = 'auth.logout';
    case PasswordResetRequested = 'auth.password_reset_requested';
    case PasswordReset = 'auth.password_reset';
    case PasswordChanged = 'auth.password_changed';
    case EmailVerified = 'auth.email_verified';
    case ProfileUpdated = 'account.profile_updated';
    case AccountExported = 'account.exported';
    case AccountDeleted = 'account.deleted';

    case ResumeUploaded = 'resume.uploaded';
    case ResumeReplaced = 'resume.replaced';
    case ResumeDeleted = 'resume.deleted';

    case AnalysisRequested = 'analysis.requested';

    case ApplicationSubmitted = 'application.submitted';
    case ApplicationWithdrawn = 'application.withdrawn';
    case ApplicationStageChanged = 'application.stage_changed';
    case ApplicationNoteAdded = 'application.note_added';
    case ApplicationResumeViewed = 'application.resume_viewed';

    case JobCreated = 'job.created';
    case JobUpdated = 'job.updated';
    case JobPublished = 'job.published';
    case JobClosed = 'job.closed';
    case JobDeleted = 'job.deleted';

    case AiRequested = 'ai.requested';

    case QuestionSaved = 'assessment.question_saved';
    case QuestionDeleted = 'assessment.question_deleted';
    case RoundSaved = 'assessment.round_saved';
    case RoundDeleted = 'assessment.round_deleted';
    case InterviewPrepared = 'assessment.interview_prepared';
    case AssessmentInvited = 'assessment.invited';
    case AssessmentCancelled = 'assessment.cancelled';
    case AssessmentStarted = 'assessment.started';
    case AssessmentSubmitted = 'assessment.submitted';
    case AssessmentMarked = 'assessment.marked';

    case UserSuspended = 'admin.user_suspended';
    case UserReactivated = 'admin.user_reactivated';
    case AdminCreated = 'admin.admin_created';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Created an account',
            self::LoggedIn => 'Signed in',
            self::LoginFailed => 'Sign-in failed',
            self::LoggedOut => 'Signed out',
            self::PasswordResetRequested => 'Asked for a password reset link',
            self::PasswordReset => 'Chose a new password from an email link',
            self::PasswordChanged => 'Changed their password',
            self::EmailVerified => 'Confirmed their email address',
            self::ProfileUpdated => 'Changed their name',
            self::AccountExported => 'Downloaded their data',
            self::AccountDeleted => 'Deleted their account',
            self::ResumeUploaded => 'Uploaded a resume',
            self::ResumeReplaced => 'Replaced a resume file',
            self::ResumeDeleted => 'Deleted a resume',
            self::AnalysisRequested => 'Started a match analysis',
            self::ApplicationSubmitted => 'Applied to a job',
            self::ApplicationWithdrawn => 'Withdrew an application',
            self::ApplicationStageChanged => 'Moved an application',
            self::ApplicationNoteAdded => 'Added a note',
            self::ApplicationResumeViewed => 'Opened an applicant’s resume',
            self::JobCreated => 'Created a job',
            self::JobUpdated => 'Edited a job',
            self::JobPublished => 'Published a job',
            self::JobClosed => 'Closed a job',
            self::JobDeleted => 'Deleted a job',
            self::AiRequested => 'Asked for AI writing',
            self::QuestionSaved => 'Saved a question in the question bank',
            self::QuestionDeleted => 'Deleted a question from the question bank',
            self::RoundSaved => 'Saved an assessment round',
            self::RoundDeleted => 'Removed an assessment round',
            self::InterviewPrepared => 'Changed an applicant’s interview questions',
            self::AssessmentInvited => 'Invited an applicant to an assessment',
            self::AssessmentCancelled => 'Cancelled an assessment invitation',
            self::AssessmentStarted => 'Started an assessment',
            self::AssessmentSubmitted => 'Submitted an assessment',
            self::AssessmentMarked => 'Marked an assessment answer',
            self::UserSuspended => 'Suspended an account',
            self::UserReactivated => 'Reactivated an account',
            self::AdminCreated => 'Admin account created from the command line',
        };
    }

    /** The part before the dot: auth, account, resume, analysis, application, job, ai, assessment or admin. */
    public function area(): string
    {
        return strstr($this->value, '.', true);
    }

    /** @return list<string> */
    public static function areas(): array
    {
        return array_values(array_unique(array_map(fn (self $a) => $a->area(), self::cases())));
    }
}
