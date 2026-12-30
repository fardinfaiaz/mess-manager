<?php

namespace Tests\Feature;

use App\Models\DutyRotation;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\MoveOutRequest;
use App\Models\Room;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F8 Room Leader Role Assignment and Room Roster Manager
class RoomTest extends TestCase
{
    use RefreshDatabase;

    private function createMessWithManager(string $name): array
    {
        $user = User::factory()->create();
        $mess = Mess::create([
            'name' => $name,
            'address' => '5 Road',
            'area' => 'Badda',
            'created_by' => $user->id,
            'status' => 'active',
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

    private function addMember(Mess $mess, ?Room $room = null, string $role = 'resident', string $status = 'active'): array
    {
        $user = User::factory()->create();
        $membership = Membership::create([
            'user_id' => $user->id,
            'mess_id' => $mess->id,
            'room_id' => $room?->id,
            'role' => $role,
            'status' => $status,
            'joined_at' => now()->toDateString(),
            'left_at' => $status === 'left' ? now()->toDateString() : null,
        ]);

        return [$user, $membership];
    }

    public function test_manager_can_create_view_and_edit_room_with_same_mess_unique_name(): void
    {
        [$managerA, $messA] = $this->createMessWithManager('Mess A');
        [$managerB, $messB] = $this->createMessWithManager('Mess B');

        $this->actingAs($managerA)
            ->post(route('rooms.store'), ['name' => '101', 'capacity' => 3])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success', 'Room 101 added.');

        // Duplicate name in same mess is rejected
        $this->actingAs($managerA)
            ->post(route('rooms.store'), ['name' => '101', 'capacity' => 2])
            ->assertSessionHasErrors(['name' => 'This mess already has a room with that name.']);

        // Same room name in another mess is allowed
        $this->actingAs($managerB)
            ->post(route('rooms.store'), ['name' => '101', 'capacity' => 2])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success');

        $roomA = Room::where('mess_id', $messA->id)->firstOrFail();

        $this->actingAs($managerA)->get(route('rooms.index'))->assertOk()->assertSee('101');
        $this->actingAs($managerA)->get(route('rooms.edit', $roomA))->assertOk()->assertSee('101');

        $this->actingAs($managerA)
            ->put(route('rooms.update', $roomA), ['name' => '101-A', 'capacity' => 4])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success', 'Room 101-A updated.');

        $this->assertDatabaseHas('rooms', [
            'id' => $roomA->id,
            'mess_id' => $messA->id,
            'name' => '101-A',
            'capacity' => 4,
        ]);
        $this->assertSame(1, Room::where('mess_id', $messB->id)->where('name', '101')->count());
    }

    public function test_room_creation_and_edit_enforce_capacity_and_occupancy_bounds(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');

        $this->actingAs($manager)
            ->post(route('rooms.store'), ['name' => 'BadLow', 'capacity' => 0])
            ->assertSessionHasErrors('capacity');

        $this->actingAs($manager)
            ->post(route('rooms.store'), ['name' => 'BadHigh', 'capacity' => 21])
            ->assertSessionHasErrors('capacity');

        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 3]);
        $this->addMember($mess, $room);
        $this->addMember($mess, $room);

        // Cannot shrink below current occupancy of 2
        $this->actingAs($manager)
            ->put(route('rooms.update', $room), ['name' => '101', 'capacity' => 1])
            ->assertSessionHasErrors('capacity');

        // Shrinking to exact occupancy succeeds
        $this->actingAs($manager)
            ->put(route('rooms.update', $room), ['name' => '101', 'capacity' => 2])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success');

        $this->assertSame(2, $room->fresh()->capacity);
        $this->assertSame(2, $room->fresh()->occupancy());
        $this->assertSame(0, $room->fresh()->vacantSeats());
    }

    public function test_manager_can_assign_unassigned_member_and_move_member_between_rooms(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');
        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 2]);
        [$residentUser, $resident] = $this->addMember($mess, null);

        $this->actingAs($manager)
            ->post(route('rooms.assign'), ['membership_id' => $resident->id, 'room_id' => $room1->id])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success', "{$residentUser->name} moved to room 101.");

        $this->assertSame($room1->id, $resident->fresh()->room_id);
        $this->assertSame(1, $room1->fresh()->occupancy());
        $this->assertSame(0, $room2->fresh()->occupancy());

        $this->actingAs($manager)
            ->post(route('rooms.assign'), ['membership_id' => $resident->id, 'room_id' => $room2->id])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success');

