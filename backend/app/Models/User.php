<?php

namespace App\Models;

use App\Enums\JobStatus;
use App\Enums\Role;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * MustVerifyEmail: accounts confirm their email address (Phase 9). Confirming is encouraged, not
 * required: no route uses the `verified` middleware, so nothing is locked until then.
 */
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * `role` and `status` are deliberately NOT mass assignable, so a request can never
     * promote itself to admin. Set them explicitly in code.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
        ];
    }

    /** Queued emails worded for HireSense, with links into the React app. */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    public function isCandidate(): bool
    {
        return $this->role === Role::Candidate;
    }

    public function isRecruiter(): bool
    {
        return $this->role === Role::Recruiter;
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function candidateProfile(): HasOne
    {
        return $this->hasOne(CandidateProfile::class);
    }

    public function resumes(): HasMany
    {
        return $this->hasMany(Resume::class);
    }

    /** The candidate's own analyses. Those made for applications belong to the application instead. */
    public function analysisRuns(): HasMany
    {
        return $this->hasMany(AnalysisRun::class)->whereNull('application_id');
    }

    /** Applications this candidate has sent. */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** Activity-log entries this person made. */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /** A candidate's private job descriptions (personal targets). */
    public function jobTargets(): HasMany
    {
        return $this->hasMany(JobPosting::class, 'created_by')->where('status', JobStatus::Private);
    }

    /** @var list<int>|null Per-request cache so policy checks in lists don't query once per row. */
    private ?array $organizationIdCache = null;

    /** True when this user belongs to the organization that owns the job. */
    public function belongsToOrganization(?int $organizationId): bool
    {
        if ($organizationId === null) {
            return false;
        }
        $this->organizationIdCache ??= $this->organizations()->pluck('organizations.id')->all();

        return in_array($organizationId, $this->organizationIdCache, true);
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_members')
            ->withPivot('member_role')
            ->withTimestamps();
    }

    /** A recruiter belongs to one organization in the MVP. */
    public function organization(): ?Organization
    {
        return $this->organizations()->first();
    }
}
