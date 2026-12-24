<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * An account as the admin sees it: who, which role, whether it's active.
 *
 * @mixin \App\Models\User
 */
class AdminUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $lastSeen = $this->last_seen_at ?? null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role->value,
            'status' => $this->status,
            'email_verified' => $this->hasVerifiedEmail(),
            'organization' => $this->whenLoaded('organizations', fn () => $this->organizations->first()?->only(['id', 'name'])),
            'created_at' => $this->created_at?->toIso8601String(),
            // The newest activity-log entry by this account, so "never" for older accounts.
            'last_seen_at' => $lastSeen ? Carbon::parse($lastSeen)->toIso8601String() : null,
            'is_me' => $request->user()?->id === $this->id,
        ];
    }
}
