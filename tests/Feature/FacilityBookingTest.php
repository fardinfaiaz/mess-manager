<?php

namespace Tests\Feature;

use App\Models\Facility;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\SlotBooking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F16 Facility Time Slot Booking
class FacilityBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $resident;
    private User $other;
    private Mess $mess;
    private Facility $laundry;

    protected function setUp(): void
    {
        parent::setUp();

        // A fixed time keeps "past" and "future" slots the same on every run
        $this->travelTo(now()->setTime(10, 30));

        $this->manager = User::factory()->create();
        $this->resident = User::factory()->create();
        $this->other = User::factory()->create();

        $this->mess = $this->makeMess('Test Mess');
        $this->addMember($this->manager, 'manager');
        $this->addMember($this->resident, 'resident');
        $this->addMember($this->other, 'resident');

        $this->laundry = $this->makeFacility($this->mess);
    }

    private function makeMess(string $name): Mess
    {
        return Mess::create([
            'name' => $name, 'address' => '1 Road', 'area' => 'Badda',
            'created_by' => $this->manager->id, 'status' => 'active',
        ]);
    }

    private function addMember(User $user, string $role): Membership
    {
        return Membership::create([
            'user_id' => $user->id, 'mess_id' => $this->mess->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now()->toDateString(),
        ]);
    }

    private function makeFacility(Mess $mess): Facility
    {
        return Facility::create([
            'mess_id' => $mess->id, 'name' => 'Laundry', 'open_time' => '08:00', 'close_time' => '12:00',
            'slot_minutes' => 60, 'max_per_day' => 2,
        ]);
    }

    private function bookAs(User $user, string $time, int $daysAhead = 1)
    {
        return $this->actingAs($user)->post(route('facilities.book', $this->laundry), [
            'starts_at' => today()->addDays($daysAhead)->toDateString() . ' ' . $time,
        ]);
    }

    private function facilityForm(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Reading room', 'open_time' => '09:00', 'close_time' => '17:00',
            'slot_minutes' => 60, 'max_per_day' => 1,
        ];
    }

    public function test_only_the_manager_can_add_a_facility(): void
    {
        $this->actingAs($this->resident)->post(route('facilities.store'), $this->facilityForm())->assertForbidden();
        $this->actingAs($this->manager)->post(route('facilities.store'), $this->facilityForm())
            ->assertRedirect(route('facilities.index'));

        $this->assertDatabaseHas('facilities', ['name' => 'Reading room', 'mess_id' => $this->mess->id]);
    }

    public function test_wrong_opening_hours_are_rejected(): void
    {
        $this->actingAs($this->manager);

        $this->post(route('facilities.store'), $this->facilityForm(['close_time' => '08:00']))
            ->assertSessionHasErrors('close_time');
        $this->post(route('facilities.store'), $this->facilityForm(['close_time' => '09:30']))
            ->assertSessionHasErrors('slot_minutes');
    }

    public function test_slots_stay_inside_the_opening_hours(): void
    {
        $slots = $this->laundry->slotsFor(today());

        $this->assertCount(4, $slots);
        $this->assertSame('08:00', $slots->first()['start']->format('H:i'));
        $this->assertSame('12:00', $slots->last()['end']->format('H:i'));
    }

    public function test_resident_can_book_a_free_slot(): void
    {
        $this->bookAs($this->resident, '09:00')->assertSessionHas('success');

        $booking = SlotBooking::first();
        $this->assertSame('10:00', $booking->ends_at->format('H:i'));

        $this->actingAs($this->other)
            ->get(route('facilities.show', [$this->laundry, 'date' => today()->addDay()->toDateString()]))
            ->assertOk()->assertSee($this->resident->name);
    }

    public function test_the_same_slot_cannot_be_booked_twice(): void
    {
        $this->bookAs($this->resident, '09:00');
        $this->bookAs($this->other, '09:00')->assertSessionHas('error', 'This time slot is already booked.');

        $this->assertSame(1, SlotBooking::count());
    }

    public function test_slots_next_to_each_other_do_not_conflict(): void
    {
        $this->bookAs($this->resident, '09:00');
        $this->bookAs($this->other, '10:00')->assertSessionHas('success');
    }

    public function test_past_outside_and_unlisted_times_are_refused(): void
    {
        $this->bookAs($this->resident, '09:00', 0)->assertSessionHas('error');
        $this->bookAs($this->resident, '10:00', 0)->assertSessionHas('error');
        $this->bookAs($this->resident, '12:00')->assertSessionHas('error');
        $this->bookAs($this->resident, '09:15')->assertSessionHas('error');

        $this->assertSame(0, SlotBooking::count());
        $this->bookAs($this->resident, '11:00', 0)->assertSessionHas('success');
    }

    public function test_booking_is_limited_to_seven_days_ahead(): void
    {
        $this->bookAs($this->resident, '09:00', Facility::MAX_DAYS_AHEAD + 1)->assertSessionHas('error');
        $this->bookAs($this->resident, '09:00', Facility::MAX_DAYS_AHEAD)->assertSessionHas('success');
    }

    public function test_daily_limit_is_enforced_per_day(): void
    {
        $this->bookAs($this->resident, '08:00');
        $this->bookAs($this->resident, '09:00')->assertSessionHas('success');
        $this->bookAs($this->resident, '10:00')->assertSessionHas('error');

        $this->bookAs($this->resident, '10:00', 2)->assertSessionHas('success');
        $this->assertSame(3, SlotBooking::count());
    }

    public function test_cancelled_slot_can_be_booked_again(): void
    {
        $this->bookAs($this->resident, '09:00');

        $this->post(route('bookings.cancel', SlotBooking::first()))->assertSessionHas('success');
        $this->bookAs($this->other, '09:00')->assertSessionHas('success');
    }

    public function test_only_the_owner_or_manager_can_cancel(): void
    {
        $this->bookAs($this->resident, '09:00');
        $booking = SlotBooking::first();

        $this->actingAs($this->other)->post(route('bookings.cancel', $booking))->assertForbidden();
        $this->actingAs($this->manager)->post(route('bookings.cancel', $booking))->assertSessionHas('success');
    }

    public function test_started_booking_cannot_be_cancelled(): void
    {
        $this->bookAs($this->resident, '11:00', 0);
        $this->travel(1)->hours();

        $this->post(route('bookings.cancel', SlotBooking::first()))->assertSessionHas('error');
        $this->assertSame('booked', SlotBooking::first()->status);
    }

    public function test_closed_facility_takes_no_bookings(): void
    {
        $this->actingAs($this->manager)->post(route('facilities.toggle', $this->laundry));

        $this->bookAs($this->resident, '09:00')->assertSessionHas('error');
    }

    public function test_slot_is_free_again_when_the_resident_has_left(): void
    {
        $this->bookAs($this->resident, '09:00');
        Membership::where('user_id', $this->resident->id)->update(['status' => 'left']);

        $this->bookAs($this->other, '09:00')->assertSessionHas('success');
    }

    public function test_facility_of_another_mess_is_blocked(): void
    {
        $foreign = $this->makeFacility($this->makeMess('Other Mess'));

        $this->actingAs($this->resident)->get(route('facilities.show', $foreign))->assertNotFound();
        $this->post(route('facilities.book', $foreign), [
            'starts_at' => today()->addDay()->toDateString() . ' 09:00',
        ])->assertNotFound();
    }

    public function test_pages_open_and_a_wrong_date_shows_today(): void
    {
        $this->actingAs($this->manager)->get(route('facilities.index'))->assertOk()->assertSee('Add a facility');
        $this->actingAs($this->resident)->get(route('facilities.index'))->assertOk()->assertDontSee('Add a facility');
        $this->get(route('facilities.show', [$this->laundry, 'date' => 'abc']))
            ->assertOk()->assertSee(today()->format('d M Y'));
    }
}
