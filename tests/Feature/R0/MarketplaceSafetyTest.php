<?php

namespace Tests\Feature\R0;

use App\Models\Category;
use App\Models\Escrow;
use App\Models\EscrowLedger;
use App\Models\ForumCategory;
use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\EscrowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketplaceSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tanzania', 'country_code' => 'tz', 'currency' => 'TZS']);
        $category = Category::create(['name' => 'Mbegu', 'slug' => 'mbegu', 'is_active' => true, 'tenant_id' => 1]);
        $this->buyer = User::factory()->create(['kyc_documents' => ['id_number' => '19900101-00000-00000-00']]);
        $this->seller = User::factory()->create(['role' => 'agrodealer', 'kyc_status' => 'verified']);
        $this->product = Product::create(['tenant_id' => 1, 'user_id' => $this->seller->id, 'category_id' => $category->id, 'name' => 'Mbegu', 'price' => 1000, 'stock_quantity' => 5, 'unit' => 'kg', 'status' => 'active']);
    }

    private function orderFor(int $quantity): array
    {
        return [
            'items' => [['product_uuid' => $this->product->uuid, 'quantity' => $quantity]],
            'delivery_address' => ['region' => 'Mbeya', 'district' => 'Mbarali', 'ward' => 'Rujewa'],
            'delivery_phone' => '255712000222',
        ];
    }

    public function test_a_buyer_can_place_an_order(): void
    {
        $this->actingAs($this->buyer)->postJson('/api/marketplace/orders', $this->orderFor(2))
            ->assertCreated()->assertJsonPath('order.subtotal', '2000.00');

        $this->assertSame(3, $this->product->fresh()->stock_quantity);
    }

    public function test_ordering_more_than_there_is_explains_itself_and_changes_nothing(): void
    {
        $this->actingAs($this->buyer)->postJson('/api/marketplace/orders', $this->orderFor(6))
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertSame(5, $this->product->fresh()->stock_quantity);
        $this->assertSame(0, Order::count());
    }

    public function test_a_seller_does_not_see_the_buyers_identity_documents(): void
    {
        $this->order();

        $body = $this->actingAs($this->seller)->getJson('/api/seller/orders')->assertOk()->getContent();

        foreach (['kyc_documents', '19900101', $this->buyer->email, 'device_fingerprint'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        $this->assertStringContainsString($this->buyer->name, $body);
    }

    public function test_choosing_the_agrodealer_role_is_not_approval_to_sell(): void
    {
        $payload = ['category_id' => $this->product->category_id, 'name' => 'Dawa', 'description' => 'x', 'price' => 10, 'stock_quantity' => 1, 'unit' => 'kg'];
        $selfDeclared = User::factory()->create(['role' => 'agrodealer', 'kyc_status' => 'not_submitted']);
        $approvedSeller = User::factory()->create(['role' => 'seller', 'kyc_status' => 'verified']);

        $this->actingAs($selfDeclared)->postJson('/api/marketplace/products', $payload)->assertForbidden();
        $this->actingAs($approvedSeller)->postJson('/api/marketplace/products', $payload)->assertCreated();
    }

    public function test_a_seller_cannot_undo_a_takedown(): void
    {
        $this->product->update(['status' => 'suspended']);

        $this->actingAs($this->seller)->putJson("/api/marketplace/products/{$this->product->uuid}", ['status' => 'active'])->assertForbidden();

        $this->assertSame('suspended', $this->product->fresh()->status);
    }

    public function test_a_buyer_opens_a_dispute_and_staff_decide_it(): void
    {
        $escrow = $this->escrow('held');

        $this->actingAs($this->buyer)->postJson("/api/payments/escrows/{$escrow->uuid}/refund")->assertOk()->assertJsonPath('status', 'disputed');
        $this->assertSame('disputed', $escrow->fresh()->status);
        $this->assertSame(0, EscrowLedger::count());

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson("/api/admin/escrows/{$escrow->uuid}/refund")->assertOk()->assertJsonPath('success', true);
        $this->assertSame('refunded', $escrow->fresh()->status);
    }

    public function test_an_unpaid_escrow_is_cancelled_without_inventing_a_refund(): void
    {
        $escrow = $this->escrow('pending');

        $this->actingAs($this->buyer)->postJson("/api/payments/escrows/{$escrow->uuid}/refund")->assertOk();

        $this->assertSame('failed', $escrow->fresh()->status);
        $this->assertSame(0, EscrowLedger::count());
    }

    public function test_a_stale_copy_cannot_release_an_escrow_twice(): void
    {
        $escrow = $this->escrow('held');
        $stale = Escrow::find($escrow->id);

        $this->assertTrue(app(EscrowService::class)->releaseFunds($escrow)['success']);
        $this->assertFalse(app(EscrowService::class)->refundBuyer($stale, 'late')['success']);
        $this->assertSame(1, EscrowLedger::count());
    }

    public function test_payment_totals_are_the_callers_own(): void
    {
        $this->escrow('held');

        $this->actingAs(User::factory()->create())->getJson('/api/payments/stats')->assertOk()->assertJsonPath('total_escrows', 0);
        $this->actingAs($this->buyer)->getJson('/api/payments/stats')->assertOk()->assertJsonPath('total_escrows', 1);
    }

    public function test_forum_media_is_limited_to_photos(): void
    {
        Storage::fake('public');
        $category = ForumCategory::create(['name' => 'Mahindi', 'slug' => 'mahindi', 'is_active' => true, 'tenant_id' => 1]);
        $post = fn (UploadedFile $file) => $this->actingAs($this->buyer)->post('/api/forum/threads', [
            'forum_category_id' => $category->id, 'title' => 'T', 'body' => 'B', 'media' => [$file],
        ], ['Accept' => 'application/json']);

        $post(UploadedFile::fake()->createWithContent('x.html', '<script>alert(1)</script>'))->assertUnprocessable();
        $post(UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'))->assertUnprocessable();
        $post(UploadedFile::fake()->image('x.jpg'))->assertCreated();
    }

    public function test_choosing_the_agronomist_role_does_not_make_an_expert(): void
    {
        $this->assertFalse(User::factory()->create(['role' => 'agronomist'])->isExpert());
        $this->assertTrue(User::factory()->create(['is_verified_expert' => true])->isExpert());
    }

    private function order(): Order
    {
        return Order::create(['tenant_id' => 1, 'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id, 'status' => 'paid', 'subtotal' => 1000, 'total' => 1000, 'currency' => 'TZS', 'delivery_address' => ['region' => 'Mbeya'], 'delivery_phone' => '255712000222']);
    }

    private function escrow(string $status): Escrow
    {
        $order = $this->order();

        return Escrow::create(['tenant_id' => 1, 'order_id' => $order->id, 'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id, 'amount' => 1000, 'currency' => 'TZS', 'payment_method' => 'mpesa', 'status' => $status]);
    }
}
