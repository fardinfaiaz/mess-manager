<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\HouseRule;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use App\Models\Violation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepositTest extends TestCase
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

        $res1 = $this->createMember($mess, $room, "Alice {$suffix}");
        $res2 = $this->createMember($mess, $room, "Bob {$suffix}");

        $period = $createCurrentPeriod
            ? BillingPeriod::create([
                'mess_id' => $mess->id,
                'month'   => now()->month,
                'year'    => now()->year,
                'status'  => 'open',
            ])
            : null;

        return compact('mess', 'room', 'manager', 'res1', 'res2', 'period');
    }

    private function createMember(Mess $mess, ?Room $room, string $name, string $status = 'active'): Membership
    {
        $user = User::factory()->create(['name' => $name]);

        return Membership::create([
            'user_id'   => $user->id,
            'mess_id'   => $mess->id,
            'room_id'   => $room?->id,
            'role'      => 'resident',
            'status'    => $status,
            'joined_at' => now()->toDateString(),
            'left_at'   => $status === 'left' ? now()->toDateString() : null,
        ]);
    }

    public function test_manager_records_deposit_and_deduction_with_chronological_running_balance(): void
    {
        $fx = $this->createMessFixture('A', true);
        $day1 = now()->startOfMonth()->toDateString();
        $day2 = now()->startOfMonth()->addDay()->toDateString();

        // Record deposit on day 1.
        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '1000.00',
                'entry_date'    => $day1,
                'note'          => 'Initial security deposit',
            ])
            ->assertRedirect(route('deposits.index', ['membership_id' => $fx['res1']->id]))
            ->assertSessionHas('status', 'Recorded deposit of 1000.00 BDT for Alice A.');

        // Record second deposit on day 2.
        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '250.50',
                'entry_date'    => $day2,
                'note'          => 'Top-up deposit',
            ])
            ->assertRedirect(route('deposits.index', ['membership_id' => $fx['res1']->id]))
            ->assertSessionHas('status', 'Recorded deposit of 250.50 BDT for Alice A.');

        // Record deduction on day 2.
        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEDUCTION,
                'amount'        => '300.25',
                'entry_date'    => $day2,
                'note'          => 'Broken kettle replacement',
            ])
            ->assertRedirect(route('deposits.index', ['membership_id' => $fx['res1']->id]))
            ->assertSessionHas('status', 'Recorded authorized deduction of 300.25 BDT for Alice A.');

        $this->assertSame(3, LedgerEntry::count());
        $this->assertSame(95025, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));

        // Verify chronological running balances rendered in UI: 1000.00 -> 1250.50 -> 950.25.
        $this->actingAs($fx['manager']->user)
            ->get(route('deposits.index', ['membership_id' => $fx['res1']->id]))
            ->assertOk()
            ->assertSeeInOrder(['+1000.00', '1000.00', '+250.50', '1250.50', '-300.25', '950.25'])
            ->assertSee('950.25 BDT')
            ->assertSee('Total Deposited:')
            ->assertSee('1250.50 BDT')
            ->assertSee('300.25 BDT');
    }

    public function test_excessive_deduction_is_rejected_and_balance_remains_unchanged(): void
    {
        $fx = $this->createMessFixture('A', true);
        $today = now()->toDateString();

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '750.00',
                'entry_date'    => $today,
            ])
            ->assertSessionHas('status');

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEDUCTION,
                'amount'        => '750.01',
                'entry_date'    => $today,
                'note'          => 'Over balance by 1 paisa',
            ])
            ->assertSessionHasErrors('amount');

        $this->assertSame(1, LedgerEntry::count());
        $this->assertSame(75000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));
    }

    public function test_invalid_amounts_and_blank_deduction_note_are_rejected(): void
    {
        $fx = $this->createMessFixture('A', true);
        $today = now()->toDateString();

        // Seed balance so deduction validation reaches note check rather than balance check.
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEPOSIT, '500.00', $today);

        foreach (['0', '0.00', '-50', 'abc', '10.123', '1e2', '+10.00', '10.', '100000000.00'] as $badAmount) {
            $this->actingAs($fx['manager']->user)
                ->post(route('deposits.store'), [
                    'membership_id' => $fx['res1']->id,
                    'type'          => LedgerEntry::TYPE_DEPOSIT,
                    'amount'        => $badAmount,
                    'entry_date'    => $today,
                ])
                ->assertSessionHasErrors('amount');
        }

        // Blank and whitespace-only deduction note rejected.
        foreach (['', '   '] as $blankNote) {
            $this->actingAs($fx['manager']->user)
                ->post(route('deposits.store'), [
                    'membership_id' => $fx['res1']->id,
                    'type'          => LedgerEntry::TYPE_DEDUCTION,
                    'amount'        => '10.00',
                    'entry_date'    => $today,
                    'note'          => $blankNote,
                ])
                ->assertSessionHasErrors('note');
        }

        // Invalid transaction type and impossible date rejected.
        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_PAYMENT,
                'amount'        => '10.00',
                'entry_date'    => $today,
            ])
            ->assertSessionHasErrors('type');

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '10.00',
                'entry_date'    => '2026-02-31',
            ])
            ->assertSessionHasErrors('entry_date');

        $this->assertSame(1, LedgerEntry::count());
        $this->assertSame(50000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));
    }

    public function test_resident_cannot_record_transactions_or_view_other_residents_deposits(): void
    {
        $fx = $this->createMessFixture('A', true);
        $today = now()->toDateString();

        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEPOSIT, '1000.00', $today, 'Alice secret deposit');
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res2']->id, LedgerEntry::TYPE_DEPOSIT, '400.00', $today, 'Bob private deposit');

        // Resident cannot POST deposit or deduction -> 403.
        $this->actingAs($fx['res1']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '50.00',
                'entry_date'    => $today,
            ])
            ->assertForbidden();

        // Resident sees only own data; spoofed membership_id is ignored.
        $this->actingAs($fx['res1']->user)
            ->get(route('deposits.index', ['membership_id' => $fx['res2']->id]))
            ->assertOk()
            ->assertSee('My Current Deposit Balance')
            ->assertSee('1000.00 BDT')
            ->assertSee('Alice secret deposit')
            ->assertDontSee('Bob private deposit')
            ->assertDontSee('400.00')
            ->assertDontSee('Record Deposit / Authorized Deduction')
            ->assertDontSee('Resident Deposit Balances');

        $this->assertSame(2, LedgerEntry::count());
    }

    public function test_cross_mess_manager_cannot_view_or_mutate_other_mess_records(): void
    {
        $fxA = $this->createMessFixture('A', true);
        $fxB = $this->createMessFixture('B', true);
        $today = now()->toDateString();

        LedgerEntry::recordDepositTransaction($fxA['manager'], $fxA['res1']->id, LedgerEntry::TYPE_DEPOSIT, '900.00', $today, 'Mess A secret');

        // Cross-mess GET ignores Mess A membership_id and shows only Mess B.
        $this->actingAs($fxB['manager']->user)
            ->get(route('deposits.index', ['membership_id' => $fxA['res1']->id]))
            ->assertOk()
            ->assertSee('0.00 BDT')
            ->assertDontSee('Alice A')
            ->assertDontSee('Mess A secret')
            ->assertDontSee('900.00');

        // Cross-mess POST rejected with 404.
        $this->actingAs($fxB['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fxA['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '100.00',
                'entry_date'    => $today,
            ])
            ->assertNotFound();

        $this->assertSame(1, LedgerEntry::count());
        $this->assertSame(90000, LedgerEntry::depositBalanceCents($fxA['mess']->id, $fxA['res1']->id));
    }

    public function test_inactive_target_membership_is_rejected(): void
    {
        $fx = $this->createMessFixture('A', true);
        $departed = $this->createMember($fx['mess'], $fx['room'], 'Departed A', 'left');

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $departed->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '100.00',
                'entry_date'    => now()->toDateString(),
            ])
            ->assertSessionHasErrors('membership_id');

        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_closed_billing_period_rejects_deposit_and_deduction(): void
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

        // Seed open-period balance so deduction test targets the closed-period guard.
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEPOSIT, '500.00', now()->toDateString());
        $closedDate = $lastMonth->copy()->day(10)->toDateString();

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '100.00',
                'entry_date'    => $closedDate,
            ])
            ->assertSessionHasErrors('entry_date');

        $this->actingAs($fx['manager']->user)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEDUCTION,
                'amount'        => '50.00',
                'entry_date'    => $closedDate,
                'note'          => 'Closed period attempt',
            ])
            ->assertSessionHasErrors('entry_date');

        $this->assertSame(1, LedgerEntry::count());
        $this->assertSame(50000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));
    }

    public function test_deposit_fund_is_unaffected_by_payment_fine_reversal_and_reimbursement_entries(): void
    {
        $fx = $this->createMessFixture('A', true);
        $today = now()->toDateString();

        // F3 deposit (600.00) and deduction (100.00) => 500.00 deposit balance.
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEPOSIT, '600.00', $today, 'Security deposit');
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['res1']->id, LedgerEntry::TYPE_DEDUCTION, '100.00', $today, 'Key replacement');

        // F4 PAYMENT (200.00).
        LedgerEntry::recordPayment($fx['manager'], $fx['res1']->id, $fx['period']->id, '200.00', $today, 'Bill payment');

        // F12 FINE (80.00) posted and reversed (FINE_REVERSAL 80.00).
        $rule = HouseRule::create([
            'mess_id'      => $fx['mess']->id,
            'title'        => 'Noise rule',
            'default_fine' => '80.00',
        ]);
        $violation = Violation::record($fx['manager'], $rule->id, $fx['res1']->id, $today, '80.00')['violation'];
        $violation->applyFine($fx['manager']);
        LedgerEntry::postPendingCharges($fx['manager'], $fx['period']->id);
        $violation->fresh()->reverse($fx['manager'], 'Waived');

        // F2 REIMBURSEMENT (150.00).
        $oopExpense = Expense::create([
            'billing_period_id'  => $fx['period']->id,
            'membership_id'      => $fx['res1']->id,
            'category'           => 'ELECTRICITY',
            'amount'             => '150.00',
            'date'               => $today,
            'paid_out_of_pocket' => true,
            'status'             => 'approved',
        ]);
        LedgerEntry::recordExpenseReimbursement($fx['manager'], $oopExpense->id);

        // Total ledger rows = 2 (F3) + 1 (PAYMENT) + 2 (FINE + FINE_REVERSAL) + 1 (REIMBURSEMENT) = 6.
        $this->assertSame(6, LedgerEntry::count());
        $this->assertSame(50000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['res1']->id));

        $this->actingAs($fx['res1']->user)
            ->get(route('deposits.index'))
            ->assertOk()
            ->assertSee('500.00 BDT')
            ->assertSee('Security deposit')
            ->assertSee('Key replacement')
            ->assertDontSee('Bill payment')
            ->assertDontSee('Rule Violation Fine')
            ->assertDontSee('Out-of-Pocket Reimbursement');
    }

    public function test_stale_demoted_manager_and_user_without_mess_are_rejected(): void
    {
        $fx = $this->createMessFixture('A', true);
        $staleManager = clone $fx['manager'];
        Membership::whereKey($fx['manager']->id)->update(['role' => 'resident']);

        $result = LedgerEntry::recordDepositTransaction(
            $staleManager,
            $fx['res1']->id,
            LedgerEntry::TYPE_DEPOSIT,
            '100.00',
            now()->toDateString()
        );
        $this->assertSame(403, $result['status']);
        $this->assertNull($result['entry']);

        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->get(route('deposits.index'))
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('deposits.store'), [
                'membership_id' => $fx['res1']->id,
                'type'          => LedgerEntry::TYPE_DEPOSIT,
                'amount'        => '100.00',
                'entry_date'    => now()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertSame(0, LedgerEntry::count());
    }
}
