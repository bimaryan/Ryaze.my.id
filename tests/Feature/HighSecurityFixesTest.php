<?php

namespace Tests\Feature;

use App\Models\ConsultationSession;
use App\Models\HostingBilling;
use App\Models\HostingPayment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class HighSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_wallet_routes_require_verified_email(): void
    {
        $unverified = User::factory()->create([
            'role'               => 'user_hosting',
            'email_verified_at'  => null,
        ]);

        $this->actingAs($unverified)
            ->get('/user/wallet')
            ->assertRedirect('/email/verify');
    }

    public function test_double_wallet_payment_only_charges_once(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);
        $user->wallet()->create(['balance' => 100000]);

        HostingPayment::create([
            'user_id'        => $user->id,
            'invoice_number' => 'HST-INV-DOUBLE-1',
            'amount'         => 30000,
            'status'         => 'unpaid',
            'notes'          => json_encode(['plan' => 'pro', 'billing_cycle' => 'monthly']),
        ]);

        $this->actingAs($user)
            ->post('/user/hosting/billing/pay-wallet', ['invoice_number' => 'HST-INV-DOUBLE-1'])
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post('/user/hosting/billing/pay-wallet', ['invoice_number' => 'HST-INV-DOUBLE-1'])
            ->assertSessionHas('error');

        $this->assertSame(70000, (int) $user->wallet()->value('balance'));
        $this->assertSame(1, HostingBilling::where('user_id', $user->id)->where('status', 'active')->count());
        $this->assertSame('paid', HostingPayment::where('invoice_number', 'HST-INV-DOUBLE-1')->value('status'));
    }

    public function test_consultation_history_requires_header_token(): void
    {
        ConsultationSession::create([
            'token'        => 'secret-token-123',
            'chat_history' => [['role' => 'user', 'content' => 'halo']],
        ]);

        $this->getJson('/api/consultation/history?token=secret-token-123')
            ->assertStatus(401);

        $this->withHeader('X-Consultation-Token', 'secret-token-123')
            ->getJson('/api/consultation/history')
            ->assertOk()
            ->assertJsonPath('history.0.content', 'halo');
    }

    public function test_admin_settings_ignores_arbitrary_keys(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin']);

        $this->actingAs($admin)
            ->put('/superadmin/settings', [
                'site_name'        => 'Nama Baru',
                'evil_injected_key' => 'pwned',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('settings', ['key' => 'evil_injected_key']);
        $this->assertDatabaseHas('settings', ['key' => 'site_name', 'value' => 'Nama Baru']);
    }
}
