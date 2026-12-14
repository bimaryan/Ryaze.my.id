<?php

namespace Tests\Feature\Hosting;

use App\Models\HostingBilling;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\User;
use App\Services\HostingProjectReactivationService;
use App\Services\PaymentFulfillmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SubscriptionDowngradeReactivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();
    }

    private function makeUser(): User
    {
        return User::factory()->create(['role' => 'user_hosting']);
    }

    /**
     * @return HostingProject[]
     */
    private function suspendedProjects(User $user, int $count, string $prefix = 'app'): array
    {
        $projects = [];
        for ($i = 1; $i <= $count; $i++) {
            $projects[] = HostingProject::create([
                'user_id'      => $user->id,
                'project_name' => $prefix . '-' . $i,
                'framework'    => 'html',
                'ryaze_domain' => $prefix . '-' . $i . '.ryaze.my.id',
                'status'       => 'suspended',
            ]);
        }

        return $projects;
    }

    public function test_downgrade_to_pro_reactivates_only_projects_within_the_quota(): void
    {
        $user = $this->makeUser();
        $projects = $this->suspendedProjects($user, 16);

        $result = app(HostingProjectReactivationService::class)->reactivate($user, 'pro', 'QRIS');

        $this->assertSame(['reactivated' => 10, 'deferred' => 6], $result);
        $this->assertSame(10, HostingProject::where('user_id', $user->id)->where('status', 'active')->count());
        $this->assertSame(6, HostingProject::where('user_id', $user->id)->where('status', 'suspended')->count());

        // Oldest projects are kept online, the newest six stay suspended.
        foreach (array_slice($projects, 0, 10) as $project) {
            $this->assertSame('active', $project->fresh()->status);
        }
        foreach (array_slice($projects, 10) as $project) {
            $this->assertSame('suspended', $project->fresh()->status);
        }
    }

    public function test_business_plan_reactivates_all_suspended_projects(): void
    {
        $user = $this->makeUser();
        $this->suspendedProjects($user, 16);

        $result = app(HostingProjectReactivationService::class)->reactivate($user, 'business', 'Pakasir');

        $this->assertSame(16, $result['reactivated']);
        $this->assertSame(0, $result['deferred']);
        $this->assertSame(16, HostingProject::where('user_id', $user->id)->where('status', 'active')->count());
    }

    public function test_already_active_projects_consume_the_new_plan_quota(): void
    {
        $user = $this->makeUser();
        foreach ($this->suspendedProjects($user, 4, 'live') as $project) {
            $project->update(['status' => 'active']);
        }
        $this->suspendedProjects($user, 16);

        $result = app(HostingProjectReactivationService::class)->reactivate($user, 'pro', 'Wallet');

        $this->assertSame(6, $result['reactivated']);
        $this->assertSame(10, $result['deferred']);
        $this->assertSame(10, HostingProject::where('user_id', $user->id)->where('status', 'active')->count());
        $this->assertSame(10, HostingProject::where('user_id', $user->id)->where('status', 'suspended')->count());
    }

    public function test_payment_fulfillment_respects_the_downgraded_plan_quota(): void
    {
        $user = $this->makeUser();

        HostingBilling::create([
            'user_id'      => $user->id,
            'plan'         => 'business',
            'plan_name'    => 'Bisnis',
            'amount'       => 75000,
            'billing_cycle'=> 'monthly',
            'status'       => 'past_due',
            'next_due_date'=> Carbon::now()->subDay(),
        ]);

        $this->suspendedProjects($user, 16);

        HostingPayment::create([
            'user_id'        => $user->id,
            'invoice_number' => 'HST-INV-DOWNGRADE-001',
            'amount'         => 30000,
            'status'         => 'unpaid',
            'notes'          => json_encode(['plan' => 'pro', 'billing_cycle' => 'monthly']),
        ]);

        $fulfilled = app(PaymentFulfillmentService::class)
            ->fulfill('HST-INV-DOWNGRADE-001', 'QRIS');

        $this->assertTrue($fulfilled);
        $this->assertSame('pro', HostingBilling::where('user_id', $user->id)->latest()->first()->plan);
        $this->assertSame(10, HostingProject::where('user_id', $user->id)->where('status', 'active')->count());
        $this->assertSame(6, HostingProject::where('user_id', $user->id)->where('status', 'suspended')->count());
    }
}
