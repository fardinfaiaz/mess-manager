<?php

namespace App\Http\Controllers;

use App\Models\Membership;
use App\Models\Warning;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// F13 Warning and Strike System
class WarningController extends Controller
{
    // Managers get the control page, residents get their own warnings
    public function index(Request $request)
    {
        $membership = $this->membership($request);

        if (! $membership->isManager()) {
            return view('warnings.history', ['member' => $membership] + $this->historyOf($membership));
        }

        $members = $membership->mess->activeMembers()
            ->where('role', '!=', 'manager')
            ->with('user', 'room')
            ->withCount(['warnings', 'warnings as strikes_count' => fn ($q) => $q->strikes()])
            ->get()
            ->sortByDesc('strikes_count');

        return view('warnings.manage', ['mess' => $membership->mess, 'members' => $members]);
    }

    // Manager: record a warning for a resident of the mess
    public function store(Request $request)
    {
        $data = $request->validate([
            'membership_id' => ['required', Rule::exists('memberships', 'id')
                                ->where('mess_id', $this->membership($request)->mess_id)
                                ->where('status', 'active')
                                ->whereNot('role', 'manager')],
            'reason'        => ['required', 'string', 'min:5', 'max:500'],
            'date'          => ['required', 'date', 'before_or_equal:today'],
        ], [
            'membership_id.required' => 'Choose a resident.',
            'membership_id.exists'   => 'Choose a current resident of your own mess.',
            'reason.required'        => 'Write the reason for the warning.',
            'reason.min'             => 'The reason must be at least :min characters.',
            'date.before_or_equal'   => 'The date cannot be in the future.',
        ]);

        $warning = Warning::create($data + [
            'issued_by'         => $request->user()->id,
            'counted_in_strike' => $request->boolean('counted_in_strike'),
        ]);

        $member = $warning->membership;
        $message = "Warning recorded for {$member->user->name}. Strikes: {$member->strikeCount()} of " . Warning::STRIKE_LIMIT . '.';

        return redirect()->route('warnings.index')->with('success', $message);
    }

    // Manager: full warning history of one resident
    public function show(Request $request, Membership $membership)
    {
        $this->ensureOwnMess($request, $membership);

        return view('warnings.history', ['member' => $membership] + $this->historyOf($membership));
    }

    // Manager: remove a strike, or count it again
    public function toggleStrike(Request $request, Warning $warning)
    {
        $this->ensureOwnMess($request, $warning->membership);

        $warning->toggleStrike();

        return back()->with('success', $warning->counted_in_strike
            ? 'This warning now counts as a strike.'
            : 'Strike removed. The warning stays in the history.');
    }

    // Data shared by the resident page and the manager's history page
    private function historyOf(Membership $member): array
    {
        return [
            'warnings'    => $member->warnings()->with('issuer')->latest('date')->latest('id')->get(),
            'strikeCount' => $member->strikeCount(),
        ];
    }

    // The routes use EnsureActiveMembership or EnsureManager, so a membership always exists here
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }

    // Managers only touch residents of their own mess
    private function ensureOwnMess(Request $request, Membership $member): void
    {
        if ($member->mess_id != $this->membership($request)->mess_id) {
            abort(404);
        }
    }
}
