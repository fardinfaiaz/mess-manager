@extends('layouts.app')

@section('title', 'Maintenance request')

@section('content')
    <h2>{{ $ticket->categoryLabel() }}: {{ $ticket->locationLabel() }}</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <p>
        <span class="badge badge-{{ $ticket->status }}" style="margin-left:0">{{ $ticket->statusLabel() }}</span>
        @if ($ticket->priority === 'urgent') <span class="badge badge-urgent">Urgent</span> @endif
    </p>
    <p>{!! nl2br(e($ticket->description)) !!}</p>
    <p class="meta">Reported by {{ $ticket->membership->user->name }}</p>
    @if ($ticket->assignee) <p><strong>Assigned to:</strong> {{ $ticket->assignee }}</p> @endif
    @if ($ticket->cost) <p><strong>Cost:</strong> {{ number_format((float) $ticket->cost, 2) }} BDT (added to <a href="{{ route('expenses.index') }}">this mess's expenses</a>)</p> @endif

    <h3>Progress</h3>
    <div class="table-wrap">
    <table>
        <tr><th>When</th><th>Status</th><th>By</th><th>Note</th></tr>
        @foreach ($ticket->updates as $update)
            <tr>
                <td>{{ $update->created_at->format('d M Y, H:i') }}</td>
                <td>{{ $update->statusLabel() }}</td>
                <td>{{ $update->user->name }}</td>
                <td>{{ $update->note ?? '-' }}</td>
            </tr>
        @endforeach
    </table>
    </div>

    @if ($membership->isManager() && $ticket->nextStatuses())
        <div class="card">
            <h3 style="margin-top:0">Update this request</h3>
            <form method="POST" action="{{ route('maintenance.status', $ticket) }}">
                @csrf
                <label for="status">New status</label>
                <select id="status" name="status" required>
                    @foreach ($ticket->nextStatuses() as $value)
                        <option value="{{ $value }}" @selected(old('status') === $value)>{{ \App\Models\RepairTicket::STATUSES[$value] }}</option>
                    @endforeach
                </select>

                <label for="assignee">Assigned to</label>
                <input type="text" id="assignee" name="assignee" maxlength="100" value="{{ old('assignee', $ticket->assignee) }}" placeholder="e.g. Karim, electrician">

                @if (in_array('resolved', $ticket->nextStatuses(), true))
                    <label for="cost">Repair cost in BDT (optional)</label>
                    <input type="number" id="cost" name="cost" min="0" step="0.01" value="{{ old('cost') }}">
                @endif

                <label for="note">Note{{ in_array('rejected', $ticket->nextStatuses(), true) ? ' (required when rejecting)' : '' }}</label>
                <input type="text" id="note" name="note" maxlength="500" value="{{ old('note') }}">

                <button type="submit" class="btn">Save update</button>
            </form>
        </div>
    @endif

    <p><a href="{{ route('maintenance.index') }}">Back to maintenance requests</a></p>
@endsection
