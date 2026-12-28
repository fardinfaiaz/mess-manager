<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F17 Feedback and Complaint Registry
class ComplaintTest extends TestCase
{
    use RefreshDatabase;

    private Mess $mess;
    private Membership $manager;
    private Membership $resident;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mess = $this->makeMess('Test Mess');
        $this->manager = $this->addMember('manager');
        $this->resident = $this->addMember('resident');
    }

    private function makeMess(string $name): Mess
    {
        return Mess::create([
            'name' => $name, 'address' => '1 Road', 'area' => 'Badda',
            'created_by' => User::factory()->create()->id, 'status' => 'active',
        ]);
    }

    private function addMember(string $role, ?Mess $mess = null): Membership
    {
        return Membership::create([
            'user_id' => User::factory()->create()->id, 'mess_id' => ($mess ?? $this->mess)->id,
            'role' => $role, 'status' => 'active', 'joined_at' => now()->toDateString(),
        ]);
    }

    private function makeComplaint(array $overrides = []): Complaint
    {
        return Complaint::create($overrides + [
            'mess_id' => $this->mess->id, 'membership_id' => $this->resident->id,
            'type' => 'complaint', 'subject' => 'Noise at night', 'body' => 'Loud music after midnight.',
        ]);
    }

    public function test_resident_can_submit_a_complaint(): void
    {
        $this->actingAs($this->resident->user)->post(route('complaints.store'), [
            'type' => 'complaint', 'subject' => 'Noise at night', 'body' => 'Loud music after midnight.',
        ])->assertRedirect(route('complaints.index'));

        $this->assertDatabaseHas('complaints', [
            'membership_id' => $this->resident->id, 'mess_id' => $this->mess->id, 'status' => 'open',
        ]);
    }

    public function test_short_or_invalid_input_is_refused(): void
    {
        $this->actingAs($this->resident->user)->post(route('complaints.store'), [
            'type' => 'rumour', 'subject' => 'Hi', 'body' => 'short',
        ])->assertSessionHasErrors(['type', 'subject', 'body']);

        $this->assertSame(0, Complaint::count());
    }

    public function test_manager_cannot_submit_a_complaint(): void
    {
        $this->actingAs($this->manager->user)->post(route('complaints.store'), [
            'type' => 'complaint', 'subject' => 'Noise at night', 'body' => 'Loud music after midnight.',
        ])->assertSessionHas('error');

        $this->assertSame(0, Complaint::count());
    }

    public function test_resident_sees_the_response_and_status(): void
    {
        $complaint = $this->makeComplaint();

        $this->actingAs($this->manager->user)->post(route('complaints.respond', $complaint), [
            'status' => 'in_review', 'response' => 'I will talk to room 102.',
        ])->assertRedirect(route('complaints.index'));

        $this->actingAs($this->resident->user)->get(route('complaints.index'))
            ->assertOk()->assertSee('I will talk to room 102.')->assertSee('In review');
    }

    public function test_resident_cannot_see_another_residents_complaint(): void
    {
        $this->makeComplaint();
        $other = $this->addMember('resident');

        $this->actingAs($other->user)->get(route('complaints.index'))->assertOk()->assertDontSee('Noise at night');
        $this->actingAs($this->manager->user)->get(route('complaints.index'))->assertSee('Noise at night');
    }

    public function test_resident_cannot_respond(): void
    {
        $complaint = $this->makeComplaint();

        $this->actingAs($this->resident->user)->post(route('complaints.respond', $complaint), [
            'status' => 'resolved', 'response' => 'Done.',
        ])->assertForbidden();
    }

    public function test_manager_of_another_mess_cannot_respond(): void
    {
        $complaint = $this->makeComplaint();
        $outsider = $this->addMember('manager', $this->makeMess('Other Mess'));

        $this->actingAs($outsider->user)->post(route('complaints.respond', $complaint), [
            'status' => 'resolved', 'response' => 'Done.',
        ])->assertNotFound();
    }

    public function test_closed_complaint_cannot_be_changed(): void
    {
        $complaint = $this->makeComplaint(['status' => 'resolved']);

        $this->actingAs($this->manager->user)->post(route('complaints.respond', $complaint), [
            'status' => 'in_review', 'response' => 'Opening again.',
        ])->assertSessionHas('error');

        $this->assertSame('resolved', $complaint->fresh()->status);
    }

    public function test_resident_can_withdraw_only_while_open(): void
    {
        $open = $this->makeComplaint();
        $started = $this->makeComplaint(['status' => 'in_review']);

        $this->actingAs($this->resident->user)->post(route('complaints.withdraw', $open));
        $this->actingAs($this->resident->user)->post(route('complaints.withdraw', $started))->assertSessionHas('error');

        $this->assertSame('withdrawn', $open->fresh()->status);
        $this->assertSame('in_review', $started->fresh()->status);
    }
}
