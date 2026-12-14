<?php

namespace Tests\Feature;

use App\Models\AffiliateCommission;
use App\Models\HostingBilling;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\JokiOrder;
use App\Models\JokiPayment;
use App\Models\JokiService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CriticalSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pakasir.webhook_secret' => 'test-secret',
            'services.pakasir.api_key'        => 'test-key',
            'services.pakasir.slug'           => 'test-slug',
        ]);
    }

    private function pakasirWebhook(string $orderId, int $amount): \Illuminate\Testing\TestResponse
    {
        Http::fake([
            'https://app.pakasir.com/*' => Http::response([
                'txn_id'   => 'TXN-REPLAY-1',
                'order_id' => $orderId,
                'amount'   => $amount,
                'status'   => 'completed',
            ]),
        ]);

        return $this->withHeaders(['X-Secret' => 'test-secret'])
            ->postJson('/api/pakasir/webhook', [
                'txn_id'   => 'TXN-REPLAY-1',
                'order_id' => $orderId,
                'amount'   => $amount,
            ]);
    }

    public function test_joki_webhook_replay_does_not_double_affiliate_commission(): void
    {
        $referrer = User::factory()->create(['role' => 'user_joki']);
        $referrer->wallet()->create(['balance' => 0]);
        $client = User::factory()->create([
            'role'        => 'user_joki',
            'referred_by' => $referrer->id,
        ]);

        $service = JokiService::create([
            'name'        => 'Web App',
            'slug'        => 'web-app',
            'description' => 'Test',
            'base_price'  => 100000,
            'is_active'   => true,
        ]);

        $order = JokiOrder::create([
            'client_id'    => $client->id,
            'service_id'   => $service->id,
            'order_number' => 'JOKI-REPLAY-1',
            'project_name' => 'Replay Project',
            'description'  => 'Test',
            'tech_stack'   => 'PHP',
            'deadline'     => now()->addDays(7),
            'status'       => 'progress',
        ]);

        JokiPayment::create([
            'order_id'        => $order->id,
            'invoice_number'  => 'INV-REPLAY-1',
            'payment_name'    => 'DP',
            'amount'          => 100000,
            'payment_method'  => 'Pakasir',
            'status'          => 'unpaid',
        ]);

        $this->pakasirWebhook('INV-REPLAY-1', 100000)->assertOk();
        $this->pakasirWebhook('INV-REPLAY-1', 100000)->assertOk();

        $this->assertSame('paid', JokiPayment::where('invoice_number', 'INV-REPLAY-1')->value('status'));
        $this->assertSame(1, AffiliateCommission::where('referred_user_id', $client->id)->count());
        $this->assertSame(10000, (int) $referrer->wallet()->value('balance'));
    }

    public function test_hosting_subscription_webhook_replay_is_idempotent(): void
    {
        $referrer = User::factory()->create(['role' => 'user_hosting']);
        $referrer->wallet()->create(['balance' => 0]);
        $user = User::factory()->create([
            'role'        => 'user_hosting',
            'referred_by' => $referrer->id,
        ]);

        HostingPayment::create([
            'user_id'        => $user->id,
            'invoice_number' => 'HST-INV-REPLAY-1',
            'amount'         => 30000,
            'status'         => 'unpaid',
            'notes'          => json_encode(['plan' => 'pro', 'billing_cycle' => 'monthly']),
        ]);

        $this->pakasirWebhook('HST-INV-REPLAY-1', 30000)->assertOk();
        $this->pakasirWebhook('HST-INV-REPLAY-1', 30000)->assertOk();

        $this->assertSame('paid', HostingPayment::where('invoice_number', 'HST-INV-REPLAY-1')->value('status'));
        $this->assertSame(1, HostingBilling::where('user_id', $user->id)->where('status', 'active')->count());
        $this->assertSame(1, AffiliateCommission::where('referred_user_id', $user->id)->count());
    }

    public function test_doku_payment_endpoint_is_post_only_and_requires_auth(): void
    {
        $this->get('/payment/doku?order_id=HST-INV-REPLAY-1')->assertStatus(405);

        $this->post('/payment/doku', ['order_id' => 'HST-INV-REPLAY-1'])->assertRedirect();
    }

    public function test_file_read_blocks_sibling_prefix_traversal(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);

        HostingBilling::create([
            'user_id'       => $user->id,
            'plan'          => 'pro',
            'plan_name'     => 'Pro',
            'amount'        => 30000,
            'billing_cycle' => 'monthly',
            'status'        => 'active',
            'next_due_date' => now()->addMonth(),
        ]);

        $tmp = storage_path('framework/testing/hosting-clients');
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp . '/abc');
        File::ensureDirectoryExists($tmp . '/abcd');
        File::put($tmp . '/abc/hello.txt', 'hello-inside');
        File::put($tmp . '/abcd/secret.txt', 'top-secret-sibling');
        config(['hosting.client_dir' => $tmp]);

        try {
            $project = HostingProject::create([
                'user_id'      => $user->id,
                'project_name' => 'abc',
                'framework'    => 'html',
                'ryaze_domain' => 'abc.ryaze.my.id',
                'status'       => 'active',
            ]);

            $this->actingAs($user)
                ->get('/user/hosting/projects/' . $project->hashid . '/files/read?path=hello.txt')
                ->assertOk()
                ->assertJson(['content' => 'hello-inside']);

            $this->actingAs($user)
                ->get('/user/hosting/projects/' . $project->hashid . '/files/read?path=..%2Fabcd%2Fsecret.txt')
                ->assertStatus(403)
                ->assertDontSee('top-secret-sibling');
        } finally {
            File::deleteDirectory($tmp);
        }
    }
}
