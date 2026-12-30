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

class ExpenseTest extends TestCase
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

        $room = Room::create([
            'mess_id'  => $mess->id,
            'name'     => '101',
            'capacity' => 4,
        ]);

        $manager = Membership::create([
            'user_id'   => $managerUser->id,
            'mess_id'   => $mess->id,
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $resUser = User::factory()->create(['name' => "Resident {$suffix}"]);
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

    public function test_index_defaults_to_current_period_or_shows_empty_state_without_creating_period(): void
    {
        $fxNoPeriod = $this->createMessFixture('A', false);

        $this->actingAs($fxNoPeriod['resident']->user)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('No billing period exists for the current month yet.');

        $this->assertSame(0, BillingPeriod::count());

        $fxWithPeriod = $this->createMessFixture('B', true);
        Expense::create([
            'billing_period_id' => $fxWithPeriod['period']->id,
            'membership_id'     => $fxWithPeriod['resident']->id,
            'category'          => 'ELECTRICITY',
            'amount'            => '125.00',
            'date'              => now()->toDateString(),
            'status'            => 'pending',
        ]);

        $this->actingAs($fxWithPeriod['resident']->user)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('125.00');
    }

    public function test_current_and_past_month_expenses_attach_to_matching_existing_open_periods(): void
    {
        $fx = $this->createMessFixture('A', true);
        $lastMonth = now()->startOfMonth()->subMonth();
        $pastPeriod = BillingPeriod::create([
            'mess_id' => $fx['mess']->id,
            'month'   => $lastMonth->month,
            'year'    => $lastMonth->year,
            'status'  => 'open',
        ]);

        $today = now()->toDateString();
        $pastDate = $lastMonth->copy()->day(15)->toDateString();

        // Current-month expense with paid_out_of_pocket preserved.
        $this->actingAs($fx['resident']->user)
            ->post(route('expenses.store'), [
                'category'           => 'ELECTRICITY',
                'amount'             => '120.50',
                'date'               => $today,
                'note'               => 'Current bill',
                'paid_out_of_pocket' => '1',
            ])
            ->assertRedirect(route('expenses.index', ['period_id' => $fx['period']->id]))
            ->assertSessionHas('success');

        $currentExpense = Expense::where('note', 'Current bill')->firstOrFail();
        $this->assertSame($fx['period']->id, $currentExpense->billing_period_id);
        $this->assertTrue($currentExpense->paid_out_of_pocket);
        $this->assertSame('pending', $currentExpense->status);

        // Past-month expense routes to the past open period, NOT the current period.
        $this->actingAs($fx['resident']->user)
            ->post(route('expenses.store'), [
                'category' => 'BAZAR',
                'amount'   => '80.00',
                'date'     => $pastDate,
                'note'     => 'Past bazar',
            ])
            ->assertRedirect(route('expenses.index', ['period_id' => $pastPeriod->id]))
            ->assertSessionHas('success');

        $pastExpense = Expense::where('note', 'Past bazar')->firstOrFail();
        $this->assertSame($pastPeriod->id, $pastExpense->billing_period_id);
        $this->assertFalse($pastExpense->paid_out_of_pocket);
    }

    public function test_closed_and_nonexistent_periods_are_rejected_without_creating_records(): void
    {
        $fx = $this->createMessFixture('A', true);
        $lastMonth = now()->startOfMonth()->subMonth();
        BillingPeriod::create([
            'mess_id'   => $fx['mess']->id,
            'month'     => $lastMonth->month,
            'year'      => $lastMonth->year,
            'status'    => 'closed',
            'closed_at' => now(),
        ]);

        // Closed existing period -> rejected.
        $this->actingAs($fx['resident']->user)
            ->post(route('expenses.store'), [
                'category' => 'GAS',
                'amount'   => '50.00',
                'date'     => $lastMonth->copy()->day(10)->toDateString(),
            ])
            ->assertSessionHasErrors('date');

        // Nonexistent future period -> rejected and NOT auto-created.
        $future = now()->startOfMonth()->addMonths(2);
        $this->actingAs($fx['resident']->user)
            ->post(route('expenses.store'), [
                'category' => 'WATER',
                'amount'   => '50.00',
                'date'     => $future->copy()->day(5)->toDateString(),
            ])
            ->assertSessionHasErrors('date');

        $this->assertSame(0, Expense::count());
        $this->assertSame(2, BillingPeriod::count());
    }

    public function test_period_selector_shows_only_own_mess_periods_and_rejects_cross_mess_id(): void
    {
        $fxA = $this->createMessFixture('A', true);
        $fxB = $this->createMessFixture('B', true);

        $lastMonth = now()->startOfMonth()->subMonth();
        $pastA = BillingPeriod::create([
            'mess_id' => $fxA['mess']->id,
            'month'   => $lastMonth->month,
            'year'    => $lastMonth->year,
            'status'  => 'open',
        ]);

        Expense::create([
            'billing_period_id' => $fxB['period']->id,
            'membership_id'     => $fxB['resident']->id,
            'category'          => 'OTHER',
            'amount'            => '777.00',
            'date'              => now()->toDateString(),
            'note'              => 'Mess B secret',
            'status'            => 'pending',
        ]);

        $this->actingAs($fxA['resident']->user)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee("value=\"{$fxA['period']->id}\"", false)
            ->assertSee("value=\"{$pastA->id}\"", false)
            ->assertDontSee("value=\"{$fxB['period']->id}\"", false)
            ->assertDontSee('Mess B secret');

        // Cross-mess period_id -> 403.
        $this->actingAs($fxA['resident']->user)
            ->get(route('expenses.index', ['period_id' => $fxB['period']->id]))
            ->assertForbidden();

        // Malformed / non-existent period_id -> 404.
        $this->actingAs($fxA['resident']->user)
            ->get('/expenses?period_id=abc')
            ->assertNotFound();

        $this->actingAs($fxA['resident']->user)
            ->get('/expenses?period_id=99999')
            ->assertNotFound();
    }

    public function test_strict_amount_validation_and_maximum_enforcement(): void
    {
        $fx = $this->createMessFixture('A', true);
        $today = now()->toDateString();

        foreach (['10.123', '-5', 'abc', '1e2', '0.50', '0', '10.', '+10.00', '100000000.00'] as $badAmount) {
            $this->actingAs($fx['resident']->user)
                ->post(route('expenses.store'), [
                    'category' => 'GAS',
                    'amount'   => $badAmount,
                    'date'     => $today,
                ])
                ->assertSessionHasErrors('amount');
        }

        $this->assertSame(0, Expense::count());

        foreach (['1' => '1.00', '10.5' => '10.50', '120.50' => '120.50', '99999999.99' => '99999999.99'] as $input => $expected) {
            $inputStr = (string) $input;
            $this->actingAs($fx['resident']->user)
                ->post(route('expenses.store'), [
                    'category' => 'GAS',
                    'amount'   => $inputStr,
                    'date'     => $today,
                    'note'     => "amt-{$inputStr}",
                ])
                ->assertSessionHas('success');

            $this->assertSame($expected, Expense::where('note', "amt-{$inputStr}")->value('amount'));
        }
    }

    public function test_invalid_and_impossible_dates_are_rejected(): void
    {
        $fx = $this->createMessFixture('A', true);

        foreach (['12/29/2026', 'next monday', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($fx['resident']->user)
                ->post(route('expenses.store'), [
                    'category' => 'WATER',
                    'amount'   => '10.00',
                    'date'     => $badDate,
                ])
                ->assertSessionHasErrors('date');
        }

        $this->assertSame(0, Expense::count());
    }

    public function test_closed_period_blocks_approval_and_rejection(): void
    {
        $fx = $this->createMessFixture('A', true);

        $expense = Expense::create([
            'billing_period_id' => $fx['period']->id,
            'membership_id'     => $fx['resident']->id,
            'category'          => 'ELECTRICITY',
            'amount'            => '100.00',
            'date'              => now()->toDateString(),
            'status'            => 'pending',
        ]);

        $fx['period']->update(['status' => 'closed', 'closed_at' => now()]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.approve', $expense))
            ->assertSessionHas('error', 'This billing period is closed.');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reject', $expense), ['rejection_reason' => 'Too late'])
            ->assertSessionHas('error', 'This billing period is closed.');

        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_double_approval_and_conflicting_transitions_are_rejected(): void
    {
        $fx = $this->createMessFixture('A', true);

        $exp1 = Expense::create([
            'billing_period_id' => $fx['period']->id,
            'membership_id'     => $fx['resident']->id,
            'category'          => 'GAS',
            'amount'            => '50.00',
            'date'              => now()->toDateString(),
            'status'            => 'pending',
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.approve', $exp1))
            ->assertSessionHas('success');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.approve', $exp1))
            ->assertSessionHas('error', 'Only pending expenses can be approved.');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reject', $exp1), ['rejection_reason' => 'Changed mind'])
            ->assertSessionHas('error', 'Only pending expenses can be rejected.');

        $this->assertSame('approved', $exp1->fresh()->status);

        $exp2 = Expense::create([
            'billing_period_id' => $fx['period']->id,
            'membership_id'     => $fx['resident']->id,
            'category'          => 'WATER',
            'amount'            => '30.00',
            'date'              => now()->toDateString(),
            'status'            => 'pending',
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reject', $exp2), ['rejection_reason' => 'Missing receipt'])
            ->assertSessionHas('success');

        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.approve', $exp2))
            ->assertSessionHas('error', 'Only pending expenses can be approved.');

        $this->assertSame('rejected', $exp2->fresh()->status);
        $this->assertSame('Missing receipt', $exp2->fresh()->rejection_reason);
    }

    public function test_resident_and_cross_mess_manager_cannot_approve_or_reject(): void
    {
        $fxA = $this->createMessFixture('A', true);
        $fxB = $this->createMessFixture('B', true);

        $expense = Expense::create([
            'billing_period_id' => $fxA['period']->id,
            'membership_id'     => $fxA['resident']->id,
            'category'          => 'INTERNET',
            'amount'            => '60.00',
            'date'              => now()->toDateString(),
            'status'            => 'pending',
        ]);

        $this->actingAs($fxA['resident']->user)
            ->post(route('expenses.approve', $expense))
            ->assertForbidden();

        $this->actingAs($fxA['resident']->user)
            ->post(route('expenses.reject', $expense), ['rejection_reason' => 'No'])
            ->assertForbidden();

        $this->actingAs($fxB['manager']->user)
            ->post(route('expenses.approve', $expense))
            ->assertForbidden();

        $this->actingAs($fxB['manager']->user)
            ->post(route('expenses.reject', $expense), ['rejection_reason' => 'Cross mess'])
            ->assertForbidden();

        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_f19_repair_expense_creation_remains_functional(): void
    {
        $fx = $this->createMessFixture('A', true);

        $ticket = RepairTicket::report($fx['resident'], [
            'room_id'     => $fx['room']->id,
            'category'    => 'electrical',
            'priority'    => 'normal',
            'description' => 'Light switch sparking in bedroom wall',
        ]);

        $ticket->updateStatus($fx['manager'], ['status' => 'in_progress']);
        $ticket->updateStatus($fx['manager'], ['status' => 'resolved', 'cost' => 250.00]);

        $repairExpense = $ticket->fresh()->expense;
        $this->assertNotNull($repairExpense);
        $this->assertSame('REPAIR', $repairExpense->category);
        $this->assertSame('approved', $repairExpense->status);
        $this->assertSame('250.00', $repairExpense->amount);
        $this->assertSame($fx['period']->id, $repairExpense->billing_period_id);

        $this->actingAs($fx['manager']->user)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('250.00')
            ->assertSee('REPAIR');
    }
}
