<?php

namespace App\Http\Controllers;

use App\Models\Membership;
use App\Models\MoveOutRequest;
use Illuminate\Http\Request;

// F18 Move-Out Clearance and Deposit Settlement
class MoveOutController extends Controller
{
    // Manager: every request of the mess. Resident: the form and their own requests.
    public function index(Request $request)
    {
        $membership = $this->membership($request);

        $moveOuts = MoveOutRequest::where('mess_id', $membership->mess_id)
            ->when(! $membership->isManager(), fn ($q) => $q->where('membership_id', $membership->id))
            ->with(['membership.user', 'membership.room'])
            ->latest()
            ->get();

        return view('move_outs.index', [
            'membership' => $membership,
            'moveOuts'   => $moveOuts,
            'hasOpen'    => $moveOuts->contains(fn ($moveOut) => $moveOut->isOpen()),
        ]);
    }

    // Resident: ask to leave the mess
    public function store(Request $request)
    {
        $membership = $this->membership($request);

        if ($membership->isManager()) {
            return back()->with('error', 'The manager runs the mess and cannot request a move-out.');
        }
        if (MoveOutRequest::open()->where('membership_id', $membership->id)->exists()) {
            return back()->with('error', 'You already have an open move-out request.');
        }

        $data = $request->validate([
            'planned_date' => ['required', 'date', 'after_or_equal:today', 'before_or_equal:+90 days'],
            'reason'       => ['nullable', 'string', 'max:500'],
        ], [
            'planned_date.after_or_equal'  => 'The move-out date cannot be in the past.',
            'planned_date.before_or_equal' => 'The move-out date must be within 90 days.',
        ]);

        $moveOut = MoveOutRequest::create($data + [
            'mess_id'       => $membership->mess_id,
            'membership_id' => $membership->id,
        ]);

        return redirect()->route('move-outs.show', $moveOut)->with('success', 'Move-out requested.');
    }

    // The checklist and the settlement summary, for the resident and their manager
    public function show(Request $request, MoveOutRequest $moveOutRequest)
    {
        $isOwner = $moveOutRequest->membership->user_id == $request->user()->id;
        $isManager = $this->managesMessOf($request, $moveOutRequest);

        if (! $isOwner && ! $isManager) {
            abort(404);
        }

        $moveOutRequest->load(['membership.user', 'membership.room', 'mess', 'settler']);

        return view('move_outs.show', ['moveOut' => $moveOutRequest, 'isOwner' => $isOwner, 'isManager' => $isManager]);
    }

    // Resident: change their mind before the membership is closed
    public function cancel(Request $request, MoveOutRequest $moveOutRequest)
    {
        if ($moveOutRequest->membership_id != $this->membership($request)->id) {
            abort(404);
        }

        return $moveOutRequest->cancel()
            ? redirect()->route('move-outs.index')->with('success', 'Move-out cancelled.')
            : back()->with('error', 'This request is already closed.');
    }

    // Manager: save or correct the settlement summary
    public function settle(Request $request, MoveOutRequest $moveOutRequest)
    {
        $this->ensureManages($request, $moveOutRequest);

        $money = ['required', 'numeric', 'min:0', 'max:1000000'];
        $data = $request->validate([
            'deposit'         => $money,
            'reimbursement'   => $money,
            'dues'            => $money,
            'settlement_note' => ['nullable', 'string', 'max:500'],
        ]);

        return $moveOutRequest->settle($request->user(), $data)
            ? redirect()->route('move-outs.show', $moveOutRequest)->with('success', 'Settlement saved. The resident can see it now.')
            : back()->with('error', 'This request is already closed.');
    }

    // Manager: close the membership
    public function complete(Request $request, MoveOutRequest $moveOutRequest)
    {
        $this->ensureManages($request, $moveOutRequest);

        // Other problems first, so the manager sees the most useful message
        if ($problem = $moveOutRequest->completionProblem()) {
            return back()->with('error', $moveOutRequest->isOpen() ? $problem : 'This request is already closed.');
        }

        $request->validate([
            'payment_settled' => $moveOutRequest->needsPayment() ? ['accepted'] : ['nullable'],
        ], [
            'payment_settled.accepted' => 'Confirm that the payment is settled first.',
        ]);

        if (! $moveOutRequest->complete($request->boolean('payment_settled'))) {
            return back()->with('error', 'This request has changed. Check it and try again.');
        }

        return redirect()->route('move-outs.show', $moveOutRequest)
            ->with('success', "{$moveOutRequest->membership->user->name} has moved out and the seat is free.");
    }

    // The routes that use this have EnsureActiveMembership or EnsureManager, so it always exists
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }

    private function managesMessOf(Request $request, MoveOutRequest $moveOut): bool
    {
        $membership = $request->user()->activeMembership;

        return $membership && $membership->isManager() && $membership->mess_id == $moveOut->mess_id;
    }

    private function ensureManages(Request $request, MoveOutRequest $moveOut): void
    {
        if (! $this->managesMessOf($request, $moveOut)) {
            abort(404);
        }
    }
}
