<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\RepairTicket;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F19 Room Maintenance and Repair Request
class RepairTicketTest extends TestCase
{
    use RefreshDatabase;

    private Mess $mess;
    private Room $room;
    private Membership $manager;
    private Membership $resident;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mess = $this->makeMess('Test Mess');
        $this->room = Room::create(['mess_id' => $this->mess->id, 'name' => '101', 'capacity' => 3]);
        $this->manager = $this->addMember('manager');
        $this->resident = $this->addMember('resident', $this->room);
    }

    private function makeMess(string $name): Mess
    {
        return Mess::create([
            'name' => $name, 'address' => '1 Road', 'area' => 'Badda',
            'created_by' => User::factory()->create()->id, 'status' => 'active',
        ]);
    }

    private function addMember(string $role, ?Room $room = null, ?Mess $mess = null): Membership
    {
        return Membership::create([
            'user_id' => User::factory()->create()->id, 'mess_id' => ($mess ?? $this->mess)->id,
            'room_id' => $room?->id, 'role' => $role, 'status' => 'active', 'joined_at' => now()->toDateString(),
        ]);
    }

    private function makeTicket(array $overrides = []): RepairTicket
    {
        return RepairTicket::report($this->resident, $overrides + [
            'room_id' => $this->room->id, 'category' => 'electrical',
            'priority' => 'normal', 'description' => 'The ceiling fan has stopped.',
        ])->fresh();
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'location' => 'room', 'category' => 'plumbing',
            'priority' => 'urgent', 'description' => 'The bathroom tap is leaking.',
        ];
    }

    public function test_resident_can_report_a_problem_in_their_room(): void
    {
        $this->actingAs($this->resident->user)->post(route('maintenance.store'), $this->form())
            ->assertSessionHas('success');

        $ticket = RepairTicket::sole();
        $this->assertSame('submitted', $ticket->status);
        $this->assertEquals($this->room->id, $ticket->room_id);
        $this->assertSame(1, $ticket->updates()->count());
    }

    public function test_member_without_a_room_can_only_report_a_shared_area(): void
    {
        $roomless = $this->addMember('resident');

        $this->actingAs($roomless->user)->post(route('maintenance.store'), $this->form())
            ->assertSessionHasErrors('location');
        $this->actingAs($roomless->user)->post(route('maintenance.store'), $this->form(['location' => 'shared']))
            ->assertSessionHas('success');
    }

    public function test_resident_can_follow_the_ticket_until_it_is_resolved(): void
    {
        $ticket = $this->makeTicket();
        $url = route('maintenance.status', $ticket);

        $this->actingAs($this->manager->user)->post($url, ['status' => 'in_progress', 'assignee' => 'Karim, electrician']);
        $this->actingAs($this->manager->user)->post($url, ['status' => 'resolved', 'note' => 'New capacitor fitted.']);

        $this->assertSame('resolved', $ticket->fresh()->status);
        $this->actingAs($this->resident->user)->get(route('maintenance.show', $ticket))->assertOk()
            ->assertSee('Karim, electrician')->assertSee('In progress')->assertSee('New capacitor fitted.');
    }

    public function test_repair_cost_becomes_one_approved_expense(): void
    {
        $ticket = $this->makeTicket(['status' => 'in_progress']);
        $url = route('maintenance.status', $ticket);

        $this->actingAs($this->manager->user)->post($url, ['status' => 'resolved', 'cost' => 450]);
        $this->actingAs($this->manager->user)->post($url, ['status' => 'resolved', 'cost' => 450])->assertSessionHas('error');

        $expense = Expense::sole();
        $this->assertSame(['REPAIR', 'approved', '450.00'], [$expense->category, $expense->status, $expense->amount]);
        $this->assertEquals($expense->id, $ticket->fresh()->expense_id);
        $this->actingAs($this->manager->user)->get(route('expenses.index'))->assertOk()->assertSee('450');
    }

    public function test_cost_is_refused_when_the_month_is_closed(): void
    {
        $ticket = $this->makeTicket(['status' => 'in_progress']);
        BillingPeriod::currentFor($this->mess->id)->update(['status' => 'closed']);

        $this->actingAs($this->manager->user)
            ->post(route('maintenance.status', $ticket), ['status' => 'resolved', 'cost' => 450])
            ->assertSessionHas('error');

        $this->assertSame('in_progress', $ticket->fresh()->status);
        $this->assertSame(0, Expense::count());
    }

    public function test_a_step_cannot_be_skipped_and_rejecting_needs_a_reason(): void
    {
        $ticket = $this->makeTicket();
        $url = route('maintenance.status', $ticket);

        $this->actingAs($this->manager->user)->post($url, ['status' => 'resolved'])->assertSessionHas('error');
        $this->actingAs($this->manager->user)->post($url, ['status' => 'rejected'])->assertSessionHasErrors('note');

        $this->assertSame('submitted', $ticket->fresh()->status);
    }

    public function test_resident_cannot_change_the_status(): void
    {
        $this->actingAs($this->resident->user)
            ->post(route('maintenance.status', $this->makeTicket()), ['status' => 'in_progress'])
            ->assertForbidden();
    }

    public function test_other_rooms_tickets_are_hidden_but_shared_areas_are_not(): void
    {
        $private = $this->makeTicket();
        $shared = $this->makeTicket(['room_id' => null]);
        $neighbour = $this->addMember('resident', Room::create(['mess_id' => $this->mess->id, 'name' => '102', 'capacity' => 2]));

        $this->actingAs($neighbour->user)->get(route('maintenance.show', $private))->assertNotFound();
        $this->actingAs($neighbour->user)->get(route('maintenance.show', $shared))->assertOk();
    }

    public function test_manager_of_another_mess_has_no_access(): void
    {
        $ticket = $this->makeTicket();
        $outsider = $this->addMember('manager', null, $this->makeMess('Other Mess'));

        $this->actingAs($outsider->user)->get(route('maintenance.show', $ticket))->assertNotFound();
        $this->actingAs($outsider->user)->post(route('maintenance.status', $ticket), ['status' => 'in_progress'])->assertNotFound();
    }
}
