<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SmsLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'uuid',
        'phone',
        'message',
        'gateway',
        'status',
        'gateway_response',
        'message_id',
        'type',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The column is NOT NULL and SmsService never set it, so every send failed. */
    protected static function booted(): void
    {
        static::creating(fn (self $log) => $log->uuid ??= (string) Str::uuid());
    }
}
