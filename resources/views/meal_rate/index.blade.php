@extends('layouts.app')

@section('title', 'Dynamic Meal Rate')

@section('content')
    <p><a class="btn btn-sm" style="display:inline-block;width:auto;" href="{{ route('dashboard') }}">&larr; Back to Dashboard</a></p>



    <h2>
        Dynamic Meal Rate ({{ $period->label() }})
        <span class="badge {{ $period->isClosed() ? 'badge-cancelled' : 'badge-completed' }}">
            {{ ucfirst($period->status) }}
        </span>
    </h2>

    <form method="GET" action="{{ route('meal-rate.index') }}" class="card">
        <label for="period_id">Billing Period</label>
        <select name="period_id" id="period_id" onchange="this.form.submit()">
            @foreach ($periods as $p)
                <option value="{{ $p->id }}" @selected($p->id === $period->id)>
                    {{ $p->label() }} ({{ ucfirst($p->status) }})
                </option>
            @endforeach
        </select>
    </form>

    <div class="card">
        <h3 style="margin-top:0;">Current Rate</h3>
        <p style="font-size:28px;font-weight:bold;color:#1f3b57;margin:6px 0;">
            {{ number_format($rate, 2) }} BDT <span style="font-size:15px;font-weight:normal;color:#555;">/ meal unit</span>
        </p>
        <p class="meta">
            Approved Bazar Total: <strong>{{ number_format($bazarTotal, 2) }} BDT</strong>
            &divide;
            Chargeable Meal Units: <strong>{{ $mealUnits }}</strong>
        </p>
        <p class="meta">Only approved <strong>BAZAR</strong> expenses count. Pending requests and utility expenses are excluded.</p>

        @if ($membership->isManager() && ! $period->isClosed())
            <form method="POST" action="{{ route('meal-rate.recalculate') }}">
                @csrf
                <input type="hidden" name="billing_period_id" value="{{ $period->id }}">
                <button type="submit" class="btn btn-sm">Recalculate &amp; Save Snapshot</button>
            </form>
        @endif
    </div>

    <div class="card">
        <h3 style="margin-top:0;">Rate History</h3>
        @if ($records->isEmpty())
            <p class="meta">No snapshots saved yet.</p>
        @else
            <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Bazar Total (BDT)</th>
                        <th>Meal Units</th>
                        <th>Rate (BDT)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($records as $record)
                        <tr>
                            <td>{{ $record->date->format('d M Y') }}</td>
                            <td>{{ number_format((float) $record->bazar_total, 2) }}</td>
                            <td>{{ $record->meal_units }}</td>
                            <td><strong>{{ number_format((float) $record->rate, 2) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>
@endsection
