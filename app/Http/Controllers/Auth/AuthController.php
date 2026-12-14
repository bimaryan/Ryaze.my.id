<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function __construct(
        protected readonly \App\Services\TotpService $totp
    ) {
    }

    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_MINUTES = 5;

    // Menampilkan halaman login
    public function loginindex(Request $request)
    {
        return Inertia::render('Auth/Login', [
            'siteName' => \App\Models\Setting::where('key', 'site_name')->value('value') ?? 'Ryaze Portal',
            'seoTitle' => 'Masuk | Ryaze',
            'seoDescription' => 'Masuk ke akun Ryaze Anda untuk mengelola hosting, joki, dan layanan digital Anda.',
            'robots' => 'noindex, nofollow',
        ]);
    }

    // Menampilkan halaman register
    public function registerindex(Request $request)
    {
        $enableRegistration = \App\Models\Setting::where('key', 'enable_registration')->value('value');
        if (isset($enableRegistration) && $enableRegistration == '0') {
            return redirect()->route('login')->with('error', 'Pendaftaran akun baru ditutup sementara.');
        }

        return Inertia::render('Auth/Register', [
            'siteName' => \App\Models\Setting::where('key', 'site_name')->value('value') ?? 'Ryaze Portal',
            'seoTitle' => 'Daftar | Ryaze',
            'seoDescription' => 'Buat akun Ryaze gratis untuk mulai menggunakan shared hosting dan layanan digital lainnya.',
            'robots' => 'noindex, nofollow',
        ]);
    }

    // Memproses data login
    public function loginProcess(Request $request)
    {
        // 1. Validasi dasar
        $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string',
            'cf-turnstile-response' => 'required',
        ], [
            'cf-turnstile-response.required' => 'Mohon selesaikan tantangan CAPTCHA.',
        ]);

        // 2. Rate limiting berbasis IP + email (lawan fuzzing & brute force)
        $throttleKey = Str::lower($request->input('email')).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login. Coba lagi dalam {$seconds} detik.",
            ])->onlyInput('email');
        }

        // 3. Validasi Cloudflare Turnstile
        if (! $this->verifyTurnstile($request->input('cf-turnstile-response'))) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_MINUTES * 60);
            return back()->withErrors([
                'captcha' => 'Validasi CAPTCHA gagal. Silakan coba lagi.',
            ])->onlyInput('email');
        }

        // 4. Cek apakah user di-lock di level DB (opsional: double protection)
        $user = User::where('email', $request->email)->first();

        if ($user && $user->locked_until && now()->lessThan($user->locked_until)) {
            $remaining = now()->diffInMinutes($user->locked_until);

            return back()->withErrors([
                'email' => "Akun terkunci sementara. Coba lagi dalam {$remaining} menit.",
            ])->onlyInput('email');
        }

        // 5. Autentikasi
        $credentials = $request->only('email', 'password');
        $remember = $request->has('remember');

        if (Auth::attempt($credentials, $remember)) {
            // Check if suspended
            if (Auth::user()->status === 'suspended') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return back()->withErrors([
                    'email' => 'Akun Anda telah ditangguhkan. Silakan hubungi admin.',
                ])->onlyInput('email');
            }

            // ── 2FA CHALLENGE ────────────────────────────────────────────
            // Akun dengan 2FA aktif belum boleh dianggap login penuh.
            // Simpan identitas di session sementara lalu arahkan keOTP.
            if ($this->totp->hasTwoFactorEnabled(Auth::user())) {
                $request->session()->put('2fa.user_id', Auth::user()->id);
                $request->session()->put('2fa.remember', $remember);

                Auth::logout();
                $request->session()->regenerate();

                // Halaman challenge adalah Blade (bukan komponen Inertia), jadi harus
                // full page visit. Inertia::location() mengirim 409 + X-Inertia-Location
                // agar client melakukan hard navigation, bukan XHR yang ditolak.
                return Inertia::location(route('two-factor.challenge'));
            }
            $request->session()->regenerate();

            // Reset counter & catat login sukses
            RateLimiter::clear($throttleKey);
            Auth::user()->update([
                'login_attempts' => 0,
                'locked_until' => null,
                'last_login_ip' => $request->ip(),
                'last_login_at' => now(),
            ]);

            return match (Auth::user()->role) {
                'superadmin' => Inertia::location('/superadmin/dashboard'),
                'admin_joki' => Inertia::location('/admin/joki/dashboard'),
                'admin_hosting' => Inertia::location('/admin/hosting/dashboard'),
                'user_joki' => Inertia::location('/user/joki/dashboard'),
                'user_hosting' => Inertia::location('/user/hosting/dashboard'),
                default => Inertia::location('/dashboard'),
            };
        }

        // 6. Login gagal — increment attempt di DB juga
        RateLimiter::hit($throttleKey, self::LOCKOUT_MINUTES * 60);

        if ($user) {
            $attempts = $user->login_attempts + 1;
            $user->update([
                'login_attempts' => $attempts,
                'locked_until' => $attempts >= self::MAX_ATTEMPTS
                    ? now()->addMinutes(self::LOCKOUT_MINUTES)
                    : null,
            ]);
        }

        return back()->withErrors([
            'email' => 'Email atau password yang Anda masukkan salah.',
        ])->onlyInput('email');
    }

    // Memproses data register
    public function registerProcess(Request $request)
    {
        $enableRegistration = \App\Models\Setting::where('key', 'enable_registration')->value('value');
        if (isset($enableRegistration) && $enableRegistration == '0') {
            return redirect()->route('login')->with('error', 'Pendaftaran akun baru ditutup sementara.');
        }

        // 1. Validasi Input form register (Password diperkuat)
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'role' => 'required|in:user_joki,user_hosting',
            'cf-turnstile-response' => 'required',
            'password' => [
                'required',
                'confirmed',
                Password::min(8)        // Minimal 8 karakter
                    ->letters()         // Harus mengandung huruf
                    ->mixedCase()       // Harus mengandung huruf besar dan kecil (A-Z, a-z)
                    ->numbers()         // Harus mengandung angka (0-9)
                    ->symbols()         // Harus mengandung simbol (@, #, $, dll)
                    ->uncompromised(),   // (Opsional) Cek apakah password ini pernah bocor di database hacker global
            ],
        ], [
            'email.unique' => 'Email ini sudah terdaftar.',
            'role.in' => 'Pilihan layanan tidak valid.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
            // Custom pesan error untuk password yang kuat
            'password.min' => 'Password minimal harus 8 karakter.',
            'password.letters' => 'Password harus mengandung setidaknya satu huruf.',
            'password.mixed_case' => 'Password harus mengandung huruf besar dan huruf kecil.',
            'password.numbers' => 'Password harus mengandung setidaknya satu angka.',
            'password.symbols' => 'Password harus mengandung setidaknya satu simbol (!, @, #, dst).',
            'password.uncompromised' => 'Password ini terlalu umum dan tidak aman. Silakan gunakan password lain.',
            'cf-turnstile-response.required' => 'Mohon selesaikan tantangan CAPTCHA.',
        ]);

        // 1.5 Validasi Cloudflare Turnstile
        if (! $this->verifyTurnstile($request->input('cf-turnstile-response'))) {
            return back()->withErrors([
                'captcha' => 'Validasi CAPTCHA gagal. Silakan coba lagi.',
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // 2. Simpan User Baru ke Database
        $referrerId = null;
        if ($request->has('ref')) {
            $referrer = User::where('referral_code', $request->ref)->first();
            if ($referrer) {
                $referrerId = $referrer->id;
            }
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'hosting_storage_limit_mb' => User::getPlanLimits('free')['storage_mb'],
            'referral_code' => Str::random(8),
            'referred_by' => $referrerId,
        ]);

        // 2.2 Tautkan Sesi Konsultasi AI (jika ada)
        if ($request->filled('consultation_token')) {
            $consultation = \App\Models\ConsultationSession::where('token', $request->input('consultation_token'))->first();
            if ($consultation) {
                $consultation->update([
                    'user_id' => $user->id,
                    'status' => 'converted'
                ]);
            }
        }


        // 2.3 Kirim email verifikasi (listener Registered bawaan Laravel akan
        // memanggil sendEmailVerificationNotification() -> CustomVerifyEmail).
        event(new Registered($user));

        // 3. Auto-Login setelah berhasil register
        Auth::login($user);

        // 4. Redirect sesuai role yang dipilih saat daftar
        if ($user->role === 'user_joki') {
            return Inertia::location('/user/joki/dashboard');
        } else {
            return Inertia::location('/user/hosting/dashboard');
        }
    }

    public function logout(Request $request)
    {
        Auth::logout();

        // Mencegah Session Fixation Attack
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    /**
     * Memverifikasi token Cloudflare Turnstile
     *
     * @param string $token
     * @return bool
     */
    private function verifyTurnstile(?string $token): bool
    {
        if (empty($token)) {
            return false;
        }

        $secret = config('services.turnstile.secret_key');

        if (empty($secret)) {
            // Fail-closed di production: tanpa secret key, CAPTCHA tidak boleh dianggap valid.
            if (app()->environment('production')) {
                return false;
            }

            // Dev convenience: biarkan lolos agar form tidak mati saat development
            return true;
        }

        try {
            $response = Http::asForm()->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret,
                'response' => $token,
            ]);

            $result = $response->json();
            return isset($result['success']) && $result['success'] === true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
