<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use HasFactory;
    use Searchable;

    protected $fillable = [
        'username',
        'account',
        'onlyfans_id',
        'name',
        'likes',
        'revision',
        'raw_payload',
        'last_synced_at',
        'last_attempted_at',
        'last_outcome',
        'last_error',
        'consecutive_failures',
        'next_refresh_at',
    ];

    protected function casts(): array
    {
        return [
            'onlyfans_id' => 'integer',
            'likes' => 'integer',
            'revision' => 'integer',
            'raw_payload' => 'array',
            'last_synced_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'consecutive_failures' => 'integer',
        ];
    }

    public function refreshLogs(): HasMany
    {
        return $this->hasMany(ProfileRefreshLog::class);
    }

    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
        ];
    }

    public function scopeDueForRefresh($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now());
        });
    }
}