        $this->assertSame($room2->id, $resident->fresh()->room_id);
        $this->assertSame(0, $room1->fresh()->occupancy());
        $this->assertSame(1, $room2->fresh()->occupancy());
    }

    public function test_assign_rejects_same_room_full_room_inactive_member_and_cross_mess_ids(): void
    {
        [$managerA, $messA] = $this->createMessWithManager('Mess A');
        $room1 = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 1]);
        $room2 = Room::create(['mess_id' => $messA->id, 'name' => '102', 'capacity' => 1]);
        [, $res1] = $this->addMember($messA, $room1);
        [, $res2] = $this->addMember($messA, $room2);
        [, $inactive] = $this->addMember($messA, null, 'resident', 'left');

        [, $messB] = $this->createMessWithManager('Mess B');
        $roomB = Room::create(['mess_id' => $messB->id, 'name' => 'B1', 'capacity' => 2]);
        [, $resB] = $this->addMember($messB, $roomB);

        $this->actingAs($managerA)
            ->post(route('rooms.assign'), ['membership_id' => $res1->id, 'room_id' => $room1->id])
            ->assertSessionHas('error');

        $this->actingAs($managerA)
            ->post(route('rooms.assign'), ['membership_id' => $res1->id, 'room_id' => $room2->id])
            ->assertSessionHas('error', 'Room 102 is full.');

        $this->actingAs($managerA)
            ->post(route('rooms.assign'), ['membership_id' => $inactive->id, 'room_id' => $room1->id])
            ->assertSessionHasErrors('membership_id');

        $this->actingAs($managerA)
            ->post(route('rooms.assign'), ['membership_id' => $resB->id, 'room_id' => $room1->id])
            ->assertSessionHasErrors('membership_id');

        $this->actingAs($managerA)
            ->post(route('rooms.assign'), ['membership_id' => $res1->id, 'room_id' => $roomB->id])
            ->assertSessionHasErrors('room_id');

        $this->assertSame($room1->id, $res1->fresh()->room_id);
        $this->assertSame($room2->id, $res2->fresh()->room_id);
    }

    public function test_manager_can_set_replace_and_clear_single_room_leader(): void
    {
        [$manager, $mess] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 3]);
        [, $res1] = $this->addMember($mess, $room);
        [, $res2] = $this->addMember($mess, $room);

        $this->actingAs($manager)
            ->post(route('rooms.leader', $room), ['membership_id' => $res1->id])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success');

        $this->assertSame('room_leader', $res1->fresh()->role);
        $this->assertSame($res1->id, $room->fresh()->leader->id);

        // Replacing demotes previous leader automatically
        $this->actingAs($manager)
            ->post(route('rooms.leader', $room), ['membership_id' => $res2->id])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success');

        $this->assertSame('resident', $res1->fresh()->role);
        $this->assertSame('room_leader', $res2->fresh()->role);
        $this->assertSame($res2->id, $room->fresh()->leader->id);

        // Clearing removes leader
        $this->actingAs($manager)
            ->post(route('rooms.leader', $room), ['membership_id' => null])
            ->assertRedirect(route('rooms.index'))
            ->assertSessionHas('success', 'Room 101 has no leader now.');

        $this->assertSame('resident', $res2->fresh()->role);
        $this->assertNull($room->fresh()->leader);
    }

    public function test_manager_cannot_be_room_leader_and_leader_must_live_in_room(): void
    {
        [$managerUser, $mess, $managerMembership] = $this->createMessWithManager('Mess A');
        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 2]);
        $managerMembership->update(['room_id' => $room1->id]);

        [, $residentInRoom2] = $this->addMember($mess, $room2);
        [, $inactiveInRoom1] = $this->addMember($mess, $room1, 'resident', 'left');

        $this->actingAs($managerUser)
            ->post(route('rooms.leader', $room1), ['membership_id' => $managerMembership->id])
            ->assertSessionHas('error', 'The manager cannot also be a room leader.');

        $this->actingAs($managerUser)
            ->post(route('rooms.leader', $room1), ['membership_id' => $residentInRoom2->id])
            ->assertSessionHasErrors('membership_id');

        $this->actingAs($managerUser)
            ->post(route('rooms.leader', $room1), ['membership_id' => $inactiveInRoom1->id])
            ->assertSessionHasErrors('membership_id');

        $this->assertSame('manager', $managerMembership->fresh()->role);
        $this->assertNull($room1->fresh()->leader);
    }

    public function test_moving_room_leader_demotes_to_resident_and_revokes_f9_and_f11_scoped_access(): void
    {
        [$managerUser, $mess] = $this->createMessWithManager('Mess A');
        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 2]);
        [$leaderUser, $leader] = $this->addMember($mess, $room1, 'room_leader');
        [, $room1Resident] = $this->addMember($mess, $room1, 'resident');

        $taskType = TaskType::create(['mess_id' => $mess->id, 'name' => 'Sweep Floor', 'is_active' => true]);

        // Before move, room leader can assign F9 task in own room
        $this->actingAs($leaderUser)
            ->post(route('tasks.store'), [
                'task_type_id' => $taskType->id,
                'membership_id' => $room1Resident->id,
                'due_date' => now()->toDateString(),
            ])
            ->assertSessionHas('success');

        // Moving room leader to Room 102 demotes them to resident
        $this->actingAs($managerUser)
            ->post(route('rooms.assign'), ['membership_id' => $leader->id, 'room_id' => $room2->id])
            ->assertSessionHas('success');

        $leader->refresh();
        $this->assertSame('resident', $leader->role);
        $this->assertSame($room2->id, $leader->room_id);
        $this->assertNull($room1->fresh()->leader);

        // Former leader can no longer access F9 or F11 manager-or-room-leader endpoints
        $this->actingAs($leaderUser)
            ->post(route('tasks.store'), [
                'task_type_id' => $taskType->id,
                'membership_id' => $room1Resident->id,
                'due_date' => now()->toDateString(),
            ])
            ->assertForbidden();

        $this->actingAs($leaderUser)
            ->post(route('duty-rotations.store'), [
                'task_type_id' => $taskType->id,
                'room_id' => $room2->id,
                'frequency' => DutyRotation::FREQUENCY_WEEKLY,
                'start_date' => now()->toDateString(),
                'participant_ids' => [$leader->id],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('task_assignments', 1);
        $this->assertDatabaseCount('duty_rotations', 0);
    }

    public function test_moving_resident_out_of_room_removes_them_from_old_room_leader_f9_scope(): void
    {
        [$managerUser, $mess] = $this->createMessWithManager('Mess A');
        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 2]);
        [$leaderUser] = $this->addMember($mess, $room1, 'room_leader');
        [, $resident] = $this->addMember($mess, $room1, 'resident');

        $taskType = TaskType::create(['mess_id' => $mess->id, 'name' => 'Clean Sink', 'is_active' => true]);

        // Move resident to Room 102
        $this->actingAs($managerUser)
            ->post(route('rooms.assign'), ['membership_id' => $resident->id, 'room_id' => $room2->id])
            ->assertSessionHas('success');

        // Room 101 leader can no longer assign a task to resident now in Room 102
        $this->actingAs($leaderUser)
            ->post(route('tasks.store'), [
                'task_type_id' => $taskType->id,
                'membership_id' => $resident->id,
                'due_date' => now()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('task_assignments', 0);
    }

    public function test_resident_room_leader_and_cross_mess_manager_cannot_manage_rooms(): void
    {
        [, $messA] = $this->createMessWithManager('Mess A');
        $roomA = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 2]);
        [$residentA, $resMembership] = $this->addMember($messA, $roomA, 'resident');
        [$leaderA] = $this->addMember($messA, $roomA, 'room_leader');
        [$managerB] = $this->createMessWithManager('Mess B');

        foreach ([$residentA, $leaderA] as $actor) {
            $this->actingAs($actor)->get(route('rooms.index'))->assertForbidden();
            $this->actingAs($actor)->post(route('rooms.store'), ['name' => '999', 'capacity' => 2])->assertForbidden();
            $this->actingAs($actor)->get(route('rooms.edit', $roomA))->assertForbidden();
            $this->actingAs($actor)->put(route('rooms.update', $roomA), ['name' => 'X', 'capacity' => 2])->assertForbidden();
            $this->actingAs($actor)->post(route('rooms.assign'), ['membership_id' => $resMembership->id, 'room_id' => $roomA->id])->assertForbidden();
            $this->actingAs($actor)->post(route('rooms.leader', $roomA), ['membership_id' => $resMembership->id])->assertForbidden();
        }

        $this->actingAs($managerB)->get(route('rooms.edit', $roomA))->assertNotFound();
        $this->actingAs($managerB)->put(route('rooms.update', $roomA), ['name' => 'Hijack', 'capacity' => 2])->assertNotFound();
        $this->actingAs($managerB)->post(route('rooms.leader', $roomA), ['membership_id' => $resMembership->id])->assertNotFound();
    }

    public function test_f18_move_out_of_room_leader_frees_seat_clears_active_leader_and_blocks_leader_routes(): void
    {
        [$managerUser, $mess] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        [$leaderUser, $leader] = $this->addMember($mess, $room, 'room_leader');
        [, $remainingResident] = $this->addMember($mess, $room, 'resident');
        $taskType = TaskType::create(['mess_id' => $mess->id, 'name' => 'Trash', 'is_active' => true]);

        $this->assertSame(2, $room->fresh()->occupancy());
        $this->assertSame(0, $room->fresh()->vacantSeats());

        $moveOut = MoveOutRequest::create([
            'mess_id' => $mess->id,
            'membership_id' => $leader->id,
            'planned_date' => today()->toDateString(),
            'status' => 'requested',
        ]);

        $this->actingAs($managerUser)
            ->post(route('move-outs.settle', $moveOut), [
                'deposit' => 0,
                'reimbursement' => 0,
                'dues' => 0,
            ])
            ->assertSessionHas('success');

        $this->actingAs($managerUser)
            ->post(route('move-outs.complete', $moveOut))
            ->assertSessionHas('success');

        $leader->refresh();
        $this->assertSame('left', $leader->status);
        $this->assertSame(today()->toDateString(), $leader->left_at->toDateString());
        $this->assertSame(1, $room->fresh()->occupancy());
        $this->assertSame(1, $room->fresh()->vacantSeats());
        $this->assertNull($room->fresh()->leader);

        // Former room leader has no active membership, so managing remaining active residents is denied
        $this->actingAs($leaderUser)
            ->post(route('tasks.store'), [
                'task_type_id' => $taskType->id,
                'membership_id' => $remainingResident->id,
                'due_date' => now()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('task_assignments', 0);
    }

    public function test_manager_can_transfer_management_to_active_resident_and_loses_manager_access(): void
    {
        [$oldManagerUser, $mess, $oldManager] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        [$residentUser, $resident] = $this->addMember($mess, $room, 'resident');

        $this->actingAs($oldManagerUser)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $resident->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', "Management transferred to {$residentUser->name}. You are now a resident of this mess.");

        $this->assertSame('resident', $oldManager->fresh()->role);
        $this->assertSame('active', $oldManager->fresh()->status);
        $this->assertSame('manager', $resident->fresh()->role);
        $this->assertSame('active', $resident->fresh()->status);

        // Previous manager can no longer manage rooms; new manager can (fresh() mimics a new HTTP request)
        $this->actingAs($oldManagerUser->fresh())->get(route('rooms.index'))->assertForbidden();
        $this->actingAs($residentUser->fresh())->get(route('rooms.index'))->assertOk();
    }

    public function test_transferring_management_to_room_leader_vacates_old_room_leader(): void
    {
        [$oldManagerUser, $mess, $oldManager] = $this->createMessWithManager('Mess A');
        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 2]);
        [$leaderUser, $leader] = $this->addMember($mess, $room, 'room_leader');

        $this->actingAs($oldManagerUser)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $leader->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame('resident', $oldManager->fresh()->role);
        $this->assertSame('manager', $leader->fresh()->role);
        $this->assertNull($room->fresh()->leader);
        $this->actingAs($leaderUser)->get(route('rooms.index'))->assertOk();
    }

    public function test_manager_transfer_rejects_self_inactive_cross_mess_and_unauthorized_actors(): void
    {
        [$managerAUser, $messA, $managerA] = $this->createMessWithManager('Mess A');
        $roomA = Room::create(['mess_id' => $messA->id, 'name' => '101', 'capacity' => 2]);
        [$residentA, $resA] = $this->addMember($messA, $roomA, 'resident');
        [, $leftA] = $this->addMember($messA, null, 'resident', 'left');

        [, $messB] = $this->createMessWithManager('Mess B');
        [, $memberB] = $this->addMember($messB, null, 'resident');

        // Self-transfer blocked
        $this->actingAs($managerAUser)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $managerA->id])
            ->assertSessionHas('error', 'You are already the manager of this mess.');

        // Inactive member blocked
        $this->actingAs($managerAUser)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $leftA->id])
            ->assertSessionHas('error', 'Only an active member can be assigned as manager.');

        // Cross-mess member returns 404
        $this->actingAs($managerAUser)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $memberB->id])
            ->assertNotFound();

        // Resident cannot transfer management
        $this->actingAs($residentA)
            ->post(route('rooms.transfer-manager'), ['membership_id' => $resA->id])
            ->assertForbidden();

        // Original manager remains unchanged
        $this->assertSame('manager', $managerA->fresh()->role);
        $this->assertSame('resident', $resA->fresh()->role);
    }
}
