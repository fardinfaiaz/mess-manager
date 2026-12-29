<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\GuestMeal;
use App\Models\MealEntry;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MealTest extends TestCase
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
            'role'      => 'manager',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $res1User = User::factory()->create(['name' => "Resident1 {$suffix}"]);
        $res1 = Membership::create([
            'user_id'   => $res1User->id,
            'mess_id'   => $mess->id,
            'role'      => 'resident',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        $res2User = User::factory()->create(['name' => "Resident2 {$suffix}"]);
        $res2 = Membership::create([
            'user_id'   => $res2User->id,
            'mess_id'   => $mess->id,
            'role'      => 'resident',
            'status'    => 'active',
            'joined_at' => now()->toDateString(),
        ]);

        return compact('mess', 'manager', 'res1', 'res2');
    }

    public function test_index_handles_missing_empty_and_valid_dates(): void
    {
        $fx = $this->createMessFixture('A');
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        $this->actingAs($fx['res1']->user)
            ->get(route('meals.index'))
            ->assertOk()
            ->assertSee("Mess Meal Summary ({$today})");

        $this->actingAs($fx['res1']->user)
            ->get(route('meals.index', ['date' => '']))
            ->assertOk()
            ->assertSee("Mess Meal Summary ({$today})");

        $this->actingAs($fx['res1']->user)
            ->get(route('meals.index', ['date' => $tomorrow]))
            ->assertOk()
            ->assertSee("Mess Meal Summary ({$tomorrow})");
    }

    public function test_index_redirects_safely_for_malformed_impossible_and_non_scalar_dates(): void
    {
        $fx = $this->createMessFixture('A');

        foreach (['not-a-date', '2026-02-31', '2026-13-01', '29-12-2026'] as $badDate) {
            $this->actingAs($fx['res1']->user)
                ->get('/meals?date=' . urlencode($badDate))
                ->assertRedirect(route('meals.index'))
                ->assertSessionHas('error', "Invalid date provided. Showing today's meals.");
        }

        $this->actingAs($fx['res1']->user)
            ->get('/meals?date[]=2026-12-29')
            ->assertRedirect(route('meals.index'))
            ->assertSessionHas('error', "Invalid date provided. Showing today's meals.");
    }

    public function test_toggle_and_store_guest_enforce_strict_y_m_d_date_format(): void
    {
        $fx = $this->createMessFixture('A');

        foreach (['12/29/2026', 'next monday', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($fx['res1']->user)
                ->post(route('meals.toggle'), [
                    'date' => $badDate,
                    'slot' => 'lunch',
                ])
                ->assertSessionHasErrors('date');

            $this->actingAs($fx['res1']->user)
                ->post(route('meals.guest.store'), [
                    'date'  => $badDate,
                    'slot'  => 'lunch',
                    'count' => 2,
                ])
                ->assertSessionHasErrors('date');
        }

        $this->assertSame(0, MealEntry::count());
        $this->assertSame(0, GuestMeal::count());
    }

    public function test_toggle_switches_meal_off_and_on_without_duplicate_rows(): void
    {
        $fx = $this->createMessFixture('A');
        $today = now()->toDateString();

        // First toggle turns default-ON meal OFF.
        $this->actingAs($fx['res1']->user)
            ->post(route('meals.toggle'), ['date' => $today, 'slot' => 'dinner'])
            ->assertRedirect(route('meals.index', ['date' => $today]))
            ->assertSessionHas('success');

        $entry = MealEntry::where('membership_id', $fx['res1']->id)->firstOrFail();
        $this->assertFalse($entry->is_on);

        // Second toggle turns it back ON on the exact same row.
        $this->actingAs($fx['res1']->user)
            ->post(route('meals.toggle'), ['date' => $today, 'slot' => 'dinner'])
            ->assertRedirect(route('meals.index', ['date' => $today]))
            ->assertSessionHas('success');

        $this->assertSame(1, MealEntry::count());
        $this->assertTrue($entry->fresh()->is_on);
    }

    public function test_past_dates_are_locked_for_toggle_guest_booking_and_cancel(): void
    {
        $fx = $this->createMessFixture('A');
        $yesterday = now()->subDay()->toDateString();

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.toggle'), ['date' => $yesterday, 'slot' => 'breakfast'])
            ->assertSessionHas('error', 'Past meals are locked and cannot be changed.');

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.store'), ['date' => $yesterday, 'slot' => 'breakfast', 'count' => 1])
            ->assertSessionHasErrors('date');

        $pastGuest = GuestMeal::create([
            'membership_id' => $fx['res1']->id,
            'date'          => $yesterday,
            'slot'          => 'lunch',
            'count'         => 2,
        ]);

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.cancel', $pastGuest))
            ->assertSessionHas('error', 'Past guest meals cannot be canceled.');

        $this->assertSame(0, MealEntry::count());
        $this->assertDatabaseHas('guest_meals', ['id' => $pastGuest->id]);
    }

    public function test_closed_billing_period_blocks_toggle_guest_create_and_cancel(): void
    {
        $fx = $this->createMessFixture('A');
        $target = now()->startOfMonth()->addMonth();
        $targetDate = $target->toDateString();

        BillingPeriod::create([
            'mess_id'   => $fx['mess']->id,
            'month'     => $target->month,
            'year'      => $target->year,
            'status'    => 'closed',
            'closed_at' => now(),
        ]);

        $existingGuest = GuestMeal::create([
            'membership_id' => $fx['res1']->id,
            'date'          => $targetDate,
            'slot'          => 'lunch',
            'count'         => 1,
        ]);

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.toggle'), ['date' => $targetDate, 'slot' => 'breakfast'])
            ->assertSessionHas('error', 'This billing period is closed.');

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.store'), ['date' => $targetDate, 'slot' => 'dinner', 'count' => 2])
            ->assertSessionHas('error', 'This billing period is closed.');

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.cancel', $existingGuest))
            ->assertSessionHas('error', 'This billing period is closed.');

        $this->assertSame(0, MealEntry::count());
        $this->assertSame(1, GuestMeal::count());
    }

    public function test_future_open_dates_do_not_create_billing_period_records(): void
    {
        $fx = $this->createMessFixture('A');
        $futureDate = now()->addMonths(2)->startOfMonth()->addDay()->toDateString();

        $this->assertSame(0, BillingPeriod::count());

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.toggle'), ['date' => $futureDate, 'slot' => 'breakfast'])
            ->assertRedirect(route('meals.index', ['date' => $futureDate]))
            ->assertSessionHas('success');

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.store'), ['date' => $futureDate, 'slot' => 'lunch', 'count' => 1])
            ->assertRedirect(route('meals.index', ['date' => $futureDate]))
            ->assertSessionHas('success');

        $this->assertSame(0, BillingPeriod::count());
    }

    public function test_guest_cancellation_enforces_ownership_and_succeeds_for_owner(): void
    {
        $fxA = $this->createMessFixture('A');
        $fxB = $this->createMessFixture('B');
        $today = now()->toDateString();

        $guest = GuestMeal::create([
            'membership_id' => $fxA['res1']->id,
            'date'          => $today,
            'slot'          => 'lunch',
            'count'         => 2,
        ]);

        // Another resident in the same mess -> 403.
        $this->actingAs($fxA['res2']->user)
            ->post(route('meals.guest.cancel', $guest))
            ->assertForbidden();

        // Member from another mess -> 403.
        $this->actingAs($fxB['res1']->user)
            ->post(route('meals.guest.cancel', $guest))
            ->assertForbidden();

        $this->assertDatabaseHas('guest_meals', ['id' => $guest->id]);

        // Owner cancels cleanly.
        $this->actingAs($fxA['res1']->user)
            ->post(route('meals.guest.cancel', $guest))
            ->assertRedirect(route('meals.index', ['date' => $today]))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('guest_meals', ['id' => $guest->id]);
    }

    public function test_multiple_guest_meal_bookings_same_date_and_slot_remain_allowed(): void
    {
        $fx = $this->createMessFixture('A');
        $today = now()->toDateString();

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.store'), ['date' => $today, 'slot' => 'lunch', 'count' => 2])
            ->assertSessionHas('success');

        $this->actingAs($fx['res1']->user)
            ->post(route('meals.guest.store'), ['date' => $today, 'slot' => 'lunch', 'count' => 3])
            ->assertSessionHas('success');

        $this->assertSame(2, GuestMeal::count());
        $this->assertSame(5, (int) GuestMeal::where('membership_id', $fx['res1']->id)->sum('count'));

        // Active members include manager (3 residents/manager ON) + 5 guests = 8 total lunch meals.
        $this->actingAs($fx['res1']->user)
            ->get(route('meals.index', ['date' => $today]))
            ->assertOk()
            ->assertSee('<td>3</td>', false)
            ->assertSee('<td>5</td>', false)
            ->assertSee('<td><strong>8</strong></td>', false);
    }

    public function test_meal_entry_unique_constraint_prevents_duplicate_rows(): void
    {
        $fx = $this->createMessFixture('A');
        $today = now()->toDateString();

        MealEntry::create([
            'membership_id' => $fx['res1']->id,
            'date'          => $today,
            'slot'          => 'breakfast',
            'is_on'         => false,
        ]);

        $this->expectException(QueryException::class);

        MealEntry::create([
            'membership_id' => $fx['res1']->id,
            'date'          => $today,
            'slot'          => 'breakfast',
            'is_on'         => true,
        ]);
    }
}
