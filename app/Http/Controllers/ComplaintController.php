<?php

namespace App\Http\Controllers;

use App\Models\Complaint;
use App\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// F17 Feedback and Complaint Registry
class ComplaintController extends Controller
{
    // Manager: everything in the mess. Resident: the form and their own submissions.
    public function index(Request $request)
    {
        $membership = $this->membership($request);
        $status = $request->query('status');

        $complaints = Complaint::visibleTo($membership)
            ->when(array_key_exists((string) $status, Complaint::STATUSES), fn ($q) => $q->where('status', $status))
            ->with(['membership.user', 'membership.room', 'responder'])
            ->latest()
            ->get();

        return view('complaints.index', compact('membership', 'complaints', 'status'));
    }

    // Resident: submit a complaint, feedback or suggestion
    public function store(Request $request)
    {
        $membership = $this->membership($request);

        if ($membership->isManager()) {
            return back()->with('error', 'Managers answer complaints and cannot submit them.');
        }

        $data = $request->validate([
            'type'    => ['required', Rule::in(array_keys(Complaint::TYPES))],
            'subject' => ['required', 'string', 'min:5', 'max:150'],
            'body'    => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'subject.min' => 'The subject must be at least :min characters.',
            'body.min'    => 'Describe it in at least :min characters.',
        ]);

        Complaint::create($data + [
            'mess_id'       => $membership->mess_id,
            'membership_id' => $membership->id,
        ]);

        return redirect()->route('complaints.index')->with('success', 'Submitted. The manager can see it now.');
    }

    // Manager: reply and update the status
    public function respond(Request $request, Complaint $complaint)
    {
        if ($complaint->mess_id != $this->membership($request)->mess_id) {
            abort(404);
        }

        $data = $request->validate([
            'status'   => ['required', Rule::in(array_keys(Complaint::STATUSES))],
            'response' => ['required', 'string', 'min:3', 'max:2000'],
        ], [
            'response.required' => 'Write a response for the resident.',
        ]);

        if (! $complaint->respond($request->user(), $data['status'], $data['response'])) {
            return back()->with('error', 'That status change is not allowed.');
        }

        return redirect()->route('complaints.index')->with('success', 'Response saved.');
    }

    // Resident: take back their own complaint
    public function withdraw(Request $request, Complaint $complaint)
    {
        if ($complaint->membership_id != $this->membership($request)->id) {
            abort(404);
        }

        if (! $complaint->withdraw()) {
            return back()->with('error', 'The manager has already started on this, so it cannot be withdrawn.');
        }

        return redirect()->route('complaints.index')->with('success', 'Withdrawn.');
    }

    // The routes use EnsureActiveMembership or EnsureManager, so a membership always exists here
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }
}
