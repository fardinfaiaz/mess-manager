<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ExpenseAllocation;
use App\Models\ExpenseShare;
use App\Models\Membership;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExpenseAllocationController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireActiveMembership($request, ['mess', 'room']);

        return $this->renderPage($membership);
    }

    public function preview(Request $request)
    {
        $actor = $this->requireManagerMembership($request, ['mess', 'room']);

        try {
            $data = $this->validateAllocationInput($request);

            $expense = $this->findOwnMessExpenseOrFail($actor, (int) $data['expense_id']);

            $preview = ExpenseAllocation::preview(
                (int) $actor->mess_id,
                $expense,
                $data['scope'],
                $data['method'],
                $request->boolean('include_manager'),
                $data['room_ids'] ?? [],
                $data['membership_ids'] ?? [],
                $data['custom_amounts'] ?? []
            );
        } catch (ValidationException $e) {
            return redirect()
                ->route('expense-allocations.index')
                ->withErrors($e->errors())
                ->withInput();
        }

        $previewInput = [
            'expense_id'      => (int) $data['expense_id'],
            'scope'           => $data['scope'],
            'method'          => $data['method'],
            'include_manager' => $request->boolean('include_manager'),
            'room_ids'        => array_values(array_map('intval', $data['room_ids'] ?? [])),
            'membership_ids'  => array_values(array_map('intval', $data['membership_ids'] ?? [])),
            'custom_amounts'  => $data['custom_amounts'] ?? [],
            'notes'           => $data['notes'] ?? null,
        ];

        return $this->renderPage($actor, $preview, $previewInput);
    }

    public function confirm(Request $request)
    {
        $actor = $this->requireManagerMembership($request);
        $data = $this->validateAllocationInput($request);

        $this->findOwnMessExpenseOrFail($actor, (int) $data['expense_id']);

        $result = ExpenseAllocation::confirm(
            $actor,
            (int) $data['expense_id'],
            $data['scope'],
            $data['method'],
            $request->boolean('include_manager'),
            $data['room_ids'] ?? [],
            $data['membership_ids'] ?? [],
            $data['custom_amounts'] ?? [],
            $data['notes'] ?? null
        );

        if ($result['allocation'] === null) {
            if ($result['status'] === 403) {
                abort(403, $result['error'] ?? 'Only the active mess manager can allocate expenses.');
            }

            if ($result['status'] === 404) {
                abort(404);
            }

            return redirect()->route('expense-allocations.index')
                ->with('error', $result['error'] ?? 'Could not confirm this expense allocation.');
        }

        $allocation = $result['allocation'];

        return redirect()->route('expense-allocations.index')
            ->with(
                'success',
                "Allocated {$allocation->expense->category} expense ({$allocation->total_amount} BDT) across {$allocation->shares->count()} member(s)."
            );
    }

    private function renderPage(Membership $membership, ?array $preview = null, ?array $previewInput = null)
    {
        $mess = $membership->mess;
        $isManager = $membership->isManager();

        if (! $isManager) {
            // Residents see ONLY their own allocated shares (no other members' financial details).
            $myShares = ExpenseShare::forMembership($membership->id)
                ->whereHas('billingPeriod', fn ($q) => $q->where('mess_id', $mess->id))
                ->with(['expense', 'billingPeriod', 'allocation'])
                ->latest('id')
                ->get();

            return view('expense_allocations.index', [
                'mess'         => $mess,
                'membership'   => $membership,
                'isManager'    => false,
                'myShares'     => $myShares,
                'scopes'       => ExpenseAllocation::SCOPES,
                'methods'      => ExpenseAllocation::METHODS,
            ]);
        }

        $eligibleExpenses = Expense::whereHas('billingPeriod', function ($q) use ($mess) {
                $q->where('mess_id', $mess->id)->where('status', 'open');
            })
            ->where('status', 'approved')
            ->where('category', '!=', 'BAZAR')
            ->doesntHave('allocation')
            ->with(['billingPeriod', 'membership.user'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $rooms = Room::where('mess_id', $mess->id)
            ->with(['activeMembers.user'])
            ->orderBy('name')
            ->get();

        $activeResidents = Membership::where('mess_id', $mess->id)
            ->where('status', 'active')
            ->where('role', '!=', 'manager')
            ->with(['user', 'room'])
            ->get()
            ->sortBy(fn (Membership $m) => strtolower($m->user->name))
            ->values();

        $allocations = ExpenseAllocation::forMess($mess->id)
            ->with([
                'expense',
                'billingPeriod',
                'createdBy.user',
                'shares.membership.user',
                'shares.membership.room',
            ])
            ->latest('id')
            ->get();

        return view('expense_allocations.index', [
            'mess'             => $mess,
            'membership'       => $membership,
            'isManager'        => true,
            'eligibleExpenses' => $eligibleExpenses,
            'rooms'            => $rooms,
            'activeResidents'  => $activeResidents,
            'allocations'      => $allocations,
            'preview'          => $preview,
            'previewInput'     => $previewInput,
            'scopes'           => ExpenseAllocation::SCOPES,
            'methods'          => ExpenseAllocation::METHODS,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAllocationInput(Request $request): array
    {
        return $request->validate([
            'expense_id'       => ['required', 'integer'],
            'scope'            => ['required', Rule::in(array_keys(ExpenseAllocation::SCOPES))],
            'method'           => ['required', Rule::in(array_keys(ExpenseAllocation::METHODS))],
            'include_manager'  => ['nullable', 'boolean'],
            'room_ids'         => ['nullable', 'array'],
            'room_ids.*'       => ['integer', 'distinct'],
            'membership_ids'   => ['nullable', 'array'],
            'membership_ids.*' => ['integer', 'distinct'],
            'custom_amounts'   => ['nullable', 'array'],
            'custom_amounts.*' => ['nullable', 'string'],
            'notes'            => ['nullable', 'string', 'max:500'],
        ], [
            'expense_id.required' => 'Please select an eligible approved expense to allocate.',
            'scope.in'            => 'Choose a valid allocation scope.',
            'method.in'           => 'Choose a valid allocation method.',
        ]);
    }

    private function findOwnMessExpenseOrFail(Membership $actor, int $expenseId): Expense
    {
        $expense = Expense::with('billingPeriod')->find($expenseId);

        if (! $expense || ! $expense->billingPeriod || (int) $expense->billingPeriod->mess_id !== (int) $actor->mess_id) {
            abort(404);
        }

        return $expense;
    }

    private function requireActiveMembership(Request $request, array $with = []): Membership
    {
        $query = $request->user()?->activeMembership();

        if ($query && $with !== []) {
            $query->with($with);
        }

        $membership = $query?->first();

        if (! $membership) {
            abort(403, 'You must belong to an active mess to access expense allocations.');
        }

        return $membership;
    }

    private function requireManagerMembership(Request $request, array $with = []): Membership
    {
        $membership = $this->requireActiveMembership($request, $with);

        if (! $membership->isManager()) {
            abort(403, 'Only the mess manager can allocate shared expenses.');
        }

        return $membership;
    }
}
