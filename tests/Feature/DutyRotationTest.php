<?php

namespace Tests\Feature;

use App\Models\DutyRotation;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\MoveOutRequest;
use App\Models\Room;
use App\Models\TaskAssignment;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DutyRotationTest extends TestCase
{
    use RefreshDatabase;

    private function createMessFixture(string $suffix = 'A'): array
    {
        $managerUser = User::factory()->create(['name' => "Manager {$suffix}"]);
        $mess = Mess::create([
            'name'       => "Mess {$suffix}",
            'address'    => "10 Road {$suffix}",
            'area'       => "Area {$suffix}",
            'created_by' => $managerUser->id,
            'status'     => 'active',
        ]);

        $manager = Membership::create([
            'user_id'   => $managerUser->id,
            'mess_id'   => $mess->id,
            'room_id'   => null,
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 5]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 5]);

        $leader1 = $this->createMember($mess, $room1, "Leader {$suffix}1", 'room_leader');
        $res1 = $this->createMember($mess, $room1, "Alice {$suffix}", 'resident');
        $res2 = $this->createMember($mess, $room1, "Bob {$suffix}", 'resident');
        $res3 = $this->createMember($mess, $room2, "Carol {$suffix}", 'resident');

        $taskType = TaskType::create([
            'mess_id'   => $mess->id,
            'name'      => "Kitchen Cleaning {$suffix}",
            'is_active' => true,
        ]);

        return compact('mess', 'manager', 'room1', 'room2', 'leader1', 'res1', 'res2', 'res3', 'taskType');
    }

    private function createMember(
        Mess $mess,
        ?Room $room,
        string $name,
        string $role = 'resident',
        string $status = 'active'
    ): Membership {
        $user = User::factory()->create(['name' => $name]);

        return Membership::create([
            'user_id'   => $user->id,
            'mess_id'   => $mess->id,
            'room_id'   => $room?->id,
            'role'      => $role,
            'status'    => $status,
            'joined_at' => now()->toDateString(),
            'left_at'   => $status === 'left' ? now()->toDateString() : null,
        ]);
    }

    public function test_manager_creates_rotation_including_single_participant_and_viewing_projects_without_creating_tasks(): void
    {
        $fx = $this->createMessFixture('A');

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fx['taskType']->id,
                'room_id'         => '',
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fx['res1']->id],
                'notes'           => 'Single-resident test rotation',
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $rotation = DutyRotation::with('participants')->firstOrFail();
        $this->assertSame(1, $rotation->participants->count());
        $this->assertSame(0, $rotation->current_index);
        $this->assertSame(0, $rotation->cycles_generated);
        $this->assertSame(today()->toDateString(), $rotation->next_due_date->toDateString());
        $this->assertTrue($rotation->isActive());

        $response = $this->actingAs($fx['res1']->user)->get(route('duty-rotations.index'));
        $response->assertOk()
            ->assertSee('Kitchen Cleaning A')
            ->assertSee('Projected upcoming duties')
            ->assertSee('not yet assigned')
            ->assertSee('No tasks have been generated from this rotation yet.');

        $this->assertSame(0, TaskAssignment::count());
    }

    public function test_generate_next_assigns_round_robin_and_wraps_around(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 29));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id'                  => $fx['mess']->id,
            'room_id'                  => null,
            'task_type_id'             => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id,
            'frequency'                => DutyRotation::FREQUENCY_WEEKLY,
            'start_date'               => '2026-12-29',
            'notes'                    => 'Take out trash',
        ], [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id]);

        $expectedOrder = [
            [$fx['res1']->id, '2026-12-29', 1, '2027-01-05'],
            [$fx['res2']->id, '2027-01-05', 2, '2027-01-12'],
            [$fx['res3']->id, '2027-01-12', 0, '2027-01-19'],
            [$fx['res1']->id, '2027-01-19', 1, '2027-01-26'],
        ];

        foreach ($expectedOrder as $step => [$expectedMemberId, $expectedDate, $expectedIndex, $expectedNextDate]) {
            $this->actingAs($fx['manager']->user)
                ->post(route('duty-rotations.generate', $rotation), [
                    'expected_cycle_date' => $expectedDate,
                ])
                ->assertRedirect(route('duty-rotations.index'))
                ->assertSessionHas('success');

            $rotation->refresh();
            $task = TaskAssignment::latest('id')->firstOrFail();

            $this->assertSame($rotation->id, $task->duty_rotation_id);
            $this->assertSame($expectedMemberId, $task->membership_id);
            $this->assertSame($fx['manager']->id, $task->assigned_by_membership_id);
            $this->assertSame($expectedDate, $task->due_date->toDateString());
            $this->assertSame($expectedDate, $task->rotation_cycle_date->toDateString());
            $this->assertSame(TaskAssignment::STATUS_PENDING, $task->status);
            $this->assertSame($step + 1, $rotation->cycles_generated);
            $this->assertSame($expectedIndex, $rotation->current_index);
            $this->assertSame($expectedNextDate, $rotation->next_due_date->toDateString());
        }

        $this->assertSame(4, TaskAssignment::count());
    }

    public function test_frequency_calculations_including_zero_drift_monthly_dates(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2027, 1, 31));
        $fx = $this->createMessFixture('A');

        $daily = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'daily', 'start_date' => '2027-01-31',
        ], [$fx['res1']->id]);
        $this->assertSame(['2027-01-31', '2027-02-01', '2027-02-02'], [
            $daily->cycleDateForStep(0)->toDateString(),
            $daily->cycleDateForStep(1)->toDateString(),
            $daily->cycleDateForStep(2)->toDateString(),
        ]);

        $biweekly = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'biweekly', 'start_date' => '2027-01-31',
        ], [$fx['res1']->id]);
        $this->assertSame(['2027-01-31', '2027-02-14', '2027-02-28'], [
            $biweekly->cycleDateForStep(0)->toDateString(),
            $biweekly->cycleDateForStep(1)->toDateString(),
            $biweekly->cycleDateForStep(2)->toDateString(),
        ]);

        $monthly = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'monthly', 'start_date' => '2027-01-31',
        ], [$fx['res1']->id, $fx['res2']->id]);

        $expectedDates = ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'];
        $projected = array_map(fn ($entry) => $entry['cycle_date']->toDateString(), $monthly->upcomingSchedule(5));
        $this->assertSame($expectedDates, $projected);

        foreach (['2027-01-31', '2027-02-28', '2027-03-31'] as $date) {
            $task = $monthly->generateNext($fx['manager'], $date);
            $this->assertNotNull($task);
            $this->assertSame($date, $task->due_date->toDateString());
        }

        $this->assertSame('2027-04-30', $monthly->fresh()->next_due_date->toDateString());
    }

    public function test_double_click_or_stale_expected_cycle_date_does_not_generate_second_cycle(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 29));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => '2026-12-29',
        ], [$fx['res1']->id, $fx['res2']->id]);

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => '2026-12-29'])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        // Simulated double-click / stale tab re-submitting the same expected_cycle_date.
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => '2026-12-29'])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('error');

        $this->assertSame(1, TaskAssignment::count());
        $this->assertSame(1, $rotation->fresh()->cycles_generated);
        $this->assertSame('2027-01-05', $rotation->fresh()->next_due_date->toDateString());
    }

    public function test_database_unique_constraint_prevents_duplicate_cycle_and_allows_null_manual_tasks(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id]);

        // Two manual F9 tasks with NULL rotation fields must succeed.
        TaskAssignment::create([
            'mess_id' => $fx['mess']->id, 'task_type_id' => $fx['taskType']->id, 'membership_id' => $fx['res1']->id,
            'assigned_by_membership_id' => $fx['manager']->id, 'due_date' => today()->toDateString(),
        ]);
        TaskAssignment::create([
            'mess_id' => $fx['mess']->id, 'task_type_id' => $fx['taskType']->id, 'membership_id' => $fx['res1']->id,
            'assigned_by_membership_id' => $fx['manager']->id, 'due_date' => today()->toDateString(),
        ]);

        TaskAssignment::createFromRotation($rotation, $fx['res1'], $fx['manager'], today());

        $this->expectException(QueryException::class);
        TaskAssignment::createFromRotation($rotation, $fx['res1'], $fx['manager'], today());
    }

    public function test_editing_participant_order_preserves_next_member_and_removing_next_advances_cleanly(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 29));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => '2026-12-29',
        ], [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id]);

        // Cycle 0 goes to res1 -> next up is res2 (position 1).
        $firstTask = $rotation->generateNext($fx['manager'], '2026-12-29');
        $this->assertSame($fx['res1']->id, $firstTask->membership_id);
        $this->assertSame($fx['res2']->id, $rotation->nextEligible()->id);

        // Reorder to [res3, res1, res2] -> anchor res2 MUST remain next up (at new index 2).
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fx['res3']->id, $fx['res1']->id, $fx['res2']->id],
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $rotation->refresh();
        $this->assertSame(2, $rotation->current_index);
        $this->assertSame($fx['res2']->id, $rotation->nextEligible()->id);

        // Remove res2 (the anchored next member) leaving [res3, res1] -> wraps cleanly to index 0 (res3).
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fx['res3']->id, $fx['res1']->id],
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $rotation->refresh();
        $this->assertSame(0, $rotation->current_index);
        $this->assertSame($fx['res3']->id, $rotation->nextEligible()->id);

        // Previously generated assignment must be untouched.
        $this->assertSame($fx['res1']->id, $firstTask->fresh()->membership_id);
    }

    public function test_positions_input_sets_explicit_participant_order(): void
    {
        $fx = $this->createMessFixture('A');

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id],
                'positions'       => [
                    $fx['res1']->id => 3,
                    $fx['res2']->id => 1,
                    $fx['res3']->id => 2,
                ],
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $rotation = DutyRotation::with('participants')->firstOrFail();
        $this->assertSame(
            [$fx['res2']->id, $fx['res3']->id, $fx['res1']->id],
            $rotation->participants->pluck('membership_id')->all()
        );
    }

    public function test_inactive_left_and_moved_room_participants_are_automatically_skipped(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id'                  => $fx['mess']->id,
            'room_id'                  => $fx['room1']->id,
            'task_type_id'             => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id,
            'frequency'                => 'weekly',
            'start_date'               => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id, $fx['leader1']->id]);

        // res1 leaves mess, res2 moves to room2 -> only leader1 remains eligible in room1.
        $fx['res1']->update(['status' => 'left', 'left_at' => today()->toDateString()]);
        $fx['res2']->update(['room_id' => $fx['room2']->id]);

        $this->assertSame($fx['leader1']->id, $rotation->nextEligible()->id);

        $task = $rotation->generateNext($fx['manager'], today()->toDateString());
        $this->assertNotNull($task);
        $this->assertSame($fx['leader1']->id, $task->membership_id);
    }

    public function test_no_eligible_participants_or_inactive_task_type_refuses_gracefully(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id'                  => $fx['mess']->id,
            'room_id'                  => $fx['room1']->id,
            'task_type_id'             => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id,
            'frequency'                => 'weekly',
            'start_date'               => today()->toDateString(),
        ], [$fx['res1']->id]);

        // Case 1: All participants leave.
        $fx['res1']->update(['status' => 'left', 'left_at' => today()->toDateString()]);
        $this->assertNull($rotation->nextEligible());
        $this->assertSame([], $rotation->upcomingSchedule(5));

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => today()->toDateString()])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('error');

        $rotation->refresh();
        $this->assertSame(0, $rotation->cycles_generated);
        $this->assertSame(0, $rotation->current_index);
        $this->assertSame(0, TaskAssignment::count());

        // Case 2: Participant returns, task type is deactivated.
        $fx['res1']->update(['status' => 'active', 'left_at' => null]);
        $fx['taskType']->update(['is_active' => false]);

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => today()->toDateString()])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('error');

        $this->assertSame(0, $rotation->fresh()->cycles_generated);
        $this->assertSame(0, TaskAssignment::count());
    }

    public function test_pause_and_resume_blocks_generation_and_preserves_state(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id]);

        $first = $rotation->generateNext($fx['manager'], today()->toDateString());
        $nextDate = $rotation->next_due_date->toDateString();

        // Pause
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.toggle', $rotation))
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $this->assertFalse($rotation->fresh()->isActive());

        // Generating while paused is refused.
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => $nextDate])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('error');

        $this->assertSame(1, TaskAssignment::count());
        $this->assertSame(TaskAssignment::STATUS_PENDING, $first->fresh()->status);

        // Resume and generate continues at res2.
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.toggle', $rotation))
            ->assertSessionHas('success');

        $this->assertTrue($rotation->fresh()->isActive());
        $second = $rotation->generateNext($fx['manager'], $nextDate);
        $this->assertNotNull($second);
        $this->assertSame($fx['res2']->id, $second->membership_id);
    }

    public function test_past_start_date_rules_and_overdue_cycle_display(): void
    {
        $fx = $this->createMessFixture('A');

        // Past start_date rejected on creation.
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->subDay()->toDateString(),
                'participant_ids' => [$fx['res1']->id],
            ])
            ->assertSessionHasErrors('start_date');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id]);

        // Advance clock so next_due_date is naturally overdue.
        $this->travel(3)->days();

        $this->actingAs($fx['manager']->user)
            ->get(route('duty-rotations.index'))
            ->assertOk()
            ->assertSee('Overdue cycle');

        // Overdue rotation can still generate.
        $overdueDate = $rotation->next_due_date->toDateString();
        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => $overdueDate])
            ->assertSessionHas('success');

        // After generation, editing start_date is rejected.
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->addDays(5)->toDateString(),
                'participant_ids' => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHasErrors('start_date');
    }

    public function test_sensitive_fields_are_protected_from_mass_assignment(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = new DutyRotation([
            'mess_id'                  => $fx['mess']->id,
            'task_type_id'             => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id,
            'frequency'                => 'weekly',
            'start_date'               => today()->toDateString(),
            'current_index'            => 99,
            'cycles_generated'         => 50,
            'next_due_date'            => '2099-01-01',
            'is_active'                => false,
        ]);

        $this->assertSame(0, $rotation->current_index);
        $this->assertSame(0, $rotation->cycles_generated);
        $this->assertNull($rotation->next_due_date);
        $this->assertTrue($rotation->is_active);

        $assignment = new TaskAssignment([
            'mess_id'                   => $fx['mess']->id,
            'task_type_id'              => $fx['taskType']->id,
            'membership_id'             => $fx['res1']->id,
            'assigned_by_membership_id' => $fx['manager']->id,
            'due_date'                  => today()->toDateString(),
            'duty_rotation_id'          => 123,
            'rotation_cycle_date'       => '2099-01-01',
        ]);

        $this->assertNull($assignment->duty_rotation_id);
        $this->assertNull($assignment->rotation_cycle_date);
    }

    public function test_room_leader_and_resident_rbac_and_cross_mess_isolation(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        // Room leader cannot create mess-wide rotation.
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fxA['taskType']->id,
                'room_id'         => '',
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fxA['res1']->id],
            ])
            ->assertForbidden();

        // Room leader cannot create rotation for room2.
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fxA['taskType']->id,
                'room_id'         => $fxA['room2']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fxA['res3']->id],
            ])
            ->assertForbidden();

        // Room leader cannot include outside resident in own room rotation.
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fxA['taskType']->id,
                'room_id'         => $fxA['room1']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fxA['res1']->id, $fxA['res3']->id],
            ])
            ->assertSessionHasErrors('participant_ids');

        // Room leader CAN create own-room rotation.
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fxA['taskType']->id,
                'room_id'         => $fxA['room1']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fxA['res1']->id, $fxA['res2']->id],
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $room1Rotation = DutyRotation::firstOrFail();

        // Manager-created room2 rotation is hidden from room1 resident.
        $room2Rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fxA['mess']->id, 'room_id' => $fxA['room2']->id, 'task_type_id' => $fxA['taskType']->id,
            'created_by_membership_id' => $fxA['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fxA['res3']->id]);

        $this->actingAs($fxA['res1']->user)
            ->get(route('duty-rotations.index'))
            ->assertOk()
            ->assertSee('Room 101')
            ->assertDontSee('Room 102');

        // Resident cannot create, edit, toggle, or generate.
        $this->actingAs($fxA['res1']->user)
            ->post(route('duty-rotations.store'), [])
            ->assertForbidden();
        $this->actingAs($fxA['res1']->user)
            ->put(route('duty-rotations.update', $room1Rotation), [])
            ->assertForbidden();
        $this->actingAs($fxA['res1']->user)
            ->post(route('duty-rotations.toggle', $room1Rotation))
            ->assertForbidden();
        $this->actingAs($fxA['res1']->user)
            ->post(route('duty-rotations.generate', $room1Rotation), ['expected_cycle_date' => today()->toDateString()])
            ->assertForbidden();

        // Room leader of room1 cannot toggle/generate room2 rotation.
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.toggle', $room2Rotation))
            ->assertForbidden();
        $this->actingAs($fxA['leader1']->user)
            ->post(route('duty-rotations.generate', $room2Rotation), ['expected_cycle_date' => today()->toDateString()])
            ->assertForbidden();

        // Cross-mess access returns 404.
        $this->actingAs($fxB['manager']->user)
            ->post(route('duty-rotations.toggle', $room1Rotation))
            ->assertNotFound();
        $this->actingAs($fxB['manager']->user)
            ->post(route('duty-rotations.generate', $room1Rotation), ['expected_cycle_date' => today()->toDateString()])
            ->assertNotFound();
        $this->actingAs($fxB['manager']->user)
            ->put(route('duty-rotations.update', $room1Rotation), [
                'task_type_id'    => $fxB['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fxB['res1']->id],
            ])
            ->assertNotFound();

        // Unassigned room leader cannot create rotation.
        $unassignedLeader = $this->createMember($fxA['mess'], null, 'Unassigned Leader', 'room_leader');
        $this->actingAs($unassignedLeader->user)
            ->post(route('duty-rotations.store'), [
                'task_type_id'    => $fxA['taskType']->id,
                'frequency'       => 'weekly',
                'start_date'      => today()->toDateString(),
                'participant_ids' => [$fxA['res1']->id],
            ])
            ->assertForbidden();
    }

    public function test_rotation_generated_task_can_be_exchanged_in_f10(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 29));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => '2026-12-29',
        ], [$fx['res1']->id, $fx['res2']->id]);

        $task1 = $rotation->generateNext($fx['manager'], '2026-12-29');
        $task2 = $rotation->generateNext($fx['manager'], '2027-01-05');

        $this->actingAs($fx['res1']->user)
            ->post(route('duty-trades.store'), [
                'offered_task_assignment_id'   => $task1->id,
                'requested_task_assignment_id' => $task2->id,
                'reason'                       => 'Out of town',
            ])
            ->assertRedirect(route('duty-trades.index'))
            ->assertSessionHas('success');

        $trade = \App\Models\DutyTradeRequest::firstOrFail();

        $this->actingAs($fx['res2']->user)
            ->post(route('duty-trades.accept', $trade))
            ->assertSessionHas('success');

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-trades.approve', $trade))
            ->assertSessionHas('success');

        $this->assertSame($fx['res2']->id, $task1->fresh()->membership_id);
        $this->assertSame($fx['res1']->id, $task2->fresh()->membership_id);
        $this->assertSame($rotation->id, $task1->fresh()->duty_rotation_id);
        $this->assertSame($rotation->id, $task2->fresh()->duty_rotation_id);
    }

    public function test_projected_rotations_do_not_block_f18_move_out_but_generated_pending_task_does(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id]);

        // View upcoming schedule (projects 6 future turns).
        $this->actingAs($fx['res1']->user)->get(route('duty-rotations.index'))->assertOk();

        $moveOut = MoveOutRequest::create([
            'mess_id'       => $fx['mess']->id,
            'membership_id' => $fx['res1']->id,
            'planned_date'  => today()->toDateString(),
        ]);

        // Projected duties MUST NOT block move-out clearance.
        $this->assertSame([0, 0, 0], array_column($moveOut->generateChecklist(), 'left'));
        $this->assertTrue($moveOut->isClear());

        // Generating the actual current cycle task MUST appear in F18 checklist until done.
        $task = $rotation->generateNext($fx['manager'], today()->toDateString());
        $this->assertSame([0, 1, 0], array_column($moveOut->generateChecklist(), 'left'));
        $this->assertFalse($moveOut->isClear());

        $task->markDone();
        $this->assertSame([0, 0, 0], array_column($moveOut->generateChecklist(), 'left'));
        $this->assertTrue($moveOut->isClear());
    }

    public function test_frequency_is_immutable_after_generation_but_editable_before(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 1));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'biweekly', 'start_date' => '2026-12-01',
        ], [$fx['res1']->id, $fx['res2']->id]);

        // Editable BEFORE any duty is generated.
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertRedirect(route('duty-rotations.index'))
            ->assertSessionHas('success');

        $this->assertSame('weekly', $rotation->fresh()->frequency);

        // Switch back to biweekly before generation, then generate 2 cycles (Dec 1 & Dec 15).
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'biweekly',
                'participant_ids' => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHas('success');

        $rotation->refresh();
        $this->assertNotNull($rotation->generateNext($fx['manager'], '2026-12-01'));
        $this->assertNotNull($rotation->generateNext($fx['manager'], '2026-12-15'));
        $this->assertSame('2026-12-29', $rotation->fresh()->next_due_date->toDateString());

        // Attempting biweekly -> weekly (which used to collide with Dec 15!) must fail cleanly.
        $this->actingAs($fx['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fx['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHasErrors('frequency');

        $this->assertSame('biweekly', $rotation->fresh()->frequency);
        $this->assertSame('2026-12-29', $rotation->fresh()->next_due_date->toDateString());

        // Existing rotation continues generating normally.
        $third = $rotation->generateNext($fx['manager'], '2026-12-29');
        $this->assertNotNull($third);
        $this->assertSame('2026-12-29', $third->due_date->toDateString());
    }

    public function test_simultaneous_reorder_and_removal_of_anchored_member_preserves_next_turn_order(): void
    {
        $fx = $this->createMessFixture('A');
        $res4 = $this->createMember($fx['mess'], $fx['room2'], 'Dave A', 'resident');

        // Case 1: [res1, res2, res3], anchor = res2 (pos 1) -> remove res2 AND reorder to [res3, res1].
        // Old circular order after res2 is res3, so res3 must remain next (at new index 0).
        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id]);

        $rotation->generateNext($fx['manager'], today()->toDateString());
        $this->assertSame($fx['res2']->id, $rotation->nextEligible()->id);

        $rotation->syncParticipants([$fx['res3']->id, $fx['res1']->id]);
        $this->assertSame(0, $rotation->current_index);
        $this->assertSame($fx['res3']->id, $rotation->nextEligible()->id);

        // Case 2: [res1, res2, res3], anchor = res3 (pos 2) -> remove res3 AND reorder to [res2, res1].
        // Old circular order after res3 wraps to res1, so res1 must remain next (at new index 1).
        $rotation2 = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id]);

        $d0 = $rotation2->next_due_date->toDateString();
        $rotation2->generateNext($fx['manager'], $d0);
        $rotation2->generateNext($fx['manager'], $rotation2->next_due_date->toDateString());
        $this->assertSame($fx['res3']->id, $rotation2->nextEligible()->id);

        $rotation2->syncParticipants([$fx['res2']->id, $fx['res1']->id]);
        $this->assertSame(1, $rotation2->current_index);
        $this->assertSame($fx['res1']->id, $rotation2->nextEligible()->id);

        // Case 3: Replace all old participants -> cleanly resets to index 0 (res4).
        $rotation2->syncParticipants([$res4->id]);
        $this->assertSame(0, $rotation2->current_index);
        $this->assertSame($res4->id, $rotation2->nextEligible()->id);
    }

    public function test_invalid_task_types_rooms_participants_and_frequency_are_rejected(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $inactiveType = TaskType::create([
            'mess_id'   => $fxA['mess']->id,
            'name'      => 'Inactive Duty',
            'is_active' => false,
        ]);
        $leftMember = $this->createMember($fxA['mess'], $fxA['room1'], 'Left User', 'resident', 'left');

        $base = [
            'task_type_id'    => $fxA['taskType']->id,
            'frequency'       => 'weekly',
            'start_date'      => today()->toDateString(),
            'participant_ids' => [$fxA['res1']->id],
        ];

        // Inactive task type
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['task_type_id' => $inactiveType->id] + $base)
            ->assertSessionHasErrors('task_type_id');

        // Cross-mess task type
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['task_type_id' => $fxB['taskType']->id] + $base)
            ->assertSessionHasErrors('task_type_id');

        // Cross-mess room ID
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['room_id' => $fxB['room1']->id] + $base)
            ->assertSessionHasErrors('room_id');

        // Invalid frequency
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['frequency' => 'yearly'] + $base)
            ->assertSessionHasErrors('frequency');

        // Empty participants
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['participant_ids' => []] + $base)
            ->assertSessionHasErrors('participant_ids');

        // Duplicate participants
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['participant_ids' => [$fxA['res1']->id, $fxA['res1']->id]] + $base)
            ->assertSessionHasErrors('participant_ids.1');

        // Manager in participants
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['participant_ids' => [$fxA['manager']->id]] + $base)
            ->assertSessionHasErrors('participant_ids');

        // Left / inactive resident in participants
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['participant_ids' => [$leftMember->id]] + $base)
            ->assertSessionHasErrors('participant_ids');

        // Cross-mess resident in participants
        $this->actingAs($fxA['manager']->user)
            ->post(route('duty-rotations.store'), ['participant_ids' => [$fxB['res1']->id]] + $base)
            ->assertSessionHasErrors('participant_ids');

        // On update: switching to a different inactive task type or ineligible participant returns validation error (not 500).
        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fxA['mess']->id, 'room_id' => null, 'task_type_id' => $fxA['taskType']->id,
            'created_by_membership_id' => $fxA['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fxA['res1']->id]);

        $this->actingAs($fxA['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $inactiveType->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$fxA['res1']->id],
            ])
            ->assertSessionHasErrors('task_type_id');

        $this->actingAs($fxA['manager']->user)
            ->put(route('duty-rotations.update', $rotation), [
                'task_type_id'    => $fxA['taskType']->id,
                'frequency'       => 'weekly',
                'participant_ids' => [$leftMember->id],
            ])
            ->assertSessionHasErrors('participant_ids');
    }

    public function test_missing_or_malformed_expected_cycle_date_is_rejected(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id]);

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), [])
            ->assertSessionHasErrors('expected_cycle_date');

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => 'not-a-date'])
            ->assertSessionHasErrors('expected_cycle_date');

        $this->actingAs($fx['manager']->user)
            ->post(route('duty-rotations.generate', $rotation), ['expected_cycle_date' => '29-12-2026'])
            ->assertSessionHasErrors('expected_cycle_date');

        $this->assertSame(0, TaskAssignment::count());
    }

    public function test_user_without_active_mess_cannot_access_duty_rotations(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->get(route('duty-rotations.index'))
            ->assertForbidden();
    }

    public function test_upcoming_schedule_skips_ineligible_participants_mid_list(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 29));
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => '2026-12-29',
        ], [$fx['res1']->id, $fx['res2']->id, $fx['res3']->id]);

        // Bob leaves mid-list.
        $fx['res2']->update(['status' => 'left', 'left_at' => today()->toDateString()]);

        $upcoming = $rotation->upcomingSchedule(4);
        $this->assertSame(
            [$fx['res1']->id, $fx['res3']->id, $fx['res1']->id, $fx['res3']->id],
            array_map(fn ($entry) => $entry['membership']->id, $upcoming)
        );
        $this->assertSame(
            ['2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19'],
            array_map(fn ($entry) => $entry['cycle_date']->toDateString(), $upcoming)
        );
    }

    public function test_stale_demoted_actor_is_rejected_inside_locked_toggle_and_generate(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => $fx['room1']->id, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['leader1']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id]);

        // Hold a stale in-memory copy where leader1 is still a room_leader,
        // while the database row has been demoted to resident.
        $staleActor = clone $fx['leader1'];
        Membership::whereKey($fx['leader1']->id)->update(['role' => 'resident']);

        $this->assertFalse($rotation->toggleActive($staleActor));
        $this->assertTrue($rotation->fresh()->isActive());

        $result = $rotation->generateNextWithReason($staleActor, today()->toDateString());
        $this->assertTrue($result['forbidden']);
        $this->assertNull($result['assignment']);
        $this->assertSame(0, TaskAssignment::count());
    }

    public function test_generate_confirmation_safely_encodes_quotes_and_edit_form_reopens_with_old_input(): void
    {
        $fx = $this->createMessFixture('A');
        $specialMember = $this->createMember($fx['mess'], $fx['room1'], 'O\'Brien "Bob"', 'resident');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$specialMember->id]);

        $response = $this->actingAs($fx['manager']->user)->get(route('duty-rotations.index'));
        $response->assertOk()
            ->assertSee('\\u0027Brien \\u0022Bob\\u0022', false)
            ->assertSee('skipped and omitted from this list');

        // Trigger validation error on edit form and follow redirect to confirm <details open> + old notes preserved.
        $editErrorResponse = $this->actingAs($fx['manager']->user)
            ->from(route('duty-rotations.index'))
            ->followingRedirects()
            ->put(route('duty-rotations.update', $rotation), [
                'form_type'           => 'edit',
                'editing_rotation_id' => $rotation->id,
                'task_type_id'        => $fx['taskType']->id,
                'frequency'           => 'weekly',
                'notes'               => 'Preserved note after error',
                'participant_ids'     => [$fx['manager']->id],
            ]);

        $editErrorResponse->assertOk()
            ->assertSee('class="f11-edit-details" open', false)
            ->assertSee('Preserved note after error');
    }

    public function test_f18_move_out_completes_after_rotation_generated_task_is_resolved(): void
    {
        $fx = $this->createMessFixture('A');

        $rotation = DutyRotation::createWithParticipants([
            'mess_id' => $fx['mess']->id, 'room_id' => null, 'task_type_id' => $fx['taskType']->id,
            'created_by_membership_id' => $fx['manager']->id, 'frequency' => 'weekly', 'start_date' => today()->toDateString(),
        ], [$fx['res1']->id, $fx['res2']->id]);

        $task = $rotation->generateNext($fx['manager'], today()->toDateString());

        $moveOut = MoveOutRequest::create([
            'mess_id'       => $fx['mess']->id,
            'membership_id' => $fx['res1']->id,
            'planned_date'  => today()->toDateString(),
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('move-outs.settle', $moveOut), ['deposit' => 1000, 'reimbursement' => 0, 'dues' => 1000])
            ->assertSessionHas('success');

        // Blocked while rotation task is still pending.
        $this->actingAs($fx['manager']->user)
            ->post(route('move-outs.complete', $moveOut))
            ->assertSessionHas('error');
        $this->assertSame('active', $fx['res1']->fresh()->status);

        // Once completed, move-out succeeds and rotation skips departed member.
        $task->markDone();
        $this->actingAs($fx['manager']->user)
            ->post(route('move-outs.complete', $moveOut))
            ->assertSessionHas('success');

        $this->assertSame('completed', $moveOut->fresh()->status);
        $this->assertSame('left', $fx['res1']->fresh()->status);
        $this->assertSame($fx['res2']->id, $rotation->nextEligible()->id);
    }

    public function test_f11_migrations_rollback_and_reapply_cleanly(): void
    {
        $this->assertTrue(Schema::hasTable('duty_rotations'));
        $this->assertTrue(Schema::hasTable('duty_rotation_participants'));
        $this->assertTrue(Schema::hasColumns('task_assignments', ['duty_rotation_id', 'rotation_cycle_date']));

        $migrations = [
            require database_path('migrations/2026_12_29_170000_create_duty_rotations_table.php'),
            require database_path('migrations/2026_12_29_170100_create_duty_rotation_participants_table.php'),
            require database_path('migrations/2026_12_29_170200_add_rotation_fields_to_task_assignments_table.php'),
        ];

        // Roll back only F11's migrations in reverse dependency order so newer
        // feature migrations do not affect this test.
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFalse(Schema::hasTable('duty_rotations'));
        $this->assertFalse(Schema::hasTable('duty_rotation_participants'));
        $this->assertFalse(Schema::hasColumn('task_assignments', 'duty_rotation_id'));
        $this->assertFalse(Schema::hasColumn('task_assignments', 'rotation_cycle_date'));

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('duty_rotations'));
        $this->assertTrue(Schema::hasTable('duty_rotation_participants'));
        $this->assertTrue(Schema::hasColumns('task_assignments', ['duty_rotation_id', 'rotation_cycle_date']));
    }
}
