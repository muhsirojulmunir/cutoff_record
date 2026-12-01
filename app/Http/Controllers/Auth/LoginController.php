<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLoginForm(Request $request): Response
    {
        $lockedUsername = (string) $request->session()->get('login_locked_username', '');
        $initialLockout = null;

        if ($lockedUsername !== '') {
            $remaining = $this->getRemainingLockSeconds($this->throttleKey($lockedUsername, (string) $request->ip()));
            if ($remaining > 0) {
                $initialLockout = [
                    'username' => $lockedUsername,
                    'seconds'  => $remaining,
                ];
            } else {
                $request->session()->forget('login_locked_username');
            }
        }

        return Inertia::render('Auth/Login', [
            'initialLockout' => $initialLockout,
        ]);
    }

    private function throttleKey(string $username, string $ip): string
    {
        return Str::transliterate(Str::lower(trim($username)) . '|' . $ip);
    }

    private function getRemainingLockSeconds(string $key): int
    {
        $lockUntil = (int) Cache::get("login_lock_until:{$key}", 0);
        return max(0, $lockUntil - time());
    }

    private function formatLockMessage(int $seconds, int $attempts): string
    {
        $maxLabel = $attempts > 5 ? "percobaan ke-{$attempts}" : 'maksimal 5x';
        return "Terlalu banyak percobaan login gagal ({$maxLabel}). Silakan coba lagi dalam {$seconds} detik.";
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

        $throttleKey = $this->throttleKey($username, (string) $request->ip());
        $remaining = $this->getRemainingLockSeconds($throttleKey);

        if ($remaining > 0) {
            $attempts = (int) Cache::get("login_attempts:{$throttleKey}", 5);
            $request->session()->put('login_locked_username', $username);
            return back()->withErrors([
                'username' => $this->formatLockMessage($remaining, $attempts),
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
            $attempts = (int) Cache::get("login_attempts:{$throttleKey}", 0) + 1;
            Cache::put("login_attempts:{$throttleKey}", $attempts, now()->addMinutes(30));

            if ($attempts >= 5) {
                // Penalti mulai dihitung penuh saat salah ke-5 (60s), lalu naik 2x lipat (120s, 240s, dst, maks 15 menit)
                $penaltySeconds = min(900, 60 * (2 ** ($attempts - 5)));
                Cache::put("login_lock_until:{$throttleKey}", time() + $penaltySeconds, $penaltySeconds + 5);
                $request->session()->put('login_locked_username', $username);

                return back()->withErrors([
                    'username' => $this->formatLockMessage($penaltySeconds, $attempts),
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
            return back()->withErrors([
                'username' => 'Akun Anda telah dinonaktifkan. Hubungi administrator.',
            ])->onlyInput('username');
        }

        Cache::forget("login_attempts:{$throttleKey}");
        Cache::forget("login_lock_until:{$throttleKey}");
        $request->session()->forget('login_locked_username');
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
