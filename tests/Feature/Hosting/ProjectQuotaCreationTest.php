<?php

namespace Tests\Feature\Hosting;

use App\Models\HostingBilling;
use App\Models\HostingProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProjectQuotaCreationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();

        $this->user = User::factory()->create(['role' => 'user_hosting']);

        HostingBilling::create([
            'user_id'       => $this->user->id,
            'plan'          => 'pro',
            'plan_name'     => 'Pro',
            'amount'        => 30000,
            'billing_cycle' => 'monthly',
            'status'        => 'active',
            'next_due_date' => now()->addMonth(),
        ]);
    }

    private function fillQuota(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            HostingProject::create([
                'user_id'      => $this->user->id,
                'project_name' => 'quota-app-'.$i,
                'framework'    => 'html',
                'ryaze_domain' => 'quota-app-'.$i.'.ryaze.my.id',
                'status'       => 'active',
            ]);
        }
    }

    public function test_user_at_plan_limit_cannot_create_another_project(): void
    {
        $this->fillQuota();

        $response = $this->actingAs($this->user)->post('/user/hosting/store', [
            'source_type'     => 'repo',
            'repo_source'     => 'https://github.com/laravel/laravel.git',
            'project_name'    => 'project-past-quota',
            'domain_extension'=> '.ryaze.my.id',
            'framework'       => 'laravel',
            'branch'          => 'main',
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(10, HostingProject::where('user_id', $this->user->id)->count());
        $this->assertDatabaseMissing('hosting_projects', ['project_name' => 'project-past-quota']);
    }

    public function test_user_at_plan_limit_cannot_create_staging_project(): void
    {
        $this->fillQuota();

        $project = HostingProject::where('user_id', $this->user->id)->first();

        $response = $this->actingAs($this->user)
            ->post('/user/hosting/projects/'.$project->hashid.'/staging');

        $response->assertSessionHas('error');
        $this->assertSame(10, HostingProject::where('user_id', $this->user->id)->count());
    }

    public function test_staging_project_is_allowed_when_quota_is_not_full(): void
    {
        HostingProject::create([
            'user_id'      => $this->user->id,
            'project_name' => 'only-app',
            'framework'    => 'html',
            'ryaze_domain' => 'only-app.ryaze.my.id',
            'status'       => 'active',
        ]);

        $project = HostingProject::where('user_id', $this->user->id)->first();

        $response = $this->actingAs($this->user)
            ->post('/user/hosting/projects/'.$project->hashid.'/staging');

        $response->assertRedirect();
        $this->assertSame(2, HostingProject::where('user_id', $this->user->id)->count());
        $this->assertDatabaseHas('hosting_projects', [
            'user_id'      => $this->user->id,
            'ryaze_domain' => 'staging-only-app.ryaze.my.id',
        ]);
    }
}
