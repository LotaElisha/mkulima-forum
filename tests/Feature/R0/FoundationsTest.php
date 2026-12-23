<?php

namespace Tests\Feature\R0;

use App\Contracts\AdvisoryModelInterface;
use App\Contracts\EmbeddingInterface;
use App\Contracts\ImageDiagnosisInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\TestDouble;
use App\Contracts\WeatherProviderInterface;
use App\Contracts\WhatsAppGatewayInterface;
use App\Domain\Identity\AccountLinkingService;
use App\Domain\Identity\LinkResult;
use App\Exceptions\ProviderNotConfiguredException;
use App\Logging\RedactPii;
use App\Models\AiUsageLog;
use App\Models\AuditLog;
use App\Models\ChannelIdentity;
use App\Models\Consent;
use App\Models\OtpCode;
use App\Models\Tenant;
use App\Models\User;
use App\Providers\ProviderServiceProvider;
use App\Services\AI\AIService;
use App\Services\Spine\ConfigRegistry;
use App\Services\System\ProviderHealth;
use App\Support\PiiRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use Monolog\Formatter\JsonFormatter;
use Tests\Fakes\FakeAdvisoryModel;
use Tests\Fakes\FakeEmbedding;
use Tests\Fakes\FakeImageDiagnosis;
use Tests\Fakes\FakePaymentGateway;
use Tests\Fakes\FakeWeatherProvider;
use Tests\Fakes\FakeWhatsAppGateway;
use Tests\TestCase;

class FoundationsTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '255712000333';

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
    }

    private function links(): AccountLinkingService
    {
        return app(AccountLinkingService::class);
    }

    private function identify(): LinkResult
    {
        return $this->links()->identify('whatsapp', '+'.self::NUMBER, 'Asha');
    }

    // ── Account linking ───────────────────────────────────────────────

    public function test_a_new_number_gets_one_small_flagged_profile(): void
    {
        $first = $this->identify();
        $second = $this->identify();

        $this->assertTrue($first->linked());
        $this->assertTrue($first->identity->is($second->identity));
        $user = User::sole();
        $this->assertSame(['farmer', 'unverified_email', 'sw', null, null],
            [$user->role, $user->profile_flag, $user->preferred_language, $user->email, $user->phone_verified_at]);
    }

    public function test_a_number_on_an_account_is_not_linked_until_confirmed(): void
    {
        $owner = User::factory()->create(['phone' => self::NUMBER]);

        $result = $this->identify();

        $this->assertSame(LinkResult::CONFIRMATION_REQUIRED, $result->status);
        $this->assertNull($result->identity->user_id);
        $this->assertSame(1, User::count());

        $this->assertSame(LinkResult::INVALID_CODE, $this->links()->confirmWithOtp($result->identity, '000000')->status);
        OtpCode::create(['phone' => self::NUMBER, 'code' => Hash::make('123456'), 'purpose' => 'link_channel', 'expires_at' => now()->addMinutes(5)]);
        $linked = $this->links()->confirmWithOtp($result->identity, '123456');

        $this->assertTrue($linked->linked());
        $this->assertSame($owner->id, $linked->identity->user_id);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => ChannelIdentity::class, 'event' => 'channel.linked', 'actor_id' => $owner->id]);
    }

    public function test_declining_the_match_gives_a_separate_profile_without_the_number(): void
    {
        $owner = User::factory()->create(['phone' => self::NUMBER]);

        $result = $this->links()->continueWithoutLinking($this->identify()->identity);

        $this->assertNotSame($owner->id, $result->identity->user_id);
        $this->assertNull($result->identity->user->phone);
    }

    public function test_a_code_from_the_app_moves_the_number_and_merges_nothing(): void
    {
        $owner = User::factory()->create(['phone' => null]);
        $identity = $this->identify()->identity;
        $chatProfile = $identity->user_id;

        $code = $this->links()->issueAppCode($owner);
        $this->assertSame($owner->id, $this->links()->confirmWithAppCode($identity, $code)->identity->user_id);

        $this->assertNotNull(User::find($chatProfile), 'the chat profile is left as it was');
        $this->assertNull($owner->fresh()->phone);
        $this->assertSame(LinkResult::INVALID_CODE, $this->links()->confirmWithAppCode($identity, $code)->status, 'a code works once');
    }

    public function test_a_number_on_an_established_account_cannot_be_taken_by_another(): void
    {
        $identity = ChannelIdentity::factory()->create();
        $code = $this->links()->issueAppCode(User::factory()->create());

        $this->assertSame(LinkResult::CONFLICT, $this->links()->confirmWithAppCode($identity, $code)->status);
    }

    public function test_guessing_app_codes_is_limited(): void
    {
        $identity = $this->identify()->identity;
        for ($i = 0; $i < 5; $i++) {
            $this->links()->confirmWithAppCode($identity, "guess{$i}");
        }

        $code = $this->links()->issueAppCode(User::factory()->create());
        $this->assertSame(LinkResult::RATE_LIMITED, $this->links()->confirmWithAppCode($identity, $code)->status);
    }

    public function test_an_sms_code_is_sent_only_when_phone_codes_are_switched_on(): void
    {
        config(['services.sms.provider' => 'log']);
        User::factory()->create(['phone' => self::NUMBER]);
        $identity = $this->identify()->identity;
        $registry = app(ConfigRegistry::class);

        $registry->set('auth.otp_enabled', false, null, 'authentication', 'boolean');
        $this->assertSame(LinkResult::NOT_CONFIGURED, $this->links()->sendOtp($identity)->status);
        $this->assertSame(0, OtpCode::count());

        $registry->set('auth.otp_enabled', true, null, 'authentication', 'boolean');
        $this->assertSame(LinkResult::CODE_SENT, $this->links()->sendOtp($identity)->status);
    }

    public function test_the_flag_goes_once_an_email_is_proven(): void
    {
        $user = $this->identify()->identity->user;
        $user->setPrivileged(['email' => 'asha@example.com', 'email_verified_at' => now()]);

        $this->assertNull($user->fresh()->profile_flag);
    }

    // ── Records ───────────────────────────────────────────────────────

    public function test_consent_is_no_until_given_and_keeps_its_history(): void
    {
        $user = User::factory()->create();
        $this->assertFalse(Consent::isGranted($user, Consent::AI_PROCESSING));

        $given = Consent::record($user, Consent::AI_PROCESSING, true, '2026-01', 'whatsapp');
        $this->assertTrue(Consent::isGranted($user, Consent::AI_PROCESSING));
        $this->assertFalse(Consent::isGranted($user, Consent::MARKETING));

        Consent::record($user, Consent::AI_PROCESSING, false, '2026-01', 'app');
        $this->assertFalse(Consent::isGranted($user, Consent::AI_PROCESSING));
        $this->assertSame(2, Consent::count());

        $this->expectException(LogicException::class);
        $given->update(['granted' => false]);
    }

    public function test_the_factories_make_valid_rows(): void
    {
        ChannelIdentity::factory()->create();
        Consent::factory()->create();
        AuditLog::factory()->create();

        $this->assertSame('1.2500', AiUsageLog::factory()->create()->fresh()->cost_tzs);
    }

    // ── Health ────────────────────────────────────────────────────────

    public function test_health_reports_each_part_without_details(): void
    {
        config(['services.gemini.api_key' => '', 'services.africastalking.api_key' => '', 'services.africastalking.username' => '']);

        $response = $this->get('/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks', ['database' => 'ok', 'cache' => 'ok', 'queue' => 'ok'])
            ->assertJsonPath('providers.sms', 'not configured')
            ->assertJsonPath('providers.advisory_model', 'not configured')
            ->assertJsonPath('providers.payments', 'not configured')
            ->assertJsonPath('providers.weather', 'ok');

        $this->assertStringNotContainsStringIgnoringCase('gemini', $response->getContent());
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
    }

    public function test_health_shows_a_provider_whose_last_call_failed(): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['*' => Http::response('quota for account 12345', 429)]);

        try {
            app(AdvisoryModelInterface::class)->generate('advisory', [['role' => 'user', 'content' => 'x']]);
            $this->fail('the call should have failed');
        } catch (\Throwable) {
        }

        $this->get('/health')->assertOk()->assertJsonPath('providers.advisory_model', 'failing')->assertDontSee('12345');

        app(ProviderHealth::class)->succeeded('advisory_model');
        $this->get('/health')->assertJsonPath('providers.advisory_model', 'ok');
    }

    public function test_health_is_503_when_a_core_part_is_down(): void
    {
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('secret-host refused'));
        Cache::shouldReceive('get')->andReturn(null);

        $this->get('/health')->assertStatus(503)
            ->assertJsonPath('checks.cache', 'failing')
            ->assertDontSee('secret-host');
    }

    public function test_health_notices_a_queue_nobody_is_working(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subHour()->getTimestamp(), 'created_at' => now()->subHour()->getTimestamp()]);

        $this->get('/health')->assertStatus(503)->assertJsonPath('checks.queue', 'failing');
    }

    // ── Logs and personal data ────────────────────────────────────────

    public function test_the_redactor_takes_out_what_identifies_a_person_and_leaves_the_farming(): void
    {
        $text = PiiRedactor::text('Mimi ni 0712 345 678 au +255712345678, asha@example.com, NIDA 19900101-12345-12345-12, shamba -6.823491, 39.269512. Mahindi ekari 2.5, kg 1200, tarehe 2026-12-21.');

        foreach (['0712', '255712', 'asha@', '19900101', '6.8234'] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
        $this->assertStringContainsString('Mahindi ekari 2.5, kg 1200, tarehe 2026-12-21.', $text);
    }

    public function test_every_log_line_has_a_request_id_and_channel_and_no_personal_data(): void
    {
        $path = storage_path('logs/r0-test-'.getmypid().'.log');
        config(['logging.channels.r0' => ['driver' => 'single', 'path' => $path, 'tap' => [RedactPii::class], 'formatter' => JsonFormatter::class]]);
        config(['logging.default' => 'r0']);
        \Route::get('/api/r0-log', function () {
            Log::error('Failed for 255712345678', [
                'password' => 'hunter2-hunter2',
                'exception' => new \RuntimeException('insert values (asha@example.com)'),
            ]);

            return 'ok';
        });

        try {
            $id = $this->get('/api/r0-log')->assertOk()->headers->get('X-Request-Id');
            $line = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        $this->assertJson(trim($line));
        $this->assertStringContainsString($id, $line);
        $this->assertStringContainsString('"channel":"app"', $line);
        foreach (['255712345678', 'hunter2', 'asha@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $line);
        }
    }

    public function test_every_writing_log_channel_is_redacted(): void
    {
        foreach (['single', 'daily', 'structured', 'slack', 'papertrail', 'stderr', 'syslog', 'errorlog'] as $channel) {
            $this->assertContains(RedactPii::class, config("logging.channels.{$channel}.tap"), $channel);
        }
    }

    public function test_personal_details_are_taken_out_before_a_model_sees_them(): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Sawa']]]]]])]);

        app(AIService::class)->generateText('advisory', [['role' => 'user', 'content' => 'Mahindi yangu yana wadudu, nipigie 0712345678']]);

        Http::assertSent(fn ($r) => str_contains($r->body(), 'wadudu') && ! str_contains($r->body(), '0712345678'));
    }

    public function test_advice_that_cannot_be_given_is_an_error_not_an_answer(): void
    {
        config(['services.gemini.api_key' => '']);

        $this->actingAs(User::factory()->create())->postJson('/api/agronomist/ask', ['question' => 'Nipande lini?'])
            ->assertStatus(503)->assertJsonMissingPath('answer');
    }

    public function test_advice_does_not_claim_a_confidence_nobody_measured(): void
    {
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Panda Machi.']]]]]])]);

        $this->actingAs(User::factory()->create())->postJson('/api/agronomist/ask', ['question' => 'Nipande lini?'])
            ->assertOk()->assertJsonPath('answer', 'Panda Machi.')->assertJsonPath('confidence', null);
    }

    // ── Providers ─────────────────────────────────────────────────────

    public function test_a_missing_integration_says_so_with_a_typed_error(): void
    {
        $calls = [
            EmbeddingInterface::class => fn ($p) => $p->embed(['x']),
            PaymentGatewayInterface::class => fn ($p) => $p->requestPayment(self::NUMBER, 1000, 'R-1'),
            WhatsAppGatewayInterface::class => fn ($p) => $p->sendText(self::NUMBER, 'x'),
        ];

        foreach ($calls as $contract => $call) {
            $provider = app($contract);
            $this->assertFalse($provider->isConfigured());
            try {
                $call($provider);
                $this->fail("{$contract} pretended to work");
            } catch (ProviderNotConfiguredException $e) {
                $this->assertSame($provider->name(), $e->service);
            }
        }

        $this->assertFalse(app(PaymentGatewayInterface::class)->verifyWebhook('{}', []));
        $this->assertFalse(app(WhatsAppGatewayInterface::class)->verifyWebhook('{}', []));
    }

    public function test_every_contract_has_a_fake_that_satisfies_it(): void
    {
        $fakes = [
            AdvisoryModelInterface::class => FakeAdvisoryModel::class,
            ImageDiagnosisInterface::class => FakeImageDiagnosis::class,
            EmbeddingInterface::class => FakeEmbedding::class,
            PaymentGatewayInterface::class => FakePaymentGateway::class,
            WhatsAppGatewayInterface::class => FakeWhatsAppGateway::class,
            WeatherProviderInterface::class => FakeWeatherProvider::class,
        ];

        $this->assertEqualsCanonicalizing(array_keys($fakes), array_keys(config('providers.bindings')));
        foreach ($fakes as $contract => $fake) {
            $this->assertInstanceOf($contract, new $fake);
            $this->assertInstanceOf(TestDouble::class, new $fake);
        }
    }

    public function test_production_does_not_boot_with_a_fake_provider(): void
    {
        $this->app['env'] = 'production';
        (new ProviderServiceProvider($this->app))->boot();

        config(['providers.bindings' => [PaymentGatewayInterface::class => FakePaymentGateway::class]]);

        try {
            $this->expectException(LogicException::class);
            (new ProviderServiceProvider($this->app))->boot();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_production_does_not_hand_out_a_fake_bound_later(): void
    {
        $this->app['env'] = 'production';
        (new ProviderServiceProvider($this->app))->boot();
        $this->app->bind(PaymentGatewayInterface::class, FakePaymentGateway::class);

        try {
            $this->expectException(LogicException::class);
            app(PaymentGatewayInterface::class);
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
