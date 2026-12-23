<?php

namespace App\Http\Middleware;

use App\Support\Roles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs after AdminMiddleware. Reads the role column, never User::can(). */
class EnsureSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== Roles::SUPERADMIN) {
            return response()->json(['message' => 'Superadmin access required'], 403);
        }

        return $next($request);
    }
}
