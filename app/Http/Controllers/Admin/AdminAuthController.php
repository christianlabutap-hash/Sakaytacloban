<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Database-backed sign-in for TOMECO personnel.
 *
 * Credentials are checked by Laravel's web guard against the users table,
 * failed attempts are rate limited per IP, and sign-in/sign-out events are
 * written to the activity log. Role permissions live on the user record.
 */
class AdminAuthController extends Controller
{
    public function __construct(protected TransportationDataProvider $data) {}

    /** Show the login form, or skip straight to the dashboard when signed in. */
    public function showLogin(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.auth.login');
    }

    /**
     * Verify credentials and start an authenticated session.
     *
     * Limits each IP to five failed attempts per minute; a success clears the
     * counter and regenerates the session id to prevent fixation.
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $throttleKey = 'admin-login:'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return back()->withErrors([
                'email' => 'Too many sign-in attempts. Please wait '.RateLimiter::availableIn($throttleKey).' seconds.',
            ])->onlyInput('email');
        }

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($throttleKey, 60);

            return back()->withErrors(['email' => 'These credentials do not match a TOMECO account.'])->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        $user = Auth::user();
        $this->data->log('admin.login', $user->email, ['role' => $user->role], $user->name.' signed in.');

        return redirect()->route('admin.dashboard')->with('status', 'Signed in as '.$user->name.'.');
    }

    /** Record the sign-out, then end the guard session and CSRF token. */
    public function logout(Request $request)
    {
        $user = Auth::user();

        if ($user) {
            $this->data->log('admin.logout', $user->email, [], $user->name.' signed out.');
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('status', 'You have signed out.');
    }
}
