<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sesi SiPLah hasil login helper yang menunggu diklaim pengguna aplikasi
 * lewat kode pendek yang ditampilkan helper (pairing terbalik).
 * Cookie terenkripsi dan tidak pernah diserialisasi ke browser/JSON.
 */
class SiplahPendingSession extends Model
{
    protected $fillable = [
        'code_hash',
        'claim_token_hash',
        'cookies',
        'account_name',
        'account_email',
        'expires_at',
        'claimed_at',
        'claimed_by',
    ];

    protected $hidden = ['cookies', 'code_hash', 'claim_token_hash'];

    protected function casts(): array
    {
        return [
            'cookies' => 'encrypted:array',
            'expires_at' => 'datetime',
            'claimed_at' => 'datetime',
        ];
    }

    public function claimedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function isClaimed(): bool
    {
        return $this->claimed_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }
}
