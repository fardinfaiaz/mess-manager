<?php

namespace App\Http\Controllers;

use App\Models\BorrowRecord;
use App\Models\Membership;
use App\Models\SharedItem;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// F15 Shared Item Borrowing Log
class SharedItemController extends Controller
{
    // Everyone in the mess: item list with status, plus the borrowing history
    public function index(Request $request)
    {
        $membership = $this->membership($request);
        $mess = $membership->mess;

        $items = $mess->sharedItems()->with('currentLoan.membership.user')->orderBy('name')->get();

        // The manager sees every past loan, a member sees only their own
        $history = BorrowRecord::whereIn('shared_item_id', $items->pluck('id'))
            ->whereNotNull('returned_at')
            ->when(! $membership->isManager(), fn ($q) => $q->where('membership_id', $membership->id))
            ->with('item', 'membership.user')
            ->latest('returned_at')
            ->take(20)
            ->get();

        return view('shared_items.index', compact('mess', 'membership', 'items', 'history'));
    }

    // Manager: add an item to the shared list
    public function store(Request $request)
    {
        $messId = $this->membership($request)->mess_id;

        $data = $request->validate([
            'name'      => ['required', 'string', 'min:2', 'max:100',
                            Rule::unique('shared_items')->where('mess_id', $messId)],
            'condition' => ['required', Rule::in(array_keys(SharedItem::CONDITIONS))],
        ], [
            'name.required' => 'Write the item name.',
            'name.unique'   => 'This mess already has an item with that name.',
            'condition.in'  => 'Choose a valid condition.',
        ]);

        SharedItem::create($data + [
            'mess_id'      => $messId,
            'is_available' => $data['condition'] !== 'damaged',
        ]);

        return redirect()->route('items.index')->with('success', "{$data['name']} added.");
    }

    // Manager: change the condition, e.g. after a repair
    public function updateCondition(Request $request, SharedItem $sharedItem)
    {
        $this->ensureOwnItem($request, $sharedItem);

        $data = $request->validate([
            'condition' => ['required', Rule::in(array_keys(SharedItem::CONDITIONS))],
        ]);

        if (! $sharedItem->changeCondition($data['condition'])) {
            return back()->with('error', 'This item is on loan. It must be returned first.');
        }

        return redirect()->route('items.index')->with('success', "Condition of {$sharedItem->name} updated.");
    }

    // Any member: borrow an available item
    public function borrow(Request $request, SharedItem $sharedItem)
    {
        $this->ensureOwnItem($request, $sharedItem);

        $lastDay = today()->addDays(SharedItem::MAX_LOAN_DAYS)->toDateString();

        $data = $request->validate([
            'due_date' => ['required', 'date', 'after_or_equal:today', 'before_or_equal:' . $lastDay],
        ], [
            'due_date.required'        => 'Choose a return date.',
            'due_date.after_or_equal'  => 'The return date cannot be in the past.',
            'due_date.before_or_equal' => 'You can keep an item for at most ' . SharedItem::MAX_LOAN_DAYS . ' days.',
        ]);

        if (! $sharedItem->lendTo($this->membership($request), $data['due_date'])) {
            return back()->with('error', "{$sharedItem->name} is not available right now.");
        }

        return redirect()->route('items.index')->with('success', "You borrowed {$sharedItem->name}.");
    }

    // Borrower (or the manager): record the return and the item's condition
    public function returnItem(Request $request, BorrowRecord $borrowRecord)
    {
        $membership = $this->membership($request);
        $this->ensureOwnItem($request, $borrowRecord->item);

        if (! $membership->isManager() && $borrowRecord->membership_id != $membership->id) {
            abort(403, 'Only the borrower or the manager can return this item.');
        }

        $data = $request->validate([
            'return_condition' => ['required', Rule::in(array_keys(SharedItem::CONDITIONS))],
        ]);

        if (! $borrowRecord->markReturned($data['return_condition'])) {
            return back()->with('error', 'This item was already returned.');
        }

        return redirect()->route('items.index')->with('success', "{$borrowRecord->item->name} returned.");
    }

    // The routes use EnsureActiveMembership or EnsureManager, so a membership always exists here
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }

    // Members only touch items of their own mess
    private function ensureOwnItem(Request $request, SharedItem $item): void
    {
        if ($item->mess_id != $this->membership($request)->mess_id) {
            abort(404);
        }
    }
}
