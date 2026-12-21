<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Support\UploadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AdminProfileController extends Controller
{
    /**
     * Get admin profile
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'uuid' => $user->uuid,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'avatar' => $user->avatar,
                'status' => $user->status,
                'kyc_status' => $user->kyc_status,
                'preferred_language' => $user->preferred_language,
                'last_active_at' => $user->last_active_at,
                'created_at' => $user->created_at,
                'permissions' => $user->getAllPermissions()->pluck('name'),
                'roles' => $user->getRoleNames(),
            ],
        ]);
    }

    /**
     * Update admin profile
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            // The address is how the password is reset, so a borrowed session
            // must not be enough to move it: the current password is.
            'email' => ['sometimes', 'email', 'max:255', 'unique:users,email,'.$user->id, 'unique:users,pending_email,'.$user->id],
            'phone' => ['sometimes', 'string', 'regex:/^255[0-9]{9}$/', 'unique:users,phone,'.$user->id],
            'preferred_language' => ['sometimes', 'string', 'in:sw,en,lg,rw,fr'],
        ]);

        $emailChanges = isset($validated['email']) && strcasecmp($validated['email'], (string) $user->email) !== 0;
        $phoneChanges = isset($validated['phone']) && $validated['phone'] !== $user->phone;

        if ($emailChanges || $phoneChanges) {
            $request->validate(['current_password' => ['required', 'string']]);

            if (! $user->password || ! Hash::check($request->input('current_password'), $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => [__('auth_flows.current_password_wrong')],
                ]);
            }
        }

        // The new address waits in pending_email until its owner confirms it,
        // the same as POST /api/auth/email/change.
        if ($emailChanges) {
            $user->forceFill([
                'pending_email' => strtolower($validated['email']),
                'pending_email_requested_at' => now(),
            ]);
        }
        if ($phoneChanges) {
            $user->forceFill(['phone_verified_at' => null]);
        }
        unset($validated['email']);

        $user->fill($validated)->save();

        if ($emailChanges) {
            $user->sendPendingEmailVerificationNotification();
        }

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => [
                'uuid' => $user->uuid,
                'name' => $user->name,
                'email' => $user->email,
                'pending_email' => $user->pending_email,
                'phone' => $user->phone,
                'preferred_language' => $user->preferred_language,
            ],
        ]);
    }

    /**
     * Change password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'confirmed', ...PasswordController::passwordRules()],
        ]);

        $user = $request->user();

        if (! Hash::check($request->input('current_password'), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->setPrivileged([
            'password' => Hash::make($request->input('new_password')),
        ]);

        // Revoke all tokens except current
        $currentToken = $user->currentAccessToken();
        $user->tokens()->where('id', '!=', $currentToken->id)->delete();

        return response()->json([
            'message' => 'Password changed successfully. All other sessions have been logged out.',
        ]);
    }

    /**
     * Update avatar
     */
    public function updateAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'avatar' => ['required', ...UploadRules::raster(2048)],
        ]);

        $user = $request->user();

        $path = $request->file('avatar')->store('avatars', 'public');
        $user->update(['avatar' => $path]);

        return response()->json([
            'message' => 'Avatar updated successfully.',
            'avatar' => $path,
        ]);
    }

    /**
     * Get admin activity log
     */
    public function activityLog(Request $request): JsonResponse
    {
        $user = $request->user();

        // Since we don't have a dedicated activity log table yet,
        // return recent orders, escrows, and KYC actions as proxy
        $activities = [];

        // Recent orders managed
        $recentOrders = Order::where('updated_at', '>=', now()->subDays(30))
            ->orderBy('updated_at', 'desc')
            ->limit(20)
            ->get(['uuid', 'status', 'updated_at']);

        foreach ($recentOrders as $order) {
            $activities[] = [
                'type' => 'order',
                'description' => "Order {$order->uuid} status changed to {$order->status}",
                'timestamp' => $order->updated_at,
            ];
        }

        // Recent user registrations
        $recentUsers = User::where('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get(['name', 'role', 'created_at']);

        foreach ($recentUsers as $newUser) {
            $activities[] = [
                'type' => 'user',
                'description' => "New {$newUser->role} registered: {$newUser->name}",
                'timestamp' => $newUser->created_at,
            ];
        }

        // Sort by timestamp
        usort($activities, function ($a, $b) {
            return strtotime($b['timestamp']) - strtotime($a['timestamp']);
        });

        return response()->json([
            'activities' => array_slice($activities, 0, 50),
        ]);
    }
}
