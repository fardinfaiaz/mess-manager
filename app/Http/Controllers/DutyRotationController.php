<?php

namespace App\Http\Controllers;

use App\Models\DutyRotation;
use App\Models\Membership;
use App\Models\Room;
use App\Models\TaskType;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DutyRotationController extends Controller
{
    public function index(Request $request)
    {
        $membership = $this->requireActiveMembership($request, ['mess', 'room']);
        $mess = $membership->mess;

        $isManager = $membership->role === 'manager';
        $isRoomLeader = $membership->role === 'room_leader';
        $canManage = $isManager || ($isRoomLeader && $membership->room_id !== null);

        $rotationsQuery = DutyRotation::forMess($mess->id)
            ->with([
                'taskType',
                'room',
                'createdBy.user',
                'participants.membership.user',
                'participants.membership.room',
                'generatedAssignments' => fn ($q) => $q->with(['assignee.user', 'taskType'])->limit(5),
            ])
            ->orderByDesc('is_active')
            ->orderBy('next_due_date')
            ->orderByDesc('id');

        if (! $isManager) {
            $rotationsQuery->where(function ($q) use ($membership) {
                $q->whereNull('room_id');

                if ($membership->room_id !== null) {
                    $q->orWhere('room_id', $membership->room_id);
                }
            });
        }

        $rotations = $rotationsQuery->get();

        // Build read-only projections for each rotation without creating TaskAssignment rows.
        $upcomingByRotation = [];
        foreach ($rotations as $rotation) {
            $upcomingByRotation[$rotation->id] = $rotation->isActive()
                ? $rotation->upcomingSchedule(DutyRotation::DEFAULT_UPCOMING_COUNT)
                : [];
        }

        $activeTaskTypes = collect();
        $rooms = collect();
        $eligibleMembers = collect();

        if ($canManage) {
            $activeTaskTypes = TaskType::forMess($mess->id)
                ->active()
                ->orderBy('name')
                ->get();

            if ($isManager) {
                $rooms = Room::where('mess_id', $mess->id)
                    ->orderBy('name')
                    ->get();

                $eligibleMembers = Membership::where('mess_id', $mess->id)
                    ->where('status', 'active')
                    ->where('role', '!=', 'manager')
                    ->with(['user', 'room'])
                    ->get()
                    ->sortBy(fn (Membership $m) => strtolower($m->user->name))
                    ->values();
            } else {
                $rooms = Room::where('mess_id', $mess->id)
                    ->whereKey($membership->room_id)
                    ->get();

                $eligibleMembers = Membership::where('mess_id', $mess->id)
                    ->where('status', 'active')
                    ->where('role', '!=', 'manager')
                    ->where('room_id', $membership->room_id)
                    ->with(['user', 'room'])
                    ->get()
                    ->sortBy(fn (Membership $m) => strtolower($m->user->name))
                    ->values();
            }
        }

        return view('duty_rotations.index', [
            'mess'               => $mess,
            'membership'         => $membership,
            'isManager'          => $isManager,
            'isRoomLeader'       => $isRoomLeader,
            'canManage'          => $canManage,
            'frequencies'        => DutyRotation::FREQUENCIES,
            'rotations'          => $rotations,
            'upcomingByRotation' => $upcomingByRotation,
            'activeTaskTypes'    => $activeTaskTypes,
            'rooms'              => $rooms,
            'eligibleMembers'    => $eligibleMembers,
        ]);
    }

    public function store(Request $request)
    {
        $actor = $this->requireManagerOrRoomLeader($request);

        if ($actor->role === 'room_leader' && $actor->room_id === null) {
            abort(403, 'You must be assigned to a room to create a duty rotation as a room leader.');
        }

        $data = $request->validate([
            'task_type_id' => [
                'required',
                'integer',
                Rule::exists('task_types', 'id')
                    ->where('mess_id', $actor->mess_id)
                    ->where('is_active', 1),
            ],
            'room_id' => [
                'nullable',
                'integer',
                Rule::exists('rooms', 'id')->where('mess_id', $actor->mess_id),
            ],
            'frequency' => [
                'required',
                Rule::in(array_keys(DutyRotation::FREQUENCIES)),
            ],
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'notes'      => ['nullable', 'string', 'max:500'],
            'participant_ids'   => ['required', 'array', 'min:1'],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
            'positions'         => ['nullable', 'array'],
            'positions.*'       => ['nullable', 'integer', 'min:1'],
        ], [
            'task_type_id.exists'       => 'Please select an active task type from your mess.',
            'room_id.exists'            => 'Please select a room from your mess.',
            'start_date.after_or_equal' => 'The start date must be today or a future date.',
            'participant_ids.required'  => 'Select at least one eligible resident for the rotation.',
            'participant_ids.min'       => 'Select at least one eligible resident for the rotation.',
            'participant_ids.*.distinct' => 'Each resident can only appear once in a rotation.',
        ]);

        $targetRoomId = isset($data['room_id']) && $data['room_id'] !== null ? (int) $data['room_id'] : null;

        if ($actor->role === 'room_leader') {
            if ($targetRoomId === null || $targetRoomId !== (int) $actor->room_id) {
                abort(403, 'Room leaders can only create duty rotations scoped to their own room.');
            }
        }

        $orderedParticipantIds = $this->orderParticipantIds($data['participant_ids'], $data['positions'] ?? []);
        $this->validateParticipantsForScope($actor->mess_id, $targetRoomId, $orderedParticipantIds);

        DutyRotation::createWithParticipants([
            'mess_id'                  => $actor->mess_id,
            'room_id'                  => $targetRoomId,
            'task_type_id'             => (int) $data['task_type_id'],
            'created_by_membership_id' => $actor->id,
            'frequency'                => $data['frequency'],
            'start_date'               => $data['start_date'],
            'notes'                    => $data['notes'] ?? null,
        ], $orderedParticipantIds);

        return redirect()->route('duty-rotations.index')
            ->with('success', 'Recurring duty rotation created.');
    }

    public function update(Request $request, DutyRotation $dutyRotation)
    {
        $actor = $this->requireManagerOrRoomLeader($request);
        $this->ensureOwnMessRotation($actor, $dutyRotation);

        if (! $dutyRotation->canBeManagedBy($actor)) {
            abort(403, 'You are not authorized to edit this duty rotation.');
        }

        $data = $request->validate([
            'task_type_id' => [
                'required',
                'integer',
                Rule::exists('task_types', 'id')->where('mess_id', $actor->mess_id),
            ],
            'frequency' => [
                'required',
                Rule::in(array_keys(DutyRotation::FREQUENCIES)),
            ],
            'start_date' => ['nullable', 'date'],
            'notes'      => ['nullable', 'string', 'max:500'],
            'participant_ids'   => ['required', 'array', 'min:1'],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
            'positions'         => ['nullable', 'array'],
            'positions.*'       => ['nullable', 'integer', 'min:1'],
        ], [
            'task_type_id.exists'        => 'Please select a task type from your mess.',
            'participant_ids.required'   => 'Select at least one eligible resident for the rotation.',
            'participant_ids.min'        => 'Select at least one eligible resident for the rotation.',
            'participant_ids.*.distinct' => 'Each resident can only appear once in a rotation.',
        ]);

        $orderedParticipantIds = $this->orderParticipantIds($data['participant_ids'], $data['positions'] ?? []);

        DB::transaction(function () use ($actor, $dutyRotation, $data, $orderedParticipantIds) {
            /** @var DutyRotation $locked */
            $locked = DutyRotation::whereKey($dutyRotation->id)
                ->where('mess_id', $actor->mess_id)
                ->lockForUpdate()
                ->firstOrFail();

            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            if (! $freshActor || ! in_array($freshActor->role, ['manager', 'room_leader'], true) || ! $locked->canBeManagedBy($freshActor)) {
                abort(403, 'You are not authorized to edit this duty rotation.');
            }

            $newTaskTypeId = (int) $data['task_type_id'];
            if ($newTaskTypeId !== (int) $locked->task_type_id) {
                $taskType = TaskType::whereKey($newTaskTypeId)
                    ->where('mess_id', $locked->mess_id)
                    ->where('is_active', true)
                    ->first();

                if (! $taskType) {
                    throw ValidationException::withMessages([
                        'task_type_id' => 'Please select an active task type from your mess.',
                    ]);
                }

                $locked->task_type_id = $newTaskTypeId;
            }

            if ($data['frequency'] !== $locked->frequency) {
                if (! $locked->canFrequencyBeEdited()) {
                    throw ValidationException::withMessages([
                        'frequency' => 'The frequency cannot be changed after duties have already been generated.',
                    ]);
                }

                $locked->frequency = $data['frequency'];
            }

            $locked->notes = $data['notes'] ?? null;

            if (! empty($data['start_date'])) {
                $incomingStart = Carbon::parse($data['start_date'])->startOfDay()->toDateString();
                $currentStart = $locked->start_date->toDateString();

                if ($incomingStart !== $currentStart) {
                    if (! $locked->canStartDateBeEdited()) {
                        throw ValidationException::withMessages([
                            'start_date' => 'The start date cannot be changed after duties have already been generated.',
                        ]);
                    }

                    if (Carbon::parse($incomingStart)->lt(today())) {
                        throw ValidationException::withMessages([
                            'start_date' => 'The start date must be today or a future date.',
                        ]);
                    }

                    $locked->start_date = $incomingStart;
                }
            }

            $locked->next_due_date = $locked->cycleDateForStep($locked->cycles_generated)->toDateString();

            try {
                $locked->syncParticipantsWhileLocked($orderedParticipantIds);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages([
                    'participant_ids' => $e->getMessage(),
                ]);
            }
        });

        return redirect()->route('duty-rotations.index')
            ->with('success', 'Duty rotation updated.');
    }

    public function toggle(Request $request, DutyRotation $dutyRotation)
    {
        $actor = $this->requireManagerOrRoomLeader($request);
        $this->ensureOwnMessRotation($actor, $dutyRotation);

        if (! $dutyRotation->canBeManagedBy($actor)) {
            abort(403, 'You are not authorized to update this duty rotation.');
        }

        if (! $dutyRotation->toggleActive($actor)) {
            abort(403, 'You are not authorized to update this duty rotation.');
        }

        $label = $dutyRotation->isActive() ? 'resumed' : 'paused';

        return redirect()->route('duty-rotations.index')
            ->with('success', "Duty rotation {$label}.");
    }

    public function generateNext(Request $request, DutyRotation $dutyRotation)
    {
        $actor = $this->requireManagerOrRoomLeader($request);
        $this->ensureOwnMessRotation($actor, $dutyRotation);

        if (! $dutyRotation->canBeManagedBy($actor)) {
            abort(403, 'You are not authorized to generate duties for this rotation.');
        }

        $data = $request->validate([
            'expected_cycle_date' => ['required', 'date_format:Y-m-d'],
        ], [
            'expected_cycle_date.required'    => 'Missing cycle date confirmation. Refresh the page and try again.',
            'expected_cycle_date.date_format' => 'Invalid cycle date format.',
        ]);

        $result = $dutyRotation->generateNextWithReason($actor, $data['expected_cycle_date']);

        if ($result['forbidden']) {
            abort(403, $result['error'] ?? 'You are not authorized to generate duties for this rotation.');
        }

        if ($result['assignment'] === null) {
            return redirect()->route('duty-rotations.index')
                ->with('error', $result['error'] ?? 'Could not generate the next duty assignment.');
        }

        $assignment = $result['assignment'];

        return redirect()->route('duty-rotations.index')
            ->with(
                'success',
                "Generated \"{$assignment->taskType->name}\" for {$assignment->assignee->user->name} (due {$assignment->due_date->format('Y-m-d')})."
            );
    }

    /**
     * Sorts selected participant IDs by explicit numeric positions when supplied,
     * otherwise preserving the submitted array order.
     *
     * @param  array<int, int|string>  $participantIds
     * @param  array<int|string, int|string|null>  $positions
     * @return array<int, int>
     */
    private function orderParticipantIds(array $participantIds, array $positions): array
    {
        $ids = array_values(array_map('intval', $participantIds));

        if ($positions === []) {
            return $ids;
        }

        $indexed = [];
        foreach ($ids as $originalIndex => $id) {
            $rawPos = $positions[$id] ?? $positions[(string) $id] ?? null;
            $pos = ($rawPos !== null && $rawPos !== '') ? (int) $rawPos : PHP_INT_MAX;
            $indexed[] = [
                'id'    => $id,
                'pos'   => $pos,
                'index' => $originalIndex,
            ];
        }

        usort($indexed, fn ($a, $b) => [$a['pos'], $a['index']] <=> [$b['pos'], $b['index']]);

        return array_column($indexed, 'id');
    }

    /**
     * @param  array<int, int>  $participantIds
     */
    private function validateParticipantsForScope(int $messId, ?int $roomId, array $participantIds): void
    {
        $members = Membership::whereIn('id', $participantIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        foreach ($participantIds as $id) {
            $member = $members->get($id);

            if (! $member || (int) $member->mess_id !== $messId) {
                throw ValidationException::withMessages([
                    'participant_ids' => 'All selected participants must belong to your mess.',
                ]);
            }

            if ($member->status !== 'active') {
                throw ValidationException::withMessages([
                    'participant_ids' => 'Inactive or departed residents cannot be added to a rotation.',
                ]);
            }

            if ($member->role === 'manager') {
                throw ValidationException::withMessages([
                    'participant_ids' => 'Managers cannot be added as rotation participants.',
                ]);
            }

            if ($roomId !== null && ($member->room_id === null || (int) $member->room_id !== $roomId)) {
                throw ValidationException::withMessages([
                    'participant_ids' => 'Room-scoped rotations can only include active residents of that room.',
                ]);
            }
        }
    }

    private function requireActiveMembership(Request $request, array $with = []): Membership
    {
        $query = $request->user()?->activeMembership();

        if ($query && $with !== []) {
            $query->with($with);
        }

        $membership = $query?->first();

        if (! $membership) {
            abort(403, 'You must belong to an active mess to access duty rotations.');
        }

        return $membership;
    }

    private function requireManagerOrRoomLeader(Request $request): Membership
    {
        $membership = $this->requireActiveMembership($request);

        if (! in_array($membership->role, ['manager', 'room_leader'], true)) {
            abort(403, 'Only a mess manager or room leader can perform this action.');
        }

        return $membership;
    }

    private function ensureOwnMessRotation(Membership $actor, DutyRotation $dutyRotation): void
    {
        if ((int) $dutyRotation->mess_id !== (int) $actor->mess_id) {
            abort(404);
        }
    }
}
