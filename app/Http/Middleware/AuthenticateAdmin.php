<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts every /admin page (except login) to a signed-in TOMECO account.
 */
class AuthenticateAdmin
{
    /**
     * Reject guests (redirect for pages, 401 for JSON). Laravel's guard also
     * drops the session automatically when the account no longer exists.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Administrative sign-in required.'], 401);
            }

            return redirect()->route('admin.login')->with('status', 'Please sign in to open the TOMECO dashboard.');
        }

        return $next($request);
    }
}
