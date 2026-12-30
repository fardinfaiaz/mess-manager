@extends('layouts.app')

@section('title', 'Rooms')

@section('content')
    <h2>Rooms of {{ $mess->name }}</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <div class="table-wrap">
    <table>
        <tr>
            <th>Room</th><th>Capacity</th><th>Occupied</th><th>Vacant</th>
            <th>Residents</th><th>Leader</th><th></th>
        </tr>
        @forelse ($rooms as $room)
            <tr>
                <td>{{ $room->name }}</td>
                <td>{{ $room->capacity }}</td>
                <td>{{ $room->occupancy() }}</td>
                <td>{{ $room->vacantSeats() }}</td>
                <td>{{ $room->activeMembers->pluck('user.name')->join(', ') ?: '-' }}</td>
                <td>
                    <form method="POST" action="{{ route('rooms.leader', $room) }}">
                        @csrf
                        <select name="membership_id">
                            <option value="">No leader</option>
                            @foreach ($room->activeMembers as $m)
                                @unless ($m->isManager())
                                    <option value="{{ $m->id }}" @selected($m->role === 'room_leader')>{{ $m->user->name }}</option>
                                @endunless
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm">Set</button>
                    </form>
                </td>
                <td><a href="{{ route('rooms.edit', $room) }}">Edit</a></td>
            </tr>
        @empty
            <tr><td colspan="7">No rooms yet. Add one below.</td></tr>
        @endforelse
    </table>
    </div>

    @if ($unassigned->isNotEmpty())
        <p><strong>Members without a room:</strong> {{ $unassigned->pluck('user.name')->join(', ') }}</p>
    @endif

    @if ($rooms->isNotEmpty())
        <h3>Move a member to a room</h3>
        <form method="POST" action="{{ route('rooms.assign') }}">
            @csrf
            <label>Member</label>
            <select name="membership_id" required>
                @foreach ($members as $m)
                    <option value="{{ $m->id }}">{{ $m->user->name }} (now: {{ $m->room?->name ?? 'no room' }})</option>
                @endforeach
            </select>

            <label>Move to room</label>
            <select name="room_id" required>
                @foreach ($rooms as $room)
                    <option value="{{ $room->id }}">{{ $room->name }} ({{ $room->vacantSeats() }} free)</option>
                @endforeach
            </select>

            <button type="submit" class="btn">Move member</button>
        </form>
    @endif

    <div class="card">
        <h3>Add a room</h3>
        <form method="POST" action="{{ route('rooms.store') }}">
            @csrf
            <div class="form-grid">
                <div>
                    <label for="name">Room name</label>
                    <input type="text" id="name" name="name" value="{{ old('name') }}" placeholder="e.g. 101" required>
                    @error('name') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div>
                    <label for="capacity">Capacity (seats)</label>
                    <input type="number" id="capacity" name="capacity" value="{{ old('capacity', 2) }}" min="1" max="20" required>
                    @error('capacity') <div class="error">{{ $message }}</div> @enderror
                </div>
            </div>

            <button type="submit" class="btn">Add room</button>
        </form>
    </div>

    @php
        $eligibleNewManagers = $members->filter(fn ($m) => $m->status === 'active' && ! $m->isManager());
    @endphp
    @if ($eligibleNewManagers->isNotEmpty())
        <div class="card" style="border-color:var(--mm-warning-border);background:#fffdf5">
            <h3 style="color:var(--mm-warning);margin-bottom:4px">Transfer manager role</h3>
            <p class="meta" style="margin-bottom:12px">
                Assign another active member in <strong>{{ $mess->name }}</strong> as the new Manager.
                You will stay an active <strong>Resident</strong>, and the selected member will immediately gain full management permissions.
                If the selected member is a Room Leader, their room will have no leader until assigned again.
            </p>
            <form
                method="POST"
                action="{{ route('rooms.transfer-manager') }}"
                data-mm-confirm="Transfer mess management to the selected member? You will immediately become a resident and lose manager access."
            >
                @csrf
                <label for="transfer_membership_id">New manager</label>
                <select id="transfer_membership_id" name="membership_id" required>
                    <option value="">Choose an active member</option>
                    @foreach ($eligibleNewManagers as $m)
                        <option value="{{ $m->id }}">
                            {{ $m->user->name }} ({{ ucfirst(str_replace('_', ' ', $m->role)) }}{{ $m->room ? ', Room ' . $m->room->name : '' }})
                        </option>
                    @endforeach
                </select>
                @error('membership_id') <div class="error">{{ $message }}</div> @enderror

                <button type="submit" class="btn mm-btn-danger">Transfer management</button>
            </form>
        </div>
    @endif

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection