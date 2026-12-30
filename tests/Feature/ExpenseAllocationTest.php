<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\ExpenseAllocation;
use App\Models\ExpenseShare;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\RepairTicket;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExpenseAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function createMessFixture(string $suffix = 'A', bool $assignManagerRoom = false): array
    {
        $managerUser = User::factory()->create(['name' => "Manager {$suffix}"]);
        $mess = Mess::create([
            'name'       => "Mess {$suffix}",
            'address'    => "10 Road {$suffix}",
            'area'       => "Area {$suffix}",
            'created_by' => $managerUser->id,
            'status'     => 'active',
        ]);

        $room1 = Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 5]);
        $room2 = Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 5]);
        $emptyRoom = Room::create(['mess_id' => $mess->id, 'name' => '103', 'capacity' => 2]);

        $manager = Membership::create([
            'user_id'   => $managerUser->id,
            'mess_id'   => $mess->id,
            'room_id'   => $assignManagerRoom ? $room1->id : null,
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $res1 = $this->createMember($mess, $room1, "Alice {$suffix}");
        $res2 = $this->createMember($mess, $room1, "Bob {$suffix}");
        $res3 = $this->createMember($mess, $room2, "Carol {$suffix}");

        $period = BillingPeriod::create([
            'mess_id' => $mess->id,
            'month'   => now()->month,
            'year'    => now()->year,
            'status'  => 'open',
        ]);

        return compact('mess', 'room1', 'room2', 'emptyRoom', 'manager', 'res1', 'res2', 'res3', 'period');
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

    private function createExpense(
        BillingPeriod $period,
        Membership $submitter,
        string $category = 'ELECTRICITY',
        string $amount = '100.00',
        string $status = 'approved'
    ): Expense {
        return Expense::create([
            'billing_period_id'  => $period->id,
            'membership_id'      => $submitter->id,
            'category'           => $category,
            'amount'             => $amount,
            'date'               => today()->toDateString(),
            'note'               => "{$category} bill",
            'paid_out_of_pocket' => false,
            'status'             => $status,
        ]);
    }

    public function test_preview_creates_no_database_records_and_calculates_exact_paisa_remainder(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        $response = $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ]);

        $response->assertOk()
            ->assertSee('Preview')
            ->assertSee('not yet saved')
            ->assertSee('33.34')
            ->assertSee('33.33')
            ->assertSee('100.00 BDT');

        $this->assertSame(0, ExpenseAllocation::count());
        $this->assertSame(0, ExpenseShare::count());
    }

    public function test_confirm_all_residents_equal_split_records_exact_shares_with_unposted_status(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '100.00');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'notes'           => 'Monthly gas bill',
            ])
            ->assertRedirect(route('expense-allocations.index'))
            ->assertSessionHas('success');

        $allocation = ExpenseAllocation::with('shares')->firstOrFail();
        $this->assertSame('100.00', $allocation->total_amount);
        $this->assertSame($fx['manager']->id, $allocation->created_by_membership_id);
        $this->assertFalse($allocation->include_manager);
        $this->assertSame(3, $allocation->shares->count());

        $sharesByMember = $allocation->shares->pluck('amount', 'membership_id')->all();
        $this->assertSame('33.34', $sharesByMember[$fx['res1']->id]);
        $this->assertSame('33.33', $sharesByMember[$fx['res2']->id]);
        $this->assertSame('33.33', $sharesByMember[$fx['res3']->id]);

        $this->assertSame(10000, $allocation->shares->sum(fn (ExpenseShare $s) => ExpenseAllocation::toCents($s->amount)));
        $this->assertTrue($allocation->shares->every(fn (ExpenseShare $s) => $s->posted === false));
        $this->assertSame(3, ExpenseShare::unposted()->forBillingPeriod($fx['period']->id)->count());
        $this->assertSame(1, ExpenseShare::forMembership($fx['res1']->id)->count());
    }

    public function test_strict_paisa_parser_and_float_edge_case_accuracy(): void
    {
        $this->assertSame(1999, ExpenseAllocation::toCents('19.99'));
        $this->assertSame(115, ExpenseAllocation::toCents('1.15'));
        $this->assertSame(500, ExpenseAllocation::toCents('5'));
        $this->assertSame(550, ExpenseAllocation::toCents('5.5'));
        $this->assertSame('33.34', ExpenseAllocation::fromCents(3334));

        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'WATER', '19.99');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $shares = ExpenseShare::orderBy('membership_id')->pluck('amount')->all();
        $this->assertSame(['6.67', '6.66', '6.66'], $shares);
    }

    public function test_selected_rooms_equal_and_by_room_equal_with_uneven_room_sizes(): void
    {
        $fx = $this->createMessFixture('A');
        // Room 101 has 2 residents (res1, res2); Room 102 has 1 resident (res3).
        $expenseByRoom = $this->createExpense($fx['period'], $fx['res1'], 'INTERNET', '300.00');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expenseByRoom->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '0',
                'room_ids'        => [$fx['room1']->id, $fx['room2']->id],
            ])
            ->assertSessionHas('success');

        $byRoomShares = ExpenseShare::where('expense_id', $expenseByRoom->id)
            ->pluck('amount', 'membership_id')
            ->all();
        $this->assertSame('75.00', $byRoomShares[$fx['res1']->id]);
        $this->assertSame('75.00', $byRoomShares[$fx['res2']->id]);
        $this->assertSame('150.00', $byRoomShares[$fx['res3']->id]);

        // Odd paisa split across uneven rooms: 100.01 -> Room 101 gets 50.01 (25.01 + 25.00), Room 102 gets 50.00.
        $oddExpense = $this->createExpense($fx['period'], $fx['res1'], 'OTHER', '100.01');
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $oddExpense->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '0',
                'room_ids'        => [$fx['room1']->id, $fx['room2']->id],
            ])
            ->assertSessionHas('success');

        $oddShares = ExpenseShare::where('expense_id', $oddExpense->id)
            ->pluck('amount', 'membership_id')
            ->all();
        $this->assertSame('25.01', $oddShares[$fx['res1']->id]);
        $this->assertSame('25.00', $oddShares[$fx['res2']->id]);
        $this->assertSame('50.00', $oddShares[$fx['res3']->id]);

        // Selected rooms with 'equal' method divides evenly across the 2 members in Room 101 only.
        $room1Only = $this->createExpense($fx['period'], $fx['res1'], 'WATER', '50.00');
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $room1Only->id,
                'scope'           => 'selected_rooms',
                'method'          => 'equal',
                'include_manager' => '0',
                'room_ids'        => [$fx['room1']->id],
            ])
            ->assertSessionHas('success');

        $room1Shares = ExpenseShare::where('expense_id', $room1Only->id)
            ->pluck('amount', 'membership_id')
            ->all();
        $this->assertCount(2, $room1Shares);
        $this->assertSame('25.00', $room1Shares[$fx['res1']->id]);
        $this->assertSame('25.00', $room1Shares[$fx['res2']->id]);
    }

    public function test_selected_residents_and_manager_inclusion_and_exclusion(): void
    {
        $fx = $this->createMessFixture('A', false);
        $expenseWithMgr = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        // Selected residents WITHOUT manager: res1 + res3 = 50.00 each.
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expenseWithMgr->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res3']->id],
            ])
            ->assertSessionHas('success');

        $shares = ExpenseShare::where('expense_id', $expenseWithMgr->id)->pluck('amount', 'membership_id')->all();
        $this->assertSame([$fx['res1']->id => '50.00', $fx['res3']->id => '50.00'], $shares);

        // Passing manager ID in selected_residents WITHOUT include_manager checked is rejected.
        $expense2 = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '120.00');
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense2->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['manager']->id, $fx['res1']->id],
            ])
            ->assertSessionHasErrors('membership_ids');

        // All residents WITH include_manager = 1 splits across all 4 active members (30.00 each).
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense2->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '1',
            ])
            ->assertSessionHas('success');

        $allShares = ExpenseShare::where('expense_id', $expense2->id)->pluck('amount', 'membership_id')->all();
        $this->assertCount(4, $allShares);
        $this->assertSame('30.00', $allShares[$fx['manager']->id]);
    }

    public function test_invalid_manager_inclusion_for_selected_rooms_and_valid_when_manager_lives_there(): void
    {
        // Manager has room_id = null -> rejected for selected_rooms.
        $fxNoRoom = $this->createMessFixture('A', false);
        $expense1 = $this->createExpense($fxNoRoom['period'], $fxNoRoom['res1'], 'ELECTRICITY', '100.00');

        $this->actingAs($fxNoRoom['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $expense1->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '1',
                'room_ids'        => [$fxNoRoom['room1']->id],
            ])
            ->assertSessionHasErrors('include_manager');

        // Manager lives in room1 -> rejected if only room2 is selected.
        $fxWithRoom = $this->createMessFixture('B', true);
        $expense2 = $this->createExpense($fxWithRoom['period'], $fxWithRoom['res1'], 'WATER', '90.00');

        $this->actingAs($fxWithRoom['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $expense2->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '1',
                'room_ids'        => [$fxWithRoom['room2']->id],
            ])
            ->assertSessionHasErrors('include_manager');

        // Manager lives in room1 -> ALLOWED when room1 IS selected (3 members in room1 => 30.00 each).
        $this->actingAs($fxWithRoom['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense2->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '1',
                'room_ids'        => [$fxWithRoom['room1']->id],
            ])
            ->assertSessionHas('success');

        $shares = ExpenseShare::where('expense_id', $expense2->id)->pluck('amount', 'membership_id')->all();
        $this->assertCount(3, $shares);
        $this->assertSame('30.00', $shares[$fxWithRoom['manager']->id]);
    }

    public function test_by_room_equal_is_rejected_with_non_room_scopes(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '100.00');

        foreach (['all_residents', 'selected_residents'] as $scope) {
            $this->actingAs($fx['manager']->user)
                ->post(route('expense-allocations.preview'), [
                    'expense_id'     => $expense->id,
                    'scope'          => $scope,
                    'method'         => 'by_room_equal',
                    'membership_ids' => [$fx['res1']->id],
                ])
                ->assertSessionHasErrors('method');
        }
    }

    public function test_custom_amounts_exact_sum_and_invalid_values(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'INTERNET', '100.00');

        // Mismatched total (99.99)
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '50.00', $fx['res2']->id => '49.99'],
            ])
            ->assertSessionHasErrors('custom_amounts');

        // Zero amount
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '100.00', $fx['res2']->id => '0.00'],
            ])
            ->assertSessionHasErrors("custom_amounts.{$fx['res2']->id}");

        // Negative amount
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '110.00', $fx['res2']->id => '-10.00'],
            ])
            ->assertSessionHasErrors("custom_amounts.{$fx['res2']->id}");

        // Excessive decimal precision (>2 decimal places)
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '50.005', $fx['res2']->id => '49.995'],
            ])
            ->assertSessionHasErrors("custom_amounts.{$fx['res1']->id}");

        // Exact sum succeeds (even if spoofed total/posted params are passed!)
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '60.25', $fx['res2']->id => '39.75'],
                'total_amount'   => '1.00',
                'posted'         => '1',
            ])
            ->assertSessionHas('success');

        $allocation = ExpenseAllocation::with('shares')->firstOrFail();
        $this->assertSame('100.00', $allocation->total_amount);
        $this->assertSame('60.25', $allocation->shares->firstWhere('membership_id', $fx['res1']->id)->amount);
        $this->assertSame('39.75', $allocation->shares->firstWhere('membership_id', $fx['res2']->id)->amount);
        $this->assertFalse($allocation->shares->first()->posted);
    }

    public function test_approved_repair_expense_from_f19_is_eligible_and_allocatable(): void
    {
        $fx = $this->createMessFixture('A');

        $ticket = RepairTicket::report($fx['res1'], [
            'room_id'     => $fx['room1']->id,
            'category'    => 'plumbing',
            'priority'    => 'normal',
            'description' => 'Leaking bathroom tap needs replacement',
        ]);

        $ticket->updateStatus($fx['manager'], ['status' => 'in_progress']);
        $ticket->updateStatus($fx['manager'], ['status' => 'resolved', 'cost' => 150.00]);

        $repairExpense = $ticket->fresh()->expense;
        $this->assertNotNull($repairExpense);
        $this->assertSame('REPAIR', $repairExpense->category);
        $this->assertTrue($repairExpense->isAllocatable());

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $repairExpense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $this->assertSame(3, ExpenseShare::where('expense_id', $repairExpense->id)->count());
        $this->assertFalse($repairExpense->fresh()->isAllocatable());
    }

    public function test_rejects_bazar_pending_rejected_and_closed_period_expenses(): void
    {
        $fx = $this->createMessFixture('A');

        $bazar = $this->createExpense($fx['period'], $fx['res1'], 'BAZAR', '200.00', 'approved');
        $pending = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '100.00', 'pending');
        $rejected = $this->createExpense($fx['period'], $fx['res1'], 'WATER', '100.00', 'rejected');

        $closedPeriod = BillingPeriod::create([
            'mess_id'   => $fx['mess']->id,
            'month'     => now()->subMonth()->month,
            'year'      => now()->subMonth()->year,
            'status'    => 'closed',
            'closed_at' => now(),
        ]);
        $closedExpense = $this->createExpense($closedPeriod, $fx['res1'], 'ELECTRICITY', '100.00', 'approved');

        foreach ([$bazar, $pending, $rejected, $closedExpense] as $ineligible) {
            $this->assertFalse($ineligible->isAllocatable());
            $this->actingAs($fx['manager']->user)
                ->post(route('expense-allocations.confirm'), [
                    'expense_id'      => $ineligible->id,
                    'scope'           => 'all_residents',
                    'method'          => 'equal',
                    'include_manager' => '0',
                ])
                ->assertSessionHasErrors('expense_id');
        }

        $this->assertSame(0, ExpenseAllocation::count());
    }

    public function test_duplicate_confirmation_and_db_unique_constraints_are_enforced(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '90.00');

        $payload = [
            'expense_id'      => $expense->id,
            'scope'           => 'all_residents',
            'method'          => 'equal',
            'include_manager' => '0',
        ];

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), $payload)
            ->assertSessionHas('success');

        // Second confirmation attempt is cleanly rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), $payload)
            ->assertSessionHasErrors('expense_id');

        $this->assertSame(1, ExpenseAllocation::count());
        $this->assertSame(3, ExpenseShare::count());

        // DB-level unique constraint on expense_id in expense_allocations.
        $dup = new ExpenseAllocation([
            'mess_id'           => $fx['mess']->id,
            'expense_id'        => $expense->id,
            'billing_period_id' => $fx['period']->id,
            'scope'             => 'all_residents',
            'method'            => 'equal',
        ]);
        $dup->created_by_membership_id = $fx['manager']->id;
        $dup->total_amount = '90.00';

        $this->expectException(QueryException::class);
        $dup->save();
    }

    public function test_mass_assignment_protection_on_allocation_and_share(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '100.00');

        $allocation = new ExpenseAllocation([
            'mess_id'                  => $fx['mess']->id,
            'expense_id'               => $expense->id,
            'billing_period_id'        => $fx['period']->id,
            'scope'                    => 'all_residents',
            'method'                   => 'equal',
            'created_by_membership_id' => 999,
            'total_amount'             => '9999.99',
        ]);

        $this->assertNull($allocation->created_by_membership_id);
        $this->assertNull($allocation->total_amount);

        // Because ExpenseShare has an empty $fillable list, mass assignment is rejected outright.
        $this->expectException(MassAssignmentException::class);
        new ExpenseShare([
            'expense_allocation_id' => 1,
            'expense_id'            => $expense->id,
            'billing_period_id'     => $fx['period']->id,
            'membership_id'         => $fx['res1']->id,
            'amount'                => '9999.99',
            'posted'                => true,
        ]);
    }

    public function test_resident_sees_only_own_shares_and_cannot_preview_or_confirm(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        // Alice (res1) sees her own 33.34 share and does NOT see Bob/Carol names or 33.33 shares.
        $this->actingAs($fx['res1']->user)
            ->get(route('expense-allocations.index'))
            ->assertOk()
            ->assertSee('My allocated shares')
            ->assertSee('33.34')
            ->assertDontSee('33.33')
            ->assertDontSee('Bob A')
            ->assertDontSee('Carol A')
            ->assertDontSee('Confirmed allocations');

        // Resident cannot preview or confirm.
        $this->actingAs($fx['res1']->user)
            ->post(route('expense-allocations.preview'), ['expense_id' => $expense->id])
            ->assertForbidden();

        $this->actingAs($fx['res1']->user)
            ->post(route('expense-allocations.confirm'), ['expense_id' => $expense->id])
            ->assertForbidden();

        // User without active mess gets 403.
        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->get(route('expense-allocations.index'))
            ->assertForbidden();
    }

    public function test_cross_mess_isolation_and_invalid_participant_selections(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $expenseA = $this->createExpense($fxA['period'], $fxA['res1'], 'ELECTRICITY', '100.00');
        $leftMember = $this->createMember($fxA['mess'], $fxA['room1'], 'Departed A', 'resident', 'left');

        // Cross-mess manager cannot preview or confirm Mess A's expense -> 404.
        $this->actingAs($fxB['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id' => $expenseA->id,
                'scope'      => 'all_residents',
                'method'     => 'equal',
            ])
            ->assertNotFound();

        $this->actingAs($fxB['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id' => $expenseA->id,
                'scope'      => 'all_residents',
                'method'     => 'equal',
            ])
            ->assertNotFound();

        // Empty selected_residents without include_manager.
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expenseA->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [],
            ])
            ->assertSessionHasErrors('membership_ids');

        // Inactive/departed resident.
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expenseA->id,
                'scope'          => 'selected_residents',
                'method'         => 'equal',
                'membership_ids' => [$leftMember->id],
            ])
            ->assertSessionHasErrors('membership_ids');

        // Cross-mess resident.
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expenseA->id,
                'scope'          => 'selected_residents',
                'method'         => 'equal',
                'membership_ids' => [$fxB['res1']->id],
            ])
            ->assertSessionHasErrors('membership_ids');

        // Empty room in selected_rooms.
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id' => $expenseA->id,
                'scope'      => 'selected_rooms',
                'method'     => 'by_room_equal',
                'room_ids'   => [$fxA['emptyRoom']->id],
            ])
            ->assertSessionHasErrors('room_ids');

        // Cross-mess room.
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id' => $expenseA->id,
                'scope'      => 'selected_rooms',
                'method'     => 'by_room_equal',
                'room_ids'   => [$fxB['room1']->id],
            ])
            ->assertSessionHasErrors('room_ids');
    }

    public function test_stale_demoted_manager_is_rejected_inside_confirm_transaction(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '100.00');

        $staleManager = clone $fx['manager'];
        Membership::whereKey($fx['manager']->id)->update(['role' => 'resident']);

        $result = ExpenseAllocation::confirm(
            $staleManager,
            $expense->id,
            'all_residents',
            'equal',
            false
        );

        $this->assertSame(403, $result['status']);
        $this->assertNull($result['allocation']);
        $this->assertSame(0, ExpenseAllocation::count());
    }

    public function test_f6_migrations_rollback_and_reapply_cleanly(): void
    {
        $this->assertTrue(Schema::hasTable('expense_allocations'));
        $this->assertTrue(Schema::hasTable('expense_shares'));

        $migrations = [
            require database_path('migrations/2026_12_29_183000_create_expense_allocations_table.php'),
            require database_path('migrations/2026_12_29_183100_create_expense_shares_table.php'),
        ];

        // Roll back only F6's migrations in reverse dependency order so newer
        // feature migrations do not affect this test.
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFalse(Schema::hasTable('expense_shares'));
        $this->assertFalse(Schema::hasTable('expense_allocations'));

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('expense_allocations'));
        $this->assertTrue(Schema::hasTable('expense_shares'));
    }

    public function test_custom_amounts_nested_array_input_returns_validation_error_not_500(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        $response = $this->actingAs($fx['manager']->user)
            ->from(route('expense-allocations.index'))
            ->followingRedirects()
            ->post(route('expense-allocations.preview'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id],
                'custom_amounts' => [$fx['res1']->id => ['10']],
            ]);

        $response->assertOk()
            ->assertSee('must be a string');

        $this->actingAs($fx['manager']->user)
            ->from(route('expense-allocations.index'))
            ->post(route('expense-allocations.preview'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id],
                'custom_amounts' => [$fx['res1']->id => ['nested' => '10.00']],
            ])
            ->assertRedirect(route('expense-allocations.index'))
            ->assertSessionHasErrors("custom_amounts.{$fx['res1']->id}");
    }

    public function test_deleting_allocation_with_shares_is_restricted_by_foreign_key(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '90.00');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $allocation = ExpenseAllocation::firstOrFail();

        $this->expectException(QueryException::class);
        $allocation->delete();
    }

    public function test_ten_point_zero_one_split_among_six_residents_sums_exactly(): void
    {
        $fx = $this->createMessFixture('A');
        $this->createMember($fx['mess'], $fx['room2'], 'Dave A');
        $this->createMember($fx['mess'], $fx['room2'], 'Eve A');
        $this->createMember($fx['mess'], $fx['room2'], 'Frank A');

        $expense = $this->createExpense($fx['period'], $fx['res1'], 'OTHER', '10.01');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $shares = ExpenseShare::where('expense_id', $expense->id)
            ->orderBy('membership_id')
            ->pluck('amount')
            ->all();

        $this->assertSame(['1.67', '1.67', '1.67', '1.67', '1.67', '1.66'], $shares);
        $this->assertSame(1001, ExpenseShare::where('expense_id', $expense->id)->get()->sum(fn (ExpenseShare $s) => ExpenseAllocation::toCents($s->amount)));
    }

    public function test_three_hundred_point_zero_one_split_across_uneven_rooms_sums_exactly(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '300.01');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '0',
                'room_ids'        => [$fx['room1']->id, $fx['room2']->id],
            ])
            ->assertSessionHas('success');

        $sharesByMember = ExpenseShare::where('expense_id', $expense->id)
            ->pluck('amount', 'membership_id')
            ->all();

        $this->assertSame('75.01', $sharesByMember[$fx['res1']->id]);
        $this->assertSame('75.00', $sharesByMember[$fx['res2']->id]);
        $this->assertSame('150.00', $sharesByMember[$fx['res3']->id]);
        $this->assertSame(30001, ExpenseShare::where('expense_id', $expense->id)->get()->sum(fn (ExpenseShare $s) => ExpenseAllocation::toCents($s->amount)));
    }

    public function test_custom_over_by_one_paisa_malformed_and_missing_amounts_are_rejected(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'WATER', '100.00');

        // Exceeds total by 1 paisa (100.01 vs 100.00).
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '50.01', $fx['res2']->id => '50.00'],
            ])
            ->assertSessionHasErrors('custom_amounts');

        // Malformed custom strings.
        foreach (['abc', '1e2', '10.', '+10.00'] as $bad) {
            $this->actingAs($fx['manager']->user)
                ->post(route('expense-allocations.confirm'), [
                    'expense_id'     => $expense->id,
                    'scope'          => 'selected_residents',
                    'method'         => 'custom',
                    'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                    'custom_amounts' => [$fx['res1']->id => $bad, $fx['res2']->id => '50.00'],
                ])
                ->assertSessionHasErrors("custom_amounts.{$fx['res1']->id}");
        }

        // Missing custom amount for a selected participant.
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'     => $expense->id,
                'scope'          => 'selected_residents',
                'method'         => 'custom',
                'membership_ids' => [$fx['res1']->id, $fx['res2']->id],
                'custom_amounts' => [$fx['res1']->id => '100.00'],
            ])
            ->assertSessionHasErrors('custom_amounts');

        $this->assertSame(0, ExpenseAllocation::count());
    }

    public function test_expense_amount_too_small_for_positive_shares_is_rejected(): void
    {
        $fx = $this->createMessFixture('A');
        $tiny = $this->createExpense($fx['period'], $fx['res1'], 'OTHER', '0.02');

        // 0.02 across 3 residents -> cannot give every member >= 0.01.
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $tiny->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHasErrors('method');

        // 0.03 across 2 rooms (Room 101 gets 0.02 for 2 members OK; 0.02 across 2 rooms -> Room 101 gets 0.01 for 2 members -> fails).
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $tiny->id,
                'scope'           => 'selected_rooms',
                'method'          => 'by_room_equal',
                'include_manager' => '0',
                'room_ids'        => [$fx['room1']->id, $fx['room2']->id],
            ])
            ->assertSessionHasErrors('method');

        $this->assertSame(0, ExpenseAllocation::count());
    }

    public function test_composite_unique_constraint_on_expense_shares_is_enforced(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'GAS', '90.00');

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $allocation = ExpenseAllocation::firstOrFail();

        $duplicateShare = new ExpenseShare();
        $duplicateShare->expense_allocation_id = $allocation->id;
        $duplicateShare->expense_id = $expense->id;
        $duplicateShare->billing_period_id = $fx['period']->id;
        $duplicateShare->membership_id = $fx['res1']->id;
        $duplicateShare->amount = '30.00';
        $duplicateShare->posted = false;

        $this->expectException(QueryException::class);
        $duplicateShare->save();
    }

    public function test_state_changes_between_preview_and_confirm_are_rejected(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        // Preview succeeds while period is open and res2 is active.
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $expense->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertOk()
            ->assertSee('not yet saved');

        // Case 1: Selected resident departs before confirmation.
        $fx['res2']->update(['status' => 'left', 'left_at' => today()->toDateString()]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHasErrors('membership_ids');

        // Case 2: Billing period closes before confirmation.
        $fx['res2']->update(['status' => 'active', 'left_at' => null]);
        $fx['period']->update(['status' => 'closed', 'closed_at' => now()]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHasErrors('expense_id');

        $this->assertSame(0, ExpenseAllocation::count());
        $this->assertSame(0, ExpenseShare::count());
    }

    public function test_cross_mess_resident_index_isolation(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');

        $expenseA = $this->createExpense($fxA['period'], $fxA['res1'], 'ELECTRICITY', '100.00');
        $this->actingAs($fxA['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expenseA->id,
                'scope'           => 'all_residents',
                'method'          => 'equal',
                'include_manager' => '0',
            ])
            ->assertSessionHas('success');

        $this->actingAs($fxB['res1']->user)
            ->get(route('expense-allocations.index'))
            ->assertOk()
            ->assertSee('You do not have any allocated expense shares yet.')
            ->assertDontSee('33.34')
            ->assertDontSee('ELECTRICITY bill');
    }

    public function test_invalid_preview_from_preview_url_redirects_to_index_instead_of_405(): void
    {
        $fx = $this->createMessFixture('A');
        $expense = $this->createExpense($fx['period'], $fx['res1'], 'ELECTRICITY', '100.00');

        // Simulate submitting an invalid preview while the browser URL is POST /expense-allocations/preview.
        $response = $this->actingAs($fx['manager']->user)
            ->withHeader('Referer', 'http://localhost/expense-allocations/preview')
            ->post(route('expense-allocations.preview'), [
                'expense_id'      => $expense->id,
                'scope'           => 'all_residents',
                'method'          => 'by_room_equal',
                'include_manager' => '0',
            ]);

        $response->assertRedirect(route('expense-allocations.index'))
            ->assertSessionHasErrors('method')
            ->assertSessionHasInput('expense_id', $expense->id);

        $this->assertSame(0, ExpenseAllocation::count());
        $this->assertSame(0, ExpenseShare::count());
    }
}
