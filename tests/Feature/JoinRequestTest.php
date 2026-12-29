<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\JoinRequest;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F1 Mess and Room Join Request with Manager Approval
class JoinRequestTest extends TestCase
{
    use RefreshDatabase;

    private function createMessWithManager(string $name, string $area = 'Mirpur', string $status = 'active'): array
    {
        $user = User::factory()->create();
        $mess = Mess::create([
            'name' => $name,
            'address' => '10 Road',
            'area' => $area,
            'created_by' => $user->id,
            'status' => $status,
        ]);
        $membership = Membership::create([
            'user_id' => $user->id,
            'mess_id' => $mess->id,
            'role' => 'manager',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        return [$user, $mess, $membership];
    }

    private function addResident(Mess $mess, ?Room $room = null, string $role = 'resident'): array
    {
        $user = User::factory()->create();
        $membership = Membership::create([
            'user_id' => $user->id,
            'mess_id' => $mess->id,
            'room_id' => $room?->id,
            'role' => $role,
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        return [$user, $membership];
    }

    public function test_no_mess_user_can_search_active_messes_with_vacant_seats_only(): void
    {
        [, $openMess] = $this->createMessWithManager('Sunrise Mess', 'Mirpur', 'active');
        Room::create(['mess_id' => $openMess->id, 'name' => '101', 'capacity' => 2]);

        [, $fullMess] = $this->createMessWithManager('Full House', 'Mirpur', 'active');
        $fullRoom = Room::create(['mess_id' => $fullMess->id, 'name' => 'A1', 'capacity' => 1]);
        $this->addResident($fullMess, $fullRoom);

        [, $inactiveMess] = $this->createMessWithManager('Closed Mess', 'Mirpur', 'inactive');
        Room::create(['mess_id' => $inactiveMess->id, 'name' => 'B1', 'capacity' => 2]);

        [, $otherAreaMess] = $this->createMessWithManager('Lakeview', 'Uttara', 'active');
        Room::create(['mess_id' => $otherAreaMess->id, 'name' => 'C1', 'capacity' => 2]);

        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->get(route('messes.search', ['q' => 'Mirpur']))
            ->assertOk()
            ->assertSee('Sunrise Mess')
            ->assertDontSee('Full House')
            ->assertDontSee('Closed Mess')
            ->assertDontSee('Lakeview');
    }

    public function test_no_mess_user_can_submit_join_request_with_optional_preferred_room(): void
    {
        [, $mess] = $this->createMessWithManager('Sunrise Mess');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->post(route('join.store', $mess), [
                'preferred_room_id' => $room->id,
                'message' => 'Quiet student looking for a seat.',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Request sent to Sunrise Mess.');

        $this->assertDatabaseHas('join_requests', [
            'user_id' => $visitor->id,
            'mess_id' => $mess->id,
            'preferred_room_id' => $room->id,
            'message' => 'Quiet student looking for a seat.',
            'status' => 'pending',
        ]);
    }

    public function test_join_request_blocks_existing_members_duplicate_pending_full_and_inactive_mess(): void
    {
        [, $openMess] = $this->createMessWithManager('Open Mess');
        Room::create(['mess_id' => $openMess->id, 'name' => '101', 'capacity' => 2]);

        [, $otherOpenMess] = $this->createMessWithManager('Second Open Mess');
        Room::create(['mess_id' => $otherOpenMess->id, 'name' => '201', 'capacity' => 2]);

        [, $fullMess] = $this->createMessWithManager('Full Mess');
        $fullRoom = Room::create(['mess_id' => $fullMess->id, 'name' => 'F1', 'capacity' => 1]);
        $this->addResident($fullMess, $fullRoom);

        [, $inactiveMess] = $this->createMessWithManager('Inactive Mess', 'Badda', 'inactive');
        Room::create(['mess_id' => $inactiveMess->id, 'name' => 'I1', 'capacity' => 2]);

        [$existingMember] = $this->addResident($openMess);
        $this->actingAs($existingMember)
            ->post(route('join.store', $otherOpenMess))
            ->assertSessionHas('error', 'You already belong to a mess.');

        $visitor = User::factory()->create();
        $this->actingAs($visitor)->post(route('join.store', $fullMess))
            ->assertSessionHas('error', 'This mess is not accepting members right now.');
        $this->actingAs($visitor)->post(route('join.store', $inactiveMess))
            ->assertSessionHas('error', 'This mess is not accepting members right now.');

        $this->actingAs($visitor)->post(route('join.store', $openMess))->assertSessionHas('success');
        $this->actingAs($visitor)->post(route('join.store', $otherOpenMess))
            ->assertSessionHas('error', 'You already have a pending request. Wait for a decision first.');

        $this->assertSame(1, JoinRequest::count());
    }

    public function test_join_request_rejects_preferred_room_from_another_mess(): void
    {
        [, $messA] = $this->createMessWithManager('Mess A');
        Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 2]);

        [, $messB] = $this->createMessWithManager('Mess B');
        $roomB = Room::create(['mess_id' => $messB->id, 'name' => 'B1', 'capacity' => 2]);

        $visitor = User::factory()->create();

        $this->actingAs($visitor)
            ->post(route('join.store', $messA), ['preferred_room_id' => $roomB->id])
            ->assertSessionHasErrors('preferred_room_id');

        $this->assertSame(0, JoinRequest::count());
    }

    public function test_manager_approves_request_creates_active_membership_with_joined_at_and_occupies_seat(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 1]);
        $visitor = User::factory()->create();

        $joinRequest = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $mess->id,
            'preferred_room_id' => $room->id,
            'status' => 'pending',
        ]);

        $this->actingAs($manager)
            ->get(route('join.index'))
            ->assertOk()
            ->assertSee($visitor->name);

        $this->actingAs($manager)
            ->post(route('join.approve', $joinRequest), ['room_id' => $room->id])
            ->assertRedirect(route('join.index'))
            ->assertSessionHas('success', "{$visitor->name} joined room 101.");

        $joinRequest->refresh();
        $this->assertSame('approved', $joinRequest->status);
        $this->assertSame($manager->id, $joinRequest->decided_by);
        $this->assertNotNull($joinRequest->decided_at);

        $this->assertDatabaseHas('memberships', [
            'user_id' => $visitor->id,
            'mess_id' => $mess->id,
            'room_id' => $room->id,
            'role' => 'resident',
            'status' => 'active',
        ]);
        $this->assertSame(now()->toDateString(), $visitor->fresh()->activeMembership->joined_at->toDateString());

        $this->assertSame(1, $room->fresh()->occupancy());
        $this->assertSame(0, $room->fresh()->vacantSeats());
    }

