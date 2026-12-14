<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\CustomVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_sends_verification_email_automatically(): void
    {
        Notification::fake();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
        ]);

        $response = $this->post('/register', [
            'name'                  => 'User Baru',
            'email'                 => 'user-baru-verifikasi@example.com',
            'role'                  => 'user_hosting',
            'password'              => 'Ryaze!9xQz2026aA',
            'password_confirmation' => 'Ryaze!9xQz2026aA',
            'cf-turnstile-response' => 'dummy-token',
        ]);

        $response->assertSessionHasNoErrors();

        $user = User::where('email', 'user-baru-verifikasi@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, CustomVerifyEmail::class);
    }
}
