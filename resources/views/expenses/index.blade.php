@extends('layouts.app')

@section('title', 'Expenses — Mess-Manager')

@section('content')
    <h1>
        Utility &amp; Bazar Expenses
        @if ($period)
            ({{ $period->month }}/{{ $period->year }})
            <span class="badge {{ $period->isClosed() ? 'badge-cancelled' : 'badge-completed' }}">
                {{ ucfirst($period->status) }}
            </span>
        @endif
    </h1>
    <p><a class="btn btn-sm" style="display:inline-block;width:auto;" href="{{ route('dashboard') }}">&larr; Back to Dashboard</a></p>

    @if ($periods->isNotEmpty())
        <form method="GET" action="{{ route('expenses.index') }}" class="card">
            <label for="period_id">Billing Period</label>
            <select name="period_id" id="period_id" onchange="this.form.submit()">
                @foreach ($periods as $p)
                    <option value="{{ $p->id }}" @selected($period && (int) $p->id === (int) $period->id)>
                        {{ $p->label() }} ({{ ucfirst($p->status) }})
                    </option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-sm" style="margin-top:8px;">View Period</button>
        </form>
    @endif



    @if ($errors->any())
        <div class="flash flash-error">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($period)
        <div class="card">
            <strong>Approved Bazar Total (Feeds Meal Rate):</strong> {{ number_format($approvedBazarTotal, 2) }} BDT<br>
            <strong>Approved Utility Total (Shared Expenses):</strong> {{ number_format($approvedUtilityTotal, 2) }} BDT
        </div>
    @else
        <div class="card">
            <p class="meta" style="margin:0;">No billing period exists for the current month yet.</p>
        </div>
    @endif

    <div class="card">
        <h2>Submit Expense Request</h2>
        <form method="POST" action="{{ route('expenses.store') }}">
            @csrf

            <div class="form-grid">
                <div>
                    <label for="category">Category</label>
                    <select name="category" id="category" required>
                        @foreach ($categories as $category)
                            <option value="{{ $category }}" {{ old('category') === $category ? 'selected' : '' }}>
                                {{ $category }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="amount">Amount (BDT)</label>
                    <input type="number" name="amount" id="amount" step="0.01" min="1" placeholder="e.g. 500.00" value="{{ old('amount') }}" required>
                </div>

                <div>
                    <label for="date">Date</label>
                    <input type="date" name="date" id="date" value="{{ old('date', now()->toDateString()) }}" required>
                </div>
            </div>

            <div class="form-grid">
                <div>
                    <label for="note">Note (Optional)</label>
                    <input type="text" name="note" id="note" placeholder="Short description of purchase or bill" value="{{ old('note') }}">
                </div>

                <div>
                    <label for="receipt_url">Receipt URL (Optional)</label>
                    <input type="url" name="receipt_url" id="receipt_url" placeholder="https://..." value="{{ old('receipt_url') }}">
                </div>
            </div>

            <label style="display:flex;align-items:center;gap:8px;font-weight:500;margin-top:12px;">
                <input type="checkbox" name="paid_out_of_pocket" value="1" style="width:auto;" {{ old('paid_out_of_pocket') ? 'checked' : '' }}>
                Paid out of pocket (mark for reimbursement later)
            </label>

            <button type="submit" class="btn">Submit Expense</button>
        </form>
    </div>

    @if ($period)
        <div class="card">
            <h2>Submitted Expenses</h2>
            <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>By</th>
                        <th>Category</th>
                        <th>Amount</th>
                        <th>Status</th>
                        @if (strtolower($membership->role) === 'manager')
                            <th>Actions</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($expenses as $expense)
                        <tr>
                            <td>{{ $expense->date->format('Y-m-d') }}</td>
                            <td>{{ $expense->membership->user->name }}</td>
                            <td>
                                {{ $expense->category }}
                                @if ($expense->note)
                                    <br><small>{{ $expense->note }}</small>
                                @endif
                                @if ($expense->receipt_url)
                                    <br><small><a href="{{ $expense->receipt_url }}" target="_blank">Receipt</a></small>
                                @endif
                            </td>
                            <td>
                                {{ number_format($expense->amount, 2) }}
                                @if ($expense->paid_out_of_pocket)
                                    <br><small>(Out of pocket{{ in_array($expense->id, $reimbursedExpenseIds ?? [], true) ? ' — Reimbursed' : '' }})</small>
                                @endif
                            </td>
                            <td>
                                {{ ucfirst($expense->status) }}
                                @if ($expense->status === 'rejected' && $expense->rejection_reason)
                                    <br><small class="error">Reason: {{ $expense->rejection_reason }}</small>
                                @endif
                            </td>

                            @if (strtolower($membership->role) === 'manager')
                                <td>
                                    @if ($expense->status === 'pending' && ! $period->isClosed())
                                        <form method="POST" action="{{ route('expenses.approve', $expense) }}" style="display:inline;">
                                            @csrf
                                            <button type="submit" class="btn btn-sm">Approve</button>
                                        </form>

                                        <form method="POST" action="{{ route('expenses.reject', $expense) }}" style="margin-top: 6px;">
                                            @csrf
                                            <input type="text" name="rejection_reason" placeholder="Rejection reason" required>
                                            <button type="submit" class="btn btn-sm">Reject</button>
                                        </form>
                                    @elseif ($expense->status === 'approved' && $expense->paid_out_of_pocket && ! in_array($expense->id, $reimbursedExpenseIds ?? [], true))
                                        <form method="POST" action="{{ route('expenses.reimburse', $expense) }}" style="display:inline;">
                                            @csrf
                                            <button type="submit" class="btn btn-sm">Reimburse</button>
                                        </form>
                                    @elseif ($expense->paid_out_of_pocket && in_array($expense->id, $reimbursedExpenseIds ?? [], true))
                                        Reimbursed
                                    @else
                                        -
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ strtolower($membership->role) === 'manager' ? 6 : 5 }}">No expenses submitted for this billing period yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </div>
    @endif
@endsection