<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Spine\AuditTrail;
use Illuminate\Validation\ValidationException;

/**
 * Keeps one person to one account across email and phone sign-in.
 *
 * The problem this solves: OTP registration keyed on phone alone. A farmer who
 * signed up with an email address in January and later signed in with their
 * phone in March got a second, empty account — different farm records,
 * different orders, different wallet. Nothing in the product could tell the two
 * apart, and the longer the platform ran the more expensive the mess became.
 *
 * The rules, in order of preference:
 *
 *  1. If the identity is already on an account, that is the account. Always.
 *  2. If someone is signed in and the identity is unclaimed, attach it to the
 *     account they are already using. This is the path that actually prevents
 *     duplicates, because the user has told us who they are.
 *  3. If the identity belongs to a DIFFERENT account, refuse and say so.
 *     Never merge automatically: merging two accounts silently moves farm
 *     records and wallet balances between them, and an attacker who controls
 *     one phone number should not be able to trigger that.
 *  4. Only when nothing matches and nobody is signed in do we create.
 */
class AccountIdentityService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * The account a proven phone number signs in to, if there is one.
     *
     * Call only after the caller has proved the number. An address typed at
     * registration is a claim, not proof: matching on it would let someone
     * register with a stranger's number and have that stranger land in their
     * account. So an unproven claim on an account that has another way in is
     * released, never matched and never merged. Where the number is the
     * account's only identity (a customer entered by staff at a till, say) the
     * person holding the SIM is its owner.
     */
    public function claimPhone(string $phone, ?User $currentUser = null): ?User
    {
        $owner = User::where('phone', $phone)->first();

        if (! $owner || $owner->phone_verified_at || $currentUser?->is($owner)) {
            return $owner;
        }

        if ($owner->email === null && ! $owner->socialAccounts()->exists()) {
            return $owner;
        }

        $owner->setPrivileged(['phone' => null]);
        $this->audit->record($owner, 'phone.unverified_claim_released', null, null, $currentUser, 'auth');

        return null;
    }

    /**
     * Take over an account whose address was never proved, for the person who
     * has just proved it (a social provider vouched for them).
     *
     * Someone else may have registered it first with a password of their own.
     * Whatever they set up stops working here.
     */
    public function secureForProvenEmail(User $user): void
    {
        if ($user->hasVerifiedEmail()) {
            return;
        }

        $user->tokens()->delete();
        $user->setPrivileged([
            'password' => null,
            'remember_token' => null,
            'pending_email' => null,
            'phone' => $user->phone_verified_at ? $user->phone : null,
            'email_verified_at' => now(),
        ]);
        $this->audit->record($user, 'account.secured_by_proven_email', null, null, $user, 'auth');
    }

    /**
     * Resolve a verified phone number to an account.
     *
     * @param  User|null  $currentUser  The signed-in account, if any.
     * @param  callable():User  $createNew  Called only when a new account is
     *                                      genuinely required.
     */
    public function resolveByPhone(string $phone, ?User $currentUser, callable $createNew): User
    {
        $owner = $this->claimPhone($phone, $currentUser);

        // Rule 1 — the number already belongs to someone.
        if ($owner) {
            // Rule 3 — and it is not the person holding this session.
            if ($currentUser && $currentUser->id !== $owner->id) {
                throw ValidationException::withMessages([
                    'phone' => [__('auth_flows.phone_taken')],
                ]);
            }

            $owner->setPrivileged(['phone_verified_at' => now()]);

            return $owner;
        }

        // Rule 2 — attach the unclaimed number to the account in hand.
        if ($currentUser) {
            $currentUser->setPrivileged([
                'phone' => $phone,
                'phone_verified_at' => now(),
            ]);

            return $currentUser;
        }

        // Rule 4.
        return $createNew();
    }

    /**
     * Whether this account still has a way in if the given identity is removed.
     *
     * Unlinking the only credential on an account locks the owner out
     * permanently, so both unlink paths check this first.
     */
    public function hasAlternativeCredential(User $user, string $removing): bool
    {
        $hasEmailLogin = $user->email !== null && $user->password !== null;
        $hasPhoneLogin = $user->phone !== null;
        $hasSocialLogin = $user->socialAccounts()->exists();

        return match ($removing) {
            'phone' => $hasEmailLogin || $hasSocialLogin,
            'email' => $hasPhoneLogin || $hasSocialLogin,
            default => false,
        };
    }

    /**
     * A plain description of every way into this account.
     *
     * Surfaced to the app so a farmer can see what is attached without having
     * to work it out from separate fields.
     *
     * @return array<string, mixed>
     */
    public function identities(User $user): array
    {
        return [
            'email' => [
                'value' => $user->email,
                'verified' => $user->hasVerifiedEmail(),
                'pending' => $user->pending_email,
                'can_unlink' => $user->email !== null
                    && $this->hasAlternativeCredential($user, 'email'),
            ],
            'phone' => [
                'value' => $user->phone,
                'verified' => $user->phone_verified_at !== null,
                'can_unlink' => $user->phone !== null
                    && $this->hasAlternativeCredential($user, 'phone'),
            ],
            'social' => $user->socialAccounts()
                ->get(['provider', 'email'])
                ->map(fn ($a) => ['provider' => $a->provider, 'email' => $a->email])
                ->all(),
        ];
    }
}
