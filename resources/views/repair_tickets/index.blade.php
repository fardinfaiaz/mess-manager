@extends('layouts.app')

@section('title', 'Maintenance requests')

@section('content')
    <h2>Maintenance requests</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <div class="card">
        <h3 style="margin-top:0">Report a problem</h3>
        <form method="POST" action="{{ route('maintenance.store') }}">
            @csrf
            <label for="location">Where</label>
            <select id="location" name="location" required>
                @if ($membership->room)
                    <option value="room" @selected(old('location') === 'room')>My room ({{ $membership->room->name }})</option>
                @endif
                <option value="shared" @selected(old('location') === 'shared')>Shared area</option>
            </select>

            <label for="category">Type of problem</label>
            <select id="category" name="category" required>
                @foreach (\App\Models\RepairTicket::CATEGORIES as $value => $label)
                    <option value="{{ $value }}" @selected(old('category') === $value)>{{ $label }}</option>
                @endforeach
            </select>

            <label for="priority">Priority</label>
            <select id="priority" name="priority" required>
                @foreach (\App\Models\RepairTicket::PRIORITIES as $value => $label)
                    <option value="{{ $value }}" @selected(old('priority') === $value)>{{ $label }}</option>
                @endforeach
            </select>

            <label for="description">What is wrong</label>
            <textarea id="description" name="description" rows="3" maxlength="1000" placeholder="e.g. The ceiling fan makes noise and stops" required>{{ old('description') }}</textarea>

            <button type="submit" class="btn">Submit request</button>
        </form>
    </div>

    <h3>{{ $membership->isManager() ? 'All requests' : 'My room and shared areas' }}</h3>

    <form method="GET" action="{{ route('maintenance.index') }}">
        <label for="status">Show</label>
        <select id="status" name="status" onchange="this.form.submit()">
            <option value="">All statuses</option>
            @foreach (\App\Models\RepairTicket::STATUSES as $value => $label)
                <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </form>

    @forelse ($tickets as $ticket)
        <div class="card">
            <strong>{{ $ticket->categoryLabel() }}: {{ $ticket->locationLabel() }}</strong>
            <span class="badge badge-{{ $ticket->status }}">{{ $ticket->statusLabel() }}</span>
            @if ($ticket->priority === 'urgent') <span class="badge badge-urgent">Urgent</span> @endif
            <div class="meta">Reported by {{ $ticket->membership->user->name }} &middot; {{ $ticket->created_at->format('d M Y, H:i') }}</div>
            <p>{{ \Illuminate\Support\Str::limit($ticket->description, 140) }}</p>
            <a href="{{ route('maintenance.show', $ticket) }}">{{ $membership->isManager() && $ticket->nextStatuses() ? 'Open and update' : 'View progress' }}</a>
        </div>
    @empty
        <p>Nothing to show.</p>
    @endforelse

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
