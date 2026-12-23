<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isAdmin() || ! $user->isUsable()) {
            return response()->json(['message' => 'Admin access required'], 403);
        }

        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $user->requiresSecondFactor() && ! $token->can('admin')) {
            return response()->json([
                'message' => __('auth_flows.second_factor_required'),
                'second_factor_required' => true,
            ], 403);
        }

        return $next($request);
    }
}
