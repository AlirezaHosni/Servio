<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    /** GET /login → show the Vue page resources/js/Pages/Auth/Login.vue */
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    /** POST /login */
    public function store(LoginRequest $request): RedirectResponse
    {
        // Validation already passed (LoginRequest::rules) before we got here.
        $request->authenticate();

        // New session ID after login: prevents "session fixation" (an attacker who
        // planted a known session ID before login can't ride on it afterwards).
        $request->session()->regenerate();

        // Back to the page they originally wanted (e.g. /servers/3), or the dashboard.
        return redirect()->intended(route('dashboard'));
    }

    /** POST /logout */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();      // drop all session data
        $request->session()->regenerateToken(); // new CSRF token

        return redirect()->route('login');
    }
}
