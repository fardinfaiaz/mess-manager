@extends('layouts.app')

@section('title', 'Move-out and settlement')

@section('content')
    <h2>Move-out and settlement</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    @if (! $membership->isManager() && ! $hasOpen)
        <div class="card">
            <h3 style="margin-top:0">Request a move-out</h3>
            <form method="POST" action="{{ route('move-outs.store') }}">
                @csrf
                <label for="planned_date">Move-out date</label>
                <input type="date" id="planned_date" name="planned_date" value="{{ old('planned_date') }}"
                       min="{{ today()->toDateString() }}" max="{{ today()->addDays(90)->toDateString() }}"
                       style="width:100%;padding:9px;margin-top:4px;box-sizing:border-box;border:1px solid #bbb;border-radius:4px" required>

                <label for="reason">Reason (optional)</label>
                <textarea id="reason" name="reason" rows="2" maxlength="500">{{ old('reason') }}</textarea>

                <button type="submit" class="btn">Send request</button>
            </form>
        </div>
    @endif

    <h3>{{ $membership->isManager() ? 'All move-out requests' : 'My requests' }}</h3>
    @forelse ($moveOuts as $moveOut)
        <div class="card">
            <strong>{{ $moveOut->membership->user->name }}</strong>
            <span class="badge badge-{{ $moveOut->status }}">{{ $moveOut->statusLabel() }}</span>
            <div class="meta">
                {{ $moveOut->membership->room ? 'Room ' . $moveOut->membership->room->name : 'No room' }}
                &middot; leaving {{ $moveOut->planned_date->format('d M Y') }}
            </div>
            <p style="margin-bottom:0"><a href="{{ route('move-outs.show', $moveOut) }}">{{ $membership->isManager() && $moveOut->isOpen() ? 'Open and settle' : 'View details' }}</a></p>
        </div>
    @empty
        <p>Nothing to show.</p>
    @endforelse

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
