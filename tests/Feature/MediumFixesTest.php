<?php

namespace Tests\Feature;

use App\Models\HostingBilling;
use App\Models\HostingCron;
use App\Models\HostingDatabase;
use App\Models\HostingProject;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MediumFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_direct_setting_save_invalidates_cache(): void
    {
        Setting::setVal('medium_test_key', 'one');
        $this->assertSame('one', Setting::val('medium_test_key'));

        // Direct save (bukan lewat setVal) juga harus menginvalidate cache.
        Setting::where('key', 'medium_test_key')->first()->update(['value' => 'two']);

        $this->assertSame('two', Setting::val('medium_test_key'));
    }

    public function test_grace_period_is_idempotent(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);
        HostingProject::create([
            'user_id'      => $user->id,
            'project_name' => 'grace-app',
            'framework'    => 'html',
            'ryaze_domain' => 'grace-app.ryaze.my.id',
            'status'       => 'active',
        ]);

        $this->artisan('ryaze:give-grace-period')->assertExitCode(0);
        $this->artisan('ryaze:give-grace-period')->assertExitCode(0);

        $this->assertSame(1, HostingBilling::where('user_id', $user->id)
            ->where('plan_name', 'like', 'Grace Period%')->count());
    }

    public function test_cron_rejects_parent_directory_traversal(): void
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
        $project = HostingProject::create([
            'user_id'      => $user->id,
            'project_name' => 'cron-app',
            'framework'    => 'html',
            'ryaze_domain' => 'cron-app.ryaze.my.id',
            'status'       => 'active',
        ]);

        $this->actingAs($user)
            ->post('/user/hosting/projects/' . $project->hashid . '/crons', [
                'command'             => 'cat ../secret.txt',
                'schedule_expression' => '* * * * *',
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, HostingCron::where('project_id', $project->id)->count());

        $this->actingAs($user)
            ->post('/user/hosting/projects/' . $project->hashid . '/crons', [
                'command'             => 'ls -la',
                'schedule_expression' => "* * * * *\nrm -rf /",
            ])
            ->assertSessionHasErrors('schedule_expression');

        $this->assertSame(0, HostingCron::where('project_id', $project->id)->count());
    }

    public function test_database_manager_rejects_multi_statement_and_server_ops(): void
    {
        $user = User::factory()->create(['role' => 'user_hosting']);
        $database = HostingDatabase::create([
            'user_id'      => $user->id,
            'db_name'      => 'testdb',
            'db_username'  => 'testuser',
            'db_password'  => 'secret',
            'host'         => '127.0.0.1',
            'port'         => 3306,
        ]);

        $this->actingAs($user)
            ->postJson('/user/hosting/databases/' . $database->hashid . '/manager/query?type=mysql', [
                'query' => 'SELECT 1; DROP TABLE users;',
            ])
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->actingAs($user)
            ->postJson('/user/hosting/databases/' . $database->hashid . '/manager/query?type=mysql', [
                'query' => 'DROP DATABASE testdb;',
            ])
            ->assertStatus(400)
            ->assertJsonPath('success', false);
    }
}
