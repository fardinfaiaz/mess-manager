<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\SharedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F15 Shared Item Borrowing Log
class SharedItemTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $resident;
    private User $other;
    private Mess $mess;
    private SharedItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $this->resident = User::factory()->create();
        $this->other = User::factory()->create();

        $this->mess = $this->makeMess('Test Mess');
        $this->addMember($this->manager, 'manager', $this->mess);
        $this->addMember($this->resident, 'resident', $this->mess);
        $this->addMember($this->other, 'resident', $this->mess);

        $this->item = SharedItem::create([
            'mess_id' => $this->mess->id, 'name' => 'Hammer', 'condition' => 'good', 'is_available' => true,
        ]);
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

    private function borrowAs(User $user, int $days = 3)
    {
        return $this->actingAs($user)->post(route('items.borrow', $this->item), [
            'due_date' => today()->addDays($days)->toDateString(),
        ]);
    }

    public function test_manager_can_add_an_item(): void
    {
        $this->actingAs($this->manager)
            ->post(route('items.store'), ['name' => 'Ladder', 'condition' => 'good'])
            ->assertRedirect(route('items.index'));

        $this->assertDatabaseHas('shared_items', ['name' => 'Ladder', 'mess_id' => $this->mess->id, 'is_available' => true]);
    }

    public function test_resident_cannot_add_an_item(): void
    {
        $this->actingAs($this->resident)
            ->post(route('items.store'), ['name' => 'Ladder', 'condition' => 'good'])
            ->assertForbidden();
    }

    public function test_duplicate_item_name_is_rejected(): void
    {
        $this->actingAs($this->manager)
            ->post(route('items.store'), ['name' => 'Hammer', 'condition' => 'good'])
            ->assertSessionHasErrors('name');
    }

    public function test_resident_can_borrow_and_the_borrower_is_visible(): void
    {
        $this->borrowAs($this->resident)->assertRedirect(route('items.index'));

        $this->assertFalse($this->item->fresh()->is_available);
        $this->actingAs($this->other)->get(route('items.index'))
            ->assertOk()->assertSee('Borrowed by ' . $this->resident->name);
    }

    public function test_borrowed_item_cannot_be_borrowed_again(): void
    {
        $this->borrowAs($this->resident);
        $this->borrowAs($this->other)->assertSessionHas('error');

        $this->assertSame(1, BorrowRecord::count());
    }

    public function test_return_date_limits(): void
    {
        $this->borrowAs($this->resident, -1)->assertSessionHasErrors('due_date');
        $this->borrowAs($this->resident, SharedItem::MAX_LOAN_DAYS + 1)->assertSessionHasErrors('due_date');
        $this->assertSame(0, BorrowRecord::count());

        // The last allowed day is accepted
        $this->borrowAs($this->resident, SharedItem::MAX_LOAN_DAYS)->assertSessionHasNoErrors();
        $this->assertSame(1, BorrowRecord::count());
    }

    public function test_borrower_can_return_only_once(): void
    {
        $this->borrowAs($this->resident);
        $record = BorrowRecord::first();

        $this->post(route('items.return', $record), ['return_condition' => 'worn'])->assertSessionHas('success');
        $this->assertTrue($this->item->fresh()->is_available);
        $this->assertSame('worn', $this->item->fresh()->condition);

        $this->post(route('items.return', $record), ['return_condition' => 'good'])->assertSessionHas('error');
        $this->assertSame('worn', $record->fresh()->return_condition);
    }

    public function test_another_resident_cannot_return_the_item(): void
    {
        $this->borrowAs($this->resident);

        $this->actingAs($this->other)
            ->post(route('items.return', BorrowRecord::first()), ['return_condition' => 'good'])
            ->assertForbidden();
    }

    public function test_damaged_item_is_blocked_until_the_manager_updates_it(): void
    {
        $this->borrowAs($this->resident);
        $this->post(route('items.return', BorrowRecord::first()), ['return_condition' => 'damaged']);

        $this->borrowAs($this->other)->assertSessionHas('error');

        $this->actingAs($this->manager)->post(route('items.condition', $this->item), ['condition' => 'good']);
        $this->borrowAs($this->other)->assertSessionHas('success');
    }

    public function test_condition_cannot_change_while_on_loan(): void
    {
        $this->borrowAs($this->resident);

        $this->actingAs($this->manager)
            ->post(route('items.condition', $this->item), ['condition' => 'worn'])
            ->assertSessionHas('error');

        $this->assertFalse($this->item->fresh()->is_available);
    }

    public function test_loan_is_overdue_only_after_the_due_date(): void
    {
        $this->borrowAs($this->resident, 0);
        $this->assertFalse(BorrowRecord::first()->isOverdue());

        $this->travel(1)->days();
        $this->assertTrue(BorrowRecord::first()->isOverdue());
        $this->actingAs($this->manager)->get(route('items.index'))->assertSee('Overdue');
    }

    public function test_items_of_another_mess_are_hidden_and_blocked(): void
    {
        $foreign = SharedItem::create([
            'mess_id' => $this->makeMess('Other Mess')->id, 'name' => 'Secret drill',
            'condition' => 'good', 'is_available' => true,
        ]);

        $this->actingAs($this->resident)->get(route('items.index'))->assertDontSee('Secret drill');
        $this->post(route('items.borrow', $foreign), ['due_date' => today()->toDateString()])->assertNotFound();
    }

    public function test_user_without_a_mess_cannot_open_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('items.index'))->assertForbidden();
    }
}
