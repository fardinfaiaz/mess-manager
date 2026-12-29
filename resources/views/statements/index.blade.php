<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monthly Account Statement - MessManager</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f3f4f6; color: #111827; margin: 0; padding: 24px 16px; }
        .container { max-width: 1020px; margin: 0 auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 24px; }
        h1 { margin: 0 0 12px; font-size: 26px; }
        h2 { margin: 0 0 12px; font-size: 18px; }
        h3 { margin: 14px 0 8px; font-size: 15px; color: #1f2937; }
        .btn { display: inline-block; background: #1e3a5f; color: #fff; text-decoration: none; border: none; border-radius: 5px; padding: 7px 14px; font-size: 13px; font-weight: 600; cursor: pointer; }
        .btn:hover { background: #162c49; }
        .btn-full { width: 100%; padding: 10px 14px; font-size: 14px; }
        .btn-sm { padding: 4px 10px; font-size: 12px; }
        .card { border: 1px solid #d1d5db; border-radius: 8px; padding: 16px; margin-top: 16px; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; border-radius: 6px; padding: 10px 14px; margin-top: 14px; font-size: 14px; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; border-radius: 6px; padding: 10px 14px; margin-top: 14px; font-size: 14px; }
        .alert-error ul { margin: 4px 0 0 18px; padding: 0; }
        .alert-info { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; border-radius: 6px; padding: 10px 14px; margin-top: 14px; font-size: 13px; }
        .big-amount { font-size: 28px; font-weight: 700; margin: 4px 0 6px; }
        .amt-pos { color: #166534; font-weight: 600; }
        .amt-neg { color: #991b1b; font-weight: 600; }
        .amt-neutral { color: #1e3a5f; font-weight: 600; }
        .muted { color: #4b5563; font-size: 13px; }
        .top-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-top: 10px; }
        .filter-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .filter-row select { width: auto; min-width: 190px; }
        label { display: block; font-size: 13px; font-weight: 600; margin: 10px 0 4px; }
        input, select { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #9ca3af; border-radius: 4px; font-size: 14px; background: #fff; }
        .form-grid { display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 12px; }
        .split-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        @media (max-width: 760px) { .form-grid, .split-grid { grid-template-columns: 1fr; } }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { text-align: left; padding: 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        th { font-size: 13px; color: #374151; }
        .num { text-align: right; white-space: nowrap; }
        .total-row td { font-weight: 700; border-top: 2px solid #d1d5db; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .badge-surplus, .badge-deposit { background: #dcfce7; color: #166534; }
        .badge-due, .badge-fine { background: #fee2e2; color: #991b1b; }
        .badge-settled { background: #e0e7ff; color: #3730a3; }
        .badge-closed { background: #f3f4f6; color: #374151; }
        .badge-open, .badge-payment { background: #dbeafe; color: #1e40af; }
        .badge-deduction { background: #fef3c7; color: #92400e; }
    </style>
</head>
<body>
<div class="container">
    <h1>Monthly Account Statements</h1>
    <div class="top-row">
        <a href="{{ url('/dashboard') }}" class="btn">&larr; Back to Dashboard</a>
        <form method="GET" action="{{ route('statements.index') }}" class="filter-row">
            <select name="billing_period_id" aria-label="Billing period">
                @foreach ($periods as $p)
                    <option value="{{ $p->id }}" {{ (int) $selectedPeriod->id === (int) $p->id ? 'selected' : '' }}>
                        {{ $p->label() }} ({{ ucfirst($p->status) }})
                    </option>
                @endforeach
            </select>
            @if ($isManager && $selectedMemberId)
                <input type="hidden" name="membership_id" value="{{ $selectedMemberId }}">
            @endif
            <button type="submit" class="btn">View Period</button>
        </form>
    </div>

    @if (session('status'))<div class="alert-success">{{ session('status') }}</div>@endif
    @if ($errors->any())
        <div class="alert-error"><strong>Please fix the following:</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <div class="card">
        <h2>{{ $selectedPeriod->label() }} <span class="badge {{ $selectedPeriod->isClosed() ? 'badge-closed' : 'badge-open' }}">{{ ucfirst($selectedPeriod->status) }}</span></h2>
        <div class="muted">
            Window: <strong>{{ $periodRangeLabel }}</strong> |
            Approved Bazar (F2): <strong>{{ $bazarTotal }} BDT</strong> |
            Total Meal Units (F5): <strong>{{ $totalMealUnits }}</strong> |
            Meal Rate (F7): <strong>{{ $mealRate }} BDT</strong>
        </div>

        @if (! $hasExpenseSharesTable || ! $hasViolationsTable)
            <div class="alert-info">
                @php
                    $missing = [];
                    if (! $hasExpenseSharesTable) { $missing[] = 'F6 allocated expenses (expense_shares)'; }
                    if (! $hasViolationsTable) { $missing[] = 'F12 rule violation fines (violations)'; }
                @endphp
                {{ implode(' and ', $missing) }} not merged on this branch yet — showing 0.00 BDT for those lines until merged.
            </div>
        @endif

        @if ($isManager && ! $selectedPeriod->isClosed() && ($pendingSharesCount > 0 || $pendingFinesCount > 0))
            <form method="POST" action="{{ route('statements.post-charges') }}" style="margin-top: 12px;">
                @csrf
                <input type="hidden" name="billing_period_id" value="{{ $selectedPeriod->id }}">
                <button type="submit" class="btn btn-sm">Post Pending Charges ({{ $pendingSharesCount }} share(s), {{ $pendingFinesCount }} fine(s))</button>
            </form>
        @endif
    </div>

    @if ($selectedStatement)
        @php
            $st = $selectedStatement;
            $netAbs = \App\Models\LedgerEntry::fromCents(abs($st['net_balance_cents']));
        @endphp
        <div class="card">
            <h2>{{ $st['member']->user->name }} <span class="muted" style="font-weight: 400;">({{ $st['member']->room?->name ?? 'Unassigned' }})</span></h2>
            @if ($st['status'] === 'surplus')
                <div class="big-amount amt-pos">+{{ $netAbs }} BDT</div><span class="badge badge-surplus">Surplus</span>
            @elseif ($st['status'] === 'due')
                <div class="big-amount amt-neg">-{{ $netAbs }} BDT</div><span class="badge badge-due">Due</span>
            @else
                <div class="big-amount amt-neutral">0.00 BDT</div><span class="badge badge-settled">Settled</span>
            @endif
            <span class="muted" style="margin-left: 8px;">Credits ({{ \App\Models\LedgerEntry::fromCents($st['total_credits_cents']) }}) &minus; Charges ({{ \App\Models\LedgerEntry::fromCents($st['total_charges_cents']) }})</span>

            <div class="split-grid" style="margin-top: 12px;">
                <div>
                    <h3>Charges</h3>
                    <table><tbody>
                        <tr><td>Meal Charges<div class="muted">{{ $st['resident_meals'] }} resident (OFF: {{ $st['off_count'] }}) + {{ $st['guest_meals'] }} guest = {{ $st['total_units'] }} unit(s) &times; {{ $mealRate }}</div></td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['meal_charge_cents']) }}</td></tr>
                        <tr><td>Allocated Expenses (F6)@if (count($st['share_rows']) > 0)<div class="muted">{{ count($st['share_rows']) }} line(s)</div>@endif</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['allocated_cents']) }}</td></tr>
                        <tr><td>Violation Fines (F12)@if ($st['pending_fine_cents'] > 0)<div class="muted">Includes {{ \App\Models\LedgerEntry::fromCents($st['pending_fine_cents']) }} unposted</div>@endif</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['fine_cents']) }}</td></tr>
                        <tr class="total-row"><td>Total Charges</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['total_charges_cents']) }}</td></tr>
                    </tbody></table>
                </div>
                <div>
                    <h3>Credits &amp; Payments</h3>
                    <table><tbody>
                        <tr><td>Deposits (F3, {{ $selectedPeriod->label() }})</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['deposit_cents']) }}</td></tr>
                        <tr><td>Authorized Deductions (F3)</td><td class="num">-{{ \App\Models\LedgerEntry::fromCents($st['deduction_cents']) }}</td></tr>
                        <tr><td>Recorded Bill Payments</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['payment_cents']) }}</td></tr>
                        @if ($st['fine_reversal_cents'] > 0)
                            <tr><td>Fine Reversal Credits (F12)</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['fine_reversal_cents']) }}</td></tr>
                        @endif
                        @if ($st['reimbursement_cents'] > 0)
                            <tr><td>Out-of-Pocket Reimbursements (F2)</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['reimbursement_cents']) }}</td></tr>
                        @endif
                        <tr class="total-row"><td>Total Credits</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['total_credits_cents']) }}</td></tr>
                    </tbody></table>
                    <p class="muted" style="margin: 8px 0 0;">Cumulative Deposit Fund Balance: <strong>{{ \App\Models\LedgerEntry::fromCents($st['cumulative_deposit_cents']) }} BDT</strong></p>
                </div>
            </div>

            <h3>Period Ledger Activity</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Type</th><th class="num">Amount (BDT)</th><th>Note</th><th>Recorded By</th></tr></thead>
                    <tbody>
                    @forelse ($st['ledger_entries'] as $entry)
                        @php
                            $badgeClass = match ($entry->type) {
                                \App\Models\LedgerEntry::TYPE_DEPOSIT,
                                \App\Models\LedgerEntry::TYPE_FINE_REVERSAL,
                                \App\Models\LedgerEntry::TYPE_REIMBURSEMENT => 'badge-deposit',
                                \App\Models\LedgerEntry::TYPE_DEDUCTION => 'badge-deduction',
                                \App\Models\LedgerEntry::TYPE_PAYMENT => 'badge-payment',
                                default => 'badge-fine',
                            };
                        @endphp
                        <tr>
                            <td>{{ $entry->entry_date->format('d M Y') }}</td>
                            <td><span class="badge {{ $badgeClass }}">{{ $entry->typeLabel() }}</span></td>
                            <td class="num">{{ $entry->amount }}</td>
                            <td>{{ $entry->note ?? '—' }}</td>
                            <td>{{ $entry->recordedBy?->user?->name ?? 'System' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="muted">No ledger entries recorded for this period yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            @if (count($st['share_rows']) > 0)
                <h3>Allocated Expense Shares (F6)</h3>
                <div class="table-wrap"><table><thead><tr><th>Expense ID</th><th>Status</th><th class="num">Share (BDT)</th></tr></thead><tbody>
                    @foreach ($st['share_rows'] as $sr)<tr><td>#{{ $sr['expense_id'] }}</td><td>{{ $sr['posted'] ? 'Posted' : 'Pending posting' }}</td><td class="num">{{ $sr['amount'] }}</td></tr>@endforeach
                </tbody></table></div>
            @endif

            @if (count($st['pending_fine_rows']) > 0)
                <h3>Unposted Rule Violation Fines (F12)</h3>
                <div class="table-wrap"><table><thead><tr><th>Date</th><th>Violation</th><th class="num">Fine (BDT)</th></tr></thead><tbody>
                    @foreach ($st['pending_fine_rows'] as $fr)<tr><td>{{ $fr['date'] }}</td><td>#{{ $fr['id'] }}{{ $fr['note'] ? ' — ' . $fr['note'] : '' }}</td><td class="num">{{ $fr['amount'] }}</td></tr>@endforeach
                </tbody></table></div>
            @endif
        </div>
    @endif

    @if ($isManager && ! $selectedPeriod->isClosed() && count($statements) > 0)
        <div class="card">
            <h2>Record Bill Payment ({{ $selectedPeriod->label() }})</h2>
            <form method="POST" action="{{ route('statements.payments.store') }}">
                @csrf
                <input type="hidden" name="billing_period_id" value="{{ $selectedPeriod->id }}">
                <div class="form-grid">
                    <div>
                        <label for="membership_id">Resident</label>
                        <select id="membership_id" name="membership_id" required>
                            @foreach ($members as $m)
                                <option value="{{ $m->id }}" {{ (string) old('membership_id', $selectedMemberId) === (string) $m->id ? 'selected' : '' }}>{{ $m->user->name }} ({{ $m->room?->name ?? 'Unassigned' }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div><label for="amount">Amount (BDT)</label><input id="amount" name="amount" type="text" inputmode="decimal" placeholder="e.g. 500.00" value="{{ old('amount') }}" required></div>
                    <div><label for="entry_date">Payment Date</label><input id="entry_date" name="entry_date" type="date" value="{{ old('entry_date', now()->toDateString()) }}" required></div>
                </div>
                <label for="note">Reference / Note (optional)</label>
                <input id="note" name="note" type="text" maxlength="255" placeholder="e.g. bKash TrxID or cash hand-off" value="{{ old('note') }}">
                <div style="margin-top: 14px;"><button type="submit" class="btn btn-full">Record Payment</button></div>
            </form>
        </div>
    @endif

    @if ($isManager)
        <div class="card">
            <h2>All Residents — {{ $selectedPeriod->label() }}</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Resident</th><th class="num">Units</th><th class="num">Meals</th><th class="num">Allocated</th><th class="num">Fines</th><th class="num">Net Dep.</th><th class="num">Paid</th><th class="num">Balance</th><th>Statement</th></tr></thead>
                    <tbody>
                    @forelse ($statements as $mId => $row)
                        @php $rowNet = \App\Models\LedgerEntry::fromCents($row['net_balance_cents']); @endphp
                        <tr>
                            <td>{{ $row['member']->user->name }}</td>
                            <td class="num">{{ $row['total_units'] }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['meal_charge_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['allocated_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['fine_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['net_deposit_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['payment_cents']) }}</td>
                            <td class="num {{ $row['net_balance_cents'] > 0 ? 'amt-pos' : ($row['net_balance_cents'] < 0 ? 'amt-neg' : 'amt-neutral') }}">{{ $row['net_balance_cents'] > 0 ? '+' : '' }}{{ $rowNet }} <span class="muted">({{ ucfirst($row['status']) }})</span></td>
                            <td><a class="btn btn-sm" href="{{ route('statements.index', ['billing_period_id' => $selectedPeriod->id, 'membership_id' => $mId]) }}">View</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="muted">No residents found for this billing period.</td></tr>
                    @endforelse
                    @if (count($statements) > 0)
                        <tr class="total-row">
                            <td>Total</td>
                            <td class="num">{{ $totalMealUnits }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($messTotals['meal_charge_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($messTotals['allocated_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($messTotals['fine_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($messTotals['net_deposit_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($messTotals['payment_cents']) }}</td>
                            <td class="num">{{ $messTotals['net_balance_cents'] > 0 ? '+' : '' }}{{ \App\Models\LedgerEntry::fromCents($messTotals['net_balance_cents']) }}</td>
                            <td></td>
                        </tr>
                    @endif
                    </tbody>
                </table>
            </div>
            @if ($messTotals['fine_reversal_cents'] > 0)
                <p class="muted" style="margin: 8px 0 0;">Balances include <strong>{{ \App\Models\LedgerEntry::fromCents($messTotals['fine_reversal_cents']) }} BDT</strong> in Fine Reversal Credits (F12).</p>
            @endif
            @if ($messTotals['reimbursement_cents'] > 0)
                <p class="muted" style="margin: 4px 0 0;">Balances include <strong>{{ \App\Models\LedgerEntry::fromCents($messTotals['reimbursement_cents']) }} BDT</strong> in Out-of-Pocket Reimbursements (F2).</p>
            @endif
        </div>
    @endif
</div>
</body>
</html>
