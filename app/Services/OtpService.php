<?php

namespace App\Services;

use App\Models\OtpCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class OtpService
{
    public function generate(string $phone, string $purpose = 'login'): array
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpCode::create([
            'phone' => $phone,
            'code' => Hash::make($code),
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes(10),
            'ip_address' => request()->ip(),
        ]);

        // Rate limit: max 3 OTPs per phone per hour
        // RateLimiter, not Cache::increment(): on the database cache store that
        // production uses, increment() on a missing key does nothing, so the
        // old counters never left zero and codes could be guessed without end.
        RateLimiter::hit($this->requestKey($phone), 3600);

        return [
            'code' => $code,
            'expires_in' => 600,
            'message' => 'OTP sent successfully',
        ];
    }

    public function verify(string $phone, string $code, string $purpose = 'login'): bool
    {
        if ($this->isVerificationLimited($phone, $purpose)) {
            return false;
        }

        $attemptKey = $this->attemptKey($phone, $purpose);

        $otp = OtpCode::where('phone', $phone)
            ->where('purpose', $purpose)
            ->where('expires_at', '>', now())
            ->whereNull('used_at')
            ->latest('id')
            ->get()
            ->first(fn (OtpCode $candidate) => Hash::check($code, $candidate->code));

        if (! $otp) {
            RateLimiter::hit($attemptKey, 900);

            return false;
        }

        // Conditional, so two requests carrying the same code cannot both win.
        $claimed = OtpCode::whereKey($otp->id)->whereNull('used_at')->update(['used_at' => now()]);
        RateLimiter::clear($attemptKey);

        return $claimed === 1;
    }

    public function isVerificationLimited(string $phone, string $purpose = 'login'): bool
    {
        return RateLimiter::tooManyAttempts($this->attemptKey($phone, $purpose), 5);
    }

    public function isRateLimited(string $phone): bool
    {
        return RateLimiter::tooManyAttempts($this->requestKey($phone), 3);
    }

    private function requestKey(string $phone): string
    {
        return 'otp_rate_limit:'.$phone;
    }

    private function attemptKey(string $phone, string $purpose): string
    {
        return "otp_verify_attempts:{$purpose}:{$phone}";
    }
}
