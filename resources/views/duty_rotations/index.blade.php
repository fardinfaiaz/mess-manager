@extends('layouts.app')

@section('title', 'Recurring duty rotations')

@section('content')
    <style>
        .f11-meta { color: #555; font-size: 13px; margin: 4px 0; }
        .f11-date-input { width: 100%; padding: 9px; margin-top: 4px; box-sizing: border-box; border: 1px solid #bbb; border-radius: 4px; font-family: inherit; }
        .f11-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; align-items: center; }
        .f11-actions form { margin: 0; }
        .f11-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
        .f11-badge-active { background: #e5f4e4; color: #1b5e20; }
        .f11-badge-paused { background: #eee; color: #555; }
        .f11-badge-overdue { background: #fbebeb; color: #b00020; }
        .f11-badge-projected { background: #f4f6f8; color: #1f3b57; border: 1px dashed #1f3b57; }
        .f11-badge-pending { background: #f4f6f8; color: #222; border: 1px solid #bbb; }
        .f11-badge-in_progress { background: #e8eef5; color: #1f3b57; }
        .f11-badge-done { background: #e5f4e4; color: #1b5e20; }
        .f11-badge-verified { background: #1f3b57; color: #fff; }
        .f11-badge-missed { background: #fbebeb; color: #b00020; }
        .f11-badge-skipped { background: #fff3cd; color: #664d03; }
        .f11-table-wrap { overflow-x: auto; }
        .f11-participants { list-style: none; padding: 0; margin: 8px 0 0; }
        .f11-participants li { display: flex; align-items: center; gap: 8px; padding: 4px 0; border-bottom: 1px solid #eee; }
        .f11-participants li input[type=checkbox] { width: auto; margin: 0; }
        .f11-pos-input { width: 64px !important; padding: 4px 6px !important; margin: 0 !important; }
        .f11-section-box { background: #f8fafc; border: 1px solid #e1e7ee; border-radius: 6px; padding: 10px 12px; margin-top: 12px; }
        .f11-edit-details { margin-top: 12px; }
        .f11-edit-details summary { cursor: pointer; font-weight: bold; color: #1f3b57; }
        .f11-mine { font-weight: bold; color: #1f3b57; }
        .f11-inline-chip { display: inline-block; padding: 2px 6px; margin: 2px 4px 2px 0; border-radius: 4px; background: #e8eef5; color: #1f3b57; font-size: 12px; }
        .f11-inline-chip-next { background: #1f3b57; color: #fff; font-weight: bold; }
        .f11-inline-chip-ineligible { background: #fff3cd; color: #664d03; text-decoration: line-through; }
    </style>

    <h2>Recurring duty rotations &mdash; {{ $mess->name }}</h2>
    <p class="f11-meta">
        Schedules display <strong>projected upcoming turns</strong> without creating premature household tasks.
        Generate the next cycle manually to create a real task in <a href="{{ route('tasks.index') }}">Household tasks</a> (where it can be tracked and traded via <a href="{{ route('duty-trades.index') }}">Duty exchanges</a>).
    </p>

    @if ($isRoomLeader)
        <p class="f11-meta">
            Room leader scope:
            <strong>{{ $membership->room ? 'Room ' . $membership->room->name : 'Not assigned to a room' }}</strong>
            @if (! $membership->room)
                &mdash; ask the manager to assign you to a room before managing rotations.
            @endif
        </p>
    @endif

    @if ($errors->any())
        <div class="flash flash-error">{{ $errors->first() }}</div>
    @endif

    @if ($canManage)
        <div class="card">
            <h3 style="margin-top:0">Create a recurring duty rotation</h3>

            @if ($activeTaskTypes->isEmpty())
                <p>No active task types exist yet.</p>
                @if ($isManager)
                    <a class="btn btn-sm" href="{{ route('task-types.index') }}">Add task types</a>
                @endif
            @elseif ($eligibleMembers->isEmpty())
                <p>There are no active non-manager residents available for a rotation yet.</p>
            @else
                <form method="POST" action="{{ route('duty-rotations.store') }}">
                    @csrf
                    <input type="hidden" name="form_type" value="create">

                    @php
                        $isCreateOld = old('form_type') !== 'edit';
                    @endphp

                    <label for="create_task_type_id">Task type</label>
                    <select id="create_task_type_id" name="task_type_id" required>
                        <option value="">Select a task type</option>
                        @foreach ($activeTaskTypes as $type)
                            <option value="{{ $type->id }}" @selected($isCreateOld && (string) old('task_type_id') === (string) $type->id)>
                                {{ $type->name }}
                            </option>
                        @endforeach
                    </select>

                    <label for="create_room_id">Scope</label>
                    @if ($isManager)
                        <select id="create_room_id" name="room_id">
                            <option value="" @selected(! $isCreateOld || old('room_id') === '' || old('room_id') === null)>Whole mess</option>
                            @foreach ($rooms as $room)
                                <option value="{{ $room->id }}" @selected($isCreateOld && (string) old('room_id') === (string) $room->id)>
                                    Room {{ $room->name }}
                                </option>
                            @endforeach
                        </select>
                        <div class="f11-meta">If you choose a room, all selected participants must live in that room.</div>
                    @else
                        <input type="hidden" name="room_id" value="{{ $membership->room_id }}">
                        <p class="f11-meta"><strong>Room {{ $membership->room->name }}</strong> (room leader scope)</p>
                    @endif

                    <label for="create_frequency">Frequency</label>
                    <select id="create_frequency" name="frequency" required>
                        @foreach ($frequencies as $key => $label)
                            <option value="{{ $key }}" @selected(($isCreateOld ? old('frequency', 'weekly') : 'weekly') === $key)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>

                    <label for="create_start_date">Start date</label>
                    <input
                        type="date"
                        id="create_start_date"
                        name="start_date"
                        class="f11-date-input"
                        value="{{ $isCreateOld ? old('start_date', now()->toDateString()) : now()->toDateString() }}"
                        min="{{ now()->toDateString() }}"
                        required
                    >

                    <label>Participants &amp; rotation order</label>
                    <div class="f11-meta">At least 1 resident is required. Add 2 or more residents to alternate turns between different members.</div>
                    <ul class="f11-participants">
                        @foreach ($eligibleMembers as $idx => $member)
                            <li>
                                <input
                                    type="checkbox"
                                    id="create_part_{{ $member->id }}"
                                    name="participant_ids[]"
                                    value="{{ $member->id }}"
                                    @checked($isCreateOld && is_array(old('participant_ids')) && in_array((string) $member->id, array_map('strval', old('participant_ids')), true))
                                >
                                <label for="create_part_{{ $member->id }}" style="margin:0;font-weight:normal;flex:1">
                                    {{ $member->user->name }}
                                    <span class="f11-meta">({{ $member->room ? 'Room ' . $member->room->name : 'no room' }})</span>
                                </label>
                                <span class="f11-meta">Order:</span>
                                <input
                                    type="number"
                                    name="positions[{{ $member->id }}]"
                                    class="f11-pos-input"
                                    min="1"
                                    value="{{ $isCreateOld ? old("positions.{$member->id}", $idx + 1) : ($idx + 1) }}"
                                >
                            </li>
                        @endforeach
                    </ul>

                    <label for="create_notes">Notes (optional)</label>
                    <textarea id="create_notes" name="notes" rows="2" maxlength="500">{{ $isCreateOld ? old('notes') : '' }}</textarea>

                    <button type="submit" class="btn">Create rotation</button>
                </form>
            @endif
        </div>
    @endif

    <h3>Rotation schedules</h3>

    @forelse ($rotations as $rotation)
        @php
            $canManageThis = $rotation->canBeManagedBy($membership);
            $nextSlot = $rotation->nextEligibleSlot(null, $rotation->participants);
            $upcoming = $upcomingByRotation[$rotation->id] ?? [];
            $editableMembers = $canManageThis
                ? ($rotation->room_id !== null
                    ? $eligibleMembers->where('room_id', $rotation->room_id)->values()
                    : $eligibleMembers)
                : collect();
            $currentParticipantIds = $rotation->participants->pluck('membership_id')->map('intval')->all();
            $currentPositionMap = $rotation->participants->pluck('position', 'membership_id');
        @endphp

        <div class="card">
            <p style="margin-top:0">
                <strong>{{ $rotation->taskType?->name ?? 'Task' }}</strong>
                <span class="f11-badge">{{ $rotation->frequencyLabel() }}</span>
                <span class="f11-badge">{{ $rotation->scopeLabel() }}</span>
                @if ($rotation->isActive())
                    <span class="f11-badge f11-badge-active">Active</span>
                @else
                    <span class="f11-badge f11-badge-paused">Paused</span>
                @endif
                @if ($rotation->isOverdue())
                    <span class="f11-badge f11-badge-overdue">Overdue cycle</span>
                @endif
                @if ($rotation->taskType && ! $rotation->taskType->isActive())
                    <span class="f11-badge f11-badge-skipped">Task type inactive</span>
                @endif
            </p>

            <p class="f11-meta">
                Started: <strong>{{ $rotation->start_date->format('Y-m-d') }}</strong>
                &middot; Next cycle date: <strong>{{ $rotation->next_due_date->format('Y-m-d') }}</strong>
                &middot; Cycles generated: <strong>{{ $rotation->cycles_generated }}</strong>
            </p>

            @if ($rotation->notes)
                <p class="f11-meta">Notes: {{ $rotation->notes }}</p>
            @endif

            <p class="f11-meta" style="margin-top:8px">
                <strong>Rotation order:</strong>
                @forelse ($rotation->participants as $participant)
                    @php
                        $pMember = $participant->membership;
                        $eligible = $pMember && $rotation->isParticipantEligible($pMember);
                        $isNext = $nextSlot && (int) $nextSlot['membership']->id === (int) $pMember?->id;
                    @endphp
                    <span class="f11-inline-chip {{ $isNext ? 'f11-inline-chip-next' : '' }} {{ ! $eligible ? 'f11-inline-chip-ineligible' : '' }}">
                        {{ $participant->position + 1 }}. {{ $pMember?->user?->name ?? 'Removed' }}
                        @if (! $eligible) (skipped) @elseif ($isNext) (next) @endif
                    </span>
                @empty
                    <span>None</span>
                @endforelse
            </p>

            @if ($canManageThis)
                <div class="f11-actions">
                    @if ($rotation->isActive() && $nextSlot !== null && $rotation->taskType?->isActive())
                        <form
                            method="POST"
                            action="{{ route('duty-rotations.generate', $rotation) }}"
                            onsubmit="return confirm({{ \Illuminate\Support\Js::from('Generate the next duty assignment for ' . $rotation->next_due_date->format('Y-m-d') . ' (' . $nextSlot['membership']->user->name . ')?') }});"
                        >
                            @csrf
                            <input type="hidden" name="expected_cycle_date" value="{{ $rotation->next_due_date->toDateString() }}">
                            <button type="submit" class="btn btn-sm">Generate next duty ({{ $rotation->next_due_date->format('Y-m-d') }})</button>
                        </form>
                    @endif

                    <form method="POST" action="{{ route('duty-rotations.toggle', $rotation) }}">
                        @csrf
                        @if ($rotation->isActive())
                            <button type="submit" class="btn btn-sm" style="background:#555">Pause rotation</button>
                        @else
                            <button type="submit" class="btn btn-sm">Resume rotation</button>
                        @endif
                    </form>
                </div>
            @endif

            {{-- Section A: Projected upcoming duties (read-only, NOT yet TaskAssignment rows) --}}
            <div class="f11-section-box">
                <p style="margin:0 0 6px">
                    <strong>Projected upcoming duties</strong>
                    <span class="f11-badge f11-badge-projected">Projected &mdash; not yet assigned</span>
                </p>

                @if (! $rotation->isActive())
                    <p class="f11-meta" style="margin:0">Paused &mdash; no new duties will be generated until this rotation is resumed.</p>
                @elseif ($upcoming === [])
                    <p class="f11-meta" style="margin:0">No eligible active residents available in this rotation.</p>
                @else
                    <div class="f11-table-wrap">
                        <table style="margin-top:4px">
                            <tr>
                                <th>Cycle date</th>
                                <th>Resident</th>
                                <th>Type</th>
                            </tr>
                            @foreach ($upcoming as $entry)
                                <tr>
                                    <td>
                                        {{ $entry['cycle_date']->format('Y-m-d') }}
                                        @if ($entry['is_overdue'])
                                            <span class="f11-badge f11-badge-overdue">Overdue</span>
                                        @elseif ($entry['is_next'])
                                            <span class="f11-badge f11-badge-active">Next</span>
                                        @endif
                                    </td>
                                    <td class="{{ (int) $entry['membership']->id === (int) $membership->id ? 'f11-mine' : '' }}">
                                        {{ $entry['membership']->user->name }}
                                        @if ((int) $entry['membership']->id === (int) $membership->id)
                                            (You)
                                        @endif
                                    </td>
                                    <td>
                                        <span class="f11-badge f11-badge-projected">Projected</span>
                                    </td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @endif
            </div>

            {{-- Section B: Actual generated TaskAssignment records --}}
            <div class="f11-section-box">
                <p style="margin:0 0 6px">
                    <strong>Recent generated tasks</strong>
                    <span class="f11-meta">(actual household task records)</span>
                </p>

                @if ($rotation->generatedAssignments->isEmpty())
                    <p class="f11-meta" style="margin:0">No tasks have been generated from this rotation yet.</p>
                @else
                    <div class="f11-table-wrap">
                        <table style="margin-top:4px">
                            <tr>
                                <th>Cycle date</th>
                                <th>Assigned to</th>
                                <th>Task status</th>
                            </tr>
                            @foreach ($rotation->generatedAssignments as $task)
                                <tr>
                                    <td>{{ ($task->rotation_cycle_date ?? $task->due_date)->format('Y-m-d') }}</td>
                                    <td>{{ $task->assignee?->user?->name ?? '-' }}</td>
                                    <td>
                                        <span class="f11-badge f11-badge-{{ $task->status }}">{{ $task->statusLabel() }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                    <p class="f11-meta" style="margin-top:6px"><a href="{{ route('tasks.index') }}">Open Household tasks to update, verify, or track these tasks</a></p>
                @endif
            </div>

            @if ($canManageThis)
                @php
                    $isEditingThis = old('form_type') === 'edit' && (string) old('editing_rotation_id') === (string) $rotation->id;
                    $editSelectedIds = $isEditingThis && is_array(old('participant_ids'))
                        ? array_map('intval', old('participant_ids'))
                        : $currentParticipantIds;
                    $editTaskTypeId = $isEditingThis ? (string) old('task_type_id', $rotation->task_type_id) : (string) $rotation->task_type_id;
                    $editFrequency = $isEditingThis ? (string) old('frequency', $rotation->frequency) : (string) $rotation->frequency;
                    $editStartDate = $isEditingThis ? old('start_date', $rotation->start_date->toDateString()) : $rotation->start_date->toDateString();
                    $editNotes = $isEditingThis ? old('notes', $rotation->notes) : $rotation->notes;
                @endphp
                <details class="f11-edit-details"{{ $isEditingThis ? ' open' : '' }}>
                    <summary>Edit rotation &amp; participant order</summary>
                    <form method="POST" action="{{ route('duty-rotations.update', $rotation) }}" style="margin-top:8px">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="form_type" value="edit">
                        <input type="hidden" name="editing_rotation_id" value="{{ $rotation->id }}">

                        <label for="edit_task_type_{{ $rotation->id }}">Task type</label>
                        <select id="edit_task_type_{{ $rotation->id }}" name="task_type_id" required>
                            @if ($rotation->taskType && ! $rotation->taskType->isActive())
                                <option value="{{ $rotation->taskType->id }}" @selected($editTaskTypeId === (string) $rotation->taskType->id)>
                                    {{ $rotation->taskType->name }} (currently inactive)
                                </option>
                            @endif
                            @foreach ($activeTaskTypes as $type)
                                <option value="{{ $type->id }}" @selected($editTaskTypeId === (string) $type->id)>
                                    {{ $type->name }}
                                </option>
                            @endforeach
                        </select>

                        <label for="edit_frequency_{{ $rotation->id }}">Frequency</label>
                        @if ($rotation->canFrequencyBeEdited())
                            <select id="edit_frequency_{{ $rotation->id }}" name="frequency" required>
                                @foreach ($frequencies as $key => $label)
                                    <option value="{{ $key }}" @selected($editFrequency === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="hidden" name="frequency" value="{{ $rotation->frequency }}">
                            <p class="f11-meta">{{ $rotation->frequencyLabel() }} (locked because duties have already been generated)</p>
                        @endif

                        <label for="edit_start_date_{{ $rotation->id }}">Start date</label>
                        @if ($rotation->canStartDateBeEdited())
                            <input
                                type="date"
                                id="edit_start_date_{{ $rotation->id }}"
                                name="start_date"
                                class="f11-date-input"
                                value="{{ $editStartDate }}"
                                min="{{ now()->toDateString() }}"
                            >
                        @else
                            <p class="f11-meta">{{ $rotation->start_date->format('Y-m-d') }} (locked because duties have already been generated)</p>
                        @endif

                        <label>Participants &amp; order</label>
                        <div class="f11-meta">
                            Reordering or removing other residents preserves who is next in line.
                            Residents who left or moved out of this room are skipped and omitted from this list; saving updates replaces the rotation order with only the checked residents above.
                        </div>
                        <ul class="f11-participants">
                            @foreach ($editableMembers as $idx => $member)
                                @php
                                    $isSelected = in_array((int) $member->id, $editSelectedIds, true);
                                    $fallbackPos = in_array((int) $member->id, $currentParticipantIds, true)
                                        ? ((int) $currentPositionMap[$member->id] + 1)
                                        : (count($currentParticipantIds) + $idx + 1);
                                    $defaultPos = $isEditingThis
                                        ? old("positions.{$member->id}", $fallbackPos)
                                        : $fallbackPos;
                                @endphp
                                <li>
                                    <input
                                        type="checkbox"
                                        id="edit_part_{{ $rotation->id }}_{{ $member->id }}"
                                        name="participant_ids[]"
                                        value="{{ $member->id }}"
                                        @checked($isSelected)
                                    >
                                    <label for="edit_part_{{ $rotation->id }}_{{ $member->id }}" style="margin:0;font-weight:normal;flex:1">
                                        {{ $member->user->name }}
                                        <span class="f11-meta">({{ $member->room ? 'Room ' . $member->room->name : 'no room' }})</span>
                                    </label>
                                    <span class="f11-meta">Order:</span>
                                    <input
                                        type="number"
                                        name="positions[{{ $member->id }}]"
                                        class="f11-pos-input"
                                        min="1"
                                        value="{{ $defaultPos }}"
                                    >
                                </li>
                            @endforeach
                        </ul>

                        <label for="edit_notes_{{ $rotation->id }}">Notes (optional)</label>
                        <textarea id="edit_notes_{{ $rotation->id }}" name="notes" rows="2" maxlength="500">{{ $editNotes }}</textarea>

                        <button type="submit" class="btn btn-sm">Save changes</button>
                    </form>
                </details>
            @endif
        </div>
    @empty
        <p class="f11-meta">No recurring duty rotations have been set up yet.</p>
    @endforelse

    <p>
        <a href="{{ route('tasks.index') }}">Household tasks</a>
        &middot;
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
    </p>
@endsection
