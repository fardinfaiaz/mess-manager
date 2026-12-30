<?php

namespace Tests\Feature;

use App\Models\HouseRule;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\TaskAssignment;
use App\Models\TaskType;
use App\Models\User;
use App\Models\Violation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ViolationTest extends TestCase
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

        $room = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 5]);

        $manager = Membership::create([
            'user_id'   => $managerUser->id,
            'mess_id'   => $mess->id,
            'room_id'   => null,
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $res1 = $this->createMember($mess, $room, "Alice {$suffix}");
        $res2 = $this->createMember($mess, $room, "Bob {$suffix}");

        $rule = HouseRule::create([
            'mess_id'      => $mess->id,
            'title'        => "Quiet hours {$suffix}",
            'description'  => 'No loud noise after 11 PM.',
            'default_fine' => '100.00',
        ]);

        return compact('mess', 'room', 'manager', 'res1', 'res2', 'rule');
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

    private function createTask(Mess $mess, Membership $assignee, Membership $assigner): TaskAssignment
    {
        $type = TaskType::firstOrCreate(
            ['mess_id' => $mess->id, 'name' => 'Cleaning'],
            ['is_active' => true]
        );

        return TaskAssignment::create([
            'mess_id'                   => $mess->id,
            'task_type_id'              => $type->id,
            'membership_id'             => $assignee->id,
            'assigned_by_membership_id' => $assigner->id,
            'due_date'                  => today()->toDateString(),
        ]);
    }

    public function test_manager_creates_updates_deactivates_and_reactivates_house_rules(): void
    {
        $fx = $this->createMessFixture('A');

        $this->actingAs($fx['manager']->user)
            ->post(route('house-rules.store'), [
                'title'        => 'Keep kitchen clean',
                'description'  => 'Wash dishes after cooking.',
                'default_fine' => '75.50',
            ])
            ->assertRedirect(route('house-rules.index'))
            ->assertSessionHas('success');

        $created = HouseRule::where('title', 'Keep kitchen clean')->firstOrFail();
        $this->assertSame('75.50', $created->default_fine);
        $this->assertTrue($created->isActive());

        $this->actingAs($fx['manager']->user)
            ->put(route('house-rules.update', $created), [
                'title'        => 'Kitchen cleanliness',
                'description'  => 'Updated description.',
                'default_fine' => '120.25',
            ])
            ->assertRedirect(route('house-rules.index'))
            ->assertSessionHas('success');

        $created->refresh();
        $this->assertSame('Kitchen cleanliness', $created->title);
        $this->assertSame('120.25', $created->default_fine);

        // Deactivate then reactivate.
        $this->actingAs($fx['manager']->user)
            ->post(route('house-rules.toggle', $created))
            ->assertSessionHas('success');
        $this->assertFalse($created->fresh()->isActive());

        $this->actingAs($fx['manager']->user)
            ->post(route('house-rules.toggle', $created))
            ->assertSessionHas('success');
        $this->assertTrue($created->fresh()->isActive());
    }

    public function test_duplicate_rule_titles_in_same_mess_are_rejected_case_insensitively(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        // Same case in same mess.
        $this->actingAs($fxA['manager']->user)
            ->post(route('house-rules.store'), [
                'title'        => $fxA['rule']->title,
                'default_fine' => '50.00',
            ])
            ->assertSessionHasErrors('title');

        // Different case in same mess.
        $this->actingAs($fxA['manager']->user)
            ->post(route('house-rules.store'), [
                'title'        => strtoupper($fxA['rule']->title),
                'default_fine' => '50.00',
            ])
            ->assertSessionHasErrors('title');

        // Same title in a DIFFERENT mess IS allowed.
        $this->actingAs($fxB['manager']->user)
            ->post(route('house-rules.store'), [
                'title'        => $fxA['rule']->title,
                'default_fine' => '50.00',
            ])
            ->assertSessionHas('success');
    }

    public function test_negative_malformed_and_excessive_precision_default_fines_are_rejected(): void
    {
        $fx = $this->createMessFixture('A');

        foreach (['-10.00', 'abc', '12.345', '10.', '1e2', '+50.00'] as $bad) {
            $this->actingAs($fx['manager']->user)
                ->post(route('house-rules.store'), [
                    'title'        => 'Rule ' . uniqid(),
                    'default_fine' => $bad,
                ])
                ->assertSessionHasErrors('default_fine');
        }

        // Nested array input does not cause 500.
        $this->actingAs($fx['manager']->user)
            ->post(route('house-rules.store'), [
                'title'        => 'Array Test Rule',
                'default_fine' => ['50.00'],
            ])
            ->assertSessionHasErrors('default_fine');
    }

    public function test_manager_records_violation_using_default_fine_and_custom_override(): void
    {
        $fx = $this->createMessFixture('A');

        // Blank fine_amount uses rule default_fine (100.00).
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id' => $fx['rule']->id,
                'membership_id' => $fx['res1']->id,
                'date'          => today()->toDateString(),
                'fine_amount'   => '',
                'note'          => 'Music past midnight',
            ])
            ->assertRedirect(route('violations.index'))
            ->assertSessionHas('success');

        $v1 = Violation::firstOrFail();
        $this->assertSame('100.00', $v1->fine_amount);
        $this->assertSame(Violation::STATUS_RECORDED, $v1->status);
        $this->assertFalse($v1->fine_posted);
        $this->assertSame($fx['manager']->id, $v1->recorded_by_membership_id);

        // Explicit fine override.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id' => $fx['rule']->id,
                'membership_id' => $fx['res2']->id,
                'date'          => today()->toDateString(),
                'fine_amount'   => '150.75',
                'note'          => 'Repeat offense',
            ])
            ->assertSessionHas('success');

        $v2 = Violation::latest('id')->firstOrFail();
        $this->assertSame('150.75', $v2->fine_amount);
        $this->assertSame(Violation::STATUS_RECORDED, $v2->status);
        $this->assertFalse($v2->fine_posted);

        // Invalid override values rejected.
        foreach (['-5.00', 'abc', '20.123'] as $bad) {
            $this->actingAs($fx['manager']->user)
                ->post(route('violations.store'), [
                    'house_rule_id' => $fx['rule']->id,
                    'membership_id' => $fx['res1']->id,
                    'date'          => today()->toDateString(),
                    'fine_amount'   => $bad,
                ])
                ->assertSessionHasErrors('fine_amount');
        }
    }

    public function test_zero_value_violation_can_be_recorded_cannot_be_applied_and_can_be_reversed(): void
    {
        $fx = $this->createMessFixture('A');

        $this->actingAs($fx['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id' => $fx['rule']->id,
                'membership_id' => $fx['res1']->id,
                'date'          => today()->toDateString(),
                'fine_amount'   => '0.00',
                'note'          => 'Logged with no monetary fine',
            ])
            ->assertSessionHas('success');

        $violation = Violation::firstOrFail();
        $this->assertSame('0.00', $violation->fine_amount);
        $this->assertFalse($violation->canApplyFine());

        // Cannot apply fine to 0.00 violation.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.apply-fine', $violation))
            ->assertRedirect(route('violations.index'))
            ->assertSessionHas('error');

        $this->assertSame(Violation::STATUS_RECORDED, $violation->fresh()->status);

        // Can still reverse with required reason.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Recorded in error'])
            ->assertSessionHas('success');

        $this->assertSame(Violation::STATUS_REVERSED, $violation->fresh()->status);
    }

    public function test_optional_task_assignment_link_validation(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $taskForRes1 = $this->createTask($fxA['mess'], $fxA['res1'], $fxA['manager']);
        $taskForRes2 = $this->createTask($fxA['mess'], $fxA['res2'], $fxA['manager']);
        $taskMessB = $this->createTask($fxB['mess'], $fxB['res1'], $fxB['manager']);

        // Valid link: same mess and same resident.
        $this->actingAs($fxA['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id'      => $fxA['rule']->id,
                'membership_id'      => $fxA['res1']->id,
                'date'               => today()->toDateString(),
                'task_assignment_id' => $taskForRes1->id,
            ])
            ->assertSessionHas('success');

        $this->assertSame($taskForRes1->id, Violation::firstOrFail()->task_assignment_id);

        // Cross-resident task rejected.
        $this->actingAs($fxA['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id'      => $fxA['rule']->id,
                'membership_id'      => $fxA['res1']->id,
                'date'               => today()->toDateString(),
                'task_assignment_id' => $taskForRes2->id,
            ])
            ->assertSessionHasErrors('task_assignment_id');

        // Cross-mess task rejected.
        $this->actingAs($fxA['manager']->user)
            ->post(route('violations.store'), [
                'house_rule_id'      => $fxA['rule']->id,
                'membership_id'      => $fxA['res1']->id,
                'date'               => today()->toDateString(),
                'task_assignment_id' => $taskMessB->id,
            ])
            ->assertSessionHasErrors('task_assignment_id');
    }

    public function test_invalid_target_residents_and_invalid_rules_are_rejected(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $leftMember = $this->createMember($fxA['mess'], $fxA['room'], 'Left A', 'resident', 'left');
        $inactiveRule = HouseRule::create([
            'mess_id'      => $fxA['mess']->id,
            'title'        => 'Old Rule',
            'default_fine' => '25.00',
        ]);
        $inactiveRule->toggleActive($fxA['manager']);

        // Left resident, manager, cross-mess resident.
        foreach ([$leftMember->id, $fxA['manager']->id, $fxB['res1']->id] as $badMemberId) {
            $this->actingAs($fxA['manager']->user)
                ->post(route('violations.store'), [
                    'house_rule_id' => $fxA['rule']->id,
                    'membership_id' => $badMemberId,
                    'date'          => today()->toDateString(),
                ])
                ->assertSessionHasErrors('membership_id');
        }

        // Inactive rule, cross-mess rule.
        foreach ([$inactiveRule->id, $fxB['rule']->id] as $badRuleId) {
            $this->actingAs($fxA['manager']->user)
                ->post(route('violations.store'), [
                    'house_rule_id' => $badRuleId,
                    'membership_id' => $fxA['res1']->id,
                    'date'          => today()->toDateString(),
                ])
                ->assertSessionHasErrors('house_rule_id');
        }

        $this->assertSame(0, Violation::count());
    }

    public function test_apply_fine_and_reverse_lifecycle_audit_fields_and_duplicate_guards(): void
    {
        $fx = $this->createMessFixture('A');

        $violation = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '125.00', 'Noise')['violation'];

        // Apply fine.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.apply-fine', $violation))
            ->assertRedirect(route('violations.index'))
            ->assertSessionHas('success');

        $violation->refresh();
        $this->assertSame(Violation::STATUS_FINE_APPLIED, $violation->status);
        $this->assertFalse($violation->fine_posted);
        $this->assertNotNull($violation->fine_applied_at);
        $this->assertSame($fx['manager']->id, $violation->applied_by_membership_id);

        // Duplicate apply rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.apply-fine', $violation))
            ->assertSessionHas('error');

        // Reverse requires a reason.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => ''])
            ->assertSessionHasErrors('reversal_reason');

        // Reverse fine_applied violation -> preserved in DB.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Approved waiver'])
            ->assertSessionHas('success');

        $violation->refresh();
        $this->assertSame(Violation::STATUS_REVERSED, $violation->status);
        $this->assertNotNull($violation->reversed_at);
        $this->assertSame($fx['manager']->id, $violation->reversed_by_membership_id);
        $this->assertSame('Approved waiver', $violation->reversal_reason);
        $this->assertSame(1, Violation::count());

        // Duplicate reversal rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Again'])
            ->assertSessionHas('error');

        // Applying fine after reversal rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.apply-fine', $violation))
            ->assertSessionHas('error');
    }

    public function test_resident_privacy_rbac_and_cross_mess_isolation(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $v1 = Violation::record($fxA['manager'], $fxA['rule']->id, $fxA['res1']->id, today()->toDateString(), '100.00', 'Alice private note')['violation'];
        $v1->applyFine($fxA['manager']);

        Violation::record($fxA['manager'], $fxA['rule']->id, $fxA['res2']->id, today()->toDateString(), '222.00', 'Bob secret note');

        // Alice sees ONLY her own violation and unposted pending label.
        $this->actingAs($fxA['res1']->user)
            ->get(route('violations.index'))
            ->assertOk()
            ->assertSee('Alice private note')
            ->assertSee('100.00')
            ->assertSee('Unposted')
            ->assertDontSee('Bob A')
            ->assertDontSee('Bob secret note')
            ->assertDontSee('222.00');

        // Residents cannot access house rules or write violations.
        $this->actingAs($fxA['res1']->user)->get(route('house-rules.index'))->assertForbidden();
        $this->actingAs($fxA['res1']->user)->post(route('house-rules.store'), ['title' => 'X', 'default_fine' => '10.00'])->assertForbidden();
        $this->actingAs($fxA['res1']->user)->put(route('house-rules.update', $fxA['rule']), ['title' => 'X', 'default_fine' => '10.00'])->assertForbidden();
        $this->actingAs($fxA['res1']->user)->post(route('house-rules.toggle', $fxA['rule']))->assertForbidden();
        $this->actingAs($fxA['res1']->user)->post(route('violations.store'), [])->assertForbidden();
        $this->actingAs($fxA['res1']->user)->post(route('violations.apply-fine', $v1))->assertForbidden();
        $this->actingAs($fxA['res1']->user)->post(route('violations.reverse', $v1), ['reversal_reason' => 'No'])->assertForbidden();

        // User without active mess gets 403.
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get(route('violations.index'))->assertForbidden();
        $this->actingAs($outsider)->get(route('house-rules.index'))->assertForbidden();

        // Cross-mess manager gets 404 on Mess A resources.
        $this->actingAs($fxB['manager']->user)->put(route('house-rules.update', $fxA['rule']), ['title' => 'Hijack', 'default_fine' => '1.00'])->assertNotFound();
        $this->actingAs($fxB['manager']->user)->post(route('house-rules.toggle', $fxA['rule']))->assertNotFound();
        $this->actingAs($fxB['manager']->user)->post(route('violations.apply-fine', $v1))->assertNotFound();
        $this->actingAs($fxB['manager']->user)->post(route('violations.reverse', $v1), ['reversal_reason' => 'Hijack'])->assertNotFound();

        // Cross-mess resident sees nothing from Mess A.
        $this->actingAs($fxB['res1']->user)
            ->get(route('violations.index'))
            ->assertOk()
            ->assertDontSee('Alice private note')
            ->assertDontSee('100.00');
    }

    public function test_mass_assignment_protection_and_future_ledger_scopes(): void
    {
        $fx = $this->createMessFixture('A');

        $rule = new HouseRule([
            'mess_id'      => $fx['mess']->id,
            'title'        => 'Protected Rule',
            'default_fine' => '50.00',
            'is_active'    => false,
        ]);
        $this->assertTrue($rule->is_active);

        $violation = new Violation([
            'mess_id'                   => $fx['mess']->id,
            'house_rule_id'             => $fx['rule']->id,
            'membership_id'             => $fx['res1']->id,
            'date'                      => today()->toDateString(),
            'fine_amount'               => '50.00',
            'status'                    => Violation::STATUS_FINE_APPLIED,
            'fine_posted'               => true,
            'recorded_by_membership_id' => 999,
            'applied_by_membership_id'  => 999,
            'reversed_by_membership_id' => 999,
            'fine_applied_at'           => now(),
            'reversed_at'               => now(),
            'reversal_reason'           => 'Spoofed',
        ]);

        $this->assertSame(Violation::STATUS_RECORDED, $violation->status);
        $this->assertFalse($violation->fine_posted);
        $this->assertNull($violation->recorded_by_membership_id);
        $this->assertNull($violation->applied_by_membership_id);
        $this->assertNull($violation->reversed_by_membership_id);
        $this->assertNull($violation->fine_applied_at);
        $this->assertNull($violation->reversed_at);
        $this->assertNull($violation->reversal_reason);

        // Verify future F3/F4 scopes return ONLY applied, unposted, non-reversed positive fines.
        $recorded = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '50.00')['violation'];
        $zero = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '0.00')['violation'];
        $applied = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '80.00')['violation'];
        $applied->applyFine($fx['manager']);
        $reversed = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '60.00')['violation'];
        $reversed->applyFine($fx['manager']);
        $reversed->reverse($fx['manager'], 'Waived');

        $appliedIds = Violation::forMembership($fx['res1']->id)->withAppliedFine()->pluck('id')->all();
        $unpostedIds = Violation::forMembership($fx['res1']->id)->unpostedFines()->pluck('id')->all();

        $this->assertSame([$applied->id], $appliedIds);
        $this->assertSame([$applied->id], $unpostedIds);
        $this->assertNotContains($recorded->id, $appliedIds);
        $this->assertNotContains($zero->id, $appliedIds);
        $this->assertNotContains($reversed->id, $appliedIds);
    }

    public function test_stale_demoted_manager_is_rejected_inside_locked_transactions(): void
    {
        $fx = $this->createMessFixture('A');
        $violation = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '100.00')['violation'];

        $staleManager = clone $fx['manager'];
        Membership::whereKey($fx['manager']->id)->update(['role' => 'resident']);

        $this->assertFalse($fx['rule']->toggleActive($staleManager));
        $this->assertTrue($fx['rule']->fresh()->isActive());

        $recordResult = Violation::record($staleManager, $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '50.00');
        $this->assertSame(403, $recordResult['status']);
        $this->assertNull($recordResult['violation']);

        $applyResult = $violation->applyFineWithReason($staleManager);
        $this->assertSame(403, $applyResult['status']);
        $this->assertFalse($applyResult['ok']);

        $reverseResult = $violation->reverseWithReason($staleManager, 'Stale attempt');
        $this->assertSame(403, $reverseResult['status']);
        $this->assertFalse($reverseResult['ok']);

        $this->assertSame(Violation::STATUS_RECORDED, $violation->fresh()->status);
    }

    public function test_migrations_rollback_reapply_and_restrictive_foreign_keys(): void
    {
        $fx = $this->createMessFixture('A');
        Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, today()->toDateString(), '100.00');

        // Restrictive FK prevents deleting a house rule that has violations.
        try {
            $fx['rule']->delete();
            $this->fail('Expected QueryException due to restrictive foreign key on violations.house_rule_id.');
        } catch (QueryException) {
            $this->assertTrue(HouseRule::whereKey($fx['rule']->id)->exists());
        }

        $migrations = [
            require database_path('migrations/2026_12_29_194500_create_house_rules_table.php'),
            require database_path('migrations/2026_12_29_194600_create_violations_table.php'),
        ];

        // Roll back only F12's migrations in reverse dependency order so newer
        // feature migrations do not affect this test.
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFalse(Schema::hasTable('violations'));
        $this->assertFalse(Schema::hasTable('house_rules'));

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('house_rules'));
        $this->assertTrue(Schema::hasTable('violations'));
    }
}
