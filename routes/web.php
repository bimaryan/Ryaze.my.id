<?php

use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Home\HomeController;
use App\Http\Controllers\Hosting\Admin\DashboardController as HostingAdminDashboardController;
use App\Http\Controllers\Hosting\User\DashboardController;
use App\Http\Controllers\Hosting\User\DatabaseController;
use App\Http\Controllers\Hosting\User\StorageController;
use App\Http\Controllers\Hosting\User\DomainController;
use App\Http\Controllers\Hosting\User\CronController;
use App\Http\Controllers\Hosting\User\WhoisController;
use App\Http\Controllers\Joki\Admin\DashboardController as JokiAdminDashboardController;
use App\Http\Controllers\Joki\User\DashboardController as UserJokiDashboardController;
use App\Http\Controllers\Joki\User\ProgressController;
use App\Http\Controllers\Joki\User\RiwayatController;
use App\Http\Controllers\Blog\BlogController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::view('/consultation', 'pages.consultation.index')->name('consultation');
Route::get('/privacy', fn () => Inertia::render('Legal/Privacy', [
    'seoTitle' => 'Kebijakan Privasi | Ryaze',
    'seoDescription' => 'Kebijakan privasi Ryaze: data apa yang kami kumpulkan, bagaimana data digunakan, dan hak Anda sebagai pengguna layanan hosting dan jasa digital kami.',
    'canonical' => route('privacy'),
    'ogImage' => asset('og-image.png'),
]))->name('privacy');
Route::get('/terms', fn () => Inertia::render('Legal/Terms', [
    'seoTitle' => 'Syarat & Ketentuan | Ryaze',
    'seoDescription' => 'Syarat dan ketentuan penggunaan layanan Ryaze: aturan akun, pembayaran, penggunaan sumber daya hosting, dan batasan tanggung jawab.',
    'canonical' => route('terms'),
    'ogImage' => asset('og-image.png'),
]))->name('terms');

// Info Update — halaman publik, tanpa login.
Route::get('/updates', [\App\Http\Controllers\Update\InfoUpdateController::class, 'index'])->name('updates.index');
Route::get('/updates/{slug}', [\App\Http\Controllers\Update\InfoUpdateController::class, 'show'])->name('updates.show');
Route::get('/sitemap.xml', function () {
    $articles = \App\Models\Article::published()->latest('updated_at')->get();
    $categories = \App\Models\ArticleCategory::whereHas('articles', fn ($query) => $query->published())
        ->orderBy('name')->get();
    $updates = \App\Models\InfoUpdate::published()->latest('updated_at')->get();

    return response()->view('sitemap', compact('articles', 'categories', 'updates'))
        ->header('Content-Type', 'text/xml; charset=UTF-8');
});

// ── BLOG PUBLIK ─────────────────────────────────────────────
Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/kategori/{slug}', [BlogController::class, 'category'])->name('blog.category');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

// ── PORTFOLIO PUBLIK ────────────────────────────────────────
Route::get('/portfolio', [\App\Http\Controllers\Home\PortfolioController::class, 'index'])->name('portfolio.index');
Route::get('/portfolio/resume', [\App\Http\Controllers\Home\PortfolioController::class, 'downloadResume'])->name('portfolio.resume');
Route::post('/portfolio/contact', [\App\Http\Controllers\Home\PortfolioController::class, 'sendContact'])
    ->middleware('throttle:10,1')
    ->name('portfolio.contact');

// ── PRODUK DIGITAL & TIP JAR ─────────────────────────────────
Route::post('/portfolio/products/{slug}/checkout', [\App\Http\Controllers\Home\PortfolioController::class, 'checkoutProduct'])
    ->middleware('throttle:10,1')
    ->name('portfolio.products.checkout');
Route::get('/pembelian/{order_id}', [\App\Http\Controllers\Home\PortfolioController::class, 'purchaseStatus'])
    ->name('portfolio.products.status');
Route::get('/portfolio/download/{order_id}', [\App\Http\Controllers\Home\PortfolioController::class, 'downloadProduct'])
    ->name('portfolio.products.download');
Route::post('/portfolio/tip', [\App\Http\Controllers\Home\PortfolioController::class, 'createTip'])
    ->middleware('throttle:10,1')
    ->name('portfolio.tip');
Route::get('/tip/sukses/{order_id}', [\App\Http\Controllers\Home\PortfolioController::class, 'tipSuccess'])
    ->name('portfolio.tip.success');

// ── WHOIS / RDAP LOOKUP (PUBLIK) ─────────────────────────────
Route::get('/whois', [WhoisController::class, 'index'])->name('whois.index');
Route::post('/whois/lookup', [WhoisController::class, 'lookup'])
    ->middleware('throttle:20,1')
    ->name('whois.lookup');



Route::middleware(['throttle:10,1'])->group(function () {
    Route::get('/login', [AuthController::class, 'loginindex'])->name('login');
    Route::get('/register', [AuthController::class, 'registerindex'])->name('register');
    Route::post('/login', [AuthController::class, 'loginProcess'])->name('login.process');
    Route::post('/register', [AuthController::class, 'registerProcess'])->name('register.process');

    // Google OAuth Routes
    Route::get('/auth/google', [\App\Http\Controllers\Auth\GoogleController::class, 'redirectToGoogle'])->name('auth.google');
    Route::get('/auth/google/callback', [\App\Http\Controllers\Auth\GoogleController::class, 'handleGoogleCallback'])->name('auth.google.callback');

    // Password Reset Routes
    Route::get('forgot-password', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('forgot-password', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('reset-password/{token}', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'showResetForm'])->name('password.reset');

    if (app()->isLocal()) {
        Route::get('/dev/login-as/{role}', function ($role) {
            $user = \App\Models\User::where('role', $role)->first();
            if ($user) {
                \Illuminate\Support\Facades\Auth::login($user);
                return redirect()->to($role === 'superadmin' ? route('superadmin.dashboard') : route('user_hosting.dashboard'));
            }
            return 'User not found';
        });
    }
    Route::post('reset-password', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'reset'])->name('password.update');
});


