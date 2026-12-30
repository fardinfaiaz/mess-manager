@extends('layouts.app')

@section('title', 'Monthly Account Statements')

@section('content')
    <div class="mm-page-header">
        <div>
            <h1>Monthly Account Statements</h1>
            <p class="mm-page-subtitle">Monthly balance reconciliation across meals, shared allocations, deposits, fines, reversals, and reimbursements.</p>
        </div>
        <div class="mm-actions" style="margin-top:0">
            <form method="GET" action="{{ route('statements.index') }}" class="filter-row" style="margin-top:0">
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
                <button type="submit" class="btn btn-sm" style="margin-top:0">View Period</button>
            </form>
            <a href="{{ url('/dashboard') }}" class="btn mm-btn-secondary btn-sm" style="margin-top:0">&larr; Back to Dashboard</a>
        </div>
    </div>

    @if ($errors->any())
        <div class="alert-error"><strong>Please fix the following:</strong><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <div class="card">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
            <h2 style="margin:0">{{ $selectedPeriod->label() }} <span class="badge {{ $selectedPeriod->isClosed() ? 'badge-closed' : 'badge-open' }}">{{ ucfirst($selectedPeriod->status) }}</span></h2>
            @if ($isManager && ! $selectedPeriod->isClosed() && ($pendingSharesCount > 0 || $pendingFinesCount > 0))
                <form method="POST" action="{{ route('statements.post-charges') }}" style="margin:0">
                    @csrf
                    <input type="hidden" name="billing_period_id" value="{{ $selectedPeriod->id }}">
                    <button type="submit" class="btn btn-sm mm-btn-accent" style="margin-top:0">Post Pending Charges ({{ $pendingSharesCount }} share(s), {{ $pendingFinesCount }} fine(s))</button>
                </form>
            @endif
        </div>
        <div class="muted" style="margin-top:8px">
            Window: <strong>{{ $periodRangeLabel }}</strong> |
            Approved Bazar (F2): <strong>{{ $bazarTotal }} BDT</strong> |
            Total Meal Units (F5): <strong>{{ $totalMealUnits }}</strong> |
            Meal Rate (F7): <strong>{{ $mealRate }} BDT</strong>
        </div>

        @if (! $hasExpenseSharesTable || ! $hasViolationsTable)
            <div class="flash flash-info" style="margin-top:12px;margin-bottom:0">
                @php
                    $missing = [];
                    if (! $hasExpenseSharesTable) { $missing[] = 'F6 allocated expenses (expense_shares)'; }
                    if (! $hasViolationsTable) { $missing[] = 'F12 rule violation fines (violations)'; }
                @endphp
                {{ implode(' and ', $missing) }} not merged on this branch yet — showing 0.00 BDT for those lines until merged.
            </div>
        @endif
    </div>

    @if ($selectedStatement)
        @php
            $st = $selectedStatement;
            $netAbs = \App\Models\LedgerEntry::fromCents(abs($st['net_balance_cents']));
        @endphp
        <div class="card">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
                <div>
                    <h2 style="margin:0">{{ $st['member']->user->name }} <span class="muted" style="font-weight: 400;">({{ $st['member']->room?->name ?? 'Unassigned' }})</span></h2>
                    <div class="muted">Credits ({{ \App\Models\LedgerEntry::fromCents($st['total_credits_cents']) }}) &minus; Charges ({{ \App\Models\LedgerEntry::fromCents($st['total_charges_cents']) }})</div>
                </div>
                <div style="text-align:right">
                    @if ($st['status'] === 'surplus')
                        <div class="big-amount amt-pos" style="margin:0">+{{ $netAbs }} BDT</div><span class="badge badge-surplus">Surplus</span>
                    @elseif ($st['status'] === 'due')
                        <div class="big-amount amt-neg" style="margin:0">-{{ $netAbs }} BDT</div><span class="badge badge-due">Due</span>
                    @else
                        <div class="big-amount amt-neutral" style="margin:0">0.00 BDT</div><span class="badge badge-settled">Settled</span>
                    @endif
                </div>
            </div>

            <div class="split-grid" style="margin-top: 16px;">
                <div>
                    <h3>Charges</h3>
                    <div class="table-wrap">
                        <table><tbody>
                            <tr><td>Meal Charges<div class="muted">{{ $st['resident_meals'] }} resident (OFF: {{ $st['off_count'] }}) + {{ $st['guest_meals'] }} guest = {{ $st['total_units'] }} unit(s) &times; {{ $mealRate }}</div></td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['meal_charge_cents']) }}</td></tr>
                            <tr><td>Allocated Expenses (F6)@if (count($st['share_rows']) > 0)<div class="muted">{{ count($st['share_rows']) }} line(s)</div>@endif</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['allocated_cents']) }}</td></tr>
                            <tr><td>Violation Fines (F12)@if ($st['pending_fine_cents'] > 0)<div class="muted">Includes {{ \App\Models\LedgerEntry::fromCents($st['pending_fine_cents']) }} unposted</div>@endif</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['fine_cents']) }}</td></tr>
                            <tr class="total-row"><td>Total Charges</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['total_charges_cents']) }}</td></tr>
                        </tbody></table>
                    </div>
                </div>
                <div>
                    <h3>Credits &amp; Payments</h3>
                    <div class="table-wrap">
                        <table><tbody>
                            <tr><td>Deposits (F3, {{ $selectedPeriod->label() }})</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['deposit_cents']) }}</td></tr>
                            <tr><td>Authorized Deductions (F3)</td><td class="num">{{ $st['deduction_cents'] > 0 ? '-' : '' }}{{ \App\Models\LedgerEntry::fromCents($st['deduction_cents']) }}</td></tr>
                            <tr><td>Recorded Bill Payments</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['payment_cents']) }}</td></tr>
                            @if ($st['fine_reversal_cents'] > 0)
                                <tr><td>Fine Reversal Credits (F12)</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['fine_reversal_cents']) }}</td></tr>
                            @endif
                            @if ($st['reimbursement_cents'] > 0)
                                <tr><td>Out-of-Pocket Reimbursements (F2)</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['reimbursement_cents']) }}</td></tr>
                            @endif
                            <tr class="total-row"><td>Total Credits</td><td class="num">{{ \App\Models\LedgerEntry::fromCents($st['total_credits_cents']) }}</td></tr>
                        </tbody></table>
                    </div>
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
                            <td><strong>{{ $row['member']->user->name }}</strong></td>
                            <td class="num">{{ $row['total_units'] }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['meal_charge_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['allocated_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['fine_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['net_deposit_cents']) }}</td>
                            <td class="num">{{ \App\Models\LedgerEntry::fromCents($row['payment_cents']) }}</td>
                            <td class="num {{ $row['net_balance_cents'] > 0 ? 'amt-pos' : ($row['net_balance_cents'] < 0 ? 'amt-neg' : 'amt-neutral') }}">{{ $row['net_balance_cents'] > 0 ? '+' : '' }}{{ $rowNet }} <span class="muted">({{ ucfirst($row['status']) }})</span></td>
                            <td><a class="btn btn-sm mm-btn-secondary" href="{{ route('statements.index', ['billing_period_id' => $selectedPeriod->id, 'membership_id' => $mId]) }}">View</a></td>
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
@endsection
