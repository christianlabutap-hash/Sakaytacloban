<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role gate for sensitive actions such as publishing a route.
 *
 * Usage: ->middleware('admin.role:administrator,tomeco_publisher')
 */
class EnsureAdminRole
{
    /**
     * Allow the request only when the authenticated user's role is one of the
     * supplied roles; otherwise return 403 JSON or a validation error.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $role = Auth::user()?->role;

        if (! in_array($role, $roles, true)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Your role is not allowed to perform this action.'], 403);
            }

            return back()->withErrors([
                'authorization' => 'Your TOMECO role is not allowed to perform this action: '.implode(', ', $roles).' permission required.',
            ]);
        }

        return $next($request);
    }
}
