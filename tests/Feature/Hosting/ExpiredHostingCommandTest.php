<?php

namespace Tests\Feature\Hosting;

use App\Models\HostingBilling;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExpiredHostingCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_suspend_expired_suspends_user_with_expired_billing(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);

        $billing = HostingBilling::create([
            'user_id' => $user->id,
            'plan' => 'pro',
            'plan_name' => 'Pro',
            'amount' => 50000,
            'status' => 'active',
            'next_due_date' => Carbon::now()->subMinute(),
        ]);

        $project = HostingProject::create([
            'user_id' => $user->id,
            'project_name' => 'expired-app',
            'framework' => 'html',
            'ryaze_domain' => 'expired-app.ryaze.my.id',
            'status' => 'active',
        ]);

        $this->artisan('hosting:suspend-expired')
            ->assertExitCode(0);

        $this->assertSame('past_due', $billing->fresh()->status);
        $this->assertSame('suspended', $project->fresh()->status);
        $this->assertTrue(
            HostingPayment::where('user_id', $user->id)->where('status', 'unpaid')->exists()
        );
    }

    public function test_suspend_expired_skips_user_who_has_another_active_billing(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);

        // Old expired billing
        HostingBilling::create([
            'user_id' => $user->id,
            'plan' => 'starter',
            'plan_name' => 'Starter',
            'amount' => 25000,
            'status' => 'past_due',
            'next_due_date' => Carbon::now()->subMonths(3),
        ]);

        // Newer active billing
        HostingBilling::create([
            'user_id' => $user->id,
            'plan' => 'pro',
            'plan_name' => 'Pro',
            'amount' => 50000,
            'status' => 'active',
            'next_due_date' => Carbon::now()->addDays(14),
        ]);

        $project = HostingProject::create([
            'user_id' => $user->id,
            'project_name' => 'active-app',
            'framework' => 'html',
            'ryaze_domain' => 'active-app.ryaze.my.id',
            'status' => 'active',
        ]);

        $this->artisan('hosting:suspend-expired')
            ->assertExitCode(0);

        $this->assertSame('active', $project->fresh()->status);
        $this->assertFalse(
            HostingPayment::where('user_id', $user->id)->where('status', 'unpaid')->exists()
        );
    }

    public function test_suspend_expired_skips_admin_and_superadmin(): void
    {
        $admin = User::factory()->create(['role' => 'admin_hosting']);

        $billing = HostingBilling::create([
            'user_id' => $admin->id,
            'plan' => 'business',
            'plan_name' => 'Business',
            'amount' => 100000,
            'status' => 'active',
            'next_due_date' => Carbon::now()->subDays(10),
        ]);

        $project = HostingProject::create([
            'user_id' => $admin->id,
            'project_name' => 'admin-app',
            'framework' => 'html',
            'ryaze_domain' => 'admin-app.ryaze.my.id',
            'status' => 'active',
        ]);

        $this->artisan('hosting:suspend-expired')
            ->assertExitCode(0);

        $this->assertSame('active', $billing->fresh()->status);
        $this->assertSame('active', $project->fresh()->status);
    }

    public function test_terminate_suspended_removes_old_suspended_and_skips_active_subscribers(): void
    {
        $expiredUser = User::factory()->create(['role' => 'user_hosting']);
        $oldProject = HostingProject::create([
            'user_id' => $expiredUser->id,
            'project_name' => 'old-suspended',
            'framework' => 'html',
            'ryaze_domain' => 'old-suspended.ryaze.my.id',
            'status' => 'suspended',
        ]);
        HostingProject::where('id', $oldProject->id)->update(['updated_at' => Carbon::now()->subDays(45)]);

        $activeUser = User::factory()->create(['role' => 'user_hosting']);
        HostingBilling::create([
            'user_id' => $activeUser->id,
            'plan' => 'pro',
            'plan_name' => 'Pro',
            'amount' => 50000,
            'status' => 'active',
            'next_due_date' => Carbon::now()->addDays(20),
        ]);
        $protectedProject = HostingProject::create([
            'user_id' => $activeUser->id,
            'project_name' => 'protected-suspended',
            'framework' => 'html',
            'ryaze_domain' => 'protected-suspended.ryaze.my.id',
            'status' => 'suspended',
        ]);
        HostingProject::where('id', $protectedProject->id)->update(['updated_at' => Carbon::now()->subDays(45)]);

        $this->artisan('hosting:terminate-suspended', ['--days' => 30])
            ->assertExitCode(0);

        $this->assertNull(HostingProject::find($oldProject->id));
        $this->assertNotNull(HostingProject::find($protectedProject->id));
    }
}
