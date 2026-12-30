<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Expense;
use App\Models\GuestMeal;
use App\Models\MealEntry;
use App\Models\MealRateRecord;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MealRateTest extends TestCase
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

        $manager = Membership::create([
            'user_id'   => $managerUser->id,
            'mess_id'   => $mess->id,
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => $joined,
        ]);

        $res1 = $this->createMember($mess, "Alice {$suffix}", 'active', $joined);
        $res2 = $this->createMember($mess, "Bob {$suffix}", 'active', $joined);

        $period = BillingPeriod::create([
            'mess_id' => $mess->id,
            'month'   => now()->month,
            'year'    => now()->year,
            'status'  => 'open',
        ]);

        return compact('mess', 'manager', 'res1', 'res2', 'period');
    }

    private function createMember(
        Mess $mess,
        string $name,
        string $status = 'active',
        ?string $joinedAt = null,
        ?string $leftAt = null
    ): Membership {
        $user = User::factory()->create(['name' => $name]);

        return Membership::create([
            'user_id'   => $user->id,
            'mess_id'   => $mess->id,
            'role'      => 'resident',
            'status'    => $status,
            'joined_at' => $joinedAt ?? now()->toDateString(),
            'left_at'   => $leftAt,
        ]);
    }

    private function createExpense(
        BillingPeriod $period,
        Membership $member,
        string $category,
        string $amount,
        string $status
    ): Expense {
        return Expense::create([
            'billing_period_id' => $period->id,
            'membership_id'     => $member->id,
            'category'          => $category,
            'amount'            => $amount,
            'date'              => Carbon::create($period->year, $period->month, 1)->toDateString(),
            'status'            => $status,
        ]);
    }

    public function test_only_approved_bazar_expenses_for_the_selected_period_and_mess_count(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $fxA = $this->createMessFixture('A', '2026-12-10');
        $fxB = $this->createMessFixture('B', '2026-12-10');

        $otherPeriodA = BillingPeriod::create([
            'mess_id' => $fxA['mess']->id,
            'month'   => 11,
            'year'    => 2026,
            'status'  => 'open',
        ]);

        // Included: approved BAZAR in Mess A Dec 2026 (250.00 + 50.00 = 300.00).
        $this->createExpense($fxA['period'], $fxA['res1'], 'BAZAR', '250.00', 'approved');
        $this->createExpense($fxA['period'], $fxA['res2'], 'BAZAR', '50.00', 'approved');

        // Excluded: pending BAZAR, rejected BAZAR, approved utility/repair, other period, other mess.
        $this->createExpense($fxA['period'], $fxA['res1'], 'BAZAR', '999.00', 'pending');
        $this->createExpense($fxA['period'], $fxA['res1'], 'BAZAR', '888.00', 'rejected');
        $this->createExpense($fxA['period'], $fxA['res1'], 'ELECTRICITY', '777.00', 'approved');
        $this->createExpense($fxA['period'], $fxA['res1'], 'REPAIR', '666.00', 'approved');
        $this->createExpense($otherPeriodA, $fxA['res1'], 'BAZAR', '555.00', 'approved');
        $this->createExpense($fxB['period'], $fxB['res1'], 'BAZAR', '444.00', 'approved');

        // 3 active members (Manager A + Alice A + Bob A) x 3 slots x 1 day = 9 meal units.
        // 300.00 / 9 = 33.3333... -> rounded to 33.33.
        $this->assertSame(300.0, $fxA['period']->totalBazarExpense());
        $this->assertSame(9, $fxA['period']->totalMealUnits());

        $this->actingAs($fxA['manager']->user)
            ->get(route('meal-rate.index', ['period_id' => $fxA['period']->id]))
            ->assertOk()
            ->assertSee('300.00 BDT')
            ->assertSee('Chargeable Meal Units: <strong>9</strong>', false)
            ->assertSee('33.33 BDT');
    }

    public function test_meal_units_account_for_three_slots_off_toggles_guest_meals_and_member_dates(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');
        $fx = $this->createMessFixture('A', '2026-12-01');
        // Active members from Dec 1..3 (Manager + Alice + Bob) = 3 members x 3 days x 3 slots = 27.

        // Left member who stayed Dec 1..2 only = 2 days x 3 slots = 6.
        $leftMember = $this->createMember($fx['mess'], 'Departed A', 'left', '2026-12-01', '2026-12-02');

        // Left member with left_at = null is excluded from totalMealUnits() (0 units).
        $this->createMember($fx['mess'], 'Inactive A', 'left', '2026-12-01', null);

        // Two OFF toggles for Alice (Dec 1 breakfast, Dec 2 lunch) => -2.
        MealEntry::create(['membership_id' => $fx['res1']->id, 'date' => '2026-12-01', 'slot' => 'breakfast', 'is_on' => false]);
        MealEntry::create(['membership_id' => $fx['res1']->id, 'date' => '2026-12-02', 'slot' => 'lunch', 'is_on' => false]);

        // One ON entry does not subtract.
        MealEntry::create(['membership_id' => $fx['res2']->id, 'date' => '2026-12-01', 'slot' => 'dinner', 'is_on' => true]);

        // Two separate guest meal bookings on the same date & slot (both sum per current implementation): 2 + 3 = +5.
        GuestMeal::create(['membership_id' => $fx['res1']->id, 'date' => '2026-12-02', 'slot' => 'lunch', 'count' => 2]);
        GuestMeal::create(['membership_id' => $fx['res1']->id, 'date' => '2026-12-02', 'slot' => 'lunch', 'count' => 3]);

        // Guest meal for left member within window = +1.
        GuestMeal::create(['membership_id' => $leftMember->id, 'date' => '2026-12-02', 'slot' => 'dinner', 'count' => 1]);

        // Expected total: 27 (3 active incl. manager) + 6 (left Dec 1-2) - 2 (OFF) + 5 + 1 (guests) = 37 units.
        $this->assertSame(37, $fx['period']->totalMealUnits());
    }

    public function test_rate_calculation_rounding_zero_bazar_and_zero_meal_units(): void
    {
        // Case 1: Zero BAZAR with positive meal units => 0.00.
        Carbon::setTestNow('2026-12-05 12:00:00');
        $fx = $this->createMessFixture('A', '2026-12-05');
        $this->assertSame(0.0, $fx['period']->totalBazarExpense());
        $this->assertSame(9, $fx['period']->totalMealUnits());

        $recordZero = MealRateRecord::recalculateFor($fx['period']);
        $this->assertSame('0.00', $recordZero->rate);

        // Case 2: Non-zero fractional rounding (100.00 / 9 = 11.111... -> 11.11; 200.00 / 9 = 22.222... -> 22.22; 100.00 / 3 = 33.33).
        $this->createExpense($fx['period'], $fx['res1'], 'BAZAR', '100.00', 'approved');
        $this->assertSame('11.11', MealRateRecord::recalculateFor($fx['period'])->rate);

        $this->createExpense($fx['period'], $fx['res1'], 'BAZAR', '5.00', 'approved');
        // 105.00 / 9 = 11.6666... -> 11.67 (half-up rounding to 2 decimals).
        $this->assertSame('11.67', MealRateRecord::recalculateFor($fx['period'])->rate);

        // Case 3: Future billing period => 0 meal units, no division by zero, rate = 0.00.
        $futurePeriod = BillingPeriod::create([
            'mess_id' => $fx['mess']->id,
            'month'   => 1,
            'year'    => 2027,
            'status'  => 'open',
        ]);
        $this->createExpense($futurePeriod, $fx['res1'], 'BAZAR', '500.00', 'approved');

        $this->assertSame(0, $futurePeriod->totalMealUnits());
        $futureRecord = MealRateRecord::recalculateFor($futurePeriod);
        $this->assertSame('500.00', $futureRecord->bazar_total);
        $this->assertSame(0, $futureRecord->meal_units);
        $this->assertSame('0.00', $futureRecord->rate);
        // Clamped to start of future period (2027-01-01).
        $this->assertSame('2027-01-01', $futureRecord->date->toDateString());
    }

    public function test_snapshot_same_day_upsert_different_days_clamping_and_unique_constraint(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $fx = $this->createMessFixture('A', '2026-12-10');
        $this->createExpense($fx['period'], $fx['res1'], 'BAZAR', '90.00', 'approved');

        // First save on Dec 10: 90 / 9 = 10.00.
        $this->actingAs($fx['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fx['period']->id])
            ->assertRedirect(route('meal-rate.index', ['period_id' => $fx['period']->id]))
            ->assertSessionHas('success', 'Meal rate snapshot saved: 10.00 BDT per meal.');

        $this->assertSame(1, MealRateRecord::count());
        $firstId = MealRateRecord::firstOrFail()->id;

        // Same-day recalculation after adding BAZAR updates the EXISTING row (no duplicate).
        $this->createExpense($fx['period'], $fx['res1'], 'BAZAR', '90.00', 'approved');
        $this->actingAs($fx['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fx['period']->id])
            ->assertSessionHas('success', 'Meal rate snapshot saved: 20.00 BDT per meal.');

        $this->assertSame(1, MealRateRecord::count());
        $updated = MealRateRecord::firstOrFail();
        $this->assertSame($firstId, $updated->id);
        $this->assertSame('2026-12-10', $updated->date->toDateString());
        $this->assertSame('180.00', $updated->bazar_total);
        $this->assertSame('20.00', $updated->rate);

        // Next day creates a second snapshot row (180 / 18 = 10.00).
        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->actingAs($fx['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fx['period']->id])
            ->assertSessionHas('success', 'Meal rate snapshot saved: 10.00 BDT per meal.');

        $this->assertSame(2, MealRateRecord::count());

        // After month ends (2027-01-05), snapshot date clamps to month end (2026-12-31).
        Carbon::setTestNow('2027-01-05 10:00:00');
        $clampedPast = MealRateRecord::recalculateFor($fx['period']);
        $this->assertSame('2026-12-31', $clampedPast->date->toDateString());
        $this->assertSame(3, MealRateRecord::count());

        // DB unique constraint blocks duplicate (billing_period_id, date).
        $this->expectException(QueryException::class);
        MealRateRecord::create([
            'billing_period_id' => $fx['period']->id,
            'date'              => '2026-12-10',
            'bazar_total'       => '100.00',
            'meal_units'        => 10,
            'rate'              => '10.00',
        ]);
    }

    public function test_authorization_cross_mess_isolation_closed_period_and_invalid_period_ids(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $fxA = $this->createMessFixture('A', '2026-12-10');
        $fxB = $this->createMessFixture('B', '2026-12-10');

        // Active resident can view own mess meal rate, cannot see recalculate button, cannot POST recalculate.
        $this->actingAs($fxA['res1']->user)
            ->get(route('meal-rate.index'))
            ->assertOk()
            ->assertSee('Dynamic Meal Rate')
            ->assertDontSee('Recalculate &amp; Save Snapshot', false);

        $this->actingAs($fxA['res1']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fxA['period']->id])
            ->assertForbidden();

        // Cross-mess access blocked (403) on both view and recalculate.
        $this->actingAs($fxB['manager']->user)
            ->get(route('meal-rate.index', ['period_id' => $fxA['period']->id]))
            ->assertForbidden();

        $this->actingAs($fxB['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fxA['period']->id])
            ->assertForbidden();

        // Closed period rejects recalculation and hides button.
        $fxA['period']->update(['status' => 'closed', 'closed_at' => now()]);
        $this->actingAs($fxA['manager']->user)
            ->get(route('meal-rate.index', ['period_id' => $fxA['period']->id]))
            ->assertOk()
            ->assertDontSee('Recalculate &amp; Save Snapshot', false);

        $this->actingAs($fxA['manager']->user)
            ->post(route('meal-rate.recalculate'), ['billing_period_id' => $fxA['period']->id])
            ->assertSessionHas('error', 'Closed billing periods are read-only.');

        $this->assertSame(0, MealRateRecord::count());

        // Invalid, zero, negative, and non-scalar period IDs return 404.
        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id=99999')
            ->assertNotFound();

        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id=abc')
            ->assertNotFound();

        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id=0')
            ->assertNotFound();

        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id=-1')
            ->assertNotFound();

        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id[]=99999')
            ->assertNotFound();

        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id[]=')
            ->assertNotFound();

        // Valid explicit positive period ID still works, and cross-mess access remains 403.
        $this->actingAs($fxA['manager']->user)
            ->get(route('meal-rate.index', ['period_id' => $fxA['period']->id]))
            ->assertOk()
            ->assertSee('Dynamic Meal Rate');

        $this->actingAs($fxA['manager']->user)
            ->get(route('meal-rate.index', ['period_id' => $fxB['period']->id]))
            ->assertForbidden();

        // Missing or empty period_id still uses the default period.
        $this->actingAs($fxA['manager']->user)
            ->get('/meal-rate?period_id=')
            ->assertOk()
            ->assertSee('Dynamic Meal Rate');

        // User with no active mess gets 403.
        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->get(route('meal-rate.index'))
            ->assertForbidden();
    }
}
