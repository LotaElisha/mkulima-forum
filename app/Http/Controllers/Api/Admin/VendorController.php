<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class VendorController extends Controller
{
    /**
     * List all vendors/agrodealers
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::whereIn('role', ['agrodealer', 'seller'])
            ->with('tenant')
            ->withAvg('products', 'rating')
            ->latest();

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('phone', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->has('kyc_status')) {
            $query->where('kyc_status', $request->input('kyc_status'));
        }

        $vendors = $query->paginate(50);

        return response()->json([
            'vendors' => $vendors,
        ]);
    }

    /**
     * Register / Onboard new Vendor, Agrodealer, Agrovet, Supplier, or Partner
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'unique:users,phone'],
            'email' => ['nullable', 'email', 'unique:users,email'],
            'role' => ['required', 'string', 'in:agrodealer,seller,supplier,partner'],
            'store_name' => ['nullable', 'string', 'max:255'],
            'store_location' => ['nullable', 'string', 'max:255'],
            'business_license' => ['nullable', 'string', 'max:255'],
            'store_description' => ['nullable', 'string'],
            'password' => ['nullable', ...PasswordController::passwordRules()],
            'kyc_status' => ['nullable', 'string', 'in:verified,pending,unverified'],
        ]);

        // SECURITY: this defaulted to the literal string 'password123'. Every
        // agrodealer or supplier onboarded without an explicit password shared
        // one guessable credential — and these accounts hold marketplace
        // listings and KYC records. A vendor with no password supplied is now
        // created with a random one they can never guess either, and must use
        // the password-reset flow to set their own.
        $password = $validated['password'] ?? Str::random(40);
        $mustReset = ! isset($validated['password']);

        $vendor = User::provision([
            'tenant_id' => $request->user()->tenant_id ?? 1,
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'role' => $validated['role'],
            'store_name' => $validated['store_name'] ?? $validated['name'],
            'store_location' => $validated['store_location'] ?? null,
            'business_license' => $validated['business_license'] ?? null,
            'store_description' => $validated['store_description'] ?? null,
            'password' => bcrypt($password),
            'status' => 'active',
            // Never verified by default: it is a statement that someone looked.
            'kyc_status' => $validated['kyc_status'] ?? 'pending',
        ]);

        // No password was chosen for them, so give them the one route in that
        // does not involve an administrator knowing their credential.
        if ($mustReset && $vendor->email) {
            Password::broker()->sendResetLink(['email' => $vendor->email]);
        }

        return response()->json([
            'message' => 'Vendor / Partner registered successfully.',
            'vendor' => $vendor,
        ], 201);
    }

    /**
     * Show vendor details with products and ratings
     */
    public function show(string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->with(['tenant', 'products', 'orders'])
            ->firstOrFail();

        $stats = [
            'total_products' => $vendor->products()->count(),
            'total_orders' => $vendor->orders()->count(),
            'total_revenue' => $vendor->orders()->where('status', 'completed')->sum('total'),
            'avg_rating' => $vendor->products()->avg('rating') ?? 0,
            'rating_count' => $vendor->products()->sum('rating_count'),
        ];

        return response()->json([
            'vendor' => $vendor,
            'stats' => $stats,
        ]);
    }

    /**
     * Update vendor
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->firstOrFail();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'unique:users,email,'.$vendor->id],
            'phone' => ['sometimes', 'string', 'regex:/^255[0-9]{9}$/', 'unique:users,phone,'.$vendor->id],
            'status' => ['sometimes', 'string', 'in:active,suspended,terminated'],
            'store_name' => ['nullable', 'string', 'max:255'],
            'store_location' => ['nullable', 'string'],
            'business_license' => ['nullable', 'string'],
            'store_description' => ['nullable', 'string'],
        ]);

        // status is not mass-assignable; update() dropped it silently.
        $vendor->setPrivileged($validated);

        return response()->json([
            'message' => 'Vendor updated successfully.',
            'vendor' => $vendor,
        ]);
    }

    /**
     * Suspend vendor
     */
    public function suspend(string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->firstOrFail();

        $vendor->setPrivileged([
            'status' => 'suspended',
            'suspended_at' => now(),
            'suspension_reason' => request()->input('reason', 'Violation of platform policies'),
        ]);

        // Suspend all products
        $vendor->products()->where('status', 'active')->update(['status' => 'suspended']);

        return response()->json([
            'message' => 'Vendor suspended successfully. All products deactivated.',
            'vendor' => $vendor,
        ]);
    }

    /**
     * Reactivate vendor
     */
    public function reactivate(string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->firstOrFail();

        $vendor->setPrivileged([
            'status' => 'active',
            'suspended_at' => null,
            'suspension_reason' => null,
        ]);

        return response()->json([
            'message' => 'Vendor reactivated. Their products stay suspended until each is reviewed.',
            'vendor' => $vendor,
        ]);
    }

    /**
     * Get vendor ratings/reviews
     */
    public function reviews(string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->firstOrFail();

        // Get reviews from order items with ratings
        $reviews = []; // Would join with reviews table

        return response()->json([
            'vendor' => [
                'uuid' => $vendor->uuid,
                'name' => $vendor->name,
            ],
            'reviews' => $reviews,
            'avg_rating' => $vendor->products()->avg('rating') ?? 0,
        ]);
    }

    /**
     * Delete vendor permanently
     */
    public function destroy(string $uuid): JsonResponse
    {
        $vendor = User::where('uuid', $uuid)
            ->whereIn('role', ['agrodealer', 'seller'])
            ->firstOrFail();

        // Revoke all tokens and delete
        $vendor->tokens()->delete();
        $vendor->products()->delete();
        $vendor->delete();

        return response()->json([
            'message' => 'Vendor deleted successfully.',
        ]);
    }
}
