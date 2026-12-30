@php
    $mmUser = auth()->user();
    $mmMembership = $mmUser?->activeMembership;
    $mmIsManager = $mmMembership?->isManager() ?? false;
    $mmIsRoomLeader = $mmMembership && $mmMembership->role === 'room_leader';
    $mmRoleLabel = $mmMembership ? ucfirst(str_replace('_', ' ', $mmMembership->role)) : null;
    $mmInitials = $mmUser ? collect(explode(' ', trim($mmUser->name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('') : 'MM';
    $mmPendingJoins = ($mmIsManager && $mmMembership?->mess)
        ? $mmMembership->mess->joinRequests()->where('status', 'pending')->count()
        : 0;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Mess-Manager') — Mess-Manager</title>
    <link rel="stylesheet" href="{{ asset('css/mess-manager.css') }}">
</head>
<body>
@if ($mmUser && $mmMembership)
    <div class="mm-shell">
        <aside class="mm-sidebar" aria-label="Main navigation">
            <a class="mm-brand" href="{{ route('dashboard') }}">
                <span class="mm-brand-mark" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></svg>
                </span>
                <span>
                    <strong>Mess-Manager</strong>
                    <span class="mm-brand-sub">Residential Portal</span>
                </span>
            </a>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Overview</div>
                <a class="mm-nav-link {{ request()->routeIs('dashboard') ? 'is-active' : '' }}" href="{{ route('dashboard') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    Dashboard
                </a>
            </div>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Finance &amp; Meals</div>
                <a class="mm-nav-link {{ request()->routeIs('meals.*') ? 'is-active' : '' }}" href="{{ route('meals.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg>
                    Daily Meals
                </a>
                <a class="mm-nav-link {{ request()->routeIs('expenses.*') ? 'is-active' : '' }}" href="{{ route('expenses.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M8 7h8"/><path d="M8 11h8"/><path d="M8 15h5"/></svg>
                    Expenses
                </a>
                <a class="mm-nav-link {{ request()->routeIs('expense-allocations.*') ? 'is-active' : '' }}" href="{{ route('expense-allocations.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="18" r="3"/><circle cx="6" cy="6" r="3"/><path d="M6 21V9a9 9 0 0 0 9 9"/></svg>
                    Expense Splits
                </a>
                <a class="mm-nav-link {{ request()->routeIs('meal-rate.*') ? 'is-active' : '' }}" href="{{ route('meal-rate.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                    Meal Rate
                </a>
                <a class="mm-nav-link {{ request()->routeIs('deposits.*') ? 'is-active' : '' }}" href="{{ route('deposits.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
                    Deposit Fund
                </a>
                <a class="mm-nav-link {{ request()->routeIs('statements.*') ? 'is-active' : '' }}" href="{{ route('statements.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
                    Statements
                </a>
            </div>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Tasks &amp; Duties</div>
                <a class="mm-nav-link {{ request()->routeIs('tasks.*', 'task-types.*') ? 'is-active' : '' }}" href="{{ route('tasks.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 11 3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    Household Tasks
                </a>
                <a class="mm-nav-link {{ request()->routeIs('duty-trades.*') ? 'is-active' : '' }}" href="{{ route('duty-trades.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></svg>
                    Duty Exchanges
                </a>
                <a class="mm-nav-link {{ request()->routeIs('duty-rotations.*') ? 'is-active' : '' }}" href="{{ route('duty-rotations.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/></svg>
                    Duty Rotations
                </a>
            </div>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Rules &amp; Conduct</div>
                <a class="mm-nav-link {{ request()->routeIs('violations.*') ? 'is-active' : '' }}" href="{{ route('violations.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>
                    Violations &amp; Fines
                </a>
                @if ($mmIsManager)
                    <a class="mm-nav-link {{ request()->routeIs('house-rules.*') ? 'is-active' : '' }}" href="{{ route('house-rules.index') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
                        House Rules
                    </a>
                @endif
                <a class="mm-nav-link {{ request()->routeIs('warnings.*') ? 'is-active' : '' }}" href="{{ route('warnings.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    Warnings &amp; Strikes
                </a>
            </div>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Community &amp; Ops</div>
                <a class="mm-nav-link {{ request()->routeIs('notices.*') ? 'is-active' : '' }}" href="{{ route('notices.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/></svg>
                    Notice Board
                </a>
                <a class="mm-nav-link {{ request()->routeIs('alerts.*') ? 'is-active' : '' }}" href="{{ route('alerts.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                    Emergency Alerts
                </a>
                <a class="mm-nav-link {{ request()->routeIs('complaints.*') ? 'is-active' : '' }}" href="{{ route('complaints.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    Complaints
                </a>
                <a class="mm-nav-link {{ request()->routeIs('facilities.*', 'bookings.*') ? 'is-active' : '' }}" href="{{ route('facilities.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                    Facility Booking
                </a>
                <a class="mm-nav-link {{ request()->routeIs('items.*') ? 'is-active' : '' }}" href="{{ route('items.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>
                    Shared Items
                </a>
                <a class="mm-nav-link {{ request()->routeIs('maintenance.*') ? 'is-active' : '' }}" href="{{ route('maintenance.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76Z"/></svg>
                    Maintenance
                </a>
            </div>

            <div class="mm-nav-section">
                <div class="mm-nav-heading">Administration</div>
                @if ($mmIsManager)
                    <a class="mm-nav-link {{ request()->routeIs('rooms.*') ? 'is-active' : '' }}" href="{{ route('rooms.index') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 4h3a2 2 0 0 1 2 2v14"/><path d="M2 20h3"/><path d="M13 20h9"/><path d="M10 12v.01"/><path d="M13 4.562v16.157a1 1 0 0 1-1.242.97L5 20V5.562a2 2 0 0 1 1.515-1.94l4-1A2 2 0 0 1 13 4.561Z"/></svg>
                        Manage Rooms
                    </a>
                    <a class="mm-nav-link {{ request()->routeIs('join.*') ? 'is-active' : '' }}" href="{{ route('join.index') }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg>
                        Join Requests
                        @if ($mmPendingJoins > 0)
                            <span class="mm-nav-pill">{{ $mmPendingJoins }}</span>
                        @endif
                    </a>
                @endif
                <a class="mm-nav-link {{ request()->routeIs('move-outs.*') ? 'is-active' : '' }}" href="{{ route('move-outs.index') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    Move-out &amp; Settlement
                </a>
            </div>

            <div class="mm-sidebar-footer">
                <div class="mm-sidebar-mess">{{ $mmMembership->mess->name }}</div>
                <div>{{ $mmMembership->mess->area }} @if ($mmMembership->room) &middot; Room {{ $mmMembership->room->name }} @endif</div>
            </div>
        </aside>

        <div class="mm-main-col">
            <header class="mm-topbar">
                <div class="mm-topbar-left">
                    <div class="mm-breadcrumb">
                        <a href="{{ route('dashboard') }}">Mess-Manager</a>
                        @unless (request()->routeIs('dashboard'))
                            <span>/</span>
                            <span style="color:var(--mm-text);font-weight:600">@yield('title', 'Page')</span>
                        @endunless
                    </div>
                </div>
                <div class="mm-topbar-right">
                    <span class="mm-role-pill">{{ $mmRoleLabel }}</span>
                    <div class="mm-user-chip">
                        <span class="mm-avatar" aria-hidden="true">{{ $mmInitials }}</span>
                        <span>{{ $mmUser->name }}</span>
                    </div>
                    <form method="POST" action="{{ route('logout') }}" style="margin:0">
                        @csrf
                        <button type="submit" class="mm-logout-btn">Log out</button>
                    </form>
                </div>
            </header>

            <main class="mm-workspace">
                @if (session('success'))
                    <div class="flash flash-success">{{ session('success') }}</div>
                @endif
                @if (session('status'))
                    <div class="flash flash-success">{{ session('status') }}</div>
                @endif
                @if (session('error'))
                    <div class="flash flash-error">{{ session('error') }}</div>
                @endif

                @yield('content')
            </main>
        </div>
    </div>
@else
    <div class="mm-guest-shell">
        <nav class="mm-guest-nav">
            <a href="{{ $mmUser?->isSystemAdmin() ? route('admin.dashboard') : route('dashboard') }}" style="display:inline-flex;align-items:center;gap:9px;margin-left:0;color:#fff">
                <span class="mm-brand-mark" style="width:28px;height:28px">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></svg>
                </span>
                <strong>Mess-Manager</strong>
            </a>
            <div>
                @auth
                    @if ($mmUser->isSystemAdmin())
                        <a href="{{ route('admin.dashboard') }}" style="margin-right:10px">Admin Dashboard</a>
                    @endif
                    <span style="font-size:13.5px;color:#e2e8f0">{{ $mmUser->name }}</span>
                    <form method="POST" action="{{ route('logout') }}" style="display:inline;margin:0">
                        @csrf
                        <button type="submit">Log out</button>
                    </form>
                @else
                    <a href="{{ route('login') }}">Log in</a>
                    <a href="{{ route('register') }}">Register</a>
                @endauth
            </div>
        </nav>

        <main class="{{ request()->routeIs('login', 'register') ? 'mm-auth-wrap' : (request()->routeIs('admin.*') ? 'mm-workspace' : 'mm-guest-main') }}">
            @if (session('success'))
                <div class="flash flash-success">{{ session('success') }}</div>
            @endif
            @if (session('status'))
                <div class="flash flash-success">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="flash flash-error">{{ session('error') }}</div>
            @endif

            @yield('content')
        </main>
    </div>
@endif
<script src="{{ asset('js/mess-manager.js') }}" defer></script>
</body>
</html>
