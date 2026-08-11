<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $expectedEmail = config('neltools.admin_email');
        $expectedPassword = config('neltools.admin_password');

        if (! $expectedEmail || ! $expectedPassword) {
            return back()->withErrors([
                'email' => 'Konto admina nie jest skonfigurowane (ustaw ADMIN_EMAIL i ADMIN_PASSWORD w .env).',
            ]);
        }

        $emailOk = hash_equals($expectedEmail, $credentials['email']);
        $passwordOk = hash_equals($expectedPassword, $credentials['password']);

        if (! $emailOk || ! $passwordOk) {
            return back()->withErrors(['email' => 'Nieprawidłowy e-mail lub hasło.'])->onlyInput('email');
        }

        $request->session()->regenerate();
        $request->session()->put('admin_authenticated', true);

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget('admin_authenticated');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
