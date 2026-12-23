<?php

namespace Tests\Feature\R0;

use App\Models\OtpCode;
use App\Models\SocialAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\SocialIdentityVerifier;
use App\Services\OtpService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '255712000111';

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
    }

    private function issueCode(string $purpose = 'login', string $code = '123456'): void
    {
        OtpCode::create([
            'phone' => self::PHONE,
            'code' => Hash::make($code),
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function bearer(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_code_guessing_is_limited_on_the_database_cache_store(): void
    {
        config(['cache.default' => 'database']);
        $this->app->forgetInstance(RateLimiter::class);
        Facade::clearResolvedInstances();

        $this->issueCode();
        $otp = app(OtpService::class);

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($otp->verify(self::PHONE, '000000'));
        }

        $this->assertTrue($otp->isVerificationLimited(self::PHONE));
        $this->assertFalse($otp->verify(self::PHONE, '123456'), 'the right code must not work after five wrong ones');

        for ($i = 0; $i < 3; $i++) {
            $otp->generate(self::PHONE);
        }
        $this->assertTrue($otp->isRateLimited(self::PHONE));
    }

    public function test_a_reset_code_for_an_unknown_number_is_a_404_not_a_crash(): void
    {
        $this->issueCode('reset');

        $this->postJson('/api/auth/otp/verify', ['phone' => self::PHONE, 'code' => '123456', 'purpose' => 'reset'])
            ->assertNotFound();
    }

    public function test_an_unproven_phone_claim_does_not_capture_the_real_owner(): void
    {
        $squatter = User::factory()->create(['phone' => self::PHONE, 'phone_verified_at' => null]);
        $this->issueCode('register');

        $this->postJson('/api/auth/otp/verify', [
            'phone' => self::PHONE, 'code' => '123456', 'purpose' => 'register',
            'name' => 'Asha', 'country_code' => 'tz',
        ])->assertOk();

        $owner = User::where('phone', self::PHONE)->sole();
        $this->assertNotSame($squatter->id, $owner->id);
        $this->assertNull($squatter->fresh()->phone);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $squatter->id, 'event' => 'phone.unverified_claim_released']);
    }

    public function test_a_phone_only_customer_entered_by_staff_can_still_sign_in(): void
    {
        $customer = User::factory()->create(['phone' => self::PHONE, 'phone_verified_at' => null, 'email' => null, 'password' => null]);
        $this->issueCode();

        $this->postJson('/api/auth/otp/verify', ['phone' => self::PHONE, 'code' => '123456'])
            ->assertOk()->assertJsonPath('user.uuid', $customer->uuid);
    }

    public function test_a_suspended_account_cannot_sign_in_with_a_code(): void
    {
        User::factory()->create(['phone' => self::PHONE, 'status' => 'suspended']);
        $this->issueCode();

        $this->postJson('/api/auth/otp/verify', ['phone' => self::PHONE, 'code' => '123456'])->assertForbidden();
    }

    public function test_suspension_ends_sessions_already_open(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile-app')->plainTextToken;
        $this->getJson('/api/auth/me', $this->bearer($token))->assertOk();

        // Straight to the table, so this covers the check and not the cleanup.
        DB::table('users')->where('id', $user->id)->update(['status' => 'suspended']);
        $this->getJson('/api/auth/me', $this->bearer($token))->assertUnauthorized();

        $other = User::factory()->create();
        $other->createToken('mobile-app');
        $other->setPrivileged(['status' => 'suspended']);
        $this->assertSame(0, $other->tokens()->count());
    }

    public function test_social_sign_in_evicts_whoever_registered_the_address_without_proving_it(): void
    {
        $squatted = User::factory()->create(['email' => 'asha@example.com', 'email_verified_at' => null, 'password' => Hash::make('attacker-password')]);
        $squatted->createToken('attacker');

        $this->mock(SocialIdentityVerifier::class)->shouldReceive('verify')
            ->andReturn(['id' => 'g-1', 'email' => 'asha@example.com', 'name' => 'Asha', 'avatar' => null]);

        $this->postJson('/api/auth/social', ['provider' => 'google', 'identity_token' => 'x'])->assertOk();

        $squatted->refresh();
        $this->assertNull($squatted->password);
        $this->assertNotNull($squatted->email_verified_at);
        $this->assertSame(1, $squatted->tokens()->count(), 'only the new session is left');
        $this->assertSame(1, SocialAccount::where('user_id', $squatted->id)->count());
    }

    public function test_social_sign_in_leaves_a_proven_account_alone(): void
    {
        $user = User::factory()->create(['email' => 'asha@example.com', 'email_verified_at' => now()]);
        $this->mock(SocialIdentityVerifier::class)->shouldReceive('verify')
            ->andReturn(['id' => 'g-1', 'email' => 'asha@example.com', 'name' => 'Asha', 'avatar' => null]);

        $this->postJson('/api/auth/social', ['provider' => 'google', 'identity_token' => 'x'])->assertOk();

        $this->assertNotNull($user->fresh()->password);
    }

    public function test_a_password_alone_does_not_open_the_admin_api_to_enrolled_staff(): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $staff = User::factory()->create(['role' => 'superadmin', 'email' => 'boss@example.com']);
        $staff->saveAppAuthenticationSecret($secret);
        $credentials = ['email' => 'boss@example.com', 'password' => 'password'];

        $this->postJson('/api/auth/login', $credentials)->assertForbidden()->assertJsonPath('second_factor_required', true);
        $this->postJson('/api/auth/login', $credentials + ['code' => '000000'])->assertForbidden();

        foreach (['/api/auth/login/email', '/api/v1/auth/login'] as $path) {
            $response = $this->postJson($path, $credentials)->assertOk();
            $token = $response->json('token') ?? $response->json('data.token');

            $this->getJson('/api/admin/users', $this->bearer($token))
                ->assertForbidden()->assertJsonPath('second_factor_required', true);
            $this->getJson('/api/auth/me', $this->bearer($token))->assertOk();
        }

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->postJson('/api/auth/login', $credentials + ['code' => $code])->assertOk()->assertCookie('admin_token', null, false);
        $this->postJson('/api/auth/login', $credentials + ['code' => $code])->assertForbidden();

        $full = $staff->issueAccessToken('admin-dashboard', secondFactorPassed: true);
        $this->getJson('/api/admin/users', $this->bearer($full))->assertOk();
    }

    public function test_a_superadmin_who_never_enrolled_is_kept_out_of_the_admin_api(): void
    {
        $staff = User::factory()->create(['role' => 'superadmin', 'email' => 'boss@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'boss@example.com', 'password' => 'password'])->assertForbidden();
        $this->getJson('/api/admin/users', $this->bearer($staff->issueAccessToken('mobile-app')))->assertForbidden();
    }

    public function test_an_admin_without_a_second_factor_signs_in_as_before(): void
    {
        User::factory()->create(['role' => 'admin', 'email' => 'admin@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'admin@example.com', 'password' => 'password'])->assertOk();
    }
}
