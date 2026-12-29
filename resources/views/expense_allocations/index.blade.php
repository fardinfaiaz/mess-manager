@extends('layouts.app')

@section('title', 'Expense splitting & allocation')

@section('content')
    <style>
        .f6-meta { color: #555; font-size: 13px; margin: 4px 0; }
        .f6-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
        .f6-badge-preview { background: #f4f6f8; color: #1f3b57; border: 1px dashed #1f3b57; }
        .f6-badge-confirmed { background: #e5f4e4; color: #1b5e20; }
        .f6-badge-immutable { background: #e8eef5; color: #1f3b57; }
        .f6-badge-unposted { background: #fff3cd; color: #664d03; }
        .f6-badge-posted { background: #1f3b57; color: #fff; }
        .f6-preview-box { background: #f8fafc; border: 2px dashed #1f3b57; border-radius: 6px; padding: 14px; margin-top: 16px; }
        .f6-history-box { background: #f8fafc; border: 1px solid #e1e7ee; border-radius: 6px; padding: 12px; margin-top: 12px; }
        .f6-check-list { list-style: none; padding: 0; margin: 6px 0 0; }
        .f6-check-list li { display: flex; align-items: center; gap: 8px; padding: 5px 0; border-bottom: 1px solid #eee; }
        .f6-check-list li input[type=checkbox] { width: auto; margin: 0; }
        .f6-amount-input { width: 110px !important; padding: 5px 6px !important; margin: 0 !important; }
        .f6-table-wrap { overflow-x: auto; }
        .f6-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .f6-actions form { margin: 0; }
    </style>

    <h2>Expense splitting &amp; allocation &mdash; {{ $mess->name }}</h2>

    @if ($errors->any())
        <div class="flash flash-error">
            <ul style="margin:0;padding-left:18px">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! $isManager)
        <p class="f6-meta">This page shows only your own allocated shared-expense shares.</p>

        <div class="card">
            <h3 style="margin-top:0">My allocated shares</h3>

            @if ($myShares->isEmpty())
                <p class="f6-meta">You do not have any allocated expense shares yet.</p>
            @else
                <div class="f6-table-wrap">
                    <table>
                        <tr>
                            <th>Period</th>
                            <th>Expense</th>
                            <th>Date</th>
                            <th>Your share (BDT)</th>
                            <th>Ledger status</th>
                        </tr>
                        @foreach ($myShares as $share)
                            <tr>
                                <td>{{ $share->billingPeriod?->month }}/{{ $share->billingPeriod?->year }}</td>
                                <td>
                                    <strong>{{ $share->expense?->category ?? '-' }}</strong>
                                    @if ($share->expense?->note)
                                        <div class="f6-meta">{{ $share->expense->note }}</div>
                                    @endif
                                </td>
                                <td>{{ $share->expense?->date?->format('Y-m-d') ?? '-' }}</td>
                                <td><strong>{{ number_format((float) $share->amount, 2) }}</strong></td>
                                <td>
                                    @if ($share->posted)
                                        <span class="f6-badge f6-badge-posted">Posted</span>
                                    @else
                                        <span class="f6-badge f6-badge-unposted">Unposted (pending ledger)</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endif
        </div>
    @else
        <p class="f6-meta">
            Only <strong>approved</strong>, <strong>non-BAZAR</strong> expenses (including approved <strong>REPAIR</strong> expenses) from an <strong>open billing period</strong> can be allocated.
            Confirmed allocations are <strong>immutable</strong> and each share starts with <code>posted = false</code> for future ledger integration (F3/F4).
        </p>

        {{-- Unconfirmed Preview Section --}}
        @if ($preview && $previewInput)
            <div class="f6-preview-box">
                <p style="margin-top:0">
                    <strong>Allocation preview</strong>
                    <span class="f6-badge f6-badge-preview">Preview &mdash; not yet saved</span>
                </p>
                <p class="f6-meta">
                    Expense: <strong>{{ $preview['expense']->category }}</strong>
                    ({{ $preview['expense']->date->format('Y-m-d') }}, Period {{ $preview['period']->month }}/{{ $preview['period']->year }})
                    &middot; Total: <strong>{{ $preview['total_amount'] }} BDT</strong>
                </p>
                <p class="f6-meta">
                    Scope: <strong>{{ $scopes[$previewInput['scope']] ?? $previewInput['scope'] }}</strong>
                    &middot; Method: <strong>{{ $methods[$previewInput['method']] ?? $previewInput['method'] }}</strong>
                    &middot; Include manager: <strong>{{ $previewInput['include_manager'] ? 'Yes' : 'No' }}</strong>
                </p>

                <div class="f6-table-wrap">
                    <table>
                        <tr>
                            <th>Member</th>
                            <th>Room</th>
                            <th>Calculated share (BDT)</th>
                        </tr>
                        @foreach ($preview['shares'] as $entry)
                            <tr>
                                <td>
                                    {{ $entry['membership']->user->name }}
                                    @if ($entry['membership']->isManager())
                                        <span class="f6-badge">Manager</span>
                                    @endif
                                </td>
                                <td>{{ $entry['membership']->room ? 'Room ' . $entry['membership']->room->name : 'No room' }}</td>
                                <td><strong>{{ $entry['amount'] }}</strong></td>
                            </tr>
                        @endforeach
                        <tr>
                            <th colspan="2">Total (exact paisa match)</th>
                            <th>{{ $preview['total_amount'] }} BDT</th>
                        </tr>
                    </table>
                </div>

                <div class="f6-actions">
                    <form
                        method="POST"
                        action="{{ route('expense-allocations.confirm') }}"
                        onsubmit="return confirm('Confirm and permanently record this allocation? Confirmed allocations cannot be edited or deleted.');"
                    >
                        @csrf
                        <input type="hidden" name="expense_id" value="{{ $previewInput['expense_id'] }}">
                        <input type="hidden" name="scope" value="{{ $previewInput['scope'] }}">
                        <input type="hidden" name="method" value="{{ $previewInput['method'] }}">
                        <input type="hidden" name="include_manager" value="{{ $previewInput['include_manager'] ? '1' : '0' }}">
                        @foreach ($previewInput['room_ids'] as $rid)
                            <input type="hidden" name="room_ids[]" value="{{ $rid }}">
                        @endforeach
                        @foreach ($previewInput['membership_ids'] as $mid)
                            <input type="hidden" name="membership_ids[]" value="{{ $mid }}">
                        @endforeach
                        @foreach ($previewInput['custom_amounts'] as $mid => $amt)
                            @if (is_scalar($amt) && trim((string) $amt) !== '')
                                <input type="hidden" name="custom_amounts[{{ $mid }}]" value="{{ (string) $amt }}">
                            @endif
                        @endforeach
                        @if (! empty($previewInput['notes']))
                            <input type="hidden" name="notes" value="{{ $previewInput['notes'] }}">
                        @endif

                        <button type="submit" class="btn btn-sm">Confirm &amp; record allocation</button>
                    </form>

                    <a class="btn btn-sm" style="background:#555" href="{{ route('expense-allocations.index') }}">Cancel preview</a>
                </div>
            </div>
        @endif

        {{-- Allocation Form --}}
        <div class="card">
            <h3 style="margin-top:0">Allocate an approved shared expense</h3>

            @if ($eligibleExpenses->isEmpty())
                <p class="f6-meta">
                    No eligible unallocated approved shared expenses are available in open billing periods right now.
                    Approve expenses in <a href="{{ route('expenses.index') }}">Utility &amp; bazar expenses</a> or resolve repair costs in <a href="{{ route('maintenance.index') }}">Maintenance requests</a>.
                </p>
            @else
                @php
                    $selExpenseId = (string) old('expense_id', $previewInput['expense_id'] ?? '');
                    $selScope = (string) old('scope', $previewInput['scope'] ?? 'all_residents');
                    $selMethod = (string) old('method', $previewInput['method'] ?? 'equal');
                    $selIncludeManager = old('include_manager') !== null
                        ? (bool) old('include_manager')
                        : (bool) ($previewInput['include_manager'] ?? false);
                    $selRoomIds = old('room_ids') !== null
                        ? array_map('intval', (array) old('room_ids'))
                        : ($previewInput['room_ids'] ?? []);
                    $selMemberIds = old('membership_ids') !== null
                        ? array_map('intval', (array) old('membership_ids'))
                        : ($previewInput['membership_ids'] ?? []);
                    $selCustomAmounts = old('custom_amounts') !== null
                        ? (array) old('custom_amounts')
                        : ($previewInput['custom_amounts'] ?? []);
                    $selNotes = old('notes', $previewInput['notes'] ?? '');
                @endphp

                <form method="POST" action="{{ route('expense-allocations.preview') }}">
                    @csrf

                    <label for="expense_id">Eligible expense</label>
                    <select id="expense_id" name="expense_id" required>
                        <option value="">Select an approved shared expense</option>
                        @foreach ($eligibleExpenses as $expense)
                            <option value="{{ $expense->id }}" @selected($selExpenseId === (string) $expense->id)>
                                {{ $expense->category }} &mdash; {{ number_format((float) $expense->amount, 2) }} BDT
                                ({{ $expense->date->format('Y-m-d') }}, {{ $expense->billingPeriod->month }}/{{ $expense->billingPeriod->year }})
                                @if ($expense->note) &mdash; {{ \Illuminate\Support\Str::limit($expense->note, 40) }} @endif
                            </option>
                        @endforeach
                    </select>

                    <label for="scope">Allocation scope</label>
                    <select id="scope" name="scope" required>
                        @foreach ($scopes as $key => $label)
                            <option value="{{ $key }}" @selected($selScope === $key)>{{ $label }}</option>
                        @endforeach
                    </select>

                    <label for="method">Allocation method</label>
                    <select id="method" name="method" required>
                        @foreach ($methods as $key => $label)
                            <option value="{{ $key }}" @selected($selMethod === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <div class="f6-meta">
                        <strong>Equal split by room</strong> is available only when scope is <strong>Selected rooms</strong>.
                        <strong>Custom amounts</strong> must each be greater than 0.00 and sum exactly to the expense total.
                    </div>

                    <label style="font-weight:normal;margin-top:12px">
                        <input type="checkbox" name="include_manager" value="1" @checked($selIncludeManager) style="width:auto;margin-right:6px">
                        <strong>Include manager</strong> ({{ $membership->user->name }}) in this allocation
                    </label>
                    <div class="f6-meta">
                        For <strong>Selected rooms</strong>, the manager can only be included if they live in one of the selected rooms.
                    </div>

                    @if ($rooms->isNotEmpty())
                        <label>Selected rooms (used when scope is Selected rooms)</label>
                        <ul class="f6-check-list">
                            @foreach ($rooms as $room)
                                <li>
                                    <input
                                        type="checkbox"
                                        id="room_{{ $room->id }}"
                                        name="room_ids[]"
                                        value="{{ $room->id }}"
                                        @checked(in_array((int) $room->id, $selRoomIds, true))
                                    >
                                    <label for="room_{{ $room->id }}" style="margin:0;font-weight:normal;flex:1">
                                        Room {{ $room->name }}
                                        <span class="f6-meta">({{ $room->activeMembers->count() }} active member(s))</span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <label>Residents &amp; optional custom amounts (BDT, used when method is Custom amounts)</label>
                    <div class="f6-meta">
                        Resident checkboxes are used when scope is <strong>Selected residents</strong>.
                        Enter custom amounts (up to 2 decimal places) only for participating members when method is <strong>Custom amounts</strong>.
                    </div>
                    <ul class="f6-check-list">
                        <li>
                            <span style="flex:1">
                                {{ $membership->user->name }} <span class="f6-badge">Manager</span>
                                <span class="f6-meta">({{ $membership->room ? 'Room ' . $membership->room->name : 'no room' }})</span>
                            </span>
                            <span class="f6-meta">Custom:</span>
                            <input
                                type="text"
                                name="custom_amounts[{{ $membership->id }}]"
                                class="f6-amount-input"
                                inputmode="decimal"
                                placeholder="0.00"
                                value="{{ is_scalar($selCustomAmounts[$membership->id] ?? null) ? (string) $selCustomAmounts[$membership->id] : '' }}"
                            >
                        </li>
                        @foreach ($activeResidents as $resident)
                            <li>
                                <input
                                    type="checkbox"
                                    id="member_{{ $resident->id }}"
                                    name="membership_ids[]"
                                    value="{{ $resident->id }}"
                                    @checked(in_array((int) $resident->id, $selMemberIds, true))
                                >
                                <label for="member_{{ $resident->id }}" style="margin:0;font-weight:normal;flex:1">
                                    {{ $resident->user->name }}
                                    <span class="f6-meta">({{ $resident->room ? 'Room ' . $resident->room->name : 'no room' }})</span>
                                </label>
                                <span class="f6-meta">Custom:</span>
                                <input
                                    type="text"
                                    name="custom_amounts[{{ $resident->id }}]"
                                    class="f6-amount-input"
                                    inputmode="decimal"
                                    placeholder="0.00"
                                    value="{{ is_scalar($selCustomAmounts[$resident->id] ?? null) ? (string) $selCustomAmounts[$resident->id] : '' }}"
                                >
                            </li>
                        @endforeach
                    </ul>

                    <label for="notes">Notes (optional)</label>
                    <textarea id="notes" name="notes" rows="2" maxlength="500">{{ $selNotes }}</textarea>

                    <button type="submit" class="btn">Preview split</button>
                </form>
            @endif
        </div>

        {{-- Confirmed Immutable Allocation History --}}
        <h3>Confirmed allocations</h3>

        @forelse ($allocations as $allocation)
            <div class="f6-history-box">
                <p style="margin-top:0">
                    <strong>{{ $allocation->expense?->category ?? 'Expense' }}</strong>
                    &mdash; <strong>{{ number_format((float) $allocation->total_amount, 2) }} BDT</strong>
                    <span class="f6-badge f6-badge-confirmed">Confirmed</span>
                    <span class="f6-badge f6-badge-immutable">Immutable</span>
                </p>
                <p class="f6-meta">
                    Period {{ $allocation->billingPeriod?->month }}/{{ $allocation->billingPeriod?->year }}
                    &middot; Scope: <strong>{{ $allocation->scopeLabel() }}</strong>
                    &middot; Method: <strong>{{ $allocation->methodLabel() }}</strong>
                    &middot; Manager included: <strong>{{ $allocation->include_manager ? 'Yes' : 'No' }}</strong>
                    &middot; By {{ $allocation->createdBy?->user?->name ?? '-' }}
                </p>
                @if ($allocation->expense?->note)
                    <p class="f6-meta">Expense note: {{ $allocation->expense->note }}</p>
                @endif
                @if ($allocation->notes)
                    <p class="f6-meta">Allocation note: {{ $allocation->notes }}</p>
                @endif

                <div class="f6-table-wrap">
                    <table>
                        <tr>
                            <th>Member</th>
                            <th>Room</th>
                            <th>Share (BDT)</th>
                            <th>Ledger status</th>
                        </tr>
                        @foreach ($allocation->shares as $share)
                            <tr>
                                <td>{{ $share->membership?->user?->name ?? '-' }}</td>
                                <td>{{ $share->membership?->room ? 'Room ' . $share->membership->room->name : 'No room' }}</td>
                                <td><strong>{{ number_format((float) $share->amount, 2) }}</strong></td>
                                <td>
                                    @if ($share->posted)
                                        <span class="f6-badge f6-badge-posted">Posted</span>
                                    @else
                                        <span class="f6-badge f6-badge-unposted">Unposted</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div>
        @empty
            <p class="f6-meta">No expense allocations have been confirmed yet.</p>
        @endforelse
    @endif

    <p>
        <a href="{{ route('expenses.index') }}">Utility &amp; bazar expenses</a>
        &middot;
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
    </p>
@endsection
