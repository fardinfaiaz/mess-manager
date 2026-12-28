<?php

namespace App\Http\Controllers;

use App\Models\BillingPeriod;
use App\Models\Membership;
use App\Models\RepairTicket;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// F19 Room Maintenance and Repair Request
class RepairTicketController extends Controller
{
    // The report form and every ticket this member may see, urgent open ones first
    public function index(Request $request)
    {
        $membership = $this->membership($request);
        $status = $request->query('status');

        $tickets = RepairTicket::visibleTo($membership)
            ->when(array_key_exists((string) $status, RepairTicket::STATUSES), fn ($q) => $q->where('status', $status))
            ->with(['membership.user', 'room'])
            ->latest()
            ->get()
            ->sortByDesc(fn ($ticket) => $ticket->priority === 'urgent' && $ticket->nextStatuses() !== []);

        return view('repair_tickets.index', compact('membership', 'tickets', 'status'));
    }

    // Report a problem in the member's own room or in a shared area
    public function store(Request $request)
    {
        $membership = $this->membership($request);

        $data = $request->validate([
            'location'    => ['required', Rule::in($membership->room_id ? ['room', 'shared'] : ['shared'])],
            'category'    => ['required', Rule::in(array_keys(RepairTicket::CATEGORIES))],
            'priority'    => ['required', Rule::in(array_keys(RepairTicket::PRIORITIES))],
            'description' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'description.min' => 'Describe the problem in at least :min characters.',
        ]);

        $ticket = RepairTicket::report($membership, [
            'room_id'     => $data['location'] === 'room' ? $membership->room_id : null,
            'category'    => $data['category'],
            'priority'    => $data['priority'],
            'description' => $data['description'],
        ]);

        return redirect()->route('maintenance.show', $ticket)->with('success', 'Request submitted.');
    }

    // One ticket with its full history
    public function show(Request $request, RepairTicket $repairTicket)
    {
        $membership = $this->membership($request);

        if (! RepairTicket::visibleTo($membership)->whereKey($repairTicket->id)->exists()) {
            abort(404);
        }

        $repairTicket->load(['membership.user', 'room', 'updates.user']);

        return view('repair_tickets.show', ['membership' => $membership, 'ticket' => $repairTicket]);
    }

    // Manager: move the ticket to its next status
    public function updateStatus(Request $request, RepairTicket $repairTicket)
    {
        $membership = $this->membership($request);

        if ($repairTicket->mess_id != $membership->mess_id) {
            abort(404);
        }

        $data = $request->validate([
            'status'   => ['required', Rule::in(array_keys(RepairTicket::STATUSES))],
            'assignee' => ['nullable', 'string', 'max:100'],
            'cost'     => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'note'     => ['nullable', 'required_if:status,rejected', 'string', 'max:500'],
        ], [
            'note.required_if' => 'Write a reason when you reject a request.',
        ]);

        // A closed month is read-only, so no cost can be added to it
        if (($data['cost'] ?? 0) > 0 && BillingPeriod::currentFor($membership->mess_id)->isClosed()) {
            return back()->with('error', 'This month is closed, so a repair cost cannot be added.');
        }

        if (! $repairTicket->updateStatus($membership, $data)) {
            return back()->with('error', 'That status change is not allowed.');
        }

        return redirect()->route('maintenance.show', $repairTicket)->with('success', 'Request updated.');
    }

    // The routes use EnsureActiveMembership or EnsureManager, so a membership always exists here
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }
}
