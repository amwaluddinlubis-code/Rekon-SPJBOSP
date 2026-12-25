<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiplahSession extends Model
{
    public const STATUS_CONNECTED = 'CONNECTED';

    public const STATUS_EXPIRED = 'EXPIRED';

    protected $fillable = [
        'user_id',
        'cookies',
        'status',
        'account_name',
        'account_email',
        'connected_at',
        'last_used_at',
        'last_error',
    ];

    /** Cookie jar terenkripsi tidak pernah dikembalikan ke serialisasi/JSON. */
    protected $hidden = ['cookies'];

    protected function casts(): array
    {
        return [
            'cookies' => 'encrypted:array',
            'connected_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConnected(): bool
    {
        if ($this->status !== self::STATUS_CONNECTED || ! is_array($this->cookies)) {
            return false;
        }

        foreach ($this->cookies as $cookie) {
            if (is_array($cookie)
                && ($cookie['name'] ?? null) === 'api_siplah_session'
                && filled($cookie['value'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
