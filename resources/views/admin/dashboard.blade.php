@extends('layouts.app')

@section('title', 'System Admin Dashboard')

@section('content')
    <div class="mm-page-header">
        <div>
            <h1 style="margin-bottom:4px">System Admin Dashboard</h1>
            <p class="mm-page-subtitle">Platform-level management: create messes and assign or reassign Mess Managers.</p>
        </div>
        <span class="mm-role-pill" style="font-size:12px;padding:4px 10px">Global System Admin</span>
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

    <div class="mm-kpi-grid">
        <div class="mm-kpi">
            <div class="mm-kpi-label">Registered Users</div>
            <div class="mm-kpi-value">{{ $totalUsers }}</div>
            <div class="mm-kpi-sub">Non-admin accounts on platform</div>
        </div>
        <div class="mm-kpi">
            <div class="mm-kpi-label">Total Messes</div>
            <div class="mm-kpi-value is-accent">{{ $totalMesses }}</div>
            <div class="mm-kpi-sub">Active residential messes</div>
        </div>
        <div class="mm-kpi">
            <div class="mm-kpi-label">Unassigned Users</div>
            <div class="mm-kpi-value">{{ $unassignedUsers->count() }}</div>
            <div class="mm-kpi-sub">Available for new mess assignment</div>
        </div>
        <div class="mm-kpi">
            <div class="mm-kpi-label">System Admins</div>
            <div class="mm-kpi-value">{{ $totalSystemAdmins }}</div>
            <div class="mm-kpi-sub">Provisioned via CLI only</div>
        </div>
    </div>

    <div class="card">
        <h2>Create a New Mess</h2>
        <p class="meta" style="margin-top:0">Select an eligible registered user (not currently active in another mess) as the initial Mess Manager.</p>

        @if ($unassignedUsers->isEmpty())
            <div class="mm-empty" style="text-align:left">
                No unassigned registered users are available to manage a new mess right now. Have the intended manager register first via the normal registration page.
            </div>
        @else
            <form method="POST" action="{{ route('admin.messes.store') }}">
                @csrf
                <div class="form-grid">
                    <div>
                        <label for="mess_name">Mess name</label>
                        <input type="text" id="mess_name" name="name" value="{{ old('name') }}" placeholder="e.g. Green Valley Mess" required>
                    </div>
                    <div>
                        <label for="mess_area">Area</label>
                        <input type="text" id="mess_area" name="area" value="{{ old('area') }}" placeholder="e.g. Mohakhali" required>
                    </div>
                </div>

                <div class="form-grid">
                    <div>
                        <label for="mess_address">Address</label>
                        <input type="text" id="mess_address" name="address" value="{{ old('address') }}" placeholder="House, road, and block" required>
                    </div>
                    <div>
                        <label for="manager_user_id">Initial Mess Manager</label>
                        <select id="manager_user_id" name="manager_user_id" required>
                            <option value="">Select an eligible user</option>
                            @foreach ($unassignedUsers as $u)
                                <option value="{{ $u->id }}" @selected((string) old('manager_user_id') === (string) $u->id)>
                                    {{ $u->name }} ({{ $u->email }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <button type="submit" class="btn">Create Mess &amp; Assign Manager</button>
            </form>
        @endif
    </div>

    <div class="card">
        <h2>Existing Messes &amp; Managers</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Mess</th>
                        <th>Area</th>
                        <th>Status</th>
                        <th class="num">Rooms</th>
                        <th class="num">Active Members</th>
                        <th>Current Manager</th>
                        <th>Assign / Reassign Manager</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($messes as $mess)
                        @php
                            $currentManager = $mess->activeMembers->first(fn ($m) => $m->isManager());
                            $sameMessCandidates = $mess->activeMembers->filter(fn ($m) => ! $m->isManager() && $m->user && ! $m->user->isSystemAdmin());
                            $hasCandidates = $sameMessCandidates->isNotEmpty() || $unassignedUsers->isNotEmpty();
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $mess->name }}</strong>
                                <div class="meta">{{ $mess->address }}</div>
                            </td>
                            <td>{{ $mess->area }}</td>
                            <td><span class="badge badge-{{ $mess->status === 'active' ? 'open' : 'closed' }}">{{ ucfirst($mess->status) }}</span></td>
                            <td class="num">{{ $mess->rooms->count() }}</td>
                            <td class="num">{{ $mess->activeMembers->count() }}</td>
                            <td>
                                @if ($currentManager && $currentManager->user)
                                    <strong>{{ $currentManager->user->name }}</strong>
                                    <div class="meta">{{ $currentManager->user->email }}</div>
                                @else
                                    <span class="badge badge-rejected">Unassigned</span>
                                @endif
                            </td>
                            <td style="min-width:250px">
                                @if ($hasCandidates)
                                    <form
                                        method="POST"
                                        action="{{ route('admin.messes.assign-manager', $mess) }}"
                                        data-mm-confirm="Assign the selected user as Manager of {{ $mess->name }}? Any current manager will become an active resident."
                                        style="display:flex;flex-direction:column;gap:6px"
                                    >
                                        @csrf
                                        <select name="user_id" required aria-label="Select manager for {{ $mess->name }}">
                                            <option value="">Choose eligible user...</option>
                                            @if ($sameMessCandidates->isNotEmpty())
                                                <optgroup label="Members in {{ $mess->name }}">
                                                    @foreach ($sameMessCandidates as $member)
                                                        <option value="{{ $member->user->id }}">
                                                            {{ $member->user->name }} ({{ ucfirst(str_replace('_', ' ', $member->role)) }})
                                                        </option>
                                                    @endforeach
                                                </optgroup>
                                            @endif
                                            @if ($unassignedUsers->isNotEmpty())
                                                <optgroup label="Unassigned Registered Users">
                                                    @foreach ($unassignedUsers as $u)
                                                        <option value="{{ $u->id }}">
                                                            {{ $u->name }} ({{ $u->email }})
                                                        </option>
                                                    @endforeach
                                                </optgroup>
                                            @endif
                                        </select>
                                        <button type="submit" class="btn btn-sm" style="margin-top:0">
                                            {{ $currentManager ? 'Reassign Manager' : 'Assign Manager' }}
                                        </button>
                                    </form>
                                @else
                                    <span class="meta">No other eligible users available.</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="muted">No messes have been created yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
