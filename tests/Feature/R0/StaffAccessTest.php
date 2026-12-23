<?php

namespace Tests\Feature\R0;

use App\Models\AiProvider;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Report;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\AIService;
use App\Services\AI\Secrets\SecretManagerServiceInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StaffAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz']);
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->admin->assignRole('admin');
        $this->superadmin = User::factory()->create(['role' => 'superadmin']);
        $this->superadmin->assignRole('superadmin');
    }

    private function newUser(string $role): array
    {
        return ['name' => 'X', 'email' => 'x@example.com', 'phone' => '255712999888', 'password' => 'a-long-enough-password', 'role' => $role, 'tenant_id' => 1];
    }

    public function test_an_admin_cannot_make_staff_or_touch_a_superadmin(): void
    {
        $farmer = User::factory()->create();
        $this->actingAs($this->admin);

        foreach (['admin', 'superadmin'] as $role) {
            $this->postJson('/api/admin/users', $this->newUser($role))->assertForbidden();
            $this->putJson("/api/admin/users/{$farmer->uuid}", ['role' => $role])->assertForbidden();
        }
        $this->putJson("/api/admin/users/{$this->admin->uuid}", ['role' => 'superadmin'])->assertForbidden();
        $this->putJson("/api/admin/users/{$this->superadmin->uuid}", ['email' => 'mine@example.com'])->assertForbidden();
        $this->deleteJson("/api/admin/users/{$this->superadmin->uuid}")->assertForbidden();
        $this->postJson('/api/admin/hr/staff', $this->newUser('admin'))->assertForbidden();

        $this->assertSame('farmer', $farmer->fresh()->role);
        $this->assertNotNull($this->superadmin->fresh());
    }

    public function test_the_ordinary_admin_work_still_works(): void
    {
        $farmer = User::factory()->create();

        $this->actingAs($this->admin)->postJson('/api/admin/users', $this->newUser('buyer'))->assertCreated();
        $this->actingAs($this->admin)->putJson("/api/admin/users/{$farmer->uuid}", ['status' => 'suspended'])->assertOk();
        $this->assertSame('suspended', $farmer->fresh()->status);

        $this->actingAs($this->superadmin)->putJson("/api/admin/users/{$farmer->uuid}", ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $farmer->fresh()->role);
    }

    public function test_an_admin_cannot_hand_out_a_permission_they_lack(): void
    {
        $farmer = User::factory()->create();

        $this->actingAs($this->admin)
            ->postJson("/api/admin/users/{$farmer->uuid}/permissions", ['permissions' => ['system.secrets.manage']])->assertForbidden();
        $this->actingAs($this->admin)
            ->postJson("/api/admin/users/{$this->admin->uuid}/permissions", ['permissions' => ['system.secrets.manage']])->assertForbidden();
        $this->actingAs($this->admin)
            ->postJson("/api/admin/users/{$farmer->uuid}/permissions", ['permissions' => ['analytics.view']])->assertOk();
    }

    public function test_terminating_staff_takes_effect(): void
    {
        $agronomist = User::factory()->create(['role' => 'agronomist']);

        $this->actingAs($this->admin)->putJson("/api/admin/hr/staff/{$agronomist->uuid}", ['status' => 'suspended'])->assertOk();
        $this->assertSame('suspended', $agronomist->fresh()->status);

        $this->actingAs($this->admin)->deleteJson("/api/admin/hr/staff/{$agronomist->uuid}")->assertOk();
        $this->assertSame('terminated', $agronomist->fresh()->status);
        $this->assertFalse($agronomist->fresh()->is_active);
    }

    public function test_staff_can_be_created_and_unsupported_fields_are_refused(): void
    {
        $this->actingAs($this->admin)->postJson('/api/admin/hr/staff', $this->newUser('agronomist') + ['salary' => 900000])
            ->assertUnprocessable()->assertJsonValidationErrors('salary');
        $this->actingAs($this->admin)->postJson('/api/admin/hr/staff', $this->newUser('agronomist'))->assertCreated();

        $this->assertTrue(User::where('email', 'x@example.com')->sole()->isExpert());
    }

    public function test_suspending_a_vendor_suspends_the_vendor_and_the_products(): void
    {
        $vendor = User::factory()->create(['role' => 'agrodealer']);
        $product = $this->product($vendor);

        $this->actingAs($this->admin)->postJson("/api/admin/vendors/{$vendor->uuid}/suspend", ['reason' => 'Feki'])->assertOk();
        $this->assertSame('suspended', $vendor->fresh()->status);
        $this->assertSame('Feki', $vendor->fresh()->suspension_reason);
        $this->assertSame('suspended', $product->fresh()->status);

        $this->actingAs($this->admin)->postJson("/api/admin/vendors/{$vendor->uuid}/reactivate")->assertOk();
        $this->assertSame('active', $vendor->fresh()->status);
    }

    public function test_a_vendor_is_not_verified_unless_someone_says_so(): void
    {
        $this->actingAs($this->admin)->postJson('/api/admin/vendors', ['name' => 'Duka', 'phone' => '255712999777', 'role' => 'agrodealer'])->assertCreated();

        $this->assertSame('pending', User::where('phone', '255712999777')->sole()->kyc_status);
    }

    public function test_moderation_actions_reach_the_reported_thing(): void
    {
        $user = User::factory()->create();
        $product = $this->product(User::factory()->create(['role' => 'agrodealer']));

        foreach ([['user', $user], ['product', $product]] as [$type, $target]) {
            $report = Report::create(['reporter_id' => $this->admin->id, 'reportable_type' => $type, 'reportable_id' => $target->id, 'reason' => Report::REASONS[0], 'status' => 'pending']);
            $this->actingAs($this->admin)->postJson("/api/admin/reports/{$report->uuid}/resolve", ['action' => 'content_hidden'])->assertOk();
            $this->assertSame('suspended', $target->fresh()->status);
        }
    }

    public function test_kyc_can_be_rejected_with_a_reason(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->admin)->postJson("/api/admin/kyc/{$user->uuid}/reject", ['reason' => 'Picha haisomeki'])->assertOk();

        $this->assertSame('rejected', $user->fresh()->kyc_status);
        $this->assertSame('Picha haisomeki', $user->fresh()->kyc_rejection_reason);
    }

    public function test_a_staff_email_change_needs_the_password_and_the_new_inbox(): void
    {
        $before = $this->admin->email;
        $this->actingAs($this->admin)->putJson('/api/admin/profile', ['email' => 'new@example.com'])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/api/admin/profile', ['email' => 'new@example.com', 'current_password' => 'password'])->assertOk();

        $this->assertSame($before, $this->admin->fresh()->email);
        $this->assertSame('new@example.com', $this->admin->fresh()->pending_email);
    }

    public function test_provider_keys_are_superadmin_only_and_never_follow_a_new_address(): void
    {
        Http::fake();
        $provider = AiProvider::create(['name' => 'P', 'provider_type' => 'gemini', 'model' => 'm', 'status' => 'active']);
        app(SecretManagerServiceInterface::class)->storeSecret($provider->id, 'stored-test-key');

        $this->actingAs($this->admin)->putJson("/api/admin/ai/providers/{$provider->uuid}", ['base_url' => 'https://attacker.example'])->assertForbidden();
        $this->actingAs($this->admin)->postJson("/api/admin/ai/providers/{$provider->uuid}/test")->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($this->superadmin)->putJson("/api/admin/ai/providers/{$provider->uuid}", ['base_url' => 'https://proxy.example'])
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->actingAs($this->superadmin)->putJson("/api/admin/ai/providers/{$provider->uuid}", ['base_url' => 'https://proxy.example', 'api_key' => 'new-test-key'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => AiProvider::class, 'event' => 'secret rotated']);
        $this->assertStringNotContainsString('new-test-key', AuditLog::all()->toJson());
    }

    public function test_the_provider_key_is_not_in_the_request_url(): void
    {
        Http::fake(['*' => Http::response(['candidates' => []])]);
        $provider = AiProvider::create(['name' => 'P', 'provider_type' => 'gemini', 'model' => 'm', 'status' => 'active']);
        app(SecretManagerServiceInterface::class)->storeSecret($provider->id, 'stored-test-key');

        app(AIService::class)->createProviderAdapter($provider)->healthCheck();

        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'stored-test-key') && $r->hasHeader('x-goog-api-key', 'stored-test-key'));
    }

    public function test_an_unsupported_provider_type_is_refused_instead_of_sent_to_another_vendor(): void
    {
        $this->actingAs($this->superadmin)->postJson('/api/admin/ai/providers', ['name' => 'G', 'provider_type' => 'groq', 'api_key' => 'abc', 'model' => 'm'])->assertUnprocessable();
    }

    private function product(User $seller): Product
    {
        $category = Category::firstOrCreate(['slug' => 'mbegu'], ['name' => 'Mbegu', 'is_active' => true, 'tenant_id' => 1]);

        return Product::create(['tenant_id' => 1, 'user_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Mbegu', 'price' => 1000, 'stock_quantity' => 5, 'unit' => 'kg', 'status' => 'active']);
    }
}
