@extends('layouts.app')

@section('title', 'Complaints and feedback')

@section('content')
    <h2>Complaints and feedback</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    @unless ($membership->isManager())
        <div class="card">
            <h3 style="margin-top:0">Tell the manager</h3>
            <form method="POST" action="{{ route('complaints.store') }}">
                @csrf
                <label for="type">Type</label>
                <select id="type" name="type" required>
                    @foreach (\App\Models\Complaint::TYPES as $value => $label)
                        <option value="{{ $value }}" @selected(old('type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>

                <label for="subject">Subject</label>
                <input type="text" id="subject" name="subject" maxlength="150" value="{{ old('subject') }}" placeholder="e.g. Noise after midnight" required>

                <label for="body">Details</label>
                <textarea id="body" name="body" rows="4" maxlength="2000" required>{{ old('body') }}</textarea>

                <button type="submit" class="btn">Submit</button>
            </form>
        </div>
    @endunless

    <h3>{{ $membership->isManager() ? 'All submissions' : 'My submissions' }}</h3>

    <form method="GET" action="{{ route('complaints.index') }}">
        <label for="status">Show</label>
        <select id="status" name="status" onchange="this.form.submit()">
            <option value="">All statuses</option>
            @foreach (\App\Models\Complaint::STATUSES as $value => $label)
                <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </form>

    @forelse ($complaints as $complaint)
        <div class="card">
            <strong>{{ $complaint->subject }}</strong>
            <span class="badge badge-{{ $complaint->status }}">{{ $complaint->statusLabel() }}</span>
            <div class="meta">
                {{ $complaint->typeLabel() }}
                @if ($membership->isManager())
                    from {{ $complaint->membership->user->name }}
                    ({{ $complaint->membership->room ? 'room ' . $complaint->membership->room->name : 'no room' }})
                @endif
                &middot; {{ $complaint->created_at->format('d M Y, H:i') }}
            </div>
            <p>{!! nl2br(e($complaint->body)) !!}</p>

            @if ($complaint->response)
                <div class="reply">
                    <strong>{{ $complaint->responder->name }} replied</strong>
                    <span class="meta">{{ $complaint->responded_at->format('d M Y, H:i') }}</span>
                    <p style="margin:6px 0 0">{!! nl2br(e($complaint->response)) !!}</p>
                </div>
            @endif

            @if ($membership->isManager() && ! $complaint->isClosed())
                <form method="POST" action="{{ route('complaints.respond', $complaint) }}">
                    @csrf
                    <label for="response_{{ $complaint->id }}">Response</label>
                    <textarea id="response_{{ $complaint->id }}" name="response" rows="2" maxlength="2000" required></textarea>

                    <label for="status_{{ $complaint->id }}">New status</label>
                    <select id="status_{{ $complaint->id }}" name="status" required>
                        @foreach ($complaint->nextStatuses() as $value)
                            <option value="{{ $value }}">{{ \App\Models\Complaint::STATUSES[$value] }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-sm">Save response</button>
                </form>
            @endif

            @if (! $membership->isManager() && $complaint->status === 'open')
                <form method="POST" action="{{ route('complaints.withdraw', $complaint) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm" style="background:#b00020">Withdraw</button>
                </form>
            @endif
        </div>
    @empty
        <p>Nothing to show.</p>
    @endforelse

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
