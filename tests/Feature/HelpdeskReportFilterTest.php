<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\TicketStatus;
use App\Models\User;
use App\Services\HelpdeskTimingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class HelpdeskReportFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Organization $orgA;
    private Organization $orgB;
    private Project $projectA1;
    private Project $projectA2;
    private Project $projectB;
    private TicketStatus $open;
    private TicketStatus $inProgress;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();

        TicketStatus::query()->delete();
        $this->open = TicketStatus::create(['name' => 'Open', 'is_default' => true, 'sort_order' => 1]);
        $this->inProgress = TicketStatus::create(['name' => 'In Progress', 'sort_order' => 2]);

        $this->admin = $this->makeUser('Administrator', ['helpdesk_tickets.view', 'helpdesk_tickets.assign', 'helpdesk_tickets.update', 'helpdesk_reports.view', 'helpdesk_reports.export']);
        Employee::forceCreate(['user_id' => $this->admin->id, 'full_name' => 'Admin', 'ic_number' => '1']);

        $this->orgA = Organization::create(['name' => 'Org Alpha']);
        $this->orgB = Organization::create(['name' => 'Org Beta']);
        $this->projectA1 = $this->makeProject('Alpha One', $this->orgA);
        $this->projectA2 = $this->makeProject('Alpha Two', $this->orgA);
        $this->projectB = $this->makeProject('Beta One', $this->orgB);
    }

    private function makeUser(string $roleName, array $permissions = []): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['permissions' => $permissions, 'is_active' => true]);
        $role->update(['permissions' => $permissions]);
        $n = ++$this->sequence;

        return User::create([
            'name' => "{$roleName} {$n}",
            'email' => "user{$n}@example.com",
            'password' => 'password',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }

    private function makeProject(string $name, Organization $org): Project
    {
        return Project::create(['name' => $name, 'organization_id' => $org->id, 'status' => 'active', 'start_date' => now(), 'end_date' => now()->addYear()]);
    }

    private function makeAsset(Project $project): Asset
    {
        $category = Category::firstOrCreate(['name' => 'Switch'], ['code' => 'SW']);

        return Asset::create([
            'project_id' => $project->id,
            'category_id' => $category->id,
            'asset_tag' => 'TAG' . ++$this->sequence,
        ]);
    }

    private function makeTicket(?Organization $org, ?Project $project = null, array $attributes = []): Ticket
    {
        $createdAt = $attributes['created_at'] ?? now();
        unset($attributes['created_at']);

        $ticket = Ticket::create($attributes + [
            'ticket_number' => 'TKT' . ++$this->sequence,
            'organization_id' => $org?->id,
            'asset_id' => $project ? $this->makeAsset($project)->id : null,
            'created_by' => $this->admin->id,
            'subject' => 'Subject',
            'description' => 'Description',
            'status' => 'open',
            'status_id' => $this->open->id,
        ]);
        $ticket->forceFill(['created_at' => $createdAt])->save();

        return $ticket;
    }

    private function makeReply(Ticket $ticket, User $user, $at, bool $internal = false): void
    {
        $reply = TicketReply::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'message' => 'Hi', 'is_internal_note' => $internal]);
        $reply->forceFill(['created_at' => $at])->save();
    }

    private function report(User $user, array $filters = [])
    {
        return $this->actingAs($user)
            ->get(route('helpdesk.index', ['tab' => 'reports'] + $filters))
            ->assertOk();
    }

    public function test_filters_apply_to_cards_charts_and_recent_tickets(): void
    {
        $a1 = $this->makeTicket($this->orgA, $this->projectA1);
        $this->makeTicket($this->orgA, $this->projectA2);
        $this->makeTicket($this->orgA);
        $b = $this->makeTicket($this->orgB, $this->projectB);
        $this->makeReply($a1, $this->admin, now());
        $this->makeReply($b, $this->admin, now());

        $cases = [
            [[], 4, 2, 2],
            [['organization_id' => $this->orgA->id], 3, 1, 1],
            [['project_id' => $this->projectA1->id], 1, 1, 1],
            [['organization_id' => $this->orgB->id, 'project_id' => $this->projectB->id], 1, 1, 1],
        ];

        foreach ($cases as [$filters, $tickets, $replies, $clients]) {
            $response = $this->report($this->admin, $filters);
            $stats = $response->viewData('reportStats');

            $this->assertSame($tickets, $stats['total_tickets']);
            $this->assertSame($replies, $stats['total_replies']);
            $this->assertSame($clients, $stats['total_clients']);
            $this->assertSame($tickets, $response->viewData('ticketsByStatus')->sum('count'));
            $this->assertSame($tickets, $response->viewData('monthlyTrend')->sum('created'));
            $this->assertSame($replies, $response->viewData('replyComparison')->sum('staff'));
            $this->assertSame($replies, $response->viewData('responseTimeDistribution')->sum('count'));
            $this->assertSame($tickets, $response->viewData('topClientsByTickets')->sum('count'));
            $this->assertCount($tickets, $response->viewData('recentTickets'));
        }
    }

    public function test_organization_filter_uses_asset_project_when_ticket_has_no_organization(): void
    {
        $this->makeTicket(null, $this->projectA1);

        $this->assertSame(1, $this->report($this->admin, ['organization_id' => $this->orgA->id])->viewData('reportStats')['total_tickets']);
        $this->assertSame(0, $this->report($this->admin, ['organization_id' => $this->orgB->id])->viewData('reportStats')['total_tickets']);
    }

    public function test_deleted_assets_stay_in_the_project_report(): void
    {
        $this->makeTicket($this->orgA, $this->projectA1)->asset->delete();

        $this->assertSame(1, $this->report($this->admin, ['project_id' => $this->projectA1->id])->viewData('reportStats')['total_tickets']);
    }

    public function test_project_outside_the_chosen_organization_is_dropped(): void
    {
        $this->makeTicket($this->orgA, $this->projectA1);
        $response = $this->report($this->admin, ['organization_id' => $this->orgA->id, 'project_id' => $this->projectB->id]);

        $this->assertNull($response->viewData('reportFilters')['project']);
        $this->assertSame(1, $response->viewData('reportStats')['total_tickets']);
    }

    public function test_malformed_filter_values_are_ignored(): void
    {
        $this->makeTicket($this->orgA);

        $this->assertSame(1, $this->report($this->admin, ['organization_id' => ['x'], 'project_id' => 'abc'])->viewData('reportStats')['total_tickets']);
    }

    public function test_client_cannot_see_or_filter_to_other_projects(): void
    {
        $client = $this->makeUser('Client');
        $client->projects()->attach($this->projectA1->id);
        $this->makeTicket($this->orgA, $this->projectA1);
        $this->makeTicket($this->orgA, $this->projectA2);
        $this->makeTicket($this->orgB, $this->projectB);

        $response = $this->report($client, ['organization_id' => $this->orgB->id, 'project_id' => $this->projectB->id]);
        $filters = $response->viewData('reportFilters');

        $this->assertSame(['Org Alpha'], $filters['organizations']->pluck('name')->all());
        $this->assertSame(['Alpha One'], $filters['projects']->pluck('name')->all());
        $this->assertSame(1, $response->viewData('reportStats')['total_tickets']);
        $this->assertSame(1, $response->viewData('ticketsByStatus')->sum('count'));
        $response->assertDontSee('Beta One')->assertDontSee('Alpha Two')->assertDontSee('Org Beta');
    }

    public function test_average_response_is_time_to_first_staff_reply(): void
    {
        $start = now()->subDays(5);
        $client = $this->makeUser('Client');
        $ticket = $this->makeTicket($this->orgA, null, ['created_at' => $start, 'resolved_at' => $start->copy()->addHours(48)]);
        $this->makeReply($ticket, $client, $start->copy()->addHour());
        $this->makeReply($ticket, $this->admin, $start->copy()->addHours(2), internal: true);
        $this->makeReply($ticket, $this->admin, $start->copy()->addHours(5));
        $this->makeReply($ticket, $this->admin, $start->copy()->addHours(9));
        $this->makeTicket($this->orgA, null, ['created_at' => $start]);

        $response = $this->report($this->admin);

        $this->assertSame('5h', $response->viewData('reportStats')['avg_response_time']);
        $this->assertSame('1d 23h', $response->viewData('reportStats')['avg_resolution_time']);
        $this->assertSame(1, $response->viewData('responseTimeDistribution')->sum('count'));
    }

    public function test_printed_report_shows_detailed_times_and_waiting_tickets(): void
    {
        $start = now()->subDays(2);
        $answered = $this->makeTicket($this->orgA, $this->projectA1, ['subject' => 'Answered one', 'created_at' => $start, 'resolved_at' => $start->copy()->addMinutes(1640)]);
        $this->makeReply($answered, $this->admin, $start->copy()->addMinutes(135));
        $this->makeTicket($this->orgA, null, ['subject' => 'Nobody replied', 'created_at' => now()->subMinutes(200)]);
        $this->makeTicket($this->orgB, $this->projectB, ['subject' => 'Other organization']);

        $response = $this->report($this->admin, ['organization_id' => $this->orgA->id]);
        $timing = $response->viewData('reportTiming');

        $this->assertSame(['Nobody replied'], $timing['waiting']->pluck('subject')->all());
        $this->assertSame(1, $timing['durations'][0]['count']);
        $response->assertSee('Helpdesk report: Org Alpha')->assertSee('2h 15m')->assertSee('1d 3h 20m')
            ->assertSee('3h 20m')->assertDontSee('Other organization');
    }

    public function test_report_renders_without_tickets(): void
    {
        $this->report($this->admin)->assertSee('No tickets match this report.');
    }

    public function test_durations_are_written_as_days_hours_and_minutes(): void
    {
        $cases = [[null, '-'], [0.4, '< 1m'], [42, '42m'], [60, '1h'], [135, '2h 15m'], [1440, '1d'], [1640, '1d 3h 20m'], [1439.7, '1d']];

        foreach ($cases as [$minutes, $expected]) {
            $this->assertSame($expected, HelpdeskTimingService::format($minutes));
        }
    }

    public function test_assigning_a_ticket_updates_both_status_fields(): void
    {
        $ticket = $this->makeTicket($this->orgA);

        $this->actingAs($this->admin)
            ->post(route('helpdesk.assign', $ticket), ['assignee_ids' => [$this->admin->id]])
            ->assertRedirect(route('helpdesk.show', $ticket));

        $ticket->refresh();
        $this->assertSame('in_progress', $ticket->status);
        $this->assertSame($this->inProgress->id, $ticket->status_id);
    }

    public function test_repair_command_previews_then_fixes_only_affected_tickets(): void
    {
        $broken = $this->makeTicket($this->orgA, null, ['status' => 'in_progress']);
        $untouched = $this->makeTicket($this->orgA);

        $this->artisan('helpdesk:sync-assigned-status')->assertSuccessful();
        $this->assertSame($this->open->id, $broken->fresh()->status_id);

        $this->artisan('helpdesk:sync-assigned-status', ['--apply' => true])->assertSuccessful();
        $this->assertSame($this->inProgress->id, $broken->fresh()->status_id);
        $this->assertSame($this->open->id, $untouched->fresh()->status_id);
    }
}
