@extends('layouts.app')

@section('title', 'Violations & fines')

@section('content')
    <style>
        .f12-meta { color: #555; font-size: 13px; margin: 4px 0; }
        .f12-date-input { width: 100%; padding: 9px; margin-top: 4px; box-sizing: border-box; border: 1px solid #bbb; border-radius: 4px; font-family: inherit; }
        .f12-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
        .f12-badge-recorded { background: #e8eef5; color: #1f3b57; }
        .f12-badge-fine_applied { background: #e5f4e4; color: #1b5e20; }
        .f12-badge-reversed { background: #eee; color: #555; text-decoration: line-through; }
        .f12-badge-unposted { background: #fff3cd; color: #664d03; }
        .f12-badge-posted { background: #1f3b57; color: #fff; }
        .f12-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; align-items: center; }
        .f12-actions form { margin: 0; }
        .f12-filter { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-top: 12px; }
        .f12-filter-field { flex: 1 1 180px; }
        .f12-table-wrap { overflow-x: auto; }
        .f12-reverse-box { margin-top: 10px; padding-top: 8px; border-top: 1px solid #eee; }
    </style>

    <h2>Violations &amp; fines &mdash; {{ $mess->name }}</h2>

    @if ($errors->any())
        <div class="flash flash-error">
            <ul style="margin:0;padding-left:18px">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="GET" action="{{ route('violations.index') }}" class="f12-filter">
        <div class="f12-filter-field">
            <label for="status_filter">Filter by status</label>
            <select id="status_filter" name="status">
                <option value="all" @selected($statusFilter === 'all')>All statuses</option>
                @foreach ($statuses as $key => $label)
                    <option value="{{ $key }}" @selected($statusFilter === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <button type="submit" class="btn btn-sm">Filter</button>
        </div>
    </form>

    @if (! $isManager)
        <p class="f12-meta">
            This read-only page shows only your own house-rule violations and fines.
            Applied fines marked <strong>Unposted</strong> are pending future ledger integration (F3/F4).
        </p>

        <div class="card">
            <strong>Approved fines pending ledger posting:</strong> {{ $unpostedFineTotal }} BDT
        </div>

        <div class="card">
            <h3 style="margin-top:0">My violations &amp; fines</h3>

            @if ($myViolations->isEmpty())
                <p class="f12-meta">You have no violation records matching this filter.</p>
            @else
                <div class="f12-table-wrap">
                    <table>
                        <tr>
                            <th>Date</th>
                            <th>Rule</th>
                            <th>Fine (BDT)</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                        @foreach ($myViolations as $violation)
                            <tr>
                                <td>{{ $violation->date->format('Y-m-d') }}</td>
                                <td>
                                    <strong>{{ $violation->houseRule?->title ?? '-' }}</strong>
                                    @if ($violation->taskAssignment?->taskType)
                                        <div class="f12-meta">Related task: {{ $violation->taskAssignment->taskType->name }} ({{ $violation->taskAssignment->due_date->format('Y-m-d') }})</div>
                                    @endif
                                </td>
                                <td><strong>{{ number_format((float) $violation->fine_amount, 2) }}</strong></td>
                                <td>
                                    <span class="f12-badge f12-badge-{{ $violation->status }}">{{ $violation->statusLabel() }}</span>
                                    @if ($violation->status === \App\Models\Violation::STATUS_FINE_APPLIED)
                                        <div style="margin-top:4px">
                                            @if ($violation->fine_posted)
                                                <span class="f12-badge f12-badge-posted">Posted</span>
                                            @else
                                                <span class="f12-badge f12-badge-unposted">Unposted (pending F3/F4 ledger)</span>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    @if ($violation->note)
                                        <div>{{ $violation->note }}</div>
                                    @endif
                                    @if ($violation->status === \App\Models\Violation::STATUS_REVERSED && $violation->reversal_reason)
                                        <div class="f12-meta">Reversal reason: {{ $violation->reversal_reason }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endif
        </div>
    @else
        <p class="f12-meta">
            Applied fines are recorded with <code>fine_posted = false</code> because ledger posting (F3/F4) is pending future integration.
            Violations are preserved permanently for audit history and cannot be deleted.
        </p>

        <a class="btn" href="{{ route('house-rules.index') }}">Manage house rules</a>

        <div class="card">
            <h3 style="margin-top:0">Record a house-rule violation</h3>

            @if ($activeRules->isEmpty())
                <p class="f12-meta">No active house rules exist yet. Add at least one house rule first.</p>
                <a class="btn btn-sm" href="{{ route('house-rules.index') }}">Add house rules</a>
            @elseif ($eligibleResidents->isEmpty())
                <p class="f12-meta">There are no active non-manager residents in this mess yet.</p>
            @else
                <form method="POST" action="{{ route('violations.store') }}">
                    @csrf

                    <label for="membership_id">Resident</label>
                    <select id="membership_id" name="membership_id" required>
                        <option value="">Select a resident</option>
                        @foreach ($eligibleResidents as $resident)
                            <option value="{{ $resident->id }}" @selected(is_scalar(old('membership_id')) && (string) old('membership_id') === (string) $resident->id)>
                                {{ $resident->user->name }} ({{ $resident->room ? 'Room ' . $resident->room->name : 'no room' }})
                            </option>
                        @endforeach
                    </select>

                    <label for="house_rule_id">House rule</label>
                    <select id="house_rule_id" name="house_rule_id" required onchange="f12UpdateDefaultFine(this)">
                        <option value="" data-default-fine="">Select an active house rule</option>
                        @foreach ($activeRules as $rule)
                            <option
                                value="{{ $rule->id }}"
                                data-default-fine="{{ $rule->default_fine }}"
                                @selected(is_scalar(old('house_rule_id')) && (string) old('house_rule_id') === (string) $rule->id)
                            >
                                {{ $rule->title }} (Default fine: {{ number_format((float) $rule->default_fine, 2) }} BDT)
                            </option>
                        @endforeach
                    </select>
                    <div class="f12-meta" id="f12-default-fine-hint">Leave fine override blank to use the selected rule's default fine.</div>

                    <label for="date">Violation date</label>
                    <input
                        type="date"
                        id="date"
                        name="date"
                        class="f12-date-input"
                        value="{{ is_scalar(old('date')) ? old('date') : now()->toDateString() }}"
                        required
                    >

                    <label for="fine_amount">Fine amount override (BDT, optional)</label>
                    <input
                        type="text"
                        id="fine_amount"
                        name="fine_amount"
                        inputmode="decimal"
                        placeholder="Leave blank to use rule default (or enter 0.00)"
                        value="{{ is_scalar(old('fine_amount')) ? old('fine_amount') : '' }}"
                    >

                    <label for="task_assignment_id">Related household task (optional)</label>
                    <select id="task_assignment_id" name="task_assignment_id">
                        <option value="">None</option>
                        @foreach ($taskAssignments as $task)
                            <option value="{{ $task->id }}" @selected(is_scalar(old('task_assignment_id')) && (string) old('task_assignment_id') === (string) $task->id)>
                                {{ $task->taskType?->name ?? 'Task' }} &mdash; {{ $task->assignee?->user?->name ?? '-' }}
                                (Due {{ $task->due_date->format('Y-m-d') }}, {{ $task->statusLabel() }})
                            </option>
                        @endforeach
                    </select>
                    <div class="f12-meta">If selected, the task must belong to the same resident chosen above.</div>

                    <label for="note">Note (optional)</label>
                    <textarea id="note" name="note" rows="2" maxlength="1000">{{ is_scalar(old('note')) ? old('note') : '' }}</textarea>

                    <button type="submit" class="btn">Record violation</button>
                </form>

                <script>
                    function f12UpdateDefaultFine(selectEl) {
                        const hint = document.getElementById('f12-default-fine-hint');
                        const selected = selectEl.options[selectEl.selectedIndex];
                        const fine = selected ? selected.getAttribute('data-default-fine') : '';
                        if (hint) {
                            hint.textContent = fine !== '' && fine !== null
                                ? 'Selected rule default fine: ' + fine + ' BDT. Leave the override blank to use it.'
                                : 'Leave fine override blank to use the selected rule\'s default fine.';
                        }
                    }
                    document.addEventListener('DOMContentLoaded', function () {
                        const sel = document.getElementById('house_rule_id');
                        if (sel) { f12UpdateDefaultFine(sel); }
                    });
                </script>
            @endif
        </div>

        <h3>Recorded violations</h3>

        @forelse ($violations as $violation)
            <div class="card">
                <p style="margin-top:0">
                    <strong>{{ $violation->houseRule?->title ?? 'Rule' }}</strong>
                    &mdash; <strong>{{ $violation->membership?->user?->name ?? '-' }}</strong>
                    @if ($violation->membership?->room)
                        <span class="f12-meta">(Room {{ $violation->membership->room->name }})</span>
                    @endif
                    <span class="f12-badge f12-badge-{{ $violation->status }}">{{ $violation->statusLabel() }}</span>
                    @if ($violation->status === \App\Models\Violation::STATUS_FINE_APPLIED)
                        @if ($violation->fine_posted)
                            <span class="f12-badge f12-badge-posted">Posted</span>
                        @else
                            <span class="f12-badge f12-badge-unposted">Unposted (pending F3/F4 ledger)</span>
                        @endif
                    @endif
                </p>

                <p class="f12-meta">
                    Date: <strong>{{ $violation->date->format('Y-m-d') }}</strong>
                    &middot; Fine: <strong>{{ number_format((float) $violation->fine_amount, 2) }} BDT</strong>
                    &middot; Recorded by {{ $violation->recordedBy?->user?->name ?? '-' }}
                </p>

                @if ($violation->taskAssignment?->taskType)
                    <p class="f12-meta">
                        Related task: {{ $violation->taskAssignment->taskType->name }} (Due {{ $violation->taskAssignment->due_date->format('Y-m-d') }}, {{ $violation->taskAssignment->statusLabel() }})
                    </p>
                @endif

                @if ($violation->note)
                    <p>{{ $violation->note }}</p>
                @endif

                @if ($violation->fine_applied_at)
                    <p class="f12-meta">
                        Fine applied by {{ $violation->appliedBy?->user?->name ?? '-' }} on {{ $violation->fine_applied_at->format('Y-m-d H:i') }}
                    </p>
                @endif

                @if ($violation->status === \App\Models\Violation::STATUS_REVERSED)
                    <p class="f12-meta">
                        Reversed by {{ $violation->reversedBy?->user?->name ?? '-' }} on {{ $violation->reversed_at?->format('Y-m-d H:i') ?? '-' }}
                        &middot; Reason: {{ $violation->reversal_reason }}
                    </p>
                @endif

                @if ($violation->canApplyFine())
                    <div class="f12-actions">
                        <form
                            method="POST"
                            action="{{ route('violations.apply-fine', $violation) }}"
                            onsubmit="return confirm({{ \Illuminate\Support\Js::from('Apply fine of ' . number_format((float) $violation->fine_amount, 2) . ' BDT to ' . ($violation->membership?->user?->name ?? 'resident') . '? (Remains unposted pending future F3/F4 ledger integration.)') }});"
                        >
                            @csrf
                            <button type="submit" class="btn btn-sm">Apply fine ({{ number_format((float) $violation->fine_amount, 2) }} BDT)</button>
                        </form>
                    </div>
                @elseif ($violation->status === \App\Models\Violation::STATUS_RECORDED)
                    <p class="f12-meta">Zero-value violation &mdash; no monetary fine can be applied.</p>
                @endif

                @if ($violation->canBeReversed())
                    <form
                        method="POST"
                        action="{{ route('violations.reverse', $violation) }}"
                        class="f12-reverse-box"
                        onsubmit="return confirm('Reverse this violation? It will remain permanently in history.');"
                    >
                        @csrf
                        <label for="reverse_reason_{{ $violation->id }}" style="margin-top:0">Reversal reason</label>
                        <input
                            type="text"
                            id="reverse_reason_{{ $violation->id }}"
                            name="reversal_reason"
                            maxlength="255"
                            placeholder="Explain why this violation is being reversed"
                            required
                        >
                        <button type="submit" class="btn btn-sm" style="background:#b00020">Reverse violation</button>
                    </form>
                @endif
            </div>
        @empty
            <p class="f12-meta">No violations match this filter.</p>
        @endforelse
    @endif

    <p>
        @if ($isManager)
            <a href="{{ route('house-rules.index') }}">House rules</a>
            &middot;
        @endif
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
    </p>
@endsection
