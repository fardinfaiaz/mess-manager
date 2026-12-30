@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <div class="mm-page-header">
        <div>
            <h2 style="font-size:24px;margin-bottom:4px">Welcome, {{ $user->name }}</h2>
            @if ($membership)
                <p class="mm-page-subtitle">
                    <strong>Mess:</strong> {{ $membership->mess->name }} ({{ $membership->mess->area }})
                    &nbsp;&middot;&nbsp;
                    <strong>Your role:</strong> {{ ucfirst(str_replace('_', ' ', $membership->role)) }}
                    &nbsp;&middot;&nbsp;
                    <strong>Room:</strong> {{ $membership->room?->name ?? 'Not assigned yet' }}
                </p>
            @else
                <p class="mm-page-subtitle">Choose whether to join an existing mess or create a new one.</p>
            @endif
        </div>
    </div>

    @foreach ($activeAlerts as $alert)
        <div class="mm-emergency-banner">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
                <strong style="color:var(--mm-danger)">&#9888; {{ $alert->typeLabel() }}</strong>
                <span class="meta">Until {{ $alert->expires_at->format('d M, H:i') }}</span>
            </div>
            <p style="margin:6px 0 8px">{!! nl2br(e($alert->message)) !!}</p>
            @unless ($membership->isManager() || in_array($alert->id, $acknowledgedIds))
                <form method="POST" action="{{ route('alerts.acknowledge', $alert) }}" style="margin:0">
                    @csrf
                    <button type="submit" class="btn btn-sm" style="margin-top:0">I have seen this</button>
                </form>
            @endunless
        </div>
    @endforeach

    @if ($membership)
        @php
            $dMess = $membership->mess;
            $dIsManager = $membership->isManager();
            $dIsRoomLeader = $membership->role === 'room_leader';
            $dActiveMembers = $dMess->activeMembers()->count();
            $dRoomCount = $dMess->rooms()->count();
            $dVacantSeats = $dMess->rooms()->with('activeMembers')->get()->sum(fn ($r) => $r->vacantSeats());
            $dOpenRepairs = \App\Models\RepairTicket::where('mess_id', $dMess->id)->whereIn('status', ['submitted', 'in_progress'])->count();
            $dMyOpenTasks = \App\Models\TaskAssignment::where('membership_id', $membership->id)->whereIn('status', ['pending', 'in_progress'])->count();
            $dMyDepositCents = \Illuminate\Support\Facades\Schema::hasTable('ledger_entries')
                ? \App\Models\LedgerEntry::depositBalanceCents((int) $dMess->id, (int) $membership->id)
                : 0;
            $dPendingExpenses = \App\Models\Expense::whereHas('billingPeriod', fn ($q) => $q->where('mess_id', $dMess->id))
                ->where('status', 'pending')->count();
            $dCurrentPeriod = \App\Models\BillingPeriod::where('mess_id', $dMess->id)
                ->where('month', now()->month)->where('year', now()->year)->first();
            $dApprovedBazar = $dCurrentPeriod ? number_format($dCurrentPeriod->totalBazarExpense(), 2) : '0.00';
            $dRoomOccupancy = $membership->room ? $membership->room->activeMembers()->count() : 0;
        @endphp

        {{-- Real database KPI summary strip tailored by role --}}
        <div class="mm-kpi-grid">
            @if ($dIsManager)
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Active Residents</div>
                    <div class="mm-kpi-value">{{ $dActiveMembers }}</div>
                    <div class="mm-kpi-sub">{{ $dRoomCount }} room(s) &middot; {{ $dVacantSeats }} vacant seat(s)</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Pending Approvals</div>
                    <div class="mm-kpi-value {{ ($pendingCount + $dPendingExpenses) > 0 ? 'is-warning' : 'is-success' }}">{{ $pendingCount + $dPendingExpenses }}</div>
                    <div class="mm-kpi-sub">{{ $pendingCount }} join(s) &middot; {{ $dPendingExpenses }} expense(s)</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Grocery Expenses ({{ now()->format('M') }})</div>
                    <div class="mm-kpi-value is-accent">{{ $dApprovedBazar }} BDT</div>
                    <div class="mm-kpi-sub">Approved bazar feeding meal rate</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Open Maintenance</div>
                    <div class="mm-kpi-value {{ $dOpenRepairs > 0 ? 'is-danger' : 'is-success' }}">{{ $dOpenRepairs }}</div>
                    <div class="mm-kpi-sub">{{ $activeAlerts->count() }} active alert(s)</div>
                </div>
            @elseif ($dIsRoomLeader)
                <div class="mm-kpi">
                    <div class="mm-kpi-label">My Room</div>
                    <div class="mm-kpi-value">{{ $membership->room ? 'Room ' . $membership->room->name : 'Unassigned' }}</div>
                    <div class="mm-kpi-sub">{{ $dRoomOccupancy }} active member(s) in room</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">My Open Tasks</div>
                    <div class="mm-kpi-value">{{ $dMyOpenTasks }}</div>
                    <div class="mm-kpi-sub">Pending or in progress</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">My Deposit Balance</div>
                    <div class="mm-kpi-value is-accent">{{ \App\Models\LedgerEntry::fromCents($dMyDepositCents) }} BDT</div>
                    <div class="mm-kpi-sub">Current deposit balance</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Strikes</div>
                    <div class="mm-kpi-value {{ ($strikeCount ?? 0) >= \App\Models\Warning::STRIKE_LIMIT ? 'is-danger' : '' }}">{{ $strikeCount ?? 0 }} of {{ \App\Models\Warning::STRIKE_LIMIT }}</div>
                    <div class="mm-kpi-sub">Warning standing</div>
                </div>
            @else
                <div class="mm-kpi">
                    <div class="mm-kpi-label">My Deposit Balance</div>
                    <div class="mm-kpi-value is-accent">{{ \App\Models\LedgerEntry::fromCents($dMyDepositCents) }} BDT</div>
                    <div class="mm-kpi-sub">Current deposit balance</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">My Open Tasks</div>
                    <div class="mm-kpi-value">{{ $dMyOpenTasks }}</div>
                    <div class="mm-kpi-sub">Pending or in progress</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Grocery Expenses ({{ now()->format('M') }})</div>
                    <div class="mm-kpi-value">{{ $dApprovedBazar }} BDT</div>
                    <div class="mm-kpi-sub">Approved bazar this month</div>
                </div>
                <div class="mm-kpi">
                    <div class="mm-kpi-label">Strikes</div>
                    <div class="mm-kpi-value {{ ($strikeCount ?? 0) >= \App\Models\Warning::STRIKE_LIMIT ? 'is-danger' : '' }}">{{ $strikeCount ?? 0 }} of {{ \App\Models\Warning::STRIKE_LIMIT }}</div>
                    <div class="mm-kpi-sub">Warning standing</div>
                </div>
            @endif
        </div>

        <div class="card">
            <h3 style="margin-top:0">Quick actions</h3>
            <p class="meta" style="margin-top:0">Common tasks for your role. All other features are grouped in the sidebar on the left.</p>
            <div class="mm-quick-grid">
                @if ($dIsManager)
                    <a class="mm-quick-link" href="{{ route('rooms.index') }}">Manage rooms <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('join.index') }}">Join requests ({{ $pendingCount }}) <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('expenses.index') }}">Expenses <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('statements.index') }}">Monthly statements <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('deposits.index') }}">Deposit fund <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('maintenance.index') }}">Maintenance requests <span>&rarr;</span></a>
                @elseif ($dIsRoomLeader)
                    <a class="mm-quick-link" href="{{ route('tasks.index') }}">Household tasks <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('duty-rotations.index') }}">Duty rotations <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('meals.index') }}">Daily meals &amp; guests <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('statements.index') }}">Monthly statements <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('maintenance.index') }}">Report repair <span>&rarr;</span></a>
                @else
                    <a class="mm-quick-link" href="{{ route('meals.index') }}">Daily meals &amp; guests <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('expenses.index') }}">Submit expense <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('statements.index') }}">Monthly statements <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('tasks.index') }}">My tasks <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('complaints.index') }}">Complaints &amp; feedback <span>&rarr;</span></a>
                    <a class="mm-quick-link" href="{{ route('maintenance.index') }}">Report repair <span>&rarr;</span></a>
                @endif
            </div>
        </div>

        @if ($latestNotices->isNotEmpty())
            <div class="card">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
                    <h3 style="margin:0">Latest notices</h3>
                    <a href="{{ route('notices.index') }}" style="font-size:13px;font-weight:600">View all &rarr;</a>
                </div>
                @foreach ($latestNotices as $notice)
                    @include('notices._card', ['notice' => $notice])
                @endforeach
            </div>
        @endif
    @else
        <div class="card" style="padding:24px">
            <h3 style="margin-top:0">You are not part of a mess yet.</h3>
            <p class="meta" style="margin-bottom:16px">Browse active messes with vacant seats and send a request to join. A mess manager will review and approve your request.</p>

            <div class="mm-onboarding-grid" style="grid-template-columns:1fr">
                <div class="mm-onboarding-card">
                    <div>
                        <h3 style="margin:0 0 6px">Join an existing mess</h3>
                        <p class="meta">Search available messes by name or area and pick your preferred room.</p>
                    </div>
                    <a class="btn mm-btn-accent" href="{{ route('messes.search') }}">Find a mess to join</a>
                </div>
            </div>

            <p class="meta" style="margin:12px 0 0">Need a new mess created? Contact the Global System Administrator to create the mess and assign its manager.</p>

            @if ($lastMoveOut)
                <div style="margin-top:16px;padding-top:16px;border-top:1px solid var(--mm-border)">
                    <a class="btn mm-btn-secondary" href="{{ route('move-outs.show', $lastMoveOut) }}">My final settlement ({{ $lastMoveOut->mess->name }})</a>
                </div>
            @endif
        </div>

        @if ($requests->isNotEmpty())
            <div class="card">
                <h3>Your join requests</h3>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Mess</th><th>Status</th><th>Manager's note</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($requests as $req)
                                <tr>
                                    <td><strong>{{ $req->mess->name }}</strong></td>
                                    <td><span class="badge badge-{{ $req->status }}">{{ ucfirst($req->status) }}</span></td>
                                    <td>{{ $req->decision_reason ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @endif
@endsection
