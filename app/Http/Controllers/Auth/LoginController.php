<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLoginForm(): Response
    {
        return Inertia::render('Auth/Login');
    }

    /**
     * Handle the incoming login request.
     */
    public function login(Request $request): RedirectResponse
    {
        $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $username = trim($request->input('username'));
        $password = $request->input('password');
        $remember = $request->boolean('remember');

        $throttleKey = Str::transliterate(Str::lower($username) . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withErrors([
                'username' => "Terlalu banyak percobaan login gagal (maksimal 5x). Silakan coba lagi dalam {$seconds} detik.",
            ])->onlyInput('username');
        }

        // Cek login via username (pada kolom email)
        $attempt = Auth::attempt(['email' => $username, 'password' => $password], $remember);

        if (!$attempt) {
            if (!str_contains($username, '@')) {
                $attempt = Auth::attempt(['email' => $username . '@company.com', 'password' => $password], $remember);
            } else {
                $stripped = explode('@', $username)[0];
                $attempt = Auth::attempt(['email' => $stripped, 'password' => $password], $remember);
            }
        }

        if (!$attempt) {
            RateLimiter::hit($throttleKey, 60);
            $attempts = RateLimiter::attempts($throttleKey);

            if ($attempts >= 5) {
                $seconds = max(1, RateLimiter::availableIn($throttleKey));
                return back()->withErrors([
                    'username' => "Terlalu banyak percobaan login gagal (maksimal 5x). Silakan coba lagi dalam {$seconds} detik.",
                ])->onlyInput('username');
            }

            if ($attempts === 4) {
                return back()->withErrors([
                    'username' => 'Username atau password tidak sesuai. Peringatan: sekali lagi salah akan tidak bisa login selama 60 detik.',
                ])->onlyInput('username');
            }

            return back()->withErrors([
                'username' => 'Username atau password yang Anda masukkan tidak sesuai.',
            ])->onlyInput('username');
        }

        // Block inactive accounts
        if (!Auth::user()->isActive()) {
            Auth::logout();
            RateLimiter::hit($throttleKey, 60);
            return back()->withErrors([
                'username' => 'Akun Anda telah dinonaktifkan. Hubungi administrator.',
            ])->onlyInput('username');
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Destroy the user's session.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
