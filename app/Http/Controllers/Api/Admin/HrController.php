<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class HrController extends Controller
{
    /** Every entry has to exist in App\Support\Roles. */
    private const STAFF = [Roles::ADMIN, Roles::AGRONOMIST, Roles::VETERINARY, Roles::LOGISTICS, Roles::MODERATOR];

    /**
     * The form offered these, but there is no column for any of them: saving
     * a staff member failed, or dropped the value while reporting success.
     * Refused until HR records have a table of their own.
     */
    private const UNSUPPORTED = [
        'department' => ['prohibited'],
        'employee_id' => ['prohibited'],
        'joining_date' => ['prohibited'],
        'salary' => ['prohibited'],
        'address' => ['prohibited'],
        'emergency_contact' => ['prohibited'],
    ];

    /**
     * List all staff/employees (users with staff roles)
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::whereIn('role', self::STAFF)
            ->with('tenant')
            ->latest();

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('phone', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        if ($request->has('role')) {
            $query->where('role', $request->input('role'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $staff = $query->paginate(50);

        return response()->json([
            'staff' => $staff,
        ]);
    }

    /**
     * Create new staff member
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users'],
            'phone' => ['required', 'string', 'regex:/^255[0-9]{9}$/', 'unique:users'],
            'role' => ['required', 'string', Roles::rule(self::STAFF)],
            'password' => ['required', ...PasswordController::passwordRules()],
            'tenant_id' => ['required', 'exists:tenants,id'],
            ...self::UNSUPPORTED,
        ]);

        abort_unless($request->user()->canGrantRole($validated['role']), 403, 'Only a superadmin may grant a staff role.');

        $validated['password'] = Hash::make($validated['password']);
        $validated['status'] = 'active';
        $validated['kyc_status'] = 'verified';
        $validated['is_verified_expert'] = in_array($validated['role'], [Roles::AGRONOMIST, Roles::VETERINARY], true);
        $validated['phone_verified_at'] = now();
        $validated['email_verified_at'] = now();

        $user = User::provision($validated);
        $user->syncRoles([Role::firstOrCreate(['name' => $validated['role'], 'guard_name' => 'web'])]);

        return response()->json([
            'message' => 'Staff member created successfully.',
            'staff' => $user,
        ], 201);
    }

    /**
     * Show staff member details
     */
    public function show(string $uuid): JsonResponse
    {
        $staff = User::where('uuid', $uuid)
            ->whereIn('role', self::STAFF)
            ->with('tenant')
            ->firstOrFail();

        return response()->json([
            'staff' => $staff,
            'permissions' => $staff->getAllPermissions()->pluck('name'),
            'roles' => $staff->getRoleNames(),
        ]);
    }

    /**
     * Update staff member
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $staff = User::where('uuid', $uuid)
            ->whereIn('role', self::STAFF)
            ->firstOrFail();
        $this->authorizeChange($request, $staff);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'unique:users,email,'.$staff->id],
            'phone' => ['sometimes', 'string', 'regex:/^255[0-9]{9}$/', 'unique:users,phone,'.$staff->id],
            'role' => ['sometimes', 'string', Roles::rule(self::STAFF)],
            'status' => ['sometimes', 'string', 'in:active,suspended,terminated'],
            ...self::UNSUPPORTED,
        ]);

        if (isset($validated['role']) && $validated['role'] !== $staff->role) {
            abort_unless($request->user()->canGrantRole($validated['role']), 403, 'Only a superadmin may grant a staff role.');
            $staff->syncRoles([$validated['role']]);
        }

        // role and status are not mass-assignable. update() dropped them and
        // still answered "updated".
        $staff->setPrivileged($validated);

        return response()->json([
            'message' => 'Staff member updated successfully.',
            'staff' => $staff,
        ]);
    }

    /**
     * Delete/terminate staff member
     */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $staff = User::where('uuid', $uuid)
            ->whereIn('role', self::STAFF)
            ->firstOrFail();
        $this->authorizeChange($request, $staff);
        abort_if($request->user()->is($staff), 403, 'You cannot terminate your own account.');

        // Soft delete by suspending
        $staff->setPrivileged([
            'status' => 'terminated',
            'is_active' => false,
        ]);

        // Revoke all tokens
        $staff->tokens()->delete();

        return response()->json([
            'message' => 'Staff member terminated successfully.',
        ]);
    }

    /**
     * Get HR statistics
     */
    public function statistics(): JsonResponse
    {
        $stats = [
            'total_staff' => User::whereIn('role', self::STAFF)->count(),
            'by_role' => [
                'admin' => User::where('role', 'admin')->count(),
                'agronomist' => User::where('role', 'agronomist')->count(),
                'veterinary' => User::where('role', 'veterinary')->count(),
                'logistics' => User::where('role', 'logistics')->count(),
                'moderator' => User::where('role', 'moderator')->count(),
            ],
            'by_status' => [
                'active' => User::whereIn('role', self::STAFF)->where('status', 'active')->count(),
                'suspended' => User::whereIn('role', self::STAFF)->where('status', 'suspended')->count(),
                'terminated' => User::whereIn('role', self::STAFF)->where('status', 'terminated')->count(),
            ],
            'new_this_month' => User::whereIn('role', self::STAFF)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count(),
        ];

        return response()->json($stats);
    }

    /**
     * Assign permissions to staff
     */
    public function assignPermissions(Request $request, string $uuid): JsonResponse
    {
        $staff = User::where('uuid', $uuid)
            ->whereIn('role', self::STAFF)
            ->firstOrFail();

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $request->user()->authorizePermissionGrant($staff, $validated['permissions']);

        $staff->syncPermissions($validated['permissions']);

        return response()->json([
            'message' => 'Permissions updated successfully.',
            'permissions' => $staff->getAllPermissions()->pluck('name'),
        ]);
    }

    private function authorizeChange(Request $request, User $target): void
    {
        abort_unless($request->user()->canManageAccount($target), 403, 'Only a superadmin may change a staff account.');
    }
}
