<?php

namespace App\Http\Controllers;

use App\Models\HouseRule;
use App\Models\Membership;
use App\Models\TaskAssignment;
use App\Models\Violation;
use Illuminate\Http\Request;

class ViolationController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireActiveMembership($request, ['mess', 'room']);
        $mess = $membership->mess;
        $isManager = $membership->isManager();

        $statusFilter = (string) $request->query('status', 'all');
        if ($statusFilter !== 'all' && ! array_key_exists($statusFilter, Violation::STATUSES)) {
            $statusFilter = 'all';
        }

        if (! $isManager) {
            // Residents see ONLY their own violation records and fines (read-only).
            $myViolations = Violation::forMess($mess->id)
                ->forMembership($membership->id)
                ->when($statusFilter !== 'all', fn ($q) => $q->where('status', $statusFilter))
                ->with(['houseRule', 'taskAssignment.taskType'])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            $unpostedFineCents = Violation::forMess($mess->id)
                ->forMembership($membership->id)
                ->unpostedFines()
                ->get(['fine_amount'])
                ->sum(fn (Violation $v) => $v->fineCents());

            return view('violations.index', [
                'mess'              => $mess,
                'membership'        => $membership,
                'isManager'         => false,
                'statusFilter'      => $statusFilter,
                'statuses'          => Violation::STATUSES,
                'myViolations'      => $myViolations,
                'unpostedFineTotal' => Violation::fromCents($unpostedFineCents),
            ]);
        }

        $violations = Violation::forMess($mess->id)
            ->when($statusFilter !== 'all', fn ($q) => $q->where('status', $statusFilter))
            ->with([
                'houseRule',
                'membership.user',
                'membership.room',
                'taskAssignment.taskType',
                'recordedBy.user',
                'appliedBy.user',
                'reversedBy.user',
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $activeRules = HouseRule::forMess($mess->id)
            ->active()
            ->orderBy('title')
            ->get();

        $eligibleResidents = Membership::where('mess_id', $mess->id)
            ->where('status', 'active')
            ->where('role', '!=', 'manager')
            ->with(['user', 'room'])
            ->get()
            ->sortBy(fn (Membership $m) => strtolower($m->user->name))
            ->values();

        $taskAssignments = TaskAssignment::forMess($mess->id)
            ->with(['taskType', 'assignee.user'])
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return view('violations.index', [
            'mess'              => $mess,
            'membership'        => $membership,
            'isManager'         => true,
            'statusFilter'      => $statusFilter,
            'statuses'          => Violation::STATUSES,
            'violations'        => $violations,
            'activeRules'       => $activeRules,
            'eligibleResidents' => $eligibleResidents,
            'taskAssignments'   => $taskAssignments,
        ]);
    }

    public function store(Request $request)
    {
        $actor = $this->requireManagerMembership($request);

        $data = $request->validate([
            'house_rule_id'      => ['required', 'integer'],
            'membership_id'      => ['required', 'integer'],
            'date'               => ['required', 'date'],
            'fine_amount'        => ['nullable', 'string'],
            'note'               => ['nullable', 'string', 'max:1000'],
            'task_assignment_id' => ['nullable', 'integer'],
        ], [
            'house_rule_id.required' => 'Please select a house rule.',
            'membership_id.required' => 'Please select a resident.',
            'date.required'          => 'Please provide the violation date.',
        ]);

        $taskAssignmentId = isset($data['task_assignment_id']) && $data['task_assignment_id'] !== null
            ? (int) $data['task_assignment_id']
            : null;

        $result = Violation::record(
            $actor,
            (int) $data['house_rule_id'],
            (int) $data['membership_id'],
            $data['date'],
            $data['fine_amount'] ?? null,
            $data['note'] ?? null,
            $taskAssignmentId
        );

        if ($result['violation'] === null) {
            if ($result['status'] === 403) {
                abort(403, $result['error'] ?? 'Only the active mess manager can record violations.');
            }

            return redirect()->route('violations.index')
                ->with('error', $result['error'] ?? 'Could not record the violation.');
        }

        return redirect()->route('violations.index')
            ->with('success', 'House-rule violation recorded.');
    }

    public function applyFine(Request $request, Violation $violation)
    {
        $actor = $this->requireManagerMembership($request);
        $this->ensureOwnMessViolation($actor, $violation);

        $result = $violation->applyFineWithReason($actor);

        if (! $result['ok']) {
            if ($result['status'] === 403) {
                abort(403, $result['error'] ?? 'Only the active mess manager can apply fines.');
            }

            if ($result['status'] === 404) {
                abort(404);
            }

            return redirect()->route('violations.index')
                ->with('error', $result['error'] ?? 'Could not apply this fine.');
        }

        return redirect()->route('violations.index')
            ->with('success', "Fine of {$violation->fine_amount} BDT applied (pending future ledger posting).");
    }

    public function reverse(Request $request, Violation $violation)
    {
        $actor = $this->requireManagerMembership($request);
        $this->ensureOwnMessViolation($actor, $violation);

        $data = $request->validate([
            'reversal_reason' => ['required', 'string', 'max:255'],
        ], [
            'reversal_reason.required' => 'Please provide a reason for reversing this violation.',
        ]);

        $result = $violation->reverseWithReason($actor, $data['reversal_reason']);

        if (! $result['ok']) {
            if ($result['status'] === 403) {
                abort(403, $result['error'] ?? 'Only the active mess manager can reverse violations.');
            }

            if ($result['status'] === 404) {
                abort(404);
            }

            return redirect()->route('violations.index')
                ->with('error', $result['error'] ?? 'Could not reverse this violation.');
        }

        return redirect()->route('violations.index')
            ->with('success', 'Violation reversed and preserved in history.');
    }

    private function requireActiveMembership(Request $request, array $with = []): Membership
    {
        $query = $request->user()?->activeMembership();

        if ($query && $with !== []) {
            $query->with($with);
        }

        $membership = $query?->first();

        if (! $membership) {
            abort(403, 'You must belong to an active mess to access violations and fines.');
        }

        return $membership;
    }

    private function requireManagerMembership(Request $request): Membership
    {
        $membership = $this->requireActiveMembership($request);

        if (! $membership->isManager()) {
            abort(403, 'Only the mess manager can perform this action.');
        }

        return $membership;
    }

    private function ensureOwnMessViolation(Membership $actor, Violation $violation): void
    {
        if ((int) $violation->mess_id !== (int) $actor->mess_id) {
            abort(404);
        }
    }
}