// ── 2FA LOGIN CHALLENGE (setelah password benar, sebelum sesi penuh) ────────
Route::middleware(['throttle:10,1'])->group(function () {
    Route::get('/two-factor-challenge', [TwoFactorController::class, 'challenge'])
        ->name('two-factor.challenge');
    Route::post('/two-factor-challenge/verify', [TwoFactorController::class, 'verifyChallenge'])
        ->name('two-factor.challenge.verify');
});
Route::middleware('auth')->group(function () {

    // ── TWO-FACTOR AUTHENTICATION (2FA) ─────────────────────────────
    Route::get('/profile/two-factor', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('/profile/two-factor/generate', [TwoFactorController::class, 'generate'])
        ->middleware('throttle:10,1')->name('two-factor.generate');
    Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])
        ->middleware('throttle:10,1')->name('two-factor.confirm');
    Route::get('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])
        ->name('two-factor.recovery-codes');
    Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])
        ->middleware('throttle:10,1')->name('two-factor.recovery-codes.regenerate');
    Route::delete('/profile/two-factor', [TwoFactorController::class, 'disable'])
        ->middleware('throttle:10,1')->name('two-factor.disable');

    // ── PROFIL USER ───────────────────────────────────────────────
    Route::get('/profile', [App\Http\Controllers\ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [App\Http\Controllers\ProfileController::class, 'update'])->name('profile.update');

    // ── SELECT SERVICE (GOOGLE AUTH) — tidak perlu verified ───────
    Route::get('/select-service', [\App\Http\Controllers\Auth\GoogleController::class, 'showSelectService'])
        ->name('auth.select_service')
        ->withoutMiddleware(['verified']);
    Route::post('/select-service', [\App\Http\Controllers\Auth\GoogleController::class, 'storeService'])
        ->name('auth.select_service.store')
        ->withoutMiddleware(['verified']);

    // ── EMAIL VERIFICATION ─────────────────────────────────────────
    Route::get('/email/verify', function () {
        return Inertia::render('Auth/VerifyEmail', [
            'siteName' => \App\Models\Setting::where('key', 'site_name')->value('value') ?? 'Ryaze Portal',
        ]);
    })->name('verification.notice');

    Route::get('/email/verify/{id}/{hash}', function (\Illuminate\Foundation\Auth\EmailVerificationRequest $request) {
        $request->fulfill();
        $user = $request->user();
        $redirect = match ($user->role) {
            'superadmin' => '/superadmin/dashboard',
            'admin_joki' => '/admin/joki/dashboard',
            'admin_hosting' => '/admin/hosting/dashboard',
            'user_joki' => '/user/joki/dashboard',
            'user_hosting' => '/user/hosting/dashboard',
            default => '/dashboard',
        };
        return redirect($redirect)->with('success', 'Email berhasil diverifikasi!');
    })->middleware(['signed'])->name('verification.verify');

    Route::post('/email/verification-notification', function (\Illuminate\Http\Request $request) {
        $request->user()->sendEmailVerificationNotification();
        return back()->with('success', 'Link verifikasi telah dikirim ulang ke email Anda!');
    })->middleware(['throttle:6,1'])->name('verification.send');
    // ── WALLET & AFFILIATE (wajib email terverifikasi, sama seperti grup role) ──
    Route::get('/user/wallet', [\App\Http\Controllers\WalletController::class, 'history'])->middleware('verified')->name('user.wallet.history');
    Route::post('/user/wallet/topup', [\App\Http\Controllers\WalletController::class, 'topUp'])->middleware('verified')->name('user.wallet.topup');
    Route::get('/user/wallet/withdraw', [\App\Http\Controllers\WalletController::class, 'withdrawForm'])->middleware('verified')->name('user.wallet.withdraw');
    Route::post('/user/wallet/withdraw', [\App\Http\Controllers\WalletController::class, 'withdrawProcess'])->middleware('verified')->name('user.wallet.withdraw.process');
    Route::get('/user/affiliate', [\App\Http\Controllers\AffiliateController::class, 'dashboard'])->middleware('verified')->name('user.affiliate.dashboard');

    // ── LOGOUT ───────────────────────────────────────────────────
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::post('/notifications/mark-all-read', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.markAllRead');
    Route::post('/notifications/{id}/mark-read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.markRead');

    // ═══════════════════════════════════════════════════════════════
    // SUPERADMIN ONLY
    // ═══════════════════════════════════════════════════════════════
    Route::middleware(['role:superadmin', 'verified'])->group(function () {

        // Katalog komponen UI — alat bantu pengembangan: satu halaman yang
        // menampilkan seluruh komponen design-system dalam keadaan nyata
        // (light & dark) supaya mudah dicek sebelum dipakai.
        Route::view('/dev/ui-showcase', 'dev.ui-showcase')->name('dev.ui-showcase');

        Route::get('superadmin/dashboard', [AdminDashboardController::class, 'index'])->name('superadmin.dashboard');
        Route::get('superadmin/server-status', [AdminDashboardController::class, 'getServerStatus'])->name('superadmin.server_status');

        // Laporan Keuangan
        Route::get('superadmin/finance', [\App\Http\Controllers\Admin\FinanceController::class, 'index'])->name('superadmin.finance');
        
        // Backup Sistem
        Route::get('superadmin/backup', [\App\Http\Controllers\Admin\BackupController::class, 'index'])->name('superadmin.backup.index');
        Route::post('superadmin/backup/create', [\App\Http\Controllers\Admin\BackupController::class, 'create'])->name('superadmin.backup.create');
        Route::get('superadmin/backup/download/{filename}', [\App\Http\Controllers\Admin\BackupController::class, 'download'])->name('superadmin.backup.download');
        Route::delete('superadmin/backup/{filename}', [\App\Http\Controllers\Admin\BackupController::class, 'destroy'])->name('superadmin.backup.destroy');
        Route::post('superadmin/backup/restore', [\App\Http\Controllers\Admin\BackupController::class, 'restore'])->name('superadmin.backup.restore');

        Route::get('superadmin/users', [UserController::class, 'index'])->name('superadmin.users.index');
        Route::get('superadmin/users/{hashid}', [UserController::class, 'show'])->name('superadmin.users.show');
        Route::put('superadmin/users/{hashid}/role', [UserController::class, 'updateRole'])->name('superadmin.users.role.update');
        Route::patch('superadmin/users/{hashid}/status', [UserController::class, 'toggleStatus'])->name('superadmin.users.status.toggle');
        Route::delete('superadmin/users/{hashid}', [UserController::class, 'destroy'])->name('superadmin.users.destroy');
        Route::get('superadmin/settings', [SettingController::class, 'index'])->name('superadmin.settings');
        Route::put('superadmin/settings', [SettingController::class, 'update'])->name('superadmin.settings.update');
        Route::get('superadmin/activity-logs', [ActivityLogController::class, 'index'])->name('superadmin.activity_logs');
        Route::get('superadmin/withdrawals', [\App\Http\Controllers\Admin\WithdrawalController::class, 'index'])->name('superadmin.withdrawals.index');
        Route::patch('superadmin/withdrawals/{id}/status', [\App\Http\Controllers\Admin\WithdrawalController::class, 'updateStatus'])->name('superadmin.withdrawals.update');
        Route::resource('superadmin/portfolios', \App\Http\Controllers\Admin\PortfolioController::class)->names('superadmin.portfolios');
        Route::patch('superadmin/portfolios/{hashid}/status', [\App\Http\Controllers\Admin\PortfolioController::class, 'toggleStatus'])->name('superadmin.portfolios.status.toggle');

        // Pendidikan
        Route::resource('superadmin/educations', \App\Http\Controllers\Admin\EducationController::class)->names('superadmin.educations');
        Route::patch('superadmin/educations/{hashid}/status', [\App\Http\Controllers\Admin\EducationController::class, 'toggleStatus'])->name('superadmin.educations.status.toggle');

        // Pengalaman
        Route::resource('superadmin/experiences', \App\Http\Controllers\Admin\ExperienceController::class)->names('superadmin.experiences');
        Route::patch('superadmin/experiences/{hashid}/status', [\App\Http\Controllers\Admin\ExperienceController::class, 'toggleStatus'])->name('superadmin.experiences.status.toggle');

        // Testimoni
        Route::resource('superadmin/testimonials', \App\Http\Controllers\Admin\TestimonialController::class)->except(['show'])->names('superadmin.testimonials');
        Route::patch('superadmin/testimonials/{hashid}/status', [\App\Http\Controllers\Admin\TestimonialController::class, 'toggleStatus'])->name('superadmin.testimonials.status.toggle');

        // Sertifikat
        Route::resource('superadmin/certifications', \App\Http\Controllers\Admin\CertificationController::class)->except(['show'])->names('superadmin.certifications');
        Route::patch('superadmin/certifications/{hashid}/status', [\App\Http\Controllers\Admin\CertificationController::class, 'toggleStatus'])->name('superadmin.certifications.status.toggle');

        // Pesan Kontak
        Route::get('superadmin/contact-messages', [\App\Http\Controllers\Admin\ContactMessageController::class, 'index'])->name('superadmin.contact_messages.index');
        Route::get('superadmin/contact-messages/{hashid}', [\App\Http\Controllers\Admin\ContactMessageController::class, 'show'])->name('superadmin.contact_messages.show');
        Route::delete('superadmin/contact-messages/{hashid}', [\App\Http\Controllers\Admin\ContactMessageController::class, 'destroy'])->name('superadmin.contact_messages.destroy');

        // Produk Digital
        Route::resource('superadmin/digital-products', \App\Http\Controllers\Admin\DigitalProductController::class)->except(['show'])->names('superadmin.digital_products');
        Route::patch('superadmin/digital-products/{hashid}/status', [\App\Http\Controllers\Admin\DigitalProductController::class, 'toggleStatus'])->name('superadmin.digital_products.status.toggle');
        Route::get('superadmin/digital-purchases', [\App\Http\Controllers\Admin\DigitalProductController::class, 'purchases'])->name('superadmin.digital_purchases.index');

        // Tips
        Route::get('superadmin/tips', [\App\Http\Controllers\Admin\TipController::class, 'index'])->name('superadmin.tips.index');

        // Skill & Tech Stack
        Route::get('superadmin/skills', [\App\Http\Controllers\Admin\SkillController::class, 'index'])->name('superadmin.skills.index');
        Route::post('superadmin/skills/group', [\App\Http\Controllers\Admin\SkillController::class, 'storeGroup'])->name('superadmin.skills.group.store');
        Route::put('superadmin/skills/group/{hashid}', [\App\Http\Controllers\Admin\SkillController::class, 'updateGroup'])->name('superadmin.skills.group.update');
        Route::delete('superadmin/skills/group/{hashid}', [\App\Http\Controllers\Admin\SkillController::class, 'destroyGroup'])->name('superadmin.skills.group.destroy');
        Route::post('superadmin/skills/skill', [\App\Http\Controllers\Admin\SkillController::class, 'storeSkill'])->name('superadmin.skills.skill.store');
        Route::put('superadmin/skills/skill/{hashid}', [\App\Http\Controllers\Admin\SkillController::class, 'updateSkill'])->name('superadmin.skills.skill.update');
        Route::delete('superadmin/skills/skill/{hashid}', [\App\Http\Controllers\Admin\SkillController::class, 'destroySkill'])->name('superadmin.skills.skill.destroy');
        Route::post('superadmin/skills/badge', [\App\Http\Controllers\Admin\SkillController::class, 'storeBadge'])->name('superadmin.skills.badge.store');
        Route::delete('superadmin/skills/badge/{hashid}', [\App\Http\Controllers\Admin\SkillController::class, 'destroyBadge'])->name('superadmin.skills.badge.destroy');

        // Manajemen Artikel
        Route::post('superadmin/articles/upload-image', [\App\Http\Controllers\Admin\ArticleController::class, 'uploadImage'])->name('superadmin.articles.uploadImage');
        Route::post('superadmin/articles/import', [\App\Http\Controllers\Admin\ArticleController::class, 'import'])->name('superadmin.articles.import');
        Route::post('superadmin/articles/generate-ai', [\App\Http\Controllers\Admin\ArticleController::class, 'generateAi'])->name('superadmin.articles.generate_ai');
        Route::get('superadmin/articles/template', [\App\Http\Controllers\Admin\ArticleController::class, 'downloadTemplate'])->name('superadmin.articles.template');
        Route::resource('superadmin/articles', \App\Http\Controllers\Admin\ArticleController::class)->names('superadmin.articles');
        Route::patch('superadmin/articles/{hashid}/featured', [\App\Http\Controllers\Admin\ArticleController::class, 'toggleFeatured'])->name('superadmin.articles.featured');
        Route::patch('superadmin/articles/{hashid}/status', [\App\Http\Controllers\Admin\ArticleController::class, 'toggleStatus'])->name('superadmin.articles.status');
        Route::resource('superadmin/article-categories', \App\Http\Controllers\Admin\ArticleCategoryController::class)->names('superadmin.article_categories');
        
        // Promo Events
        Route::post('superadmin/promo-events/generate-description', [\App\Http\Controllers\Admin\PromoEventController::class, 'generateDescription'])
            ->middleware('throttle:15,1')
            ->name('admin.promo_events.generate_description');
        Route::patch('superadmin/promo-events/{promo_event}/status', [\App\Http\Controllers\Admin\PromoEventController::class, 'toggleStatus'])->name('admin.promo_events.status');
        Route::resource('superadmin/promo-events', \App\Http\Controllers\Admin\PromoEventController::class)->names('admin.promo_events');

        // Info Update — info/pengumuman yang ditulis superadmin dan dibaca user
        // di halaman publik /updates.
        Route::post('superadmin/info-updates/generate-description', [\App\Http\Controllers\Admin\InfoUpdateController::class, 'generateDescription'])
            ->middleware('throttle:15,1')
            ->name('superadmin.info_updates.generate_description');
        Route::patch('superadmin/info-updates/{hashid}/status', [\App\Http\Controllers\Admin\InfoUpdateController::class, 'toggleStatus'])->name('superadmin.info_updates.status');
        Route::resource('superadmin/info-updates', \App\Http\Controllers\Admin\InfoUpdateController::class)
            ->parameters(['info_update' => 'hashid'])
            ->names('superadmin.info_updates');

        // Antrean verifikasi QRIS gabungan (hosting + joki) khusus superadmin.
        Route::get('superadmin/payment-confirmations', [\App\Http\Controllers\PaymentConfirmationController::class, 'all'])
            ->name('superadmin.confirmations');
    });

    // ═══════════════════════════════════════════════════════════════
    // ADMIN HOSTING (+ superadmin)
    // ═══════════════════════════════════════════════════════════════
    Route::middleware(['role:admin_hosting,superadmin', 'verified'])->group(function () {
        Route::get('admin/hosting/dashboard', [HostingAdminDashboardController::class, 'index'])->name('admin_hosting.dashboard');
        Route::get('admin/hosting/pending', [HostingAdminDashboardController::class, 'pending'])->name('admin_hosting.pending');
        Route::get('admin/hosting/deployments', [HostingAdminDashboardController::class, 'deployments'])->name('admin_hosting.deployments');
        Route::get('admin/hosting/projects', [HostingAdminDashboardController::class, 'projects'])->name('admin_hosting.projects');
        Route::get('admin/hosting/databases', [HostingAdminDashboardController::class, 'databases'])->name('admin_hosting.databases');
        Route::post('admin/hosting/databases', [HostingAdminDashboardController::class, 'storeDatabase'])->name('admin_hosting.databases.store');
        Route::delete('admin/hosting/databases/{hashid}', [HostingAdminDashboardController::class, 'destroyDatabase'])->name('admin_hosting.databases.destroy');
        Route::get('admin/hosting/storage', [HostingAdminDashboardController::class, 'storage'])->name('admin_hosting.storage');
        Route::put('admin/hosting/storage/{hashid}', [HostingAdminDashboardController::class, 'updateStorage'])->name('admin_hosting.storage.update');
        Route::patch('admin/hosting/{hashid}/activate', [HostingAdminDashboardController::class, 'activateProject'])->name('admin_hosting.activate');
        Route::patch('admin/hosting/{hashid}/suspend', [HostingAdminDashboardController::class, 'suspendProject'])->name('admin_hosting.suspend');
        Route::delete('admin/hosting/{hashid}', [HostingAdminDashboardController::class, 'destroyProject'])->name('admin_hosting.destroy');

        // Akses SSH per klien (Docker IP + port acak, SFTP / Shell)
        Route::get('admin/hosting/ssh-access', [\App\Http\Controllers\Hosting\Admin\SshAccessController::class, 'index'])->name('admin_hosting.ssh_access.index');
        Route::post('admin/hosting/ssh-access', [\App\Http\Controllers\Hosting\Admin\SshAccessController::class, 'store'])->name('admin_hosting.ssh_access.store');
        Route::delete('admin/hosting/ssh-access/{hashid}', [\App\Http\Controllers\Hosting\Admin\SshAccessController::class, 'destroy'])->name('admin_hosting.ssh_access.destroy');

        // Kelola Tagihan Hosting
        Route::get('admin/hosting/billing', [\App\Http\Controllers\Hosting\Admin\BillingController::class, 'index'])->name('admin_hosting.billing');
        Route::put('admin/hosting/billing/{hashid}/verify', [\App\Http\Controllers\Hosting\Admin\BillingController::class, 'verifyPayment'])->name('admin_hosting.billing.verify');

        // Antrean Konfirmasi Pembayaran QRIS
        Route::get('admin/hosting/payment-confirmations', [\App\Http\Controllers\PaymentConfirmationController::class, 'hosting'])->name('admin_hosting.confirmations');

        // Kelola Voucher Hosting
        Route::get('admin/hosting/vouchers', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'index'])->name('admin_hosting.vouchers.index');
        Route::get('admin/hosting/vouchers/create', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'create'])->name('admin_hosting.vouchers.create');
        Route::post('admin/hosting/vouchers', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'store'])->name('admin_hosting.vouchers.store');
        Route::get('admin/hosting/vouchers/{hashid}/edit', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'edit'])->name('admin_hosting.vouchers.edit');
        Route::put('admin/hosting/vouchers/{hashid}', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'update'])->name('admin_hosting.vouchers.update');
        Route::delete('admin/hosting/vouchers/{hashid}', [\App\Http\Controllers\Hosting\Admin\VoucherController::class, 'destroy'])->name('admin_hosting.vouchers.destroy');
        
        // Verifikasi Mahasiswa Aktif (PDDIKTI)
        Route::get('admin/hosting/student-verifications', [\App\Http\Controllers\Hosting\Admin\StudentVerificationController::class, 'index'])->name('admin_hosting.student_verifications');
        Route::put('admin/hosting/student-verifications/settings', [\App\Http\Controllers\Hosting\Admin\StudentVerificationController::class, 'updateSettings'])->name('admin_hosting.student_verifications.settings');

        // Tiket Bantuan
        Route::get('admin/hosting/tickets', [\App\Http\Controllers\Hosting\Admin\TicketController::class, 'index'])->name('admin_hosting.tickets.index');
        Route::get('admin/hosting/tickets/{hashid}', [\App\Http\Controllers\Hosting\Admin\TicketController::class, 'show'])->name('admin_hosting.tickets.show');
        Route::post('admin/hosting/tickets/{hashid}/reply', [\App\Http\Controllers\Hosting\Admin\TicketController::class, 'reply'])->name('admin_hosting.tickets.reply');
        Route::post('admin/hosting/tickets/{hashid}/mark-read', [\App\Http\Controllers\Hosting\Admin\TicketController::class, 'markAsRead'])->name('admin_hosting.tickets.markAsRead');
        Route::post('admin/hosting/tickets/{hashid}/close', [\App\Http\Controllers\Hosting\Admin\TicketController::class, 'close'])->name('admin_hosting.tickets.close');
    });

    // ═══════════════════════════════════════════════════════════════
    // USER HOSTING (+ admin_hosting, superadmin)
    // ═══════════════════════════════════════════════════════════════
    Route::middleware(['role:user_hosting,admin_hosting,superadmin', 'verified'])->group(function () {
        // Bebas Akses
        Route::get('user/hosting/subscription', [DashboardController::class, 'subscription'])->name('user_hosting.subscription');
        Route::get('user/hosting/dashboard', [DashboardController::class, 'index'])->name('user_hosting.dashboard');
        // Billing & Vouchers
        Route::get('user/hosting/billing', [DashboardController::class, 'billingHistory'])->name('user_hosting.billing');
        Route::post('user/hosting/billing/subscribe', [DashboardController::class, 'subscribe'])->name('user_hosting.billing.subscribe');
        Route::post('user/hosting/billing/pay-wallet', [DashboardController::class, 'payWithWallet'])->name('user_hosting.billing.pay_wallet');
        Route::get('user/hosting/student-promo', [\App\Http\Controllers\Hosting\User\StudentPromoController::class, 'index'])->name('user_hosting.student_promo');
        Route::post('user/hosting/student-promo/verify', [\App\Http\Controllers\Hosting\User\StudentPromoController::class, 'verify'])->name('user_hosting.student_promo.verify');
        Route::get('user/hosting/docs', [DashboardController::class, 'docs'])->name('user_hosting.docs');
        // Tiket Bantuan (User)
        Route::get('user/hosting/tickets', [\App\Http\Controllers\User\TicketController::class, 'index'])->name('user_hosting.tickets.index');
        Route::get('user/hosting/tickets/create', [\App\Http\Controllers\User\TicketController::class, 'create'])->name('user_hosting.tickets.create');
        Route::post('user/hosting/tickets', [\App\Http\Controllers\User\TicketController::class, 'store'])->name('user_hosting.tickets.store');
        Route::get('user/hosting/tickets/{hashid}', [\App\Http\Controllers\User\TicketController::class, 'show'])->name('user_hosting.tickets.show');
        Route::post('user/hosting/tickets/{hashid}/reply', [\App\Http\Controllers\User\TicketController::class, 'reply'])->name('user_hosting.tickets.reply');
        Route::post('user/hosting/tickets/{hashid}/mark-read', [\App\Http\Controllers\User\TicketController::class, 'markAsRead'])->name('user_hosting.tickets.markAsRead');

        // Butuh Langganan Aktif
        Route::middleware(['active_hosting'])->group(function () {
            Route::get('user/hosting/create', [DashboardController::class, 'create'])->name('user_hosting.create');
            Route::post('user/hosting/store', [DashboardController::class, 'store'])->name('user_hosting.store');

            // ── AKSES SSH (SFTP / Shell) ────────────────────────────────
            Route::get('user/hosting/ssh-access', [\App\Http\Controllers\Hosting\User\SshAccessController::class, 'index'])->name('user_hosting.ssh_access.index');
            Route::post('user/hosting/ssh-access', [\App\Http\Controllers\Hosting\User\SshAccessController::class, 'store'])->name('user_hosting.ssh_access.store');
            Route::delete('user/hosting/ssh-access/{hashid}', [\App\Http\Controllers\Hosting\User\SshAccessController::class, 'destroy'])->name('user_hosting.ssh_access.destroy');

            // ── APLIKASI NODE (ala cPanel Setup Node.js App) ─────────────
            Route::get('user/hosting/apps', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'index'])
                ->name('user_hosting.apps.index');
            Route::post('user/hosting/apps', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'store'])
                ->name('user_hosting.apps.store');
            // Bikin project + aplikasi Node sekaligus (alur terpisah dari Deploy Aplikasi)
            Route::post('user/hosting/apps/create-project', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'storeProject'])
                ->name('user_hosting.apps.store_project');
            Route::post('user/hosting/apps/{hashid}/start', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'start'])
                ->middleware('throttle:10,1')
                ->name('user_hosting.apps.start');
            Route::post('user/hosting/apps/{hashid}/stop', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'stop'])
                ->middleware('throttle:10,1')
                ->name('user_hosting.apps.stop');
            Route::post('user/hosting/apps/{hashid}/restart', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'restart'])
                ->middleware('throttle:10,1')
                ->name('user_hosting.apps.restart');
            Route::post('user/hosting/apps/{hashid}/redeploy', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'redeploy'])
                ->middleware('throttle:5,1')
                ->name('user_hosting.apps.redeploy');
            Route::post('user/hosting/apps/{hashid}/update', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'update'])
                ->name('user_hosting.apps.update');
            Route::get('user/hosting/apps/{hashid}/logs', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'logs'])
                ->name('user_hosting.apps.logs');
            Route::delete('user/hosting/apps/{hashid}', [\App\Http\Controllers\Hosting\User\NodeAppController::class, 'destroy'])
                ->name('user_hosting.apps.destroy');

            Route::get('user/hosting/projects/{hashid}', [DashboardController::class, 'show'])->name('user_hosting.show');
            Route::post('user/hosting/projects/{hashid}/env', [DashboardController::class, 'updateEnv'])->name('user_hosting.env.update');
            Route::get('user/hosting/projects', [DashboardController::class, 'projects'])->name('user_hosting.projects');
            Route::get('user/hosting/server-status', [DashboardController::class, 'getServerStatus'])->name('user_hosting.server_status');
            Route::post('user/hosting/projects/{hashid}/redeploy', [DashboardController::class, 'redeploy'])->name('user_hosting.redeploy');
            Route::post('user/hosting/projects/{hashid}/nginx', [DashboardController::class, 'updateNginxConfig'])->name('user_hosting.nginx.update');
            Route::post('user/hosting/projects/{hashid}/nginx/reset', [DashboardController::class, 'resetNginxConfig'])->name('user_hosting.nginx.reset');
            Route::get('user/hosting/projects/{hashid}/logs', [DashboardController::class, 'buildLogs'])->name('user_hosting.build_logs');
            Route::post('user/hosting/projects/{hashid}/terminal', [DashboardController::class, 'terminal'])->name('user_hosting.terminal');
            Route::get('user/hosting/projects/{hashid}/files', [DashboardController::class, 'getFiles'])->name('user_hosting.files');
            Route::get('user/hosting/projects/{hashid}/files/read', [DashboardController::class, 'readFile'])->name('user_hosting.files.read');
            Route::post('user/hosting/projects/{hashid}/files/save', [DashboardController::class, 'saveFile'])->name('user_hosting.files.save');
            Route::post('user/hosting/projects/{hashid}/files/upload', [DashboardController::class, 'uploadFile'])->name('user_hosting.files.upload');
            Route::post('user/hosting/projects/{hashid}/files/create', [DashboardController::class, 'createItem'])->name('user_hosting.files.create');
            Route::post('user/hosting/projects/{hashid}/files/delete', [DashboardController::class, 'deleteItem'])->name('user_hosting.files.delete');
            Route::post('user/hosting/projects/{hashid}/files/rename', [DashboardController::class, 'renameItem'])->name('user_hosting.files.rename');
            Route::post('user/hosting/projects/{hashid}/files/copy', [DashboardController::class, 'copyItem'])->name('user_hosting.files.copy');
            Route::post('user/hosting/projects/{hashid}/files/move', [DashboardController::class, 'moveItem'])->name('user_hosting.files.move');
            Route::get('user/hosting/projects/{hashid}/files/download', [DashboardController::class, 'downloadItem'])->name('user_hosting.files.download');
            Route::post('user/hosting/projects/{hashid}/ide/chat', [DashboardController::class, 'ideChat'])->name('user_hosting.ide.chat');
            Route::get('user/hosting/projects/{hashid}/ide/chats', [DashboardController::class, 'ideChats'])->name('user_hosting.ide.chats');
            Route::post('user/hosting/projects/{hashid}/ide/chats', [DashboardController::class, 'createIdeChat'])->name('user_hosting.ide.chats.create');
            Route::get('user/hosting/projects/{hashid}/ide/chats/{chatId}/messages', [DashboardController::class, 'ideChatMessages'])->name('user_hosting.ide.chats.messages');
            Route::delete('user/hosting/projects/{hashid}/ide/chats/{chatId}', [DashboardController::class, 'deleteIdeChat'])->name('user_hosting.ide.chats.delete');
            Route::get('user/hosting/projects/{hashid}/ide/log', [DashboardController::class, 'ideLogTail'])->name('user_hosting.ide.log');
            Route::post('user/hosting/projects/{hashid}/ide/lint', [DashboardController::class, 'ideLintPhp'])->name('user_hosting.ide.lint');
            Route::post('user/hosting/projects/{hashid}/ide/search', [DashboardController::class, 'ideSearch'])->name('user_hosting.ide.search');
            Route::get('user/hosting/storage', [StorageController::class, 'index'])->name('user_hosting.storage');
            Route::post('user/hosting/storage/upgrade', [StorageController::class, 'upgrade'])->name('user_hosting.storage.upgrade');
            Route::get('user/hosting/storage/{hashid}', [StorageController::class, 'show'])->name('user_hosting.storage.show');
            Route::get('user/hosting/databases', [DatabaseController::class, 'index'])->name('user_hosting.databases');
            Route::post('user/hosting/databases', [DatabaseController::class, 'store'])->name('user_hosting.databases.store');
            Route::post('user/hosting/databases/nosql', [DatabaseController::class, 'storeNosql'])->name('user_hosting.databases.nosql.store');
            Route::delete('user/hosting/databases/nosql/{hashid}', [DatabaseController::class, 'destroyNosql'])->name('user_hosting.databases.nosql.destroy');
            Route::post('user/hosting/databases/pgsql', [DatabaseController::class, 'storePgsql'])->name('user_hosting.databases.pgsql.store');
            Route::delete('user/hosting/databases/pgsql/{hashid}', [DatabaseController::class, 'destroyPgsql'])->name('user_hosting.databases.pgsql.destroy');
            Route::post('user/hosting/databases/{hashid}/api-key', [DatabaseController::class, 'generateApiKey'])->name('user_hosting.databases.apikey');
            Route::delete('user/hosting/databases/{hashid}', [DatabaseController::class, 'destroy'])->name('user_hosting.databases.destroy');
        // Email Management (disabled)
        // Route::get('user/hosting/emails', [\App\Http\Controllers\Hosting\User\EmailController::class, 'index'])->name('user_hosting.emails.index');
        // Route::post('user/hosting/emails', [\App\Http\Controllers\Hosting\User\EmailController::class, 'store'])->name('user_hosting.emails.store');
        // Route::delete('user/hosting/emails/{hashid}', [\App\Http\Controllers\Hosting\User\EmailController::class, 'destroy'])->name('user_hosting.emails.destroy');
            Route::get('user/hosting/databases/{hashid}/export', [DatabaseController::class, 'export'])->name('user_hosting.databases.export');
            Route::post('user/hosting/databases/{hashid}/import', [DatabaseController::class, 'import'])->name('user_hosting.databases.import');
            Route::get('user/hosting/pma', [\App\Http\Controllers\Hosting\User\DatabaseController::class, 'pmaIndex'])->name('user_hosting.databases.pma');
            Route::get('user/hosting/databases/{hashid}/pma', [\App\Http\Controllers\Hosting\User\DatabaseController::class, 'pmaLogin'])->name('user_hosting.databases.pma.login');
        // Custom Mini phpMyAdmin routes
            Route::get('user/hosting/databases/{hashid}/manager', [\App\Http\Controllers\Hosting\User\DatabaseManagerController::class, 'index'])->name('user_hosting.databases.manager');
            Route::get('user/hosting/databases/{hashid}/manager/{table}', [\App\Http\Controllers\Hosting\User\DatabaseManagerController::class, 'showTable'])->name('user_hosting.databases.manager.table');
            Route::post('user/hosting/databases/{hashid}/manager/query', [\App\Http\Controllers\Hosting\User\DatabaseManagerController::class, 'executeQuery'])->name('user_hosting.databases.manager.query');
            Route::delete('user/hosting/projects/{hashid}/delete', [DashboardController::class, 'deleteProject'])->name('user_hosting.destroy');
            Route::patch('user/hosting/projects/{hashid}/settings', [DashboardController::class, 'updateSettings'])->name('user_hosting.settings.update');
            Route::post('user/hosting/projects/{hashid}/team', [DashboardController::class, 'inviteTeamMember'])->name('user_hosting.team.invite');
            Route::delete('user/hosting/projects/{hashid}/team/{user_id}', [DashboardController::class, 'removeTeamMember'])->name('user_hosting.team.remove');
            Route::post('user/hosting/projects/{hashid}/dev/start', [DashboardController::class, 'startDevServer'])->name('user_hosting.dev.start');
            Route::post('user/hosting/projects/{hashid}/dev/stop', [DashboardController::class, 'stopDevServer'])->name('user_hosting.dev.stop');
            Route::post('user/hosting/projects/{hashid}/staging', [DashboardController::class, 'createStaging'])->name('user_hosting.staging.create');
            Route::post('user/hosting/projects/{hashid}/domains', [DomainController::class, 'store'])->name('user_hosting.domains.store');
            // Halaman Domains terpisah (ala Vercel): tambah domain dulu tanpa
            // project, lalu sambungkan lewat tab Domains di halaman project.
            Route::get('user/hosting/domains', [DomainController::class, 'index'])->name('user_hosting.domains.index');
            Route::post('user/hosting/domains', [DomainController::class, 'store'])->name('user_hosting.domains.create');
            // Subdomain dari domain milik user sendiri (blog.tokoanda.com).
            Route::post('user/hosting/domains/subdomain', [DomainController::class, 'storeSubdomain'])->name('user_hosting.domains.subdomain.store');
            Route::get('user/hosting/domains/{hashid}', [DomainController::class, 'show'])->name('user_hosting.domains.show');
            Route::post('user/hosting/domains/{hashid}/assign', [DomainController::class, 'assign'])->name('user_hosting.domains.assign');
            Route::post('user/hosting/domains/{hashid}/detach', [DomainController::class, 'detach'])->name('user_hosting.domains.detach');
            Route::post('user/hosting/domains/{hashid}/status', [DomainController::class, 'checkStatus'])->name('user_hosting.domains.status');
            // Redirect domain ala Vercel: Temporary (302/307) & Permanent (301/308)
            Route::post('user/hosting/domains/{hashid}/redirect', [DomainController::class, 'storeRedirect'])->name('user_hosting.domains.redirect.store');
            Route::delete('user/hosting/domains/{hashid}/redirect', [DomainController::class, 'destroyRedirect'])->name('user_hosting.domains.redirect.destroy');
            Route::delete('user/hosting/domains/{hashid}', [DomainController::class, 'destroy'])->name('user_hosting.domains.destroy');
            Route::post('user/hosting/projects/{hashid}/crons', [CronController::class, 'store'])->name('user_hosting.crons.store');
            Route::delete('user/hosting/crons/{hashid}', [CronController::class, 'destroy'])->name('user_hosting.crons.destroy');
        // Backup & Restore
            Route::get('user/hosting/projects/{hashid}/backup', [DashboardController::class, 'downloadBackup'])->name('user_hosting.backup.download');
            Route::post('user/hosting/projects/{hashid}/restore', [DashboardController::class, 'uploadBackup'])->name('user_hosting.backup.upload');
        // Env Manager
            Route::get('user/hosting/projects/{hashid}/env', [DashboardController::class, 'editEnv'])->name('user_hosting.env.edit');
            Route::put('user/hosting/projects/{hashid}/env', [DashboardController::class, 'updateEnv'])->name('user_hosting.env.update.put');
        // Apk Builder
            Route::get('user/hosting/apk', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'index'])->name('user_hosting.apk.index');
            Route::get('user/hosting/apk/create', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'create'])->name('user_hosting.apk.create');
            Route::post('user/hosting/apk', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'store'])->name('user_hosting.apk.store');
            Route::get('user/hosting/apk/{build}/progress', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'progress'])->name('user_hosting.apk.progress');
            Route::get('user/hosting/apk/{build}/download', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'download'])->name('user_hosting.apk.download');
            Route::get('user/hosting/apk/{build}/log', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'log'])->name('user_hosting.apk.log');
            Route::delete('user/hosting/apk/{build}', [\App\Http\Controllers\Hosting\User\ApkBuilderController::class, 'destroy'])->name('user_hosting.apk.destroy');
        });
    });

    // ═══════════════════════════════════════════════════════════════
    // USER JOKI (+ admin_joki, superadmin)
    // ═══════════════════════════════════════════════════════════════
    Route::middleware(['role:user_joki,admin_joki,superadmin', 'verified'])->group(function () {
        Route::get('user/joki/dashboard', [UserJokiDashboardController::class, 'index'])->name('user_joki.dashboard');
        Route::get('user/joki/create', [UserJokiDashboardController::class, 'create'])->name('user_joki.create');
        Route::post('user/joki/store', [UserJokiDashboardController::class, 'store'])->name('user_joki.store');
        Route::get('user/joki/progress', [ProgressController::class, 'index'])->name('user_joki.progress');
        Route::get('user/joki/riwayat', [RiwayatController::class, 'index'])->name('user_joki.riwayat');
        Route::get('user/joki/detail/{hashid}', [UserJokiDashboardController::class, 'detail'])->name('user_joki.detail');
        Route::get('user/joki/orders/{hashid}/chat', [\App\Http\Controllers\Joki\ChatController::class, 'fetchMessages'])->name('user_joki.chat.fetch');
        Route::post('user/joki/orders/{hashid}/chat', [\App\Http\Controllers\Joki\ChatController::class, 'sendMessage'])->name('user_joki.chat.store');
        Route::post('user/joki/orders/payment/{hashid}/proof', [UserJokiDashboardController::class, 'uploadPaymentProof'])->name('user_joki.payment.proof');
        Route::post('user/joki/orders/{hashid}/revision', [UserJokiDashboardController::class, 'requestRevision'])->name('user_joki.revision.store');
        Route::post('user/joki/orders/{hashid}/review', [UserJokiDashboardController::class, 'submitReview'])->name('user_joki.review.store');
        Route::post('user/joki/orders/{hashid}/deploy-hosting', [UserJokiDashboardController::class, 'deployToHosting'])->name('user_joki.deploy_hosting');
        Route::get('user/joki/billing', [UserJokiDashboardController::class, 'billingHistory'])->name('user_joki.billing');
    });

    // ═══════════════════════════════════════════════════════════════
    // ADMIN JOKI (+ superadmin)
    // ═══════════════════════════════════════════════════════════════
    Route::middleware(['role:admin_joki,superadmin', 'verified'])->group(function () {
        Route::get('admin/joki/dashboard', [JokiAdminDashboardController::class, 'index'])->name('admin_joki.dashboard');
        Route::get('admin/joki/orders', [JokiAdminDashboardController::class, 'manageOrders'])->name('admin_joki.orders');
        Route::get('admin/joki/orders/{hashid}/edit', [JokiAdminDashboardController::class, 'editOrder'])->name('admin_joki.orders.edit');
        Route::put('admin/joki/orders/{hashid}', [JokiAdminDashboardController::class, 'updateOrder'])->name('admin_joki.orders.update');
        Route::post('admin/joki/orders/{hashid}/portfolio', [JokiAdminDashboardController::class, 'pushToPortfolio'])->name('admin_joki.orders.portfolio');
        Route::get('admin/joki/orders/{hashid}/chat', [\App\Http\Controllers\Joki\ChatController::class, 'fetchMessages'])->name('admin_joki.chat.fetch');
        Route::post('admin/joki/orders/{hashid}/chat', [\App\Http\Controllers\Joki\ChatController::class, 'sendMessage'])->name('admin_joki.chat.store');
        Route::post('admin/joki/orders/{hashid}/milestone', [JokiAdminDashboardController::class, 'storeMilestone'])->name('admin_joki.milestone.store');
        Route::post('admin/joki/orders/{hashid}/payment', [JokiAdminDashboardController::class, 'storePayment'])->name('admin_joki.payment.store');
        Route::put('admin/joki/payments/{hashid}/verify', [JokiAdminDashboardController::class, 'verifyPayment'])->name('admin_joki.payment.verify');
        Route::get('admin/joki/payment-confirmations', [\App\Http\Controllers\PaymentConfirmationController::class, 'joki'])->name('admin_joki.confirmations');
        Route::put('admin/joki/revisions/{hashid}/reply', [JokiAdminDashboardController::class, 'replyRevision'])->name('admin_joki.revision.reply');
        
        // Manajemen Layanan Joki
        // Hanya aksi yang benar-benar dipakai: form create & edit sudah
        // tertanam di halaman index (bukan halaman terpisah), jadi route
        // resource create/edit/show sengaja tidak didaftarkan — kalau
        // didaftarkan tanpa method-nya, visiting /create akan 500.
        Route::resource('admin/joki/services', \App\Http\Controllers\Joki\Admin\ServiceController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->names('admin_joki.services');
        
        // Rekap Keuangan Joki
        Route::get('admin/joki/finance', [JokiAdminDashboardController::class, 'financeReport'])->name('admin_joki.finance');
    });
});

