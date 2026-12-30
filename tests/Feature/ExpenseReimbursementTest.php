<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\MoveOutRequest;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseReimbursementTest extends TestCase
{
    use RefreshDatabase;

    private function createMessFixture(string $suffix = 'A', bool $createCurrentPeriod = true): array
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
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $resUser = User::factory()->create(['name' => "Alice {$suffix}"]);
        $resident = Membership::create([
            'user_id'   => $resUser->id,
            'mess_id'   => $mess->id,
            'room_id'   => $room->id,
            'role'      => 'resident',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $period = $createCurrentPeriod
            ? BillingPeriod::create([
                'mess_id' => $mess->id,
                'month'   => now()->month,
                'year'    => now()->year,
                'status'  => 'open',
            ])
            : null;

        return compact('mess', 'room', 'manager', 'resident', 'period');
    }

    private function createExpense(BillingPeriod $period, Membership $member, array $overrides = []): Expense
    {
        return Expense::create($overrides + [
            'billing_period_id'  => $period->id,
            'membership_id'      => $member->id,
            'category'           => 'ELECTRICITY',
            'amount'             => '120.50',
            'date'               => now()->toDateString(),
            'note'               => 'OOP bill',
            'paid_out_of_pocket' => true,
            'status'             => 'approved',
        ]);
    }

    public function test_pending_rejected_and_non_oop_expenses_cannot_be_reimbursed(): void
    {
        $fx = $this->createMessFixture('A', true);

        $pending = $this->createExpense($fx['period'], $fx['resident'], ['status' => 'pending']);
        $rejected = $this->createExpense($fx['period'], $fx['resident'], ['status' => 'rejected', 'rejection_reason' => 'No receipt']);
        $nonOop = $this->createExpense($fx['period'], $fx['resident'], ['paid_out_of_pocket' => false]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $pending))
            ->assertSessionHas('error', 'Only approved expenses can be reimbursed.');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $rejected))
            ->assertSessionHas('error', 'Only approved expenses can be reimbursed.');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $nonOop))
            ->assertSessionHas('error', 'Only out-of-pocket expenses can be reimbursed.');

        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_reimburse_approved_oop_expense_credits_f4_updates_f18_and_preserves_f3(): void
    {
        $fx = $this->createMessFixture('A', true);
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['resident']->id, LedgerEntry::TYPE_DEPOSIT, '500.00', now()->toDateString(), 'Deposit');
        $expense = $this->createExpense($fx['period'], $fx['resident'], ['amount' => '120.50']);

        $moveOut = MoveOutRequest::create([
            'mess_id'       => $fx['mess']->id,
            'membership_id' => $fx['resident']->id,
            'planned_date'  => today()->toDateString(),
        ]);

        // Before reimbursement, F18 shows 120.50 unreimbursed OOP.
        $this->assertSame(120.50, $moveOut->outOfPocketTotal());

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertSessionHas('success');

        $entry = LedgerEntry::where('reference_type', 'expense_reimbursement')
            ->where('reference_id', $expense->id)
            ->firstOrFail();

        $this->assertSame(LedgerEntry::TYPE_REIMBURSEMENT, $entry->type);
        $this->assertSame('120.50', $entry->amount);
        $this->assertSame($fx['period']->id, $entry->billing_period_id);
        $this->assertSame($fx['resident']->id, $entry->membership_id);

        // F3 deposit balance untouched (500.00).
        $this->assertSame(50000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['resident']->id));

        // F4 statement shows Out-of-Pocket Reimbursements (F2) and +620.50 Surplus.
        $this->actingAs($fx['resident']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('Out-of-Pocket Reimbursements (F2)')
            ->assertSee('120.50')
            ->assertSee('+620.50 BDT')
            ->assertSee('Out-of-Pocket Reimbursement');

        // F18 outOfPocketTotal drops to 0.00 (no double reimbursement!).
        $this->assertSame(0.00, $moveOut->fresh()->outOfPocketTotal());

        // Expenses page shows Reimbursed marker.
        $this->actingAs($fx['manager']->user)
            ->get(route('expenses.index', ['period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('Reimbursed');
    }

    public function test_duplicate_reimbursement_is_blocked_at_app_and_db_levels(): void
    {
        $fx = $this->createMessFixture('A', true);
        $expense = $this->createExpense($fx['period'], $fx['resident']);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertSessionHas('success');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertSessionHas('error', 'This expense has already been reimbursed.');

        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_REIMBURSEMENT)->count());

        $dup = new LedgerEntry();
        $dup->mess_id = $fx['mess']->id;
        $dup->membership_id = $fx['resident']->id;
        $dup->billing_period_id = $fx['period']->id;
        $dup->type = LedgerEntry::TYPE_REIMBURSEMENT;
        $dup->amount = '120.50';
        $dup->entry_date = now()->toDateString();
        $dup->recorded_by_membership_id = $fx['manager']->id;
        $dup->reference_type = 'expense_reimbursement';
        $dup->reference_id = $expense->id;

        $this->expectException(QueryException::class);
        $dup->save();
    }

    public function test_closed_original_period_credits_current_open_period_or_fails_if_none(): void
    {
        $fx = $this->createMessFixture('A', true);
        $lastMonth = now()->startOfMonth()->subMonth();
        $closedPeriod = BillingPeriod::create([
            'mess_id'   => $fx['mess']->id,
            'month'     => $lastMonth->month,
            'year'      => $lastMonth->year,
            'status'    => 'closed',
            'closed_at' => now(),
        ]);

        $expense = $this->createExpense($closedPeriod, $fx['resident'], [
            'amount' => '85.00',
            'date'   => $lastMonth->copy()->day(12)->toDateString(),
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertSessionHas('success');

        $entry = LedgerEntry::where('reference_type', 'expense_reimbursement')
            ->where('reference_id', $expense->id)
            ->firstOrFail();

        $this->assertSame($fx['period']->id, $entry->billing_period_id);
        $this->assertSame('85.00', $entry->amount);

        // When no open period exists at all, reimbursement rolls back cleanly.
        $fx['period']->update(['status' => 'closed', 'closed_at' => now()]);
        $expense2 = $this->createExpense($closedPeriod, $fx['resident'], [
            'amount' => '40.00',
            'date'   => $lastMonth->copy()->day(15)->toDateString(),
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $expense2))
            ->assertSessionHas('error', 'No open billing period is available to record this reimbursement credit.');

        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_REIMBURSEMENT)->count());
    }

    public function test_resident_and_cross_mess_manager_cannot_reimburse(): void
    {
        $fxA = $this->createMessFixture('A', true);
        $fxB = $this->createMessFixture('B', true);
        $expense = $this->createExpense($fxA['period'], $fxA['resident']);

        $this->actingAs($fxA['resident']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertForbidden();

        $this->actingAs($fxB['manager']->user)
            ->post(route('expenses.reimburse', $expense))
            ->assertForbidden();

        $this->assertSame(0, LedgerEntry::count());
    }
}
