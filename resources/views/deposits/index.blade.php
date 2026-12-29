<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deposit Fund Tracking - MessManager</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f3f4f6;
            color: #111827;
            margin: 0;
            padding: 24px 16px;
        }
        .container {
            max-width: 960px;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            padding: 24px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
        }
        h1 { margin: 0 0 12px; font-size: 26px; }
        h2 { margin: 0 0 12px; font-size: 18px; }
        .btn {
            display: inline-block;
            background: #1e3a5f;
            color: #ffffff;
            text-decoration: none;
            border: none;
            border-radius: 5px;
            padding: 7px 14px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn:hover { background: #162c49; }
        .btn-full { width: 100%; padding: 10px 14px; font-size: 14px; }
        .btn-sm { padding: 4px 10px; font-size: 12px; }
        .card {
            border: 1px solid #d1d5db;
            border-radius: 8px;
            padding: 16px;
            margin-top: 16px;
        }
        .alert-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
            border-radius: 6px;
            padding: 10px 14px;
            margin-top: 14px;
            font-size: 14px;
        }
        .alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            border-radius: 6px;
            padding: 10px 14px;
            margin-top: 14px;
            font-size: 14px;
        }
        .alert-error ul { margin: 4px 0 0 18px; padding: 0; }
        .big-amount {
            font-size: 30px;
            font-weight: 700;
            color: #1e3a5f;
            margin: 4px 0 6px;
        }
        .muted { color: #4b5563; font-size: 13px; }
        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin: 12px 0 4px;
        }
        input, select {
            width: 100%;
            box-sizing: border-box;
            padding: 8px 10px;
            border: 1px solid #9ca3af;
            border-radius: 4px;
            font-size: 14px;
            background: #ffffff;
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
        }
        .filter-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            margin-bottom: 12px;
        }
        .filter-row select { width: auto; min-width: 220px; }
        .table-wrap { overflow-x: auto; }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        th, td {
            text-align: left;
            padding: 9px 8px;
            border-bottom: 1px solid #e5e7eb;
            vertical-align: top;
        }
        th { font-size: 13px; color: #374151; }
        .num { text-align: right; white-space: nowrap; }
        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
        }
        .badge-deposit { background: #dcfce7; color: #166534; }
        .badge-deduction { background: #fef3c7; color: #92400e; }
        .amt-pos { color: #166534; font-weight: 600; }
        .amt-neg { color: #991b1b; font-weight: 600; }
    </style>
</head>
<body>
<div class="container">
    <h1>Deposit Fund Tracking</h1>
    <a href="{{ url('/dashboard') }}" class="btn">&larr; Back to Dashboard</a>

    @if (session('status'))
        <div class="alert-success">{{ session('status') }}</div>
    @endif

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
                                {{ $m->user->name }}
                                @if ($m->status !== 'active')
                                    <span class="muted">({{ $m->status }})</span>
                                @endif
                            </td>
                            <td>{{ $m->room?->name ?? 'Unassigned' }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($s['deposited_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($s['deducted_cents']) }}</td>
                            <td class="num"><strong>{{ \App\Models\LedgerEntry::fromCents($s['balance_cents']) }}</strong></td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('deposits.index', ['membership_id' => $m->id]) }}">View</a>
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
                <button type="submit" class="btn">Filter</button>
                @if ($selectedMemberId !== null)
                    <a href="{{ route('deposits.index') }}" class="btn">Show All</a>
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
</div>
</body>
</html>
