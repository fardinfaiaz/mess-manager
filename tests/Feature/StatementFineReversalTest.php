<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\HouseRule;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\Room;
use App\Models\User;
use App\Models\Violation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatementFineReversalTest extends TestCase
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

        $rule = HouseRule::create([
            'mess_id'      => $mess->id,
            'title'        => "Quiet hours {$suffix}",
            'default_fine' => '100.00',
        ]);

        $period = $createCurrentPeriod
            ? BillingPeriod::create([
                'mess_id' => $mess->id,
                'month'   => now()->month,
                'year'    => now()->year,
                'status'  => 'open',
            ])
            : null;

        return compact('mess', 'room', 'manager', 'resident', 'rule', 'period');
    }

    private function createAndPostFine(array $fx, BillingPeriod $period, string $date, string $amount = '100.00'): array
    {
        $res = Violation::record($fx['manager'], $fx['rule']->id, $fx['resident']->id, $date, $amount, 'Noise violation');
        $violation = $res['violation'];
        $this->assertTrue($violation->applyFine($fx['manager']));

        $post = LedgerEntry::postPendingCharges($fx['manager'], $period->id);
        $this->assertSame(1, $post['posted_fines']);

        $violation->refresh();
        $this->assertTrue($violation->fine_posted);

        $fineEntry = LedgerEntry::where('reference_type', 'violation')
            ->where('reference_id', $violation->id)
            ->firstOrFail();

        return [$violation, $fineEntry];
    }

    public function test_unposted_violation_reversal_creates_no_ledger_entry(): void
    {
        $fx = $this->createMessFixture('A', true);

        $rec = Violation::record($fx['manager'], $fx['rule']->id, $fx['resident']->id, now()->toDateString(), '50.00', 'Unposted');
        $violation = $rec['violation'];
        $this->assertTrue($violation->applyFine($fx['manager']));
        $this->assertFalse($violation->fresh()->fine_posted);

        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Waived before posting'])
            ->assertRedirect(route('violations.index'))
            ->assertSessionHas('success');

        $this->assertSame(Violation::STATUS_REVERSED, $violation->fresh()->status);
        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_posted_fine_reversal_in_open_period_creates_one_credit_and_preserves_original_fine(): void
    {
        $fx = $this->createMessFixture('A', true);
        LedgerEntry::recordDepositTransaction($fx['manager'], $fx['resident']->id, LedgerEntry::TYPE_DEPOSIT, '500.00', now()->toDateString(), 'Initial deposit');

        [$violation, $fineEntry] = $this->createAndPostFine($fx, $fx['period'], now()->toDateString(), '100.00');

        // Reversing the posted fine creates one FINE_REVERSAL credit in the SAME open period.
        $this->actingAs($fx['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Mistaken report'])
            ->assertRedirect(route('violations.index'))
            ->assertSessionHas('success');

        $violation->refresh();
        $this->assertSame(Violation::STATUS_REVERSED, $violation->status);
        $this->assertTrue($violation->fine_posted);

        // Original FINE entry preserved untouched.
        $this->assertDatabaseHas('ledger_entries', [
            'id'             => $fineEntry->id,
            'type'           => LedgerEntry::TYPE_FINE,
            'amount'         => '100.00',
            'reference_type' => 'violation',
            'reference_id'   => $violation->id,
        ]);

        // Exactly one compensating credit exists in the original open period.
        $reversal = LedgerEntry::where('reference_type', 'violation_reversal')
            ->where('reference_id', $violation->id)
            ->firstOrFail();

        $this->assertSame(LedgerEntry::TYPE_FINE_REVERSAL, $reversal->type);
        $this->assertSame($fx['period']->id, $reversal->billing_period_id);
        $this->assertSame('100.00', $reversal->amount);
        $this->assertSame($fx['resident']->id, $reversal->membership_id);

        // F3 deposit fund remains completely unchanged (500.00).
        $this->assertSame(50000, LedgerEntry::depositBalanceCents($fx['mess']->id, $fx['resident']->id));
        $this->actingAs($fx['resident']->user)
            ->get(route('deposits.index'))
            ->assertOk()
            ->assertSee('500.00 BDT')
            ->assertDontSee('Fine Reversal');

        // F4 statement shows Fine Reversal Credits (F12) and net balance = 500.00 (deposit untouched, fine offset).
        $this->actingAs($fx['resident']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('Fine Reversal Credits (F12)')
            ->assertSee('100.00')
            ->assertSee('+500.00 BDT')
            ->assertSee('Rule Violation Fine Reversal');
    }

    public function test_repeated_reversal_and_duplicate_reference_constraint_block_duplicate_credits(): void
    {
        $fx = $this->createMessFixture('A', true);
        [$violation] = $this->createAndPostFine($fx, $fx['period'], now()->toDateString(), '75.00');

        $this->assertTrue($violation->reverse($fx['manager'], 'First reversal'));
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_FINE_REVERSAL)->count());

        // Second reversal is blocked cleanly.
        $second = $violation->reverseWithReason($fx['manager'], 'Duplicate attempt');
        $this->assertFalse($second['ok']);
        $this->assertSame(422, $second['status']);
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntry::TYPE_FINE_REVERSAL)->count());

        // DB unique constraint blocks duplicate ('violation_reversal', violation_id).
        $dup = new LedgerEntry();
        $dup->mess_id = $fx['mess']->id;
        $dup->membership_id = $fx['resident']->id;
        $dup->billing_period_id = $fx['period']->id;
        $dup->type = LedgerEntry::TYPE_FINE_REVERSAL;
        $dup->amount = '75.00';
        $dup->entry_date = now()->toDateString();
        $dup->recorded_by_membership_id = $fx['manager']->id;
        $dup->reference_type = 'violation_reversal';
        $dup->reference_id = $violation->id;

        $this->expectException(QueryException::class);
        $dup->save();
    }

    public function test_posted_fine_reversal_in_closed_period_credits_current_open_period(): void
    {
        $fx = $this->createMessFixture('A', true);
        $lastMonth = now()->startOfMonth()->subMonth();
        $closedPeriod = BillingPeriod::create([
            'mess_id' => $fx['mess']->id,
            'month'   => $lastMonth->month,
            'year'    => $lastMonth->year,
            'status'  => 'open',
        ]);

        [$violation, $fineEntry] = $this->createAndPostFine($fx, $closedPeriod, $lastMonth->copy()->day(10)->toDateString(), '120.00');

        // Close last month's period before reversing.
        $closedPeriod->update(['status' => 'closed', 'closed_at' => now()]);

        $this->assertTrue($violation->reverse($fx['manager'], 'Approved post-close waiver'));

        $reversal = LedgerEntry::where('reference_type', 'violation_reversal')
            ->where('reference_id', $violation->id)
            ->firstOrFail();

        // Original FINE stays in the closed period; reversal credit lands in current open period.
        $this->assertSame($closedPeriod->id, $fineEntry->fresh()->billing_period_id);
        $this->assertSame($fx['period']->id, $reversal->billing_period_id);
        $this->assertSame('120.00', $reversal->amount);

        // Closed period statement still shows historical 120.00 Due (no reversal credit inside closed month).
        $this->actingAs($fx['resident']->user)
            ->get(route('statements.index', ['billing_period_id' => $closedPeriod->id]))
            ->assertOk()
            ->assertSee('-120.00 BDT')
            ->assertDontSee('Fine Reversal Credits (F12)');

        // Current open period shows +120.00 Surplus as a credit (Total Charges stays 0.00, never negative).
        $this->actingAs($fx['resident']->user)
            ->get(route('statements.index', ['billing_period_id' => $fx['period']->id]))
            ->assertOk()
            ->assertSee('Fine Reversal Credits (F12)')
            ->assertSee('+120.00 BDT')
            ->assertSee('Total Charges')
            ->assertSee('0.00');
    }

    public function test_closed_original_period_with_no_open_current_period_rolls_back_cleanly(): void
    {
        $fx = $this->createMessFixture('A', false);
        $lastMonth = now()->startOfMonth()->subMonth();
        $closedPeriod = BillingPeriod::create([
            'mess_id' => $fx['mess']->id,
            'month'   => $lastMonth->month,
            'year'    => $lastMonth->year,
            'status'  => 'open',
        ]);

        [$violation] = $this->createAndPostFine($fx, $closedPeriod, $lastMonth->copy()->day(10)->toDateString(), '80.00');
        $closedPeriod->update(['status' => 'closed', 'closed_at' => now()]);

        $res = $violation->reverseWithReason($fx['manager'], 'Attempt with no open period');
        $this->assertFalse($res['ok']);
        $this->assertSame(422, $res['status']);
        $this->assertSame('No open billing period is available to record the fine reversal credit.', $res['error']);

        // Rolled back cleanly: violation stays fine_applied, no reversal entry, no period auto-created.
        $this->assertSame(Violation::STATUS_FINE_APPLIED, $violation->fresh()->status);
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntry::TYPE_FINE_REVERSAL)->count());
        $this->assertSame(1, BillingPeriod::count());
    }

    public function test_missing_original_fine_entry_fails_cleanly_and_rolls_back(): void
    {
        $fx = $this->createMessFixture('A', true);
        $rec = Violation::record($fx['manager'], $fx['rule']->id, $fx['resident']->id, now()->toDateString(), '60.00', 'Orphan');
        $violation = $rec['violation'];
        $violation->applyFine($fx['manager']);

        // Simulate corrupted fine_posted=true without an underlying FINE ledger row.
        Violation::whereKey($violation->id)->update(['fine_posted' => true]);

        $res = $violation->fresh()->reverseWithReason($fx['manager'], 'Try reverse');
        $this->assertFalse($res['ok']);
        $this->assertSame(422, $res['status']);
        $this->assertSame(Violation::STATUS_FINE_APPLIED, $violation->fresh()->status);
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntry::TYPE_FINE_REVERSAL)->count());
    }

    public function test_resident_and_cross_mess_manager_cannot_reverse_posted_fine(): void
    {
        $fxA = $this->createMessFixture('A', true);
        $fxB = $this->createMessFixture('B', true);

        [$violation] = $this->createAndPostFine($fxA, $fxA['period'], now()->toDateString(), '90.00');

        $this->actingAs($fxA['resident']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Self waive'])
            ->assertForbidden();

        $this->actingAs($fxB['manager']->user)
            ->post(route('violations.reverse', $violation), ['reversal_reason' => 'Cross mess'])
            ->assertNotFound();

        $this->assertSame(Violation::STATUS_FINE_APPLIED, $violation->fresh()->status);
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntry::TYPE_FINE_REVERSAL)->count());
    }
}
