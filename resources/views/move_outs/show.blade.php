@extends('layouts.app')

@section('title', 'Move-out settlement')

@section('content')
    <h2>Move-out: {{ $moveOut->membership->user->name }}</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <p><span class="badge badge-{{ $moveOut->status }}" style="margin-left:0">{{ $moveOut->statusLabel() }}</span></p>
    <p><strong>Mess:</strong> {{ $moveOut->mess->name }}</p>
    <p><strong>Room:</strong> {{ $moveOut->membership->room?->name ?? 'Not assigned' }}</p>
    <p><strong>Move-out date:</strong> {{ $moveOut->planned_date->format('d M Y') }}</p>
    @if ($moveOut->reason) <p><strong>Reason:</strong> {{ $moveOut->reason }}</p> @endif

    @if ($moveOut->isOpen())
        <h3>Clearance checklist</h3>
        <div class="table-wrap">
        <table>
            @foreach ($moveOut->generateChecklist() as $check)
                <tr>
                    <td>{{ $check['label'] }}</td>
                    <td>
                        @if ($check['left'] === 0)
                            <span class="badge badge-completed">Clear</span>
                        @else
                            <span class="badge badge-rejected">{{ $check['left'] }} left</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
        </div>
    @endif

    @if ($moveOut->settled_at)
        <h3>Settlement summary</h3>
        <div class="table-wrap">
        <table>
            <tr><td>Deposit</td><td>{{ number_format((float) $moveOut->deposit, 2) }} BDT</td></tr>
            <tr><td>Expenses to pay back</td><td>+ {{ number_format((float) $moveOut->reimbursement, 2) }} BDT</td></tr>
            <tr><td>Outstanding dues</td><td>- {{ number_format((float) $moveOut->dues, 2) }} BDT</td></tr>
            <tr>
                <th>{{ $moveOut->resultLabel() }}</th>
                <th>{{ number_format(abs((float) $moveOut->final_amount), 2) }} BDT</th>
            </tr>
        </table>
        </div>
        <p class="meta">Prepared by {{ $moveOut->settler->name }}, {{ $moveOut->settled_at->format('d M Y, H:i') }}</p>
        @if ($moveOut->payment_settled_at)
            <p class="meta">Payment settled {{ $moveOut->payment_settled_at->format('d M Y, H:i') }}</p>
        @endif
        @if ($moveOut->settlement_note) <div class="reply">{{ $moveOut->settlement_note }}</div> @endif
    @elseif ($moveOut->status === 'requested')
        <p>The manager has not prepared the settlement yet.</p>
    @endif

    @if ($isManager && $moveOut->isOpen())
        <div class="card">
            <h3 style="margin-top:0">{{ $moveOut->settled_at ? 'Correct the settlement' : 'Prepare the settlement' }}</h3>
            <form method="POST" action="{{ route('move-outs.settle', $moveOut) }}">
                @csrf
                <label for="deposit">Deposit held (BDT)</label>
                <input type="number" id="deposit" name="deposit" min="0" step="0.01" value="{{ old('deposit', $moveOut->deposit) }}" required>

                <label for="reimbursement">Expenses to pay back (BDT)</label>
                <input type="number" id="reimbursement" name="reimbursement" min="0" step="0.01" value="{{ old('reimbursement', $moveOut->reimbursement ?? 0) }}" required>
                <div class="meta">Approved expenses this resident paid from their own pocket: {{ number_format($moveOut->outOfPocketTotal(), 2) }} BDT. Leave out anything already paid back.</div>

                <label for="dues">Outstanding dues (BDT)</label>
                <input type="number" id="dues" name="dues" min="0" step="0.01" value="{{ old('dues', $moveOut->dues) }}" required>

                <label for="settlement_note">Note (optional)</label>
                <input type="text" id="settlement_note" name="settlement_note" maxlength="500" value="{{ old('settlement_note', $moveOut->settlement_note) }}">

                <button type="submit" class="btn">Save settlement</button>
            </form>
        </div>

        <div class="card">
            <h3 style="margin-top:0">Close the membership</h3>
            @if ($problem = $moveOut->completionProblem())
                <p style="margin-bottom:0">Not possible yet. {{ $problem }}</p>
            @else
                <p>This ends the membership and frees the seat. It cannot be undone.</p>
                <form method="POST" action="{{ route('move-outs.complete', $moveOut) }}">
                    @csrf
                    @if ($moveOut->needsPayment())
                        <label for="payment_settled" style="margin:0 0 16px">
                            <input type="checkbox" id="payment_settled" name="payment_settled" value="1" required>
                            {{ $moveOut->final_amount > 0 ? 'I have paid the refund of' : 'The resident has paid the due amount of' }}
                            {{ number_format(abs((float) $moveOut->final_amount), 2) }} BDT
                        </label>
                    @endif
                    <button type="submit" class="btn" style="background:#b00020;margin-top:0">Complete move-out</button>
                </form>
            @endif
        </div>
    @endif

    @if ($isOwner && $moveOut->isOpen())
        <form method="POST" action="{{ route('move-outs.cancel', $moveOut) }}">
            @csrf
            <button type="submit" class="btn btn-sm" style="background:#b00020">Cancel my request</button>
        </form>
    @endif

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
