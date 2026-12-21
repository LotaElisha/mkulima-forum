<?php

namespace Tests\Feature\R0;

use App\Models\Advisory;
use App\Models\AdvisoryDelivery;
use App\Models\AiUsageLog;
use App\Models\AuditLog;
use App\Models\CommunityChannel;
use App\Models\ConfigSetting;
use App\Models\CounterfeitReport;
use App\Models\MarketPrice;
use App\Models\OutboundMessage;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\RegulatedProduct;
use App\Models\SmsLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SmsService;
use App\Services\Spine\ChannelBus;
use App\Services\Spine\ConfigRegistry;
use App\Services\Verify\AdvisoryService;
use App\Services\Verify\CounterfeitReportService;
use App\Services\Verify\EscalationEngine;
use App\Services\Verify\VerificationEngine;
use App\Services\WeatherService;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HonestAnswersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
    }

    private function product(array $extra = []): RegulatedProduct
    {
        $category = ProductCategory::firstOrCreate(['code' => 'PESTICIDE'], ['name' => 'Pesticide']);

        return RegulatedProduct::create($extra + ['category_id' => $category->id, 'registration_number' => 'TPHPA-1001', 'trade_name' => 'Duduall 450EC', 'registration_status' => 'REGISTERED', 'provenance' => 'REGULATORY', 'confidence' => 90]);
    }

    private function verify(string $input): string
    {
        return app(VerificationEngine::class)->verify($input)['status'];
    }

    public function test_a_fragment_or_wildcard_never_verifies_a_product(): void
    {
        $this->product();

        foreach (['%', '_', 'a', '1', 'Dud', '%450%'] as $input) {
            $this->assertSame('UNVERIFIED', $this->verify($input), "input [{$input}]");
        }
        $this->assertSame('REGISTERED_SOURCE_CONFIRMED', $this->verify('tphpa-1001'));
        $this->assertSame('REGISTERED_SOURCE_CONFIRMED', $this->verify('duduall 450ec'));
    }

    public function test_a_registration_out_of_force_is_never_reported_as_registered(): void
    {
        foreach (['SUSPENDED', 'EXPIRED', 'BANNED', 'WITHDRAWN'] as $i => $status) {
            $this->product(['registration_number' => "R-{$i}", 'trade_name' => "P{$i}", 'registration_status' => $status]);
            $this->assertSame('SUSPENDED', $this->verify("R-{$i}"), $status);
        }

        $this->product(['registration_number' => 'R-9', 'trade_name' => 'P9', 'expiry_date' => now()->subDay()]);
        $this->assertSame('SUSPENDED', $this->verify('R-9'));
    }

    public function test_an_expired_batch_is_not_called_usable(): void
    {
        $product = $this->product();
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'LOT-7', 'expiry_date' => now()->subMonth()]);

        $result = app(VerificationEngine::class)->verify('LOT-7');

        $this->assertSame('SUSPENDED', $result['status']);
        $this->assertStringContainsString('USITUMIE', $result['recommended_action']['sw']);
    }

    public function test_a_match_does_not_claim_the_pack_is_genuine(): void
    {
        $this->product();
        $action = app(VerificationEngine::class)->verify('TPHPA-1001')['recommended_action'];

        $this->assertStringNotContainsString('Safe to use', $action['en']);
        $this->assertStringContainsString('Hii haithibitishi', $action['sw']);
    }

    public function test_counterfeit_evidence_and_case_files_stay_off_the_public_disk(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $report = app(CounterfeitReportService::class)->submitReport(
            ['product_name' => 'Dawa', 'description' => 'Imefunguliwa', 'dealer_name_raw' => 'Duka X'],
            [UploadedFile::fake()->image('a.jpg')]
        );
        $case = app(EscalationEngine::class)->escalateReport($report->load('evidence'));

        $this->assertSame([], Storage::disk('public')->allFiles());
        Storage::disk('local')->assertExists([$report->evidence->first()->file_path, $case->case_file_json_path, $case->case_file_pdf_path]);

        $url = '/api/admin/verify/evidence/'.$report->evidence->first()->id;
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_existing_public_evidence_can_be_moved(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Storage::disk('public')->put('regulatory_cases/MF-1.json', '{}');
        Storage::disk('public')->put('avatars/a.jpg', 'x');

        $this->artisan('mkulima:privatise-evidence', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('regulatory_cases/MF-1.json');

        $this->artisan('mkulima:privatise-evidence')->assertSuccessful();
        Storage::disk('public')->assertMissing('regulatory_cases/MF-1.json');
        Storage::disk('local')->assertExists('regulatory_cases/MF-1.json');
        Storage::disk('public')->assertExists('avatars/a.jpg');
    }

    public function test_an_anonymous_reporter_is_not_named_to_staff(): void
    {
        $reporter = User::factory()->create(['name' => 'Siri Sana']);
        CounterfeitReport::create(['reporter_id' => $reporter->id, 'product_name' => 'Dawa', 'description' => 'x', 'status' => 'RECEIVED', 'reporter_anonymous' => true]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/admin/verify/reports')
            ->assertOk()->assertDontSee('Siri Sana')->assertJsonMissingPath('data.data.0.reporter_id');
    }

    public function test_the_phone_menu_reads_recorded_prices_or_says_there_are_none(): void
    {
        config(['services.ivr.webhook_secret' => 'test-secret']);
        $call = fn (string $digit) => $this->withHeaders(['X-Webhook-Signature' => 'test-secret'])
            ->postJson('/api/ivr/incoming', ['sessionId' => 'S-1', 'phoneNumber' => '+255712000111', 'text' => $digit, 'isActive' => true]);

        $empty = $call('1')->assertOk()->assertJsonPath('sessionId', 'S-1')->json('action.say');
        $this->assertStringContainsString(__('ivr.prices_unavailable', [], 'sw'), $empty);

        MarketPrice::create(['commodity' => 'Mahindi', 'market' => 'Kibaigwa', 'region' => 'Dodoma', 'min_price' => 700, 'max_price' => 900, 'avg_price' => 812, 'unit' => 'kg', 'currency' => 'TZS', 'price_date' => now()->toDateString()]);
        $this->assertStringContainsString('812', $call('1')->json('action.say'));

        $this->mock(WeatherService::class)->shouldReceive('getCurrentWeather')->andReturn(['available' => false]);
        $this->assertStringContainsString(__('ivr.weather_unavailable', [], 'sw'), $call('2')->json('action.say'));
    }

    public function test_the_long_rains_are_masika_and_the_short_rains_are_vuli(): void
    {
        foreach (['2027-04-10' => 'Msimu wa Masika', '2027-11-10' => 'Msimu wa Vuli'] as $date => $season) {
            $this->travelTo($date);
            $titles = array_column(app(WeatherService::class)->getFarmingAdvisory(['temperature' => 25, 'humidity' => 50, 'description' => 'x']), 'title');
            $this->assertContains($season, $titles);
        }
    }

    public function test_sending_an_sms_without_a_gateway_is_an_error(): void
    {
        config(['services.sms.provider' => 'africastalking', 'services.africastalking.username' => '', 'services.africastalking.api_key' => '']);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/sms/send', ['phone' => '255712000111', 'message' => 'Habari'])->assertStatus(503);
        $this->assertSame(0, SmsLog::count());
    }

    public function test_the_log_driver_is_not_a_gateway_in_production(): void
    {
        config(['services.sms.provider' => 'log']);
        $this->assertTrue(app(SmsService::class)->isConfigured());

        $this->app['env'] = 'production';
        $this->assertFalse(app(SmsService::class)->isConfigured());
        $this->app['env'] = 'testing';
    }

    public function test_a_login_code_is_not_kept_in_the_sms_log(): void
    {
        config(['services.sms.provider' => 'log']);

        app(SmsService::class)->send('255712000111', 'Code: 482913', 'otp');

        $this->assertStringNotContainsString('482913', SmsLog::sole()->message);
    }

    public function test_a_delivery_report_updates_the_log(): void
    {
        config(['services.sms.webhook_secret' => 'test-secret']);
        $log = SmsLog::create(['phone' => '+255712000111', 'message' => 'x', 'gateway' => 'africastalking', 'status' => 'sent', 'message_id' => 'ATX-1']);

        $this->withHeaders(['X-Webhook-Signature' => 'test-secret'])
            ->postJson('/api/sms/callback', ['id' => 'ATX-1', 'status' => 'Failed'])->assertOk();

        $this->assertSame('failed', $log->fresh()->status);
    }

    public function test_a_channel_with_no_transport_is_never_reported_as_delivered(): void
    {
        config(['services.sms.provider' => 'log']);
        $bus = app(ChannelBus::class);

        $push = $bus->send(new OutboundMessage(['channel_driver' => 'push', 'payload' => ['body' => 'x']]), ['user_id' => User::factory()->create()->id], ['push', 'whatsapp_business']);
        $this->assertSame('failed', $push->status);
        $this->assertSame(0, $push->recipient_count);
        $this->assertSame(['not_configured'], $push->receipts()->distinct()->pluck('status')->all());

        $sms = $bus->send(new OutboundMessage(['channel_driver' => 'sms', 'payload' => ['body' => 'x']]), ['phone' => '255712000111'], ['sms']);
        $this->assertSame('sent', $sms->status);
        $this->assertSame(1, SmsLog::count());
    }

    public function test_an_advisory_does_not_claim_recipients_it_did_not_reach(): void
    {
        $advisory = Advisory::create(['type' => 'counterfeit_alert', 'title' => ['sw' => 'A', 'en' => 'A'], 'body' => ['sw' => 'B', 'en' => 'B'], 'channel_targets' => ['push', 'sms'], 'status' => 'DRAFT']);

        app(AdvisoryService::class)->dispatchAdvisory($advisory);

        $this->assertSame(0, (int) AdvisoryDelivery::sum('recipient_count'));
        $this->assertSame(0, AdvisoryDelivery::where('status', 'sent')->count());
    }

    public function test_rotating_a_secret_leaves_no_trace_of_either_value(): void
    {
        $registry = app(ConfigRegistry::class);
        $registry->set('mail.smtp_password', 'old-secret-value', null, 'mail', 'secret');
        $registry->set('mail.smtp_password', 'new-secret-value', null, 'mail', 'secret');

        $dump = AuditLog::all()->toJson();
        $this->assertStringNotContainsString('old-secret-value', $dump);
        $this->assertStringNotContainsString('new-secret-value', $dump);
        $this->assertStringContainsString('secret rotated', $dump);
    }

    public function test_secrets_already_in_the_audit_log_are_masked(): void
    {
        $setting = app(ConfigRegistry::class)->set('mail.smtp_password', 'x', null, 'mail', 'secret');
        DB::table('audit_logs')->insert(['auditable_type' => ConfigSetting::class, 'auditable_id' => $setting->id, 'event' => 'updated', 'before' => json_encode(['value' => 'leaked-value', 'version' => 1]), 'occurred_at' => now()]);

        (require database_path('migrations/2026_12_21_000002_mask_secrets_in_audit_logs.php'))->up();

        $this->assertStringNotContainsString('leaked-value', AuditLog::all()->toJson());
    }

    public function test_the_community_qr_code_can_be_scanned(): void
    {
        $channel = CommunityChannel::create(['name' => 'Mahindi', 'platform' => CommunityChannel::PLATFORMS[0], 'channel_type' => CommunityChannel::CHANNEL_TYPES[0], 'url' => 'https://chat.whatsapp.com/test', 'is_active' => true]);

        $data = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson("/api/admin/community/channels/{$channel->id}/qr")->assertOk()->json('data');

        $png = (new QRCode(new QROptions(['outputType' => QROutputInterface::GDIMAGE_PNG, 'outputBase64' => false])))->render($data['short_url']);
        $this->assertSame($data['short_url'], (string) (new QRCode)->readFromBlob($png));
        $this->assertSame((new QRCode(new QROptions(['outputType' => QROutputInterface::MARKUP_SVG, 'outputBase64' => false])))->render($data['short_url']), $data['qr_svg']);
    }

    public function test_a_tenant_owned_record_can_load_its_tenant(): void
    {
        $this->assertSame(1, AiUsageLog::factory()->create()->tenant->id);
    }
}