// ── PAKASIR PAYMENT (redirect ke payment link API v2) ────────
Route::post('/payment/pakasir', [\App\Http\Controllers\PakasirPayController::class, 'pay'])
    ->middleware(['auth', 'throttle:20,1'])
    ->name('payment.pakasir');

// ── DOKU PAYMENT (redirect ke DOKU Checkout hosted page) ─────
Route::post('/payment/doku', [\App\Http\Controllers\DokuPayController::class, 'pay'])
    ->middleware(['auth', 'throttle:20,1'])
    ->name('payment.doku');
Route::get('/payment/doku/{order_id}/done', [\App\Http\Controllers\DokuPayController::class, 'done'])
    ->name('payment.doku.done');

// ── QRIS DINAMIS PAYMENT ─────────────────────────────────────
Route::get('/payment/qris/{order_id}', [\App\Http\Controllers\QrisPaymentController::class, 'show'])
    ->name('payment.qris');
Route::get('/payment/qris/{order_id}/status', [\App\Http\Controllers\QrisPaymentController::class, 'checkStatus'])
    ->name('payment.qris.status');
Route::post('/payment/qris/{order_id}/confirm', [\App\Http\Controllers\QrisPaymentController::class, 'confirm'])
    ->middleware('throttle:10,1')
    ->name('payment.qris.confirm');

// ── VERIFIKASI KONFIRMASI QRIS (admin hosting / admin joki / superadmin) ──
Route::put('/admin/payment-confirmations/{hashid}/verify', [\App\Http\Controllers\PaymentConfirmationController::class, 'verify'])
    ->middleware(['role:admin_hosting,admin_joki,superadmin', 'verified'])
    ->name('payment_confirmations.verify');

// ── CHATBOT ROUTE ────────────────────────────────────────────
Route::post('/chat', [\App\Http\Controllers\ChatbotController::class, 'chat'])
    ->middleware('throttle:10,1') // Maks 10 pesan/menit per IP (Groq berbayar & anti-abuse)
    ->name('chat.send');
