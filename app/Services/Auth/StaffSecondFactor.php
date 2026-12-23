<?php

namespace App\Services\Auth;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;

/**
 * Checks the second factor staff enrolled in the admin panel, for sign-in
 * through the API. Same secret, same recovery codes, same replay protection.
 */
class StaffSecondFactor
{
    public function isEnrolled(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function verify(User $user, ?string $code): bool
    {
        if (! $this->isEnrolled($user) || blank($code)) {
            return false;
        }

        $provider = AppAuthentication::make()->recoverable();
        $code = trim((string) $code);

        if (preg_match('/^[0-9]{6}$/', $code)) {
            return $provider->verifyCode($code, $user->getAppAuthenticationSecret(), shouldPreventCodeReuse: true);
        }

        return filled($user->getAppAuthenticationRecoveryCodes()) && $provider->verifyRecoveryCode($code, $user);
    }
}
