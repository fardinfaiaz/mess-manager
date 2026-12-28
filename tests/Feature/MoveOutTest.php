<?php

namespace Tests\Feature;

use App\Models\BillingPeriod;
use App\Models\Membership;
use App\Models\Mess;
use App\Models\MoveOutRequest;
use App\Models\Room;
use App\Models\SharedItem;
use App\Models\TaskAssignment;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// F18 Move-Out Clearance and Deposit Settlement
class MoveOutTest extends TestCase
{
    use RefreshDatabase;

    private Mess $mess;
    private Room $room;
    private Membership $manager;
    private Membership $resident;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mess = $this->makeMess('Test Mess');
        $this->room = Room::create(['mess_id' => $this->mess->id, 'name' => '101', 'capacity' => 1]);
        $this->manager = $this->addMember('manager');
        $this->resident = $this->addMember('resident', $this->room);
    }

    private function makeMess(string $name): Mess
    {
        return Mess::create([
            'name' => $name, 'address' => '1 Road', 'area' => 'Badda',
            'created_by' => User::factory()->create()->id, 'status' => 'active',
        ]);
    }

    private function addMember(string $role, ?Room $room = null, ?Mess $mess = null): Membership
    {
        return Membership::create([
            'user_id' => User::factory()->create()->id, 'mess_id' => ($mess ?? $this->mess)->id,
            'room_id' => $room?->id, 'role' => $role, 'status' => 'active', 'joined_at' => now()->toDateString(),
        ]);
    }

    private function makeMoveOut(array $overrides = []): MoveOutRequest
    {
        return MoveOutRequest::create($overrides + [
            'mess_id' => $this->mess->id, 'membership_id' => $this->resident->id,
            'planned_date' => today()->toDateString(),
        ]);
    }

    private function settle(MoveOutRequest $moveOut, float $deposit = 5000, float $reimbursement = 300, float $dues = 1200)
    {
        return $this->actingAs($this->manager->user)
            ->post(route('move-outs.settle', $moveOut), compact('deposit', 'reimbursement', 'dues'));
    }

    private function complete(MoveOutRequest $moveOut, array $form = ['payment_settled' => '1'])
    {
        return $this->actingAs($this->manager->user)->post(route('move-outs.complete', $moveOut), $form);
    }

    public function test_resident_can_request_only_one_open_move_out(): void
    {
        $data = ['planned_date' => today()->addDays(5)->toDateString()];

        $this->actingAs($this->resident->user)->post(route('move-outs.store'), $data)->assertSessionHas('success');
        $this->actingAs($this->resident->user)->post(route('move-outs.store'), $data)->assertSessionHas('error');

        $this->assertSame(1, MoveOutRequest::count());
    }

    public function test_past_or_far_dates_are_refused(): void
    {
        foreach ([today()->subDay(), today()->addDays(91)] as $date) {
            $this->actingAs($this->resident->user)
                ->post(route('move-outs.store'), ['planned_date' => $date->toDateString()])
                ->assertSessionHasErrors('planned_date');
        }
    }

    public function test_manager_cannot_request_a_move_out(): void
    {
        $this->actingAs($this->manager->user)
            ->post(route('move-outs.store'), ['planned_date' => today()->toDateString()])
            ->assertSessionHas('error');

        $this->assertSame(0, MoveOutRequest::count());
    }

    public function test_settlement_calculates_a_refund_or_a_debt(): void
    {
        $moveOut = $this->makeMoveOut();

        $this->settle($moveOut);
        $this->assertSame('4100.00', $moveOut->fresh()->final_amount);
        $this->actingAs($this->resident->user)->get(route('move-outs.show', $moveOut))
            ->assertOk()->assertSee('Refund to resident')->assertSee('4,100.00');

        $this->settle($moveOut, 1000, 0, 1500.50);
        $this->assertSame('-500.50', $moveOut->fresh()->final_amount);
        $this->actingAs($this->resident->user)->get(route('move-outs.show', $moveOut))
            ->assertSee('Resident still owes')->assertSee('500.50');
    }

    public function test_completing_closes_the_membership_and_frees_the_seat(): void
    {
        $moveOut = $this->makeMoveOut();
        $this->assertFalse($this->room->hasFreeSeat());

        $this->settle($moveOut);
        $this->complete($moveOut)->assertSessionHas('success');

        $this->assertSame('completed', $moveOut->fresh()->status);
        $this->assertSame('left', $this->resident->fresh()->status);
        $this->assertTrue($this->room->hasFreeSeat());
    }

    public function test_a_refund_or_a_debt_must_be_paid_first(): void
    {
        $moveOut = $this->makeMoveOut();

        foreach ([[5000, 0, 1200], [5000, 0, 37800]] as $amounts) {
            $this->settle($moveOut, ...$amounts);
            $this->complete($moveOut, [])->assertSessionHasErrors('payment_settled');
        }
        $this->assertSame('active', $this->resident->fresh()->status);

        $this->complete($moveOut)->assertSessionHas('success');
        $this->assertNotNull($moveOut->fresh()->payment_settled_at);
        $this->actingAs($this->manager->user)->get(route('move-outs.show', $moveOut))
            ->assertSee('Paid by resident')->assertDontSee('Resident still owes');
    }

    public function test_no_payment_is_needed_when_nothing_is_owed(): void
    {
        $moveOut = $this->makeMoveOut();
        $this->settle($moveOut, 1200, 0, 1200);

        $this->complete($moveOut, [])->assertSessionHas('success');
        $this->assertNull($moveOut->fresh()->payment_settled_at);
    }

    public function test_resident_can_still_read_the_statement_after_leaving(): void
    {
        $moveOut = $this->makeMoveOut();
        $this->settle($moveOut);
        $this->complete($moveOut);

        $user = $this->resident->user->fresh();
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('My final settlement');
        $this->actingAs($user)->get(route('move-outs.show', $moveOut))->assertOk()->assertSee('4,100.00');
        $this->actingAs($user)->get(route('move-outs.index'))->assertForbidden();
    }

    public function test_cannot_complete_without_a_settlement_or_before_the_date(): void
    {
        $this->complete($this->makeMoveOut())->assertSessionHas('error', 'Save the settlement summary first.');

        $later = $this->makeMoveOut(['planned_date' => today()->addDays(3)->toDateString()]);
        $this->settle($later);
        $this->complete($later)->assertSessionHas('error', 'The move-out date has not come yet.');

        $this->assertSame('active', $this->resident->fresh()->status);
    }

    public function test_unfinished_items_tasks_and_expenses_block_the_move_out(): void
    {
        $moveOut = $this->makeMoveOut();
        $this->settle($moveOut);

        $item = SharedItem::create(['mess_id' => $this->mess->id, 'name' => 'Iron', 'condition' => 'good', 'is_available' => true]);
        $loan = $item->lendTo($this->resident, today()->addDay()->toDateString());
        $type = TaskType::create(['mess_id' => $this->mess->id, 'name' => 'Cleaning', 'is_active' => true]);
        $task = TaskAssignment::create([
            'mess_id' => $this->mess->id, 'task_type_id' => $type->id, 'membership_id' => $this->resident->id,
            'assigned_by_membership_id' => $this->manager->id, 'due_date' => today()->toDateString(),
        ]);
        $expense = BillingPeriod::currentFor($this->mess->id)->expenses()->create([
            'membership_id' => $this->resident->id, 'category' => 'BAZAR', 'amount' => 250,
            'date' => today()->toDateString(), 'status' => 'pending',
        ]);

        $this->assertSame([1, 1, 1], array_column($moveOut->generateChecklist(), 'left'));

        $loan->markReturned('good');
        $task->markDone();
        $this->complete($moveOut)->assertSessionHas('error');
        $this->assertSame('active', $this->resident->fresh()->status);

        $expense->approve();
        $this->complete($moveOut)->assertSessionHas('success');
    }

    public function test_resident_can_cancel_but_not_after_completion(): void
    {
        $moveOut = $this->makeMoveOut();
        $this->actingAs($this->resident->user)->post(route('move-outs.cancel', $moveOut))->assertSessionHas('success');
        $this->assertSame('cancelled', $moveOut->fresh()->status);

        $this->settle($moveOut)->assertSessionHas('error');
        $this->assertSame('cancelled', $moveOut->fresh()->status);
    }

    public function test_only_the_resident_and_their_manager_have_access(): void
    {
        $moveOut = $this->makeMoveOut();
        $neighbour = $this->addMember('resident');
        $outsider = $this->addMember('manager', null, $this->makeMess('Other Mess'));
        $form = ['deposit' => 1, 'reimbursement' => 0, 'dues' => 0];

        $this->actingAs($neighbour->user)->get(route('move-outs.show', $moveOut))->assertNotFound();
        $this->actingAs($neighbour->user)->post(route('move-outs.settle', $moveOut), $form)->assertForbidden();
        $this->actingAs($outsider->user)->get(route('move-outs.show', $moveOut))->assertNotFound();
        $this->actingAs($outsider->user)->post(route('move-outs.settle', $moveOut), $form)->assertNotFound();
        $this->actingAs($outsider->user)->post(route('move-outs.complete', $moveOut))->assertNotFound();
    }
}
