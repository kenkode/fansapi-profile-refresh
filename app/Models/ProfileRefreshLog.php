<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per refresh attempt. This, not "job completed", is the proof of what happened.
 */
class ProfileRefreshLog extends Model
{
    public const UPDATED_AT = null;

    public const UPDATED = 'updated';                 // valid, newer data written
    public const UNCHANGED = 'verified_unchanged';    // valid, same revision and same data: only last_synced_at moves
    public const STALE = 'stale_ignored';             // valid but older revision than stored: nothing written
    public const INVALID = 'invalid_response';        // 2xx but unusable body: nothing written
    public const CONFLICT = 'revision_conflict';      // same revision, different likes: nothing written
    public const RATE_LIMITED = 'rate_limited';       // 429: retried later with a random delay
    public const UPSTREAM_ERROR = 'upstream_error';   // 5xx or network error: retried later
    public const NOT_FOUND = 'not_found';             // 404: not retried
    public const GAVE_UP = 'gave_up';                 // retries used up: data kept, marked as failing
    public const LEGACY_SUCCESS = 'legacy_success';   // what the broken handler records for every response

    /** Outcomes after which the stored data is confirmed current. */
    public const CONFIRMED = [self::UPDATED, self::UNCHANGED];

    /** Outcomes the job should retry. */
    public const RETRYABLE = [self::RATE_LIMITED, self::UPSTREAM_ERROR];

    protected $fillable = [
        'profile_id',
        'account',
        'handler',
        'outcome',
        'http_status',
        'response_revision',
        'response_likes',
        'stored_likes',
        'stored_revision',
        'attempt',
        'queue_wait_ms',
        'duration_ms',
        'run_id',
        'message',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
