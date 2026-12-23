<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Controller;
use App\Models\DiseaseScan;
use App\Models\Escrow;
use App\Models\ForumThread;
use App\Models\LandingSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Payments\EscrowService;
use App\Services\SmsService;
use App\Services\Spine\AuditTrail;
use App\Services\Spine\ConfigRegistry;
use App\Support\Roles;
use App\Support\UploadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class AdminController extends Controller
{
    public function getOtpSettings(ConfigRegistry $config, SmsService $sms): JsonResponse
    {
        return response()->json([
            'enabled' => (bool) $config->get('auth.otp_enabled', ! app()->environment('production')),
            'gateway_configured' => $sms->isConfigured(),
        ]);
    }

    public function updateOtpSettings(Request $request, ConfigRegistry $config, SmsService $sms): JsonResponse
    {
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        if ($validated['enabled'] && app()->environment('production') && ! $sms->isConfigured()) {
            return response()->json(['message' => 'Configure the SMS gateway before enabling OTP.'], 422);
        }

        $config->set('auth.otp_enabled', $validated['enabled'], $request->user()->id, 'authentication', 'boolean');

        return response()->json(['enabled' => $validated['enabled'], 'gateway_configured' => $sms->isConfigured()]);
    }

    public function dashboard(): JsonResponse
    {
        $stats = [
            'total_users' => User::count(),
            'total_orders' => Order::count(),
            'total_revenue' => Order::where('status', 'completed')->sum('total'),
            'active_escrows' => Escrow::where('status', 'held')->count(),
            'pending_kyc' => User::where('kyc_status', 'pending')->count(),
            'active_orders' => Order::whereIn('status', ['pending', 'paid', 'processing'])->count(),
            'escrow_holdings' => Escrow::where('status', 'held')->sum('amount'),
            'new_today' => User::whereDate('created_at', today())->count(),
            'users' => [
                'total' => User::count(),
                'farmers' => User::where('role', 'farmer')->count(),
                'agrodealers' => User::where('role', 'agrodealer')->count(),
                'experts' => User::whereIn('role', ['agronomist', 'veterinary'])->count(),
                'new_today' => User::whereDate('created_at', today())->count(),
            ],
            'orders' => [
                'total' => Order::count(),
                'pending' => Order::where('status', 'pending')->count(),
                'paid' => Order::where('status', 'paid')->count(),
                'completed' => Order::where('status', 'completed')->count(),
                'total_revenue' => Order::where('status', 'completed')->sum('total'),
            ],
            'products' => [
                'total' => Product::count(),
                'active' => Product::where('status', 'active')->count(),
                'out_of_stock' => Product::where('status', 'out_of_stock')->count(),
            ],
            'escrow' => [
                'total_held' => Escrow::where('status', 'held')->sum('amount'),
                'total_released' => Escrow::where('status', 'released')->sum('amount'),
                'pending_count' => Escrow::where('status', 'pending')->count(),
            ],
            'engagement' => [
                'scans_today' => DiseaseScan::whereDate('created_at', today())->count(),
                'threads_today' => ForumThread::whereDate('created_at', today())->count(),
                'active_users' => User::where('last_active_at', '>=', now()->subDays(7))->count(),
            ],
        ];

        return response()->json($stats);
    }

    public function showUser(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)
            ->with('tenant')
            ->firstOrFail();

        return response()->json([
            'user' => $user,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getDirectPermissions()->pluck('name'),
            'effective_permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $query = User::with('tenant')->latest();

        if ($request->has('role')) {
            $query->where('role', $request->input('role'));
        }

        if ($request->has('kyc_status')) {
            $query->where('kyc_status', $request->input('kyc_status'));
        }

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('phone', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        $users = $query->paginate(50);

        return response()->json([
            'users' => $users,
        ]);
    }

    public function updateUser(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();
        $this->authorizeAccountChange($request, $user);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,'.$user->id,
            'phone' => 'sometimes|string|regex:/^255[0-9]{9}$/|unique:users,phone,'.$user->id,
            'role' => 'sometimes|string|'.Roles::rule(),
            'kyc_status' => 'sometimes|string|in:pending,verified,rejected,not_submitted',
            'status' => 'sometimes|string|in:active,suspended,terminated',
            'preferred_language' => 'sometimes|string|in:sw,en,lg,rw,fr',
        ]);

        if (isset($validated['role']) && $validated['role'] !== $user->role) {
            abort_unless($request->user()->canGrantRole($validated['role']), 403, 'Only a superadmin may grant a staff role.');
            $user->syncRoles([$validated['role']]);
        }

        // Admin-authored and whitelist-validated, but role/kyc_status/status
        // are privileged, so this goes through the explicit path.
        $user->setPrivileged($validated);

        return response()->json([
            'message' => 'User updated successfully',
            'user' => $user,
        ]);
    }

    public function createUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|unique:users',
            'phone' => 'required|string|regex:/^255[0-9]{9}$/|unique:users',
            'password' => ['required', ...PasswordController::passwordRules()],
            'role' => 'required|string|'.Roles::rule(),
            'tenant_id' => 'required|exists:tenants,id',
            'kyc_status' => 'string|in:pending,verified,rejected,not_submitted',
            'status' => 'string|in:active,suspended',
        ]);

        abort_unless($request->user()->canGrantRole($validated['role']), 403, 'Only a superadmin may grant a staff role.');

        $validated['password'] = bcrypt($validated['password']);
        $validated['uuid'] = Str::uuid();
        $validated['kyc_status'] = $validated['kyc_status'] ?? 'not_submitted';
        $validated['status'] = $validated['status'] ?? 'active';

        // Admin-authored, and every key here came through the validate()
        // whitelist directly above — but role/status/kyc_status/password are no
        // longer mass-assignable, so the privileged path is explicit.
        $user = User::provision($validated);
        $user->assignRole($validated['role']);

        return response()->json([
            'message' => 'User created successfully',
            'user' => $user,
        ], 201);
    }

    /** A plain admin must not edit, suspend or delete an admin or superadmin. */
    private function authorizeAccountChange(Request $request, User $target): void
    {
        abort_unless(
            $request->user()->canManageAccount($target) || $request->user()->is($target),
            403,
            'Only a superadmin may change a staff account.'
        );
    }

    public function deleteUser(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();
        $this->authorizeAccountChange($request, $user);

        // Prevent deleting self
        if ($user->id === auth()->id()) {
            return response()->json(['message' => 'Cannot delete your own account'], 403);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'message' => 'User deleted successfully',
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $query = Order::with(['buyer', 'seller'])->latest();

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $orders = $query->paginate(50);

        return response()->json([
            'orders' => $orders,
        ]);
    }

    public function showOrder(string $uuid): JsonResponse
    {
        $order = Order::where('uuid', $uuid)
            ->with(['buyer', 'seller', 'items.product'])
            ->firstOrFail();

        return response()->json([
            'order' => $order,
        ]);
    }

    public function updateOrder(Request $request, string $uuid): JsonResponse
    {
        $order = Order::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'status' => 'sometimes|string|in:pending,paid,processing,shipped,delivered,cancelled,refunded',
            'payment_status' => 'sometimes|string|in:pending,paid,failed,refunded',
            'notes' => 'nullable|string',
            'delivery_address' => 'nullable|string',
            'delivery_phone' => 'nullable|string',
        ]);

        $order->update($validated);

        // Update timestamps based on status
        if ($request->input('status') === 'paid' && ! $order->paid_at) {
            $order->update(['paid_at' => now()]);
        }
        if ($request->input('status') === 'shipped' && ! $order->shipped_at) {
            $order->update(['shipped_at' => now()]);
        }
        if ($request->input('status') === 'delivered' && ! $order->delivered_at) {
            $order->update(['delivered_at' => now()]);
        }

        return response()->json([
            'message' => 'Order updated successfully',
            'order' => $order->fresh()->load('buyer', 'seller', 'items.product'),
        ]);
    }

    public function deleteOrder(string $uuid): JsonResponse
    {
        $order = Order::where('uuid', $uuid)->firstOrFail();
        $order->items()->delete();
        $order->delete();

        return response()->json([
            'message' => 'Order deleted successfully',
        ]);
    }

    public function escrows(Request $request): JsonResponse
    {
        $query = Escrow::with(['buyer', 'seller', 'order'])->latest();

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $escrows = $query->paginate(50);

        return response()->json([
            'escrows' => $escrows,
        ]);
    }

    public function releaseEscrow(Request $request, string $uuid): JsonResponse
    {
        $escrow = Escrow::where('uuid', $uuid)->firstOrFail();

        $service = new EscrowService;
        $result = $service->releaseFunds($escrow);

        return response()->json($result);
    }

    public function refundEscrow(Request $request, string $uuid): JsonResponse
    {
        $escrow = Escrow::where('uuid', $uuid)->firstOrFail();

        $service = new EscrowService;
        $result = $service->refundBuyer($escrow, $request->input('reason', 'Admin initiated refund'));

        return response()->json($result);
    }

    public function kycPending(): JsonResponse
    {
        $users = User::where('kyc_status', 'pending')
            ->with('tenant')
            ->latest()
            ->paginate(20);

        // Hidden everywhere else. The reviewer is the one person who needs it.
        $users->getCollection()->each->makeVisible('kyc_documents');

        return response()->json([
            'kyc' => $users,
        ]);
    }

    public function verifyKyc(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();
        $user->setPrivileged([
            'kyc_status' => 'verified',
            'kyc_verified_at' => now(),
            'kyc_rejection_reason' => null,
        ]);
        app(AuditTrail::class)->record($user, 'kyc.verified', actor: $request->user(), source: 'admin');

        return response()->json([
            'message' => 'KYC verified',
            'user' => $user,
        ]);
    }

    public function rejectKyc(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $user = User::where('uuid', $uuid)->firstOrFail();
        $user->setPrivileged([
            'kyc_status' => 'rejected',
            'kyc_verified_at' => null,
            'kyc_rejection_reason' => $validated['reason'] ?? null,
        ]);
        app(AuditTrail::class)->record($user, 'kyc.rejected', actor: $request->user(), source: 'admin');

        return response()->json([
            'message' => 'KYC rejected',
            'user' => $user,
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $days = $request->input('days', 30);
        $startDate = now()->subDays($days);

        $dailyUsers = DB::table('users')
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'))
            ->where('created_at', '>=', $startDate)
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $dailyOrders = DB::table('orders')
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'), DB::raw('SUM(total) as revenue'))
            ->where('created_at', '>=', $startDate)
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $topProducts = DB::table('order_items')
            ->select('product_id', DB::raw('SUM(quantity) as total_sold'))
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.created_at', '>=', $startDate)
            ->groupBy('product_id')
            ->orderByDesc('total_sold')
            ->limit(10)
            ->get();

        return response()->json([
            'daily_users' => $dailyUsers,
            'daily_orders' => $dailyOrders,
            'top_products' => $topProducts,
        ]);
    }

    public function getLandingSettings(): JsonResponse
    {
        $settings = LandingSetting::pluck('value', 'key')->toArray();

        return response()->json($settings);
    }

    public function updateLandingSettings(Request $request): JsonResponse
    {
        $allowedKeys = [
            'brand_motto', 'hero_title', 'hero_tagline', 'hero_lead',
            'pillar_1', 'pillar_2', 'pillar_3', 'pillar_4',
            'kicker_jinsi', 'title_jinsi', 'sub_jinsi',
            'kicker_vipengele', 'title_vipengele', 'sub_vipengele',
            'contact_email', 'metric_farmers', 'metric_regions', 'metric_scans',
            'metric_queries', 'metric_markets',
        ];

        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.*' => 'nullable|string|max:2000',
        ]);

        foreach ($validated['settings'] as $key => $value) {
            if (! in_array($key, $allowedKeys, true)) {
                continue;
            }
            LandingSetting::updateOrCreate(
                ['key' => $key],
                ['value' => strip_tags((string) $value)]
            );
        }

        return response()->json([
            'message' => 'Landing page settings updated successfully',
            'settings' => LandingSetting::pluck('value', 'key')->toArray(),
        ]);
    }

    public function uploadLandingLogo(Request $request): JsonResponse
    {
        $request->validate([
            // SVG removed: it is a scriptable document, and this logo is
            // rendered inside first-party pages on every screen.
            'logo' => ['required', ...UploadRules::brandAsset(2048)],
        ]);

        $oldPath = LandingSetting::where('key', 'logo_path')->value('value');

        $path = $request->file('logo')->store('branding', 'public');
        $url = Storage::disk('public')->url($path);

        LandingSetting::updateOrCreate(['key' => 'logo_path'], ['value' => $path]);
        LandingSetting::updateOrCreate(['key' => 'logo_url'], ['value' => $url]);

        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'message' => 'Logo updated successfully',
            'logo_url' => $url,
        ]);
    }

    public function deleteLandingLogo(): JsonResponse
    {
        $oldPath = LandingSetting::where('key', 'logo_path')->value('value');

        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        LandingSetting::where('key', 'logo_path')->delete();
        LandingSetting::where('key', 'logo_url')->delete();

        return response()->json(['message' => 'Logo removed successfully']);
    }

    public function uploadLandingMedia(Request $request): JsonResponse
    {
        $request->validate([
            'key' => ['required', 'string', 'in:logo,banner,emblem,hero_bg,app_apk,pitch_deck'],
            // Distributables (APK, pitch deck) and rendered brand imagery have
            // different risk profiles, so they no longer share one permissive
            // rule that let an SVG in through the logo slot.
            'media' => array_merge(
                ['required'],
                in_array($request->input('key'), ['app_apk', 'pitch_deck'], true)
                    ? UploadRules::distributable(262144)
                    : UploadRules::brandAsset(51200)
            ),
        ]);

        $key = $request->input('key');
        $fileKey = "{$key}_url";
        $pathKey = "{$key}_path";

        $oldPath = LandingSetting::where('key', $pathKey)->value('value');

        $path = $request->file('media')->store('branding', 'public');
        $url = Storage::disk('public')->url($path);

        LandingSetting::updateOrCreate(['key' => $pathKey], ['value' => $path]);
        LandingSetting::updateOrCreate(['key' => $fileKey], ['value' => $url]);

        if ($key === 'logo' || $key === 'banner') {
            LandingSetting::updateOrCreate(['key' => 'banner_url'], ['value' => $url]);
            LandingSetting::updateOrCreate(['key' => 'logo_url'], ['value' => $url]);
        }
        if ($key === 'emblem') {
            LandingSetting::updateOrCreate(['key' => 'emblem_url'], ['value' => $url]);
        }
        if ($key === 'pitch_deck') {
            LandingSetting::updateOrCreate(['key' => 'pitch_deck_url'], ['value' => $url]);
        }

        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'message' => ucfirst($key).' media asset uploaded successfully',
            'url' => $url,
            'settings' => LandingSetting::pluck('value', 'key')->toArray(),
        ]);
    }

    public function getPermissions(): JsonResponse
    {
        $permissions = Permission::pluck('name');

        return response()->json($permissions);
    }

    public function assignPermissions(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $request->user()->authorizePermissionGrant($user, $validated['permissions']);

        $before = $user->getDirectPermissions()->pluck('name')->all();
        $user->syncPermissions($validated['permissions']);
        app(AuditTrail::class)->record($user, 'permissions.changed', $before, $validated['permissions'], $request->user(), 'admin');

        return response()->json([
            'message' => 'User permissions updated successfully',
            'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }
}
