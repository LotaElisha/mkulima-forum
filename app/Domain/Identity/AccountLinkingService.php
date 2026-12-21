<?php

namespace App\Domain\Identity;

use App\Models\ChannelIdentity;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsService;
use App\Services\Spine\AuditTrail;
use App\Services\Spine\ConfigRegistry;
use App\Support\Roles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Joins a WhatsApp number to a Mkulima Forum account.
 *
 * A message from a number that is on someone's account is not that person
 * signing in: numbers are recycled, and phones are shared. So a match only
 * starts a confirmation, by SMS code or by a code shown in the signed-in app.
 * A number nobody has used gets a small profile of its own.
 *
 * Accounts are never merged here. When a chat profile's owner confirms an
 * existing account, the number moves to it and the old profile is left as it
 * was, with whatever it holds, for staff to look at.
 */
class AccountLinkingService
{
    private const OTP_PURPOSE = 'link_channel';

    private const APP_CODE_MINUTES = 10;

    public function __construct(
        private readonly OtpService $otp,
        private readonly SmsService $sms,
        private readonly ConfigRegistry $config,
        private readonly AuditTrail $audit,
    ) {}

    /** Call with an address the channel itself has authenticated. */
    public function identify(string $channel, string $externalId, ?string $displayName = null, int $tenantId = 1): LinkResult
    {
        $externalId = $this->normalise($channel, $externalId);

        return DB::transaction(function () use ($channel, $externalId, $displayName, $tenantId) {
            ChannelIdentity::query()->insertOrIgnore([
                'uuid' => (string) str()->uuid(),
                'tenant_id' => $tenantId,
                'channel' => $channel,
                'external_id' => $externalId,
                'display_name' => $displayName,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Locked, so two messages arriving together make one profile.
            $identity = ChannelIdentity::where('channel', $channel)
                ->where('external_id', $externalId)->lockForUpdate()->firstOrFail();
            $identity->update(['last_seen_at' => now()]);

            if ($identity->user_id) {
                return $this->result($identity->user?->isUsable() ? LinkResult::LINKED : LinkResult::ACCOUNT_UNAVAILABLE, $identity);
            }

            if (User::where('phone', $externalId)->exists()) {
                return $this->result(LinkResult::CONFIRMATION_REQUIRED, $identity);
            }

            $this->attach($identity, $this->createProfile($identity, $externalId), 'new_profile');

            return $this->result(LinkResult::LINKED, $identity);
        });
    }

    /** The person says the matching account is not theirs, or cannot confirm it. */
    public function continueWithoutLinking(ChannelIdentity $identity): LinkResult
    {
        return DB::transaction(function () use ($identity) {
            $identity = ChannelIdentity::lockForUpdate()->findOrFail($identity->id);

            if (! $identity->user_id) {
                // No phone on the profile: the number belongs to another account.
                $this->attach($identity, $this->createProfile($identity, null), 'new_profile');
            }

            return $this->result(LinkResult::LINKED, $identity);
        });
    }

    public function sendOtp(ChannelIdentity $identity): LinkResult
    {
        if (! $this->config->get('auth.otp_enabled', false) || ! $this->sms->isConfigured()) {
            return $this->result(LinkResult::NOT_CONFIGURED, $identity);
        }

        if ($this->otp->isRateLimited($identity->external_id)) {
            return $this->result(LinkResult::RATE_LIMITED, $identity);
        }

        $code = $this->otp->generate($identity->external_id, self::OTP_PURPOSE)['code'];
        $sent = $this->sms->send($identity->external_id, __('channels.link_code', ['code' => $code], 'sw'), 'otp');

        return $this->result(($sent['success'] ?? false) ? LinkResult::CODE_SENT : LinkResult::NOT_CONFIGURED, $identity);
    }

    public function confirmWithOtp(ChannelIdentity $identity, string $code): LinkResult
    {
        if (! $this->otp->verify($identity->external_id, $code, self::OTP_PURPOSE)) {
            return $this->result(LinkResult::INVALID_CODE, $identity);
        }

        $user = User::where('phone', $identity->external_id)->first();

        return $user
            ? $this->confirm($identity, $user, 'otp')
            : $this->result(LinkResult::ACCOUNT_UNAVAILABLE, $identity);
    }

    /** Shown to a signed-in user, who sends it from the chat they want to join. */
    public function issueAppCode(User $user): string
    {
        $code = str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
        Cache::put($this->appCodeKey($code), $user->id, now()->addMinutes(self::APP_CODE_MINUTES));

        return $code;
    }

    public function confirmWithAppCode(ChannelIdentity $identity, string $code): LinkResult
    {
        $limit = 'channel-link:'.$identity->id;

        if (RateLimiter::tooManyAttempts($limit, 5)) {
            return $this->result(LinkResult::RATE_LIMITED, $identity);
        }
        RateLimiter::hit($limit, 900);

        $user = User::find(Cache::pull($this->appCodeKey(trim($code))));

        if (! $user) {
            return $this->result(LinkResult::INVALID_CODE, $identity);
        }

        RateLimiter::clear($limit);

        return $this->confirm($identity, $user, 'app');
    }

    private function confirm(ChannelIdentity $identity, User $user, string $method): LinkResult
    {
        return DB::transaction(function () use ($identity, $user, $method) {
            $identity = ChannelIdentity::lockForUpdate()->findOrFail($identity->id);

            if (! $user->isUsable()) {
                return $this->result(LinkResult::ACCOUNT_UNAVAILABLE, $identity);
            }

            $current = $identity->user;
            if ($current && ! $current->is($user) && $current->profile_flag !== User::UNVERIFIED_EMAIL) {
                return $this->result(LinkResult::CONFLICT, $identity);
            }

            $this->attach($identity, $user, $method);

            return $this->result(LinkResult::LINKED, $identity);
        });
    }

    private function attach(ChannelIdentity $identity, User $user, string $method): void
    {
        $before = ['user_id' => $identity->user_id];
        $identity->update(['user_id' => $user->id, 'link_method' => $method, 'linked_at' => now()]);
        $identity->setRelation('user', $user);

        $this->audit->record($identity, 'channel.linked', $before,
            ['user_id' => $user->id, 'method' => $method], $user, $identity->channel);
    }

    private function createProfile(ChannelIdentity $identity, ?string $phone): User
    {
        return User::provision([
            'tenant_id' => $identity->tenant_id,
            'name' => $identity->display_name ?: __('channels.default_name', [], 'sw'),
            'phone' => $phone,
            'role' => Roles::FARMER,
            'status' => 'active',
            'is_active' => true,
            'kyc_status' => 'not_submitted',
            'preferred_language' => 'sw',
            'profile_flag' => User::UNVERIFIED_EMAIL,
        ]);
    }

    private function normalise(string $channel, string $externalId): string
    {
        return $channel === ChannelIdentity::WHATSAPP
            ? (string) preg_replace('/\D/', '', $externalId)
            : trim($externalId);
    }

    private function appCodeKey(string $code): string
    {
        return 'channel-link-code:'.hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function result(string $status, ChannelIdentity $identity): LinkResult
    {
        return new LinkResult($status, $identity);
    }
}
