<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Mess;
use App\Models\User;
use App\Models\Warning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F13 Warning and Strike System
class WarningTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $resident;
    private Membership $managerMember;
    private Membership $residentMember;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->resident = User::factory()->create();

        $mess = $this->makeMess('Test Mess');
        $this->managerMember = $this->addMember($this->manager, 'manager', $mess);
        $this->residentMember = $this->addMember($this->resident, 'resident', $mess);
    }

    private function makeMess(string $name): Mess
    {
        return Mess::create([
            'name' => $name, 'address' => '1 Road', 'area' => 'Badda',
            'created_by' => $this->manager->id, 'status' => 'active',
        ]);
    }

    private function addMember(User $user, string $role, Mess $mess): Membership
    {
        return Membership::create([
            'user_id' => $user->id, 'mess_id' => $mess->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now()->toDateString(),
        ]);
    }

    private function makeWarning(Membership $member, bool $strike = true, string $reason = 'Loud music at night'): Warning
    {
        return Warning::create([
            'membership_id' => $member->id, 'issued_by' => $this->manager->id,
            'reason' => $reason, 'date' => today()->toDateString(), 'counted_in_strike' => $strike,
        ]);
    }

    private function giveWarning(array $overrides = [])
    {
        return $this->actingAs($this->manager)->post(route('warnings.store'), $overrides + [
            'membership_id' => $this->residentMember->id, 'reason' => 'Loud music at night',
            'date' => today()->toDateString(), 'counted_in_strike' => '1',
        ]);
    }

    public function test_manager_can_give_a_warning_with_a_strike(): void
    {
        $this->giveWarning()->assertRedirect(route('warnings.index'));

        $this->assertSame(1, $this->residentMember->strikeCount());
        $this->assertSame($this->manager->id, Warning::first()->issued_by);
    }

    public function test_warning_without_a_strike_is_kept_but_not_counted(): void
    {
        $this->giveWarning(['counted_in_strike' => null]);

        $this->assertSame(1, $this->residentMember->warnings()->count());
        $this->assertSame(0, $this->residentMember->strikeCount());
    }

    public function test_resident_cannot_use_manager_actions(): void
    {
        $warning = $this->makeWarning($this->residentMember);

        $this->actingAs($this->resident)->post(route('warnings.store'), [])->assertForbidden();
        $this->get(route('warnings.show', $this->residentMember))->assertForbidden();
        $this->post(route('warnings.strike', $warning))->assertForbidden();
        $this->assertSame(1, $this->residentMember->strikeCount());
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->giveWarning(['reason' => ''])->assertSessionHasErrors('reason');
        $this->giveWarning(['reason' => 'Bad'])->assertSessionHasErrors('reason');
        $this->giveWarning(['date' => today()->addDay()->toDateString()])->assertSessionHasErrors('date');

        $this->assertSame(0, Warning::count());
    }

    public function test_manager_cannot_be_warned(): void
    {
        $this->giveWarning(['membership_id' => $this->managerMember->id])->assertSessionHasErrors('membership_id');
    }

    public function test_resident_of_another_mess_is_blocked(): void
    {
        $outsider = $this->addMember(User::factory()->create(), 'resident', $this->makeMess('Other Mess'));
        $warning = $this->makeWarning($outsider);

        $this->giveWarning(['membership_id' => $outsider->id])->assertSessionHasErrors('membership_id');
        $this->get(route('warnings.show', $outsider))->assertNotFound();
        $this->post(route('warnings.strike', $warning))->assertNotFound();
    }

    public function test_resident_sees_only_their_own_warnings(): void
    {
        $other = $this->addMember(User::factory()->create(), 'resident', $this->residentMember->mess);
        $this->makeWarning($this->residentMember, true, 'Kitchen left dirty');
        $this->makeWarning($other, true, 'Private matter of someone else');

        $this->actingAs($this->resident)->get(route('warnings.index'))
            ->assertOk()->assertSee('Kitchen left dirty')->assertDontSee('Private matter of someone else');
    }

    public function test_limit_is_reached_at_exactly_three_strikes(): void
    {
        $this->makeWarning($this->residentMember);
        $this->makeWarning($this->residentMember);
        $this->assertFalse($this->residentMember->hasReachedStrikeLimit());

        $this->makeWarning($this->residentMember);
        $this->assertTrue($this->residentMember->hasReachedStrikeLimit());
        $this->actingAs($this->manager)->get(route('warnings.index'))->assertSee('Limit reached');
    }

    public function test_manager_can_remove_a_strike_and_count_it_again(): void
    {
        $warning = $this->makeWarning($this->residentMember);

        $this->actingAs($this->manager)->post(route('warnings.strike', $warning));
        $this->assertSame(0, $this->residentMember->strikeCount());
        $this->assertSame(1, Warning::count());

        $this->post(route('warnings.strike', $warning));
        $this->assertSame(1, $this->residentMember->strikeCount());
    }

    public function test_strike_count_is_shown_on_the_resident_dashboard(): void
    {
        $this->makeWarning($this->residentMember);

        $this->actingAs($this->resident)->get(route('dashboard'))->assertOk()->assertSee('1 of 3');
    }
}
