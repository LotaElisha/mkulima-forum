<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/**
 * One decision by one person about one purpose. Withdrawing adds a row.
 *
 * @property bool $granted
 */
class Consent extends Model
{
    use HasFactory;

    public const ADVISORY = 'advisory';

    public const AI_PROCESSING = 'ai_processing';

    public const MARKETING = 'marketing';

    public const DEALER_SHARING = 'dealer_sharing';

    public const LOCATION = 'location';

    public const PURPOSES = [
        self::ADVISORY, self::AI_PROCESSING, self::MARKETING, self::DEALER_SHARING, self::LOCATION,
    ];

    public $timestamps = false;

    protected $fillable = ['user_id', 'purpose', 'granted', 'policy_version', 'channel', 'recorded_at'];

    protected $casts = ['granted' => 'boolean', 'recorded_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A consent record is never edited. Record a new decision.'));
    }

    public static function record(User $user, string $purpose, bool $granted, string $policyVersion, string $channel): self
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException("Unknown consent purpose [{$purpose}].");
        }

        return self::create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'granted' => $granted,
            'policy_version' => $policyVersion,
            'channel' => $channel,
            'recorded_at' => now(),
        ]);
    }

    /** No record means no. */
    public static function isGranted(User $user, string $purpose): bool
    {
        return (bool) self::where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->latest('id')
            ->value('granted');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
