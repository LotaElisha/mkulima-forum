<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $tenant_id
 * @property int|null $user_id
 * @property string $channel
 * @property string $external_id
 * @property string|null $display_name
 * @property User|null $user
 */
class ChannelIdentity extends Model
{
    use HasFactory, HasUuids;

    public const WHATSAPP = 'whatsapp';

    protected $fillable = [
        'tenant_id', 'user_id', 'channel', 'external_id', 'display_name',
        'link_method', 'linked_at', 'last_seen_at', 'opted_out_at',
    ];

    protected $casts = [
        'linked_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'opted_out_at' => 'datetime',
    ];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
