@extends('layouts.app')

@section('title', 'Deposit Fund Tracking')

@section('content')
    <div class="mm-page-header">
        <div>
            <h1>Deposit Fund Tracking</h1>
            <p class="mm-page-subtitle">Record resident deposits, authorized deductions, and review chronological running balances.</p>
        </div>
        <a href="{{ url('/dashboard') }}" class="btn mm-btn-secondary btn-sm">&larr; Back to Dashboard</a>
    </div>

    @if ($errors->any())
        <div class="alert-error">
            <strong>Please fix the following:</strong>
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <h2>{{ $isManager ? 'Mess Deposit Pool Balance' : 'My Current Deposit Balance' }}</h2>
        <div class="big-amount">{{ $currentBalance }} BDT</div>
        <div class="muted">
            Total Deposited: <strong>{{ $totalDeposited }} BDT</strong>
            &nbsp;|&nbsp;
            Total Authorized Deductions: <strong>{{ $totalDeducted }} BDT</strong>
        </div>
    </div>

    @if ($isManager)
        <div class="card">
            <h2>Record Deposit / Authorized Deduction</h2>
            <form method="POST" action="{{ route('deposits.store') }}">
                @csrf
                <div class="form-grid">
                    <div>
                        <label for="membership_id">Resident</label>
                        <select id="membership_id" name="membership_id" required>
                            @foreach ($activeMembers as $m)
                                @php
                                    $mBal = \App\Models\LedgerEntry::fromCents($summaries[$m->id]['balance_cents'] ?? 0);
                                @endphp
                                <option value="{{ $m->id }}" {{ (string) old('membership_id', $selectedMemberId) === (string) $m->id ? 'selected' : '' }}>
                                    {{ $m->user->name }} ({{ $m->room?->name ?? 'No room' }}) — {{ $mBal }} BDT
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="type">Transaction Type</label>
                        <select id="type" name="type" required>
                            @foreach ($depositTypes as $val => $label)
                                <option value="{{ $val }}" {{ old('type', 'DEPOSIT') === $val ? 'selected' : '' }}>
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="amount">Amount (BDT)</label>
                        <input id="amount" name="amount" type="text" inputmode="decimal" placeholder="e.g. 2000.00" value="{{ old('amount') }}" required>
                    </div>

                    <div>
                        <label for="entry_date">Date</label>
                        <input id="entry_date" name="entry_date" type="date" value="{{ old('entry_date', now()->toDateString()) }}" required>
                    </div>
                </div>

                <label for="note">Reason / Authorization Note (required for deductions)</label>
                <input id="note" name="note" type="text" maxlength="255" placeholder="e.g. Initial security deposit or damaged kettle deduction" value="{{ old('note') }}">

                <div style="margin-top: 14px;">
                    <button type="submit" class="btn btn-full">Record Transaction</button>
                </div>
            </form>
        </div>

        <div class="card">
            <h2>Resident Deposit Balances</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Resident</th>
                        <th>Room</th>
                        <th class="num">Deposited (BDT)</th>
                        <th class="num">Deducted (BDT)</th>
                        <th class="num">Current Balance (BDT)</th>
                        <th>History</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse ($summaryMembers as $m)
                        @php
                            $s = $summaries[$m->id] ?? ['deposited_cents' => 0, 'deducted_cents' => 0, 'balance_cents' => 0];
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $m->user->name }}</strong>
                                @if ($m->status !== 'active')
                                    <span class="muted">({{ $m->status }})</span>
                                @endif
                            </td>
                            <td>{{ $m->room?->name ?? 'Unassigned' }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($s['deposited_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($s['deducted_cents']) }}</td>
                            <td class="num"><strong>{{ \App\Models\LedgerEntry::fromCents($s['balance_cents']) }}</strong></td>
                            <td>
                                <a class="btn btn-sm mm-btn-secondary" href="{{ route('deposits.index', ['membership_id' => $m->id]) }}">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="muted">No residents found.</td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card">
        <h2>Transaction History</h2>

        @if ($isManager)
            <form method="GET" action="{{ route('deposits.index') }}" class="filter-row">
                <select name="membership_id" aria-label="Filter by resident">
                    <option value="">All residents</option>
                    @foreach ($summaryMembers as $m)
                        <option value="{{ $m->id }}" {{ $selectedMemberId === (int) $m->id ? 'selected' : '' }}>
                            {{ $m->user->name }}
                        </option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-sm">Filter</button>
                @if ($selectedMemberId !== null)
                    <a href="{{ route('deposits.index') }}" class="btn btn-sm mm-btn-secondary">Show All</a>
                @endif
            </form>
        @endif

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Date</th>
                    @if ($isManager)
                        <th>Resident</th>
                    @endif
                    <th>Type</th>
                    <th class="num">Amount (BDT)</th>
                    <th class="num">Running Balance (BDT)</th>
                    <th>Note / Reason</th>
                    <th>Recorded By</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($transactions as $row)
                    @php
                        $entry = $row['entry'];
                    @endphp
                    <tr>
                        <td>{{ $entry->entry_date->format('d M Y') }}</td>
                        @if ($isManager)
                            <td>{{ $entry->membership->user->name }}</td>
                        @endif
                        <td>
                            <span class="badge {{ $row['is_deposit'] ? 'badge-deposit' : 'badge-deduction' }}">
                                {{ $entry->typeLabel() }}
                            </span>
                        </td>
                        <td class="num {{ $row['is_deposit'] ? 'amt-pos' : 'amt-neg' }}">
                            {{ $row['signed_amount'] }}
                        </td>
                        <td class="num"><strong>{{ $row['running_balance'] }}</strong></td>
                        <td>{{ $entry->note ?? '—' }}</td>
                        <td>{{ $entry->recordedBy?->user?->name ?? 'System' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $isManager ? 7 : 6 }}" class="muted">No deposit transactions recorded yet.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <p class="muted" style="margin: 10px 0 0;">
            Running balances are calculated chronologically from each resident's recorded deposits and authorized deductions.
        </p>
    </div>
@endsection
