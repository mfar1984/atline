<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\BannedIp;
use App\Models\Category;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccessAndDataSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $client;
    private Project $mine;
    private Project $other;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');

        $this->admin = $this->makeUser('Administrator', [
            'overview.view', 'external_projects.view', 'external_projects.create', 'external_projects.update', 'external_projects.delete',
            'external_inventory.view', 'external_inventory.delete', 'helpdesk_tickets.view', 'helpdesk_tickets.create', 'helpdesk_tickets.update',
            'helpdesk_tickets.delete', 'helpdesk_tickets.assign', 'helpdesk_reports.view', 'settings_activity_logs.view',
            'settings_users.view', 'settings_users.update', 'settings_roles.update',
        ]);
        $this->client = $this->makeUser('Client', ['overview.view', 'external_projects.view', 'external_inventory.view', 'external_attachments.view', 'helpdesk_tickets.view']);
        $this->mine = $this->makeProject('Mine', 'Majlis Daerah Alpha');
        $this->other = $this->makeProject('Other', 'Majlis Daerah Beta');
        $this->client->projects()->attach($this->mine->id);
    }

    private function makeUser(string $roleName, array $permissions = []): User
    {
        $role = Role::updateOrCreate(['name' => $roleName], ['permissions' => $permissions, 'is_active' => true]);
        $n = ++$this->sequence;

        return User::create(['name' => "Person {$n}", 'email' => "p{$n}@example.com", 'password' => 'password', 'role_id' => $role->id, 'is_active' => true]);
    }

    private function makeProject(string $name, string $organization): Project
    {
        return Project::create(['name' => $name, 'organization_id' => Organization::create(['name' => $organization])->id, 'status' => 'active']);
    }

    private function makeAsset(Project $project): Asset
    {
        $category = Category::firstOrCreate(['name' => 'Switch'], ['code' => 'SW']);

        return Asset::create(['project_id' => $project->id, 'category_id' => $category->id, 'asset_tag' => 'T' . ++$this->sequence]);
    }

    private function makeTicket(array $attributes = []): Ticket
    {
        return Ticket::createWithNumber($attributes + ['created_by' => $this->client->id, 'subject' => 'S', 'description' => 'D', 'status' => 'open']);
    }

    private function attach($parent): Attachment
    {
        $path = 'attachments/' . ++$this->sequence . '.pdf';
        Storage::disk('public')->put($path, 'x');

        return Attachment::create([
            'attachable_id' => $parent->id, 'attachable_type' => $parent::class, 'file_name' => 'a.pdf', 'file_path' => $path,
            'storage_type' => 'local', 'file_type' => 'application/pdf', 'file_size' => 1, 'uploaded_by' => $this->admin->id,
        ]);
    }

    /* ── Client column ─────────────────────────────────────────────────── */

    public function test_client_column_shows_the_selected_organization(): void
    {
        $this->actingAs($this->admin)->post('/external/projects', [
            'name' => 'New One', 'organization_id' => $this->mine->organization_id, 'user_ids' => [$this->client->id],
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/external/projects?search=New+One')
            ->assertOk()
            ->assertSee('<div class="text-xs text-gray-700">Majlis Daerah Alpha</div>', false)
            ->assertSee($this->client->name);

        $this->actingAs($this->admin)->get('/external/projects/' . Project::where('name', 'New One')->value('id'))
            ->assertOk()->assertSee('Majlis Daerah Alpha');
    }

    public function test_project_list_filters_by_organization(): void
    {
        Project::create(['name' => 'Orphan Project', 'status' => 'active']);
        $this->actingAs($this->admin);
        $names = fn (string $query) => $this->get("/external/projects?{$query}")->assertOk()->viewData('projects')->pluck('name')->sort()->values()->all();

        $this->assertSame(['Mine', 'Orphan Project', 'Other'], $names(''));
        $this->assertSame(['Mine'], $names("organization_id={$this->mine->organization_id}"));
        $this->assertSame(['Orphan Project'], $names('organization_id=none'));
        $this->assertSame([], $names("organization_id={$this->mine->organization_id}&status=completed"));
        $this->get('/external/projects')->assertSee('Majlis Daerah Alpha (1)')->assertSee('No organization (1)');

        // The choice must survive moving to page 2
        $url = $this->get("/external/projects?organization_id={$this->mine->organization_id}")->viewData('projects')->url(2);
        $this->assertStringContainsString('organization_id=', $url);

        $this->actingAs($this->client)->get("/external/projects?organization_id={$this->other->organization_id}")
            ->assertOk()->assertDontSee('All Organizations')->assertDontSee('Majlis Daerah Beta');
    }

    public function test_old_projects_still_show_their_old_client(): void
    {
        $old = Client::create(['name' => 'Legacy Sdn Bhd']);
        $project = Project::create(['name' => 'Old', 'client_id' => $old->id, 'status' => 'active']);

        $this->assertSame('Legacy Sdn Bhd', $project->client_label);
        $this->assertNull(Project::create(['name' => 'None', 'status' => 'active'])->client_label);
    }

    public function test_ticket_screens_show_the_organization(): void
    {
        $ticket = $this->makeTicket(['organization_id' => $this->mine->organization_id]);

        foreach (['/helpdesk', '/helpdesk?tab=reports', "/helpdesk/{$ticket->id}"] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Majlis Daerah Alpha');
        }
        $this->assertSame('Majlis Daerah Beta', $this->makeTicket(['asset_id' => $this->makeAsset($this->other)->id])->client_label);
    }

    /* ── Permissions ───────────────────────────────────────────────────── */

    public function test_client_cannot_use_staff_actions(): void
    {
        DB::table('activity_logs')->insert(['action' => 'x', 'description' => 'old', 'module' => 'm', 'created_at' => now()->subDays(100), 'updated_at' => now()]);
        $asset = $this->makeAsset($this->mine);
        $this->actingAs($this->client);

        $this->deleteJson('/settings/activity-logs', ['days' => 90])->assertForbidden();
        $this->postJson('/settings/activity-logs/ban-ip', ['ip_address' => '203.0.113.5', 'reason' => 'x', 'is_permanent' => 1])->assertForbidden();
        $this->postJson('/settings/configuration/branding')->assertForbidden();
        $this->postJson("/external/settings/organizations/{$this->mine->organization_id}/toggle-status")->assertForbidden();
        $this->deleteJson('/external/inventory/bulk-delete', ['ids' => [$asset->id]])->assertForbidden();

        $this->assertSame(1, ActivityLog::where('description', 'old')->count());
        $this->assertSame(0, BannedIp::count());
        $this->assertNotNull(Asset::find($asset->id));
    }

    public function test_administrator_keeps_those_actions(): void
    {
        $asset = $this->makeAsset($this->mine);
        $this->actingAs($this->admin);

        $this->delete('/settings/activity-logs', ['days' => 90])->assertSessionHas('success');
        $this->post('/settings/activity-logs/ban-ip', ['ip_address' => '203.0.113.5', 'reason' => 'x', 'is_permanent' => 1])->assertSessionHas('success');
        $this->deleteJson('/external/inventory/bulk-delete', ['ids' => [$asset->id]])->assertOk();
    }

    public function test_one_integration_permission_does_not_open_another(): void
    {
        $user = $this->makeUser('Weather', ['settings_integrations_weather.update']);

        $this->actingAs($user)->postJson('/settings/integrations/storage?tab=weather')->assertForbidden();
        $this->actingAs($user)->postJson('/settings/integrations/weather')->assertStatus(422);
    }

    public function test_anyone_signed_in_can_still_log_a_print(): void
    {
        $this->actingAs($this->client)->postJson('/settings/activity-logs/print', ['module' => 'm', 'description' => 'd'])->assertOk();
    }

    public function test_attachments_follow_project_access(): void
    {
        $foreign = $this->attach($this->other);
        $own = $this->attach($this->mine);

        $this->actingAs($this->client)->get("/attachments/{$foreign->id}/download")->assertForbidden();
        $this->actingAs($this->client)->deleteJson("/attachments/{$foreign->id}")->assertForbidden();
        $this->actingAs($this->client)->deleteJson("/attachments/{$own->id}")->assertForbidden();
        $this->actingAs($this->client)->get("/attachments/{$own->id}/download")->assertOk();
        $this->actingAs($this->admin)->deleteJson("/attachments/{$foreign->id}")->assertOk();
        $this->assertSame(1, Attachment::count());
    }

    public function test_staff_cannot_touch_tickets_they_cannot_see(): void
    {
        $staff = $this->makeUser('Employee', ['helpdesk_tickets.view', 'helpdesk_tickets.update', 'helpdesk_tickets.delete']);
        $ticket = $this->makeTicket();
        $status = TicketStatus::firstOrCreate(['name' => 'Closed'], ['sort_order' => 9, 'is_closed' => true]);

        $this->actingAs($staff)->post("/helpdesk/{$ticket->id}/reply", ['message' => 'x'])->assertForbidden();
        $this->actingAs($staff)->post("/helpdesk/{$ticket->id}/status", ['status_id' => $status->id])->assertForbidden();
        $this->actingAs($staff)->delete("/helpdesk/{$ticket->id}")->assertForbidden();

        $ticket->assignees()->sync([$staff->id]);
        $this->actingAs($staff)->post("/helpdesk/{$ticket->id}/reply", ['message' => 'x'])->assertSessionHas('success');
        $this->actingAs($this->client)->post("/helpdesk/{$ticket->id}/reply", ['message' => 'x'])->assertSessionHas('success');
    }

    public function test_managing_users_is_not_a_way_to_become_administrator(): void
    {
        $clerk = $this->makeUser('Clerk', ['settings_users.view', 'settings_users.update', 'settings_roles.update']);
        $this->actingAs($clerk);

        $this->put("/settings/users/{$clerk->id}", ['name' => 'c', 'email' => $clerk->email, 'role_id' => $this->admin->role_id, 'is_active' => 1])->assertForbidden();
        $this->put("/settings/users/{$this->admin->id}", ['name' => 'c', 'email' => 'x@example.com', 'role_id' => $clerk->role_id, 'is_active' => 1])->assertForbidden();
        $this->put("/settings/roles/{$clerk->role_id}", ['name' => 'Clerk', 'description' => '', 'is_active' => 1, 'permission_matrix' => ['settings_roles' => ['delete' => 1]]])->assertForbidden();

        $this->actingAs($this->admin)->put("/settings/users/{$clerk->id}", ['name' => 'c', 'email' => $clerk->email, 'role_id' => $this->admin->role_id, 'is_active' => 1])->assertSessionHas('success');
    }

    public function test_deactivating_an_account_ends_its_session(): void
    {
        $this->client->update(['is_active' => false]);

        $this->actingAs($this->client->fresh())->get('/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_dashboard_never_loops_or_shows_company_totals_to_clients(): void
    {
        $this->actingAs($this->client)->get('/')->assertRedirect('/helpdesk');
        $this->actingAs($this->makeUser('NoOverview'))->get('/')->assertRedirect('/profile');
        $this->actingAs($this->admin)->get('/')->assertOk()->assertSee('Majlis Daerah Alpha');
    }

    /* ── Two-factor ────────────────────────────────────────────────────── */

    public function test_two_factor_locks_after_five_wrong_codes_and_accepts_recovery_codes(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->client->forceFill([
            'two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['ABCDEF12-34567890'])),
        ])->save();
        $try = fn (string $code) => $this->withSession(['2fa:user_id' => $this->client->id])->post('/2fa/verify', ['code' => $code]);

        $try('abcdef12-34567890');
        $this->assertAuthenticatedAs($this->client);
        auth()->logout();

        for ($i = 0; $i < 5; $i++) {
            $try('000000');
        }
        $try((new Google2FA)->getCurrentOtp($secret));
        $this->assertGuest();
    }

    /* ── Data ──────────────────────────────────────────────────────────── */

    public function test_ticket_number_is_not_reused_after_a_delete(): void
    {
        $this->makeTicket();
        $second = $this->makeTicket();
        $second->delete();

        $this->assertStringEndsWith('0003', $this->makeTicket()->ticket_number);
    }

    public function test_resolved_time_is_kept_and_cleared_on_reopen(): void
    {
        TicketStatus::query()->delete();
        $resolved = TicketStatus::create(['name' => 'Resolved', 'sort_order' => 1]);
        $custom = TicketStatus::create(['name' => 'Waiting Vendor', 'sort_order' => 2]);
        $ticket = $this->makeTicket();
        $set = fn ($status) => $this->actingAs($this->admin)->post("/helpdesk/{$ticket->id}/status", ['status_id' => $status->id])->assertSessionHas('success');

        $this->travelTo(now()->startOfSecond());
        $set($resolved);
        $first = $ticket->fresh()->resolved_at;
        $this->travel(3)->hours();
        $set($resolved);
        $this->assertTrue($first->equalTo($ticket->fresh()->resolved_at));

        $set($custom);
        $this->assertNull($ticket->fresh()->resolved_at);
        // Not a value of the ENUM column, so the nearest one is stored
        $this->assertSame('in_progress', $ticket->fresh()->status);
        $this->assertSame($custom->id, $ticket->fresh()->status_id);
    }

    public function test_files_survive_the_recycle_bin_and_go_on_permanent_delete(): void
    {
        $file = $this->attach($this->other);
        $ticket = $this->makeTicket();
        Storage::disk('local')->put("ticket-attachments/{$ticket->id}/a.txt", 'x');

        $this->actingAs($this->admin)->delete("/external/projects/{$this->other->id}")->assertSessionHas('success');
        $this->actingAs($this->admin)->delete("/helpdesk/{$ticket->id}")->assertSessionHas('success');
        Storage::disk('public')->assertExists($file->file_path);
        Storage::disk('local')->assertExists("ticket-attachments/{$ticket->id}/a.txt");

        $this->other->fresh()->forceDelete();
        $ticket->fresh()->forceDelete();
        Storage::disk('public')->assertMissing($file->file_path);
        Storage::disk('local')->assertMissing("ticket-attachments/{$ticket->id}/a.txt");
        $this->assertSame(0, Attachment::count());
    }

    public function test_uploads_that_browsers_would_run_are_refused(): void
    {
        $this->admin->role->update(['permissions' => [...$this->admin->role->permissions, 'internal_employee.create']]);
        $html = UploadedFile::fake()->createWithContent('cv.html', '<html><script>1</script></html>');
        $this->actingAs($this->admin)->post('/internal/employee', ['full_name' => 'X', 'ic_number' => '9', 'resume' => $html])->assertSessionHasErrors('resume');
        $this->actingAs($this->admin)->post('/external/projects', ['name' => 'X', 'attachment_files' => [$html]])->assertSessionHasErrors('attachment_files.0');

        $pdf = UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf');
        $this->actingAs($this->admin)->post('/internal/employee', ['full_name' => 'X', 'ic_number' => '9', 'resume' => $pdf])->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/external/projects', ['name' => 'X', 'attachment_files' => [$pdf]])->assertSessionHas('success');
        $this->assertSame(1, Employee::count());
        $this->assertSame(1, Attachment::count());
    }
}
