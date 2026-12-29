<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\ExpenseShare;
use App\Models\GuestMeal;
use App\Models\HouseRule;
use App\Models\LedgerEntry;
use App\Models\MealEntry;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use App\Models\Violation;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatementTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createMessFixture(string $suffix = 'A', ?string $joinedAt = null): array
    {
        $joined = $joinedAt ?? now()->toDateString();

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
            'joined_at' => $joined,
        ]);

        $res1 = $this->createMember($mess, $room, "Alice {$suffix}", $joined);
        $res2 = $this->createMember($mess, $room, "Bob {$suffix}", $joined);

        $period = BillingPeriod::create([
            'mess_id' => $mess->id,
            'month'   => now()->month,
            'year'    => now()->year,
            'status'  => 'open',
        ]);

        $rule = HouseRule::create([
            'mess_id'      => $mess->id,
            'title'        => "Quiet hours {$suffix}",
            'default_fine' => '50.00',
        ]);

        return compact('mess', 'room', 'manager', 'res1', 'res2', 'period', 'rule');
    }

    private function createMember(Mess $mess, ?Room $room, string $name, string $joinedAt): Membership
    {
        $user = User::factory()->create(['name' => $name]);

        return Membership::create([
            'user_id'   => $user->id,
            'mess_id'   => $mess->id,
            'room_id'   => $room?->id,
            'role'      => 'resident',
            'status'    => 'active',
            'joined_at' => $joinedAt,
        ]);
    }

    public function test_full_cross_module_financial_reconciliation_in_exact_paisa(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $fx = $this->createMessFixture('A', '2026-12-10');
        $today = '2026-12-10';

        // F5 Meals (1 day x 3 slots = 3 base units each):
        //   Manager A: 3 units
        //   Alice A:   3 - 1 OFF (breakfast) + 1 guest (lunch) = 3 units
        //   Bob A:     3 + 2 guests (dinner) = 5 units
        //   Total:     11 meal units
        MealEntry::create(['membership_id' => $fx['res1']->id, 'date' => $today, 'slot' => 'breakfast', 'is_on' => false]);
        GuestMeal::create(['membership_id' => $fx['res1']->id, 'date' => $today, 'slot' => 'lunch', 'count' => 1]);
        GuestMeal::create(['membership_id' => $fx['res2']->id, 'date' => $today, 'slot' => 'dinner', 'count' => 2]);

        // F2 Expenses:
        //   Approved BAZAR 220.00 -> feeds F7 (220.00 / 11 = 20.00/unit)
        //   Pending BAZAR  500.00 -> excluded from F7
        //   Approved GAS    60.00 -> unallocated, excluded from F7
        //   Approved ELECTRICITY 100.00 (Alice OOP) -> allocated via F6 & reimbursed via F2
        Expense::create(['billing_period_id' => $fx['period']->id, 'membership_id' => $fx['res1']->id, 'category' => 'BAZAR', 'amount' => '220.00', 'date' => $today, 'status' => 'approved']);
        Expense::create(['billing_period_id' => $fx['period']->id, 'membership_id' => $fx['res1']->id, 'category' => 'BAZAR', 'amount' => '500.00', 'date' => $today, 'status' => 'pending']);
        Expense::create(['billing_period_id' => $fx['period']->id, 'membership_id' => $fx['res2']->id, 'category' => 'GAS', 'amount' => '60.00', 'date' => $today, 'status' => 'approved']);
        $electricity = Expense::create(['billing_period_id' => $fx['period']->id, 'membership_id' => $fx['res1']->id, 'category' => 'ELECTRICITY', 'amount' => '100.00', 'date' => $today, 'paid_out_of_pocket' => true, 'status' => 'approved']);

        // F7 Meal-rate snapshot (220.00 / 11 = 20.00 BDT).
        $this->actingAs($fx['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fx['period']->id])
            ->assertSessionHas('success', 'Meal rate snapshot saved: 20.00 BDT per meal.');

        // F6 Allocate ELECTRICITY 100.00 equally between Alice & Bob (50.00 each, manager excluded).
        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $electricity->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHas('success');

        // F3 Deposits & deductions:
        //   Alice: 500.00 - 100.00 = 400.00
        //   Bob:   200.00
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEPOSIT, '500.00', $today);
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEDUCTION, '100.00', $today, 'Broken glass');
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res2']->id, LedgerEntry::TYPE_DEPOSIT, '200.00', $today);

        // F12 Violations: Alice gets two applied fines (50.00 + 30.00) posted via F4 then reversed.
        $v1 = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, $today, '50.00')['violation'];
        $v1->applyFine($fx['manager']);
        $v2 = Violation::record($fx['manager'], $fx['rule']->id, $fx['res1']->id, $today, '30.00')['violation'];
        $v2->applyFine($fx['manager']);

        // F4 Post pending charges (2 F6 shares + 2 F12 fines).
        $this->actingAs($fx['manager']->user)
            ->post(route('statements.post-charges'), ['billing_period_id' => $fx['period']->id])
            ->assertRedirect(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertSessionHas('status', 'Posted 2 expense share(s) and 2 violation fine(s) to the ledger.');

        // Repeated post-charges is idempotent (0 shares, 0 fines).
        $this->actingAs($fx['manager']->user)
            ->post(route('statements.post-charges'), ['billing_period_id' => $fx['period']->id])
            ->assertSessionHas('status', 'Posted 0 expense share(s) and 0 violation fine(s) to the ledger.');

        // Reverse both posted fines for Alice (FINE_REVERSAL: 50.00 + 30.00 = 80.00 credit).
        $this->assertTrue($v1->fresh()->reverse($fx['manager'], 'Waived 1'));
        $this->assertTrue($v2->fresh()->reverse($fx['manager'], 'Waived 2'));

        // Add one eligible unposted fine for Bob (40.00).
        $v3 = Violation::record($fx['manager'], $fx['rule']->id, $fx['res2']->id, $today, '40.00')['violation'];
        $v3->applyFine($fx['manager']);

        // F2 Reimburse Alice's OOP electricity expense (100.00 credit).
        $this->actingAs($fx['manager']->user)
            ->post(route('expenses.reimburse', $electricity))
            ->assertSessionHas('success');

        // F4 Record bill payment for Bob (75.00 credit).
        $this->actingAs($fx['manager']->user)
            ->post(route('statements.payments.store'), [
                'billing_period_id' => $fx['period']->id,
                'membership_id'     => $fx['res2']->id,
                'amount'            => '75.00',
                'entry_date'        => $today,
                'note'              => 'bKash Trx123',
            ])
            ->assertRedirect(route('statements.index', [
                'billing_period_id' => $fx['period']->id,
                'membership_id'     => $fx['res2']->id,
            ]))
            ->assertSessionHas('status', 'Recorded payment of 75.00 BDT for Bob A (December 2026).');

        // Expected exact integer-paisa balances:
        //   Manager A: 0 - 60.00 = -60.00 (Due)
        //   Alice A:   (400.00 deposit + 80.00 fine rev + 100.00 OOP) - (60.00 meal + 50.00 share + 80.00 fine)
        //            = 580.00 - 190.00 = +390.00 (Surplus)
        //   Bob A:     (200.00 deposit + 75.00 payment) - (100.00 meal + 50.00 share + 40.00 unposted fine)
        //            = 275.00 - 190.00 = +85.00 (Surplus)
        //   Mess Total: 855.00 credits - 440.00 charges = +415.00 (-60.00 + 390.00 + 85.00)
        $this->assertSame(0, ExpenseShare::where('posted', false)->count());
        $this->assertSame(2, ExpenseShare::where('posted', true)->count());

        // Verify F3 deposit funds remain completely untouched by PAYMENT, FINE_REVERSAL, and REIMBURSEMENT.
        $this->assertSame(40000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));
        $this->assertSame(20000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res2']->id));

        // Check Manager A's statement + mess-wide totals.
        $this->actingAs($fx['manager']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('Approved Bazar (F2): <strong>220.00 BDT</strong>', false)
            ->assertSee('Total Meal Units (F5): <strong>11</strong>', false)
            ->assertSee('Meal Rate (F7): <strong>20.00 BDT</strong>', false)
            ->assertSee('-60.00 BDT')
            ->assertSee('+390.00')
            ->assertSee('+85.00')
            ->assertSee('+415.00')
            ->assertSee('80.00 BDT')
            ->assertSee('100.00 BDT')
            ->assertDontSee('Post Pending Charges (2 share(s)');

        // Check Alice A's statement (credits = 580.00, charges = 190.00, net = +390.00).
        $this->actingAs($fx['res1']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('+390.00 BDT')
            ->assertSee('Credits (580.00)')
            ->assertSee('Charges (190.00)')
            ->assertSee('Fine Reversal Credits (F12)')
            ->assertSee('Out-of-Pocket Reimbursements (F2)')
            ->assertSee('Cumulative Deposit Fund Balance: <strong>400.00 BDT</strong>', false);

        // Check Bob A's statement (credits = 275.00, charges = 190.00 incl. 40.00 unposted fine, net = +85.00).
        $this->actingAs($fx['res2']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('+85.00 BDT')
            ->assertSee('Credits (275.00)')
            ->assertSee('Charges (190.00)')
            ->assertSee('Includes 40.00 unposted')
            ->assertSee('Cumulative Deposit Fund Balance: <strong>200.00 BDT</strong>', false);
    }

    public function test_posting_f6_shares_does_not_double_count_or_create_ledger_share_rows(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $fx = $this->createMessFixture('A', '2026-12-10');
        $expense = Expense::create([
            'billing_period_id' => $fx['period']->id,
            'membership_id'     => $fx['res1']->id,
            'category'          => 'ELECTRICITY',
            'amount'            => '100.00',
            'date'              => '2026-12-10',
            'status'            => 'approved',
        ]);

        $this->actingAs($fx['manager']->user)
            ->post(route('expense-allocations.confirm'), [
                'expense_id'      => $expense->id,
                'scope'           => 'selected_residents',
                'method'          => 'equal',
                'include_manager' => '0',
                'membership_ids'  => [$fx['res1']->id, $fx['res2']->id],
            ])
            ->assertSessionHas('success');

        // Before posting: Alice owes -50.00.
        $this->actingAs($fx['res1']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('-50.00 BDT')
            ->assertSee('Pending posting');

        // Post pending charges.
        $this->actingAs($fx['manager']->user)
            ->post(route('statements.post-charges'), ['billing_period_id' => $fx['period']->id])
            ->assertSessionHas('status', 'Posted 2 expense share(s) and 0 violation fine(s) to the ledger.');

        // Zero ledger_entries rows created for shares, and balance remains exactly -50.00 (no double counting).
        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(2, ExpenseShare::where('posted', true)->count());

        $this->actingAs($fx['res1']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('-50.00 BDT')
            ->assertSee('Posted')
            ->assertDontSee('Pending posting');
    }

    public function test_payment_validation_and_closed_period_protection(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $fx = $this->createMessFixture('A', '2026-12-10');
        $today = '2026-12-10';

        foreach (['0', '0.00', '-50', 'abc', '10.123', '1e2', '+10.00', '10.', '100000000.00'] as $badAmount) {
            $this->actingAs($fx['manager']->user)
                ->post(route('statements.payments.store'), [
                    'billing_period_id' => $fx['period']->id,
                    'membership_id'     => $fx['res1']->id,
                    'amount'            => $badAmount,
                    'entry_date'        => $today,
                ])
                ->assertSessionHasErrors('amount');
        }

        // Impossible payment date rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('statements.payments.store'), [
                'billing_period_id' => $fx['period']->id,
                'membership_id'     => $fx['res1']->id,
                'amount'            => '50.00',
                'entry_date'        => '2026-02-31',
            ])
            ->assertSessionHasErrors('entry_date');

        $this->assertSame(0, LedgerEntry::count());

        // Close billing period -> both payments and post-charges are rejected.
        $fx['period']->update(['status' => 'closed', 'closed_at' => now()]);

        $this->actingAs($fx['manager']->user)
            ->post(route('statements.payments.store'), [
                'billing_period_id' => $fx['period']->id,
                'membership_id'     => $fx['res1']->id,
                'amount'            => '50.00',
                'entry_date'        => $today,
            ])
            ->assertSessionHasErrors('billing_period_id');

        $this->actingAs($fx['manager']->user)
            ->post(route('statements.post-charges'), [
                'billing_period_id' => $fx['period']->id,
            ])
            ->assertSessionHasErrors('billing_period_id');

        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_resident_privacy_cross_mess_isolation_and_rbac(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $fxA = $this->createMessFixture('A', '2026-12-10');
        $fxB = $this->createMessFixture('B', '2026-12-10');
        $today = '2026-12-10';

        LedgerEntry::recordPayment($fxA['manager'], $fxA['res1']->id, $fxA['period']->id, '111.00', $today, 'Alice secret payment');
        LedgerEntry::recordPayment($fxA['manager'], $fxA['res2']->id, $fxA['period']->id, '222.00', $today, 'Bob secret payment');
        LedgerEntry::recordPayment($fxB['manager'], $fxB['res1']->id, $fxB['period']->id, '333.00', $today, 'Mess B payment');

        // Resident sees only own statement; spoofed membership_id & cross-mess billing_period_id do not leak data.
        $this->actingAs($fxA['res1']->user)
            ->get(route('statements.index', [
                'billing_period_id' => $fxB['period']->id,
                'membership_id'     => $fxA['res2']->id,
            ]))
            ->assertOk()
            ->assertSee('Alice secret payment')
            ->assertDontSee('Bob secret payment')
            ->assertDontSee('Mess B payment')
            ->assertDontSee('Record Bill Payment')
            ->assertDontSee('All Residents');

        // Resident cannot record payments or post charges -> 403.
        $this->actingAs($fxA['res1']->user)
            ->post(route('statements.payments.store'), [
                'billing_period_id' => $fxA['period']->id,
                'membership_id'     => $fxA['res1']->id,
                'amount'            => '10.00',
                'entry_date'        => $today,
            ])
            ->assertForbidden();

        $this->actingAs($fxA['res1']->user)
            ->post(route('statements.post-charges'), [
                'billing_period_id' => $fxA['period']->id,
            ])
            ->assertForbidden();

        // Cross-mess manager cannot view Mess A data (falls back safely to Mess B) or mutate Mess A (404).
        $this->actingAs($fxB['manager']->user)
            ->get(route('statements.index', [
                'billing_period_id' => $fxA['period']->id,
                'membership_id'     => $fxA['res1']->id,
            ]))
            ->assertOk()
            ->assertDontSee('Alice secret payment')
            ->assertDontSee('Bob secret payment');

        $this->actingAs($fxB['manager']->user)
            ->post(route('statements.payments.store'), [
                'billing_period_id' => $fxA['period']->id,
                'membership_id'     => $fxA['res1']->id,
                'amount'            => '10.00',
                'entry_date'        => $today,
            ])
            ->assertNotFound();

        $this->actingAs($fxB['manager']->user)
            ->post(route('statements.post-charges'), [
                'billing_period_id' => $fxA['period']->id,
            ])
            ->assertNotFound();

        // User without active mess gets 403.
        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->get(route('statements.index'))
            ->assertForbidden();
    }
}