    public function test_manager_cannot_approve_into_full_room_or_cross_mess_room(): void
    {
        [$managerA, $messA] = $this->createMessWithManager('Mess A');
        $fullRoom = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 1]);
        $this->addResident($messA, $fullRoom);

        [, $messB] = $this->createMessWithManager('Mess B');
        $roomB = Room::create(['mess_id' => $messB->id, 'name' => 'B1', 'capacity' => 2]);

        $visitor = User::factory()->create();
        $joinRequest = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $messA->id,
            'status' => 'pending',
        ]);

        $this->actingAs($managerA)
            ->post(route('join.approve', $joinRequest), ['room_id' => $fullRoom->id])
            ->assertSessionHas('error', 'Room 101 is full.');

        $this->actingAs($managerA)
            ->post(route('join.approve', $joinRequest), ['room_id' => $roomB->id])
            ->assertSessionHasErrors('room_id');

        $this->assertSame('pending', $joinRequest->fresh()->status);
        $this->assertNull($visitor->fresh()->activeMembership);
    }

    public function test_repeated_approval_or_rejection_returns_422_and_preserves_state(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $visitor = User::factory()->create();

        $joinRequest = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $mess->id,
            'status' => 'pending',
        ]);

        $this->actingAs($manager)
            ->post(route('join.approve', $joinRequest), ['room_id' => $room->id])
            ->assertSessionHas('success');

        $this->actingAs($manager)
            ->post(route('join.approve', $joinRequest), ['room_id' => $room->id])
            ->assertStatus(422);

        $this->actingAs($manager)
            ->post(route('join.reject', $joinRequest), ['decision_reason' => 'Too late'])
            ->assertStatus(422);

        $this->assertSame('approved', $joinRequest->fresh()->status);
        $this->assertSame(1, Membership::where('user_id', $visitor->id)->count());
    }

    public function test_manager_cannot_approve_user_who_already_joined_another_mess(): void
    {
        [$managerA, $messA] = $this->createMessWithManager('Mess A');
        $roomA = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 2]);

        [, $messB] = $this->createMessWithManager('Mess B');
        $roomB = Room::create(['mess_id' => $messB->id, 'name' => 'B1', 'capacity' => 2]);

        $visitor = User::factory()->create();
        $joinRequest = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $messA->id,
            'status' => 'pending',
        ]);

        Membership::create([
            'user_id' => $visitor->id,
            'mess_id' => $messB->id,
            'room_id' => $roomB->id,
            'role' => 'resident',
            'status' => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $this->actingAs($managerA)
            ->post(route('join.approve', $joinRequest), ['room_id' => $roomA->id])
            ->assertSessionHas('error', 'This person has already joined a mess.');

        $this->assertSame('pending', $joinRequest->fresh()->status);
        $this->assertSame(1, Membership::where('user_id', $visitor->id)->count());
    }

    public function test_manager_rejects_request_with_required_reason_and_dashboard_shows_decision(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');
        Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $visitor = User::factory()->create();

        $joinRequest = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $mess->id,
            'status' => 'pending',
        ]);

        $this->actingAs($manager)
            ->post(route('join.reject', $joinRequest), ['decision_reason' => ''])
            ->assertSessionHasErrors('decision_reason');

        $this->actingAs($manager)
            ->post(route('join.reject', $joinRequest), ['decision_reason' => 'Room reserved for senior'])
            ->assertRedirect(route('join.index'))
            ->assertSessionHas('success', 'Request rejected.');

        $joinRequest->refresh();
        $this->assertSame('rejected', $joinRequest->status);
        $this->assertSame('Room reserved for senior', $joinRequest->decision_reason);
        $this->assertSame($manager->id, $joinRequest->decided_by);
        $this->assertNull($visitor->fresh()->activeMembership);

        $this->actingAs($visitor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Mess A')
            ->assertSee('Rejected')
            ->assertSee('Room reserved for senior');
    }

    public function test_resident_no_mess_user_and_cross_mess_manager_cannot_manage_join_requests(): void
    {
        [, $messA] = $this->createMessWithManager('Mess A');
        $roomA = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 2]);
        [$residentA] = $this->addResident($messA, $roomA);

        [$managerB] = $this->createMessWithManager('Mess B');
        $noMessUser = User::factory()->create();
        $visitor = User::factory()->create();

        $reqA = JoinRequest::create([
            'user_id' => $visitor->id,
            'mess_id' => $messA->id,
            'status' => 'pending',
        ]);

        foreach ([$residentA, $noMessUser] as $actor) {
            $this->actingAs($actor)->get(route('join.index'))->assertForbidden();
            $this->actingAs($actor)->post(route('join.approve', $reqA), ['room_id' => $roomA->id])->assertForbidden();
            $this->actingAs($actor)->post(route('join.reject', $reqA), ['decision_reason' => 'No'])->assertForbidden();
        }

        $this->actingAs($managerB)
            ->post(route('join.approve', $reqA), ['room_id' => $roomA->id])
            ->assertNotFound();

        $this->actingAs($managerB)
            ->post(route('join.reject', $reqA), ['decision_reason' => 'Cross mess'])
            ->assertNotFound();

        $this->assertSame('pending', $reqA->fresh()->status);
    }

    public function test_f1_approval_sets_joined_at_used_by_f5_f7_and_f4_calculations(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0));

        try {
            $managerUser = User::factory()->create(['name' => 'Manager A']);
            $mess = Mess::create([
                'name' => 'Calc Mess',
                'address' => '1 Street',
                'area' => 'Banani',
                'created_by' => $managerUser->id,
                'status' => 'active',
            ]);
            $manager = Membership::create([
                'user_id' => $managerUser->id,
                'mess_id' => $mess->id,
                'role' => 'manager',
                'status' => 'active',
                'joined_at' => '2026-12-01',
            ]);
            $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
            $period = BillingPeriod::create([
                'mess_id' => $mess->id,
                'month' => 12,
                'year' => 2026,
                'status' => 'open',
            ]);

            Expense::create([
                'mess_id' => $mess->id,
                'billing_period_id' => $period->id,
                'membership_id' => $manager->id,
                'category' => 'BAZAR',
                'amount' => '330.00',
                'date' => '2026-12-05',
                'note' => 'Rice & oil',
                'status' => 'approved',
                'paid_out_of_pocket' => false,
            ]);

            $joinerUser = User::factory()->create(['name' => 'MidMonth Joiner']);
            $req = JoinRequest::create([
                'user_id' => $joinerUser->id,
                'mess_id' => $mess->id,
                'status' => 'pending',
            ]);

            $this->actingAs($managerUser)
                ->post(route('join.approve', $req), ['room_id' => $room->id])
                ->assertSessionHas('success');

            $joinerMembership = $joinerUser->fresh()->activeMembership;
            $this->assertNotNull($joinerMembership);
            $this->assertSame('2026-12-10', $joinerMembership->joined_at->toDateString());

            // F5: joiner sees the meal summary on their join date with both active members ON across all slots
            $this->actingAs($joinerUser)
                ->get(route('meals.index', ['date' => '2026-12-10']))
                ->assertOk()
                ->assertSeeInOrder([
                    'Mess Meal Summary (2026-12-10)',
                    'Breakfast',
                    '<td>2</td>',
                    '<td>0</td>',
                    '<td><strong>2</strong></td>',
                    'Lunch',
                    '<td>2</td>',
                    '<td>0</td>',
                    '<td><strong>2</strong></td>',
                    'Dinner',
                    '<td>2</td>',
                    '<td>0</td>',
                    '<td><strong>2</strong></td>',
                ], false);

            // F7: Manager (Dec 1-10 = 10 days x 3 = 30) + Joiner (Dec 10 = 1 day x 3 = 3) = 33 units
            $this->actingAs($managerUser)
                ->get(route('meal-rate.index', ['period_id' => $period->id]))
                ->assertOk()
                ->assertSee('Chargeable Meal Units: <strong>33</strong>', false)
                ->assertSee('10.00 BDT');

            // F4: Statement reflects exact meal charges based on joined_at (30.00 for joiner)
            $this->actingAs($joinerUser)
                ->get(route('statements.index', ['billing_period_id' => $period->id]))
                ->assertOk()
                ->assertSee('Total Meal Units (F5): <strong>33</strong>', false)
                ->assertSee('3 unit(s)')
                ->assertSee('-30.00 BDT');
        } finally {
            Carbon::setTestNow();
        }
    }
}
