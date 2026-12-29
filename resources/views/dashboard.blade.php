@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <h2>Welcome, {{ $user->name }}</h2>

    @foreach ($activeAlerts as $alert)
        <div style="background:#fff3cd;border:1px solid #e0a800;border-left:6px solid #b00020;border-radius:6px;padding:12px;margin-bottom:12px">
            <strong>&#9888; {{ $alert->typeLabel() }}</strong>
            <span style="font-size:13px;color:#555"> &middot; until {{ $alert->expires_at->format('d M, H:i') }}</span>
            <p style="margin:6px 0">{!! nl2br(e($alert->message)) !!}</p>
            @unless ($membership->isManager() || in_array($alert->id, $acknowledgedIds))
                <form method="POST" action="{{ route('alerts.acknowledge', $alert) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm" style="margin-top:0">I have seen this</button>
                </form>
            @endunless
        </div>
    @endforeach

    @if ($membership)
        <p><strong>Mess:</strong> {{ $membership->mess->name }} ({{ $membership->mess->area }})</p>
        <p><strong>Your role:</strong> {{ ucfirst(str_replace('_', ' ', $membership->role)) }}</p>
        <p><strong>Room:</strong> {{ $membership->room?->name ?? 'Not assigned yet' }}</p>
        @if ($strikeCount !== null)
            <p><strong>Strikes:</strong> {{ $strikeCount }} of {{ \App\Models\Warning::STRIKE_LIMIT }}</p>
        @endif

        @if ($latestNotices->isNotEmpty())
            <h3>Latest notices</h3>
            @foreach ($latestNotices as $notice)
                @include('notices._card', ['notice' => $notice])
            @endforeach
        @endif

        <a class="btn" href="{{ route('notices.index') }}">Notice board</a>
        <a class="btn" href="{{ route('alerts.index') }}">Emergency alerts</a>

        @if ($membership->isManager())
            <a class="btn" href="{{ route('rooms.index') }}">Manage rooms</a>
            <a class="btn" href="{{ route('join.index') }}">Join requests ({{ $pendingCount }} pending)</a>
        @endif

        {{-- F9 Household task assignment (Raziur) --}}
        <a class="btn" href="{{ route('tasks.index') }}">Household tasks</a>

        {{-- F10 Task tracking and duty exchange (Raziur) --}}
        <a class="btn" href="{{ route('duty-trades.index') }}">Duty exchanges</a>

        {{-- F11 Recurring duty rotation (Raziur) --}}
        <a class="btn" href="{{ route('duty-rotations.index') }}">Duty rotations</a>

        {{-- F5 Daily meal on/off and guest meals (Prithu) --}}
        <a class="btn" href="{{ route('meals.index') }}">Daily meals &amp; guests</a>

        {{-- F2 Utility and bazar expenses (Prithu) --}}
        <a class="btn" href="{{ route('expenses.index') }}">Utility &amp; bazar expenses</a>

        {{-- F6 Expense splitting and allocation (Raziur) --}}
        <a class="btn" href="{{ route('expense-allocations.index') }}">Expense splitting &amp; shares</a>

        {{-- F7 Dynamic meal rate (Prithu) --}}
        <a class="btn" href="{{ route('meal-rate.index') }}">Dynamic meal rate</a>

        {{-- F3 Deposit fund tracking (Prithu) --}}
        <a class="btn" href="{{ route('deposits.index') }}">Deposit fund</a>

        {{-- F4 Individual balance calculation (Prithu) --}}
        <a class="btn" href="{{ route('statements.index') }}">Monthly statements</a>

        {{-- F15 Shared item borrowing (Labonno) --}}
        <a class="btn" href="{{ route('items.index') }}">Shared items</a>


        {{-- F13 Warnings and strikes (Labonno) --}}
        <a class="btn" href="{{ route('warnings.index') }}">Warnings and strikes</a>

        {{-- F16 Facility slot booking (Labonno) --}}
        <a class="btn" href="{{ route('facilities.index') }}">Facility booking</a>

        {{-- F12 House rule violation and fine assessment (Raziur) --}}
        <a class="btn" href="{{ route('violations.index') }}">Violations &amp; fines</a>
        @if ($membership->isManager())
            <a class="btn" href="{{ route('house-rules.index') }}">House rules</a>
        @endif

        {{-- F17 Complaint registry (Fardin) --}}
        <a class="btn" href="{{ route('complaints.index') }}">Complaints &amp; feedback</a>

        {{-- F19 Maintenance requests (Fardin) --}}
        <a class="btn" href="{{ route('maintenance.index') }}">Maintenance requests</a>

        {{-- F18 Move-out clearance (Fardin) --}}
        <a class="btn" href="{{ route('move-outs.index') }}">Move-out &amp; settlement</a>
    @else
        <p>You are not part of a mess yet.</p>
        <a class="btn" href="{{ route('messes.search') }}">Find a mess to join</a>
        <a class="btn" href="{{ route('messes.create') }}">Create a new mess</a>

        {{-- F18: the final statement stays available after leaving a mess --}}
        @if ($lastMoveOut)
            <a class="btn" href="{{ route('move-outs.show', $lastMoveOut) }}">My final settlement ({{ $lastMoveOut->mess->name }})</a>
        @endif

        @if ($requests->isNotEmpty())
            <h3>Your join requests</h3>
            <table>
                <tr><th>Mess</th><th>Status</th><th>Manager's note</th></tr>
                @foreach ($requests as $req)
                    <tr>
                        <td>{{ $req->mess->name }}</td>
                        <td>{{ ucfirst($req->status) }}</td>
                        <td>{{ $req->decision_reason ?? '-' }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @endif
@endsection