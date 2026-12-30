@extends('layouts.app')

@section('title', 'Warnings and strikes')

@section('content')
    <h2>Warnings and strikes: {{ $mess->name }}</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <div class="card">
        <h3 style="margin-top:0">Give a warning</h3>
        <form method="POST" action="{{ route('warnings.store') }}">
            @csrf
            <label for="membership_id">Resident</label>
            <select id="membership_id" name="membership_id" required>
                <option value="">Choose...</option>
                @foreach ($members as $member)
                    <option value="{{ $member->id }}" @selected((string) old('membership_id') === (string) $member->id)>{{ $member->user->name }}</option>
                @endforeach
            </select>

            <label for="reason">Reason</label>
            <textarea id="reason" name="reason" rows="3" maxlength="500" placeholder="e.g. Loud music after 11 PM" required>{{ old('reason') }}</textarea>

            <label for="date">Date</label>
            <input type="date" id="date" name="date" max="{{ today()->toDateString() }}"
                   value="{{ old('date', today()->toDateString()) }}" required
                   style="padding:8px;margin-top:4px;border:1px solid #bbb;border-radius:4px">

            <label style="font-weight:normal">
                <input type="checkbox" name="counted_in_strike" value="1" @checked(old('reason') === null || old('counted_in_strike'))> Count this as a strike
            </label>

            <button type="submit" class="btn">Record warning</button>
        </form>
    </div>

    <h3>Residents</h3>
    <div class="table-wrap">
    <table>
        <tr><th>Resident</th><th>Room</th><th>Warnings</th><th>Strikes</th><th></th></tr>
        @forelse ($members as $member)
            <tr>
                <td>{{ $member->user->name }}</td>
                <td>{{ $member->room?->name ?? '-' }}</td>
                <td>{{ $member->warnings_count }}</td>
                <td>
                    {{ $member->strikes_count }} / {{ \App\Models\Warning::STRIKE_LIMIT }}
                    @if ($member->strikes_count >= \App\Models\Warning::STRIKE_LIMIT)
                        <div class="error">Limit reached</div>
                    @endif
                </td>
                <td><a href="{{ route('warnings.show', $member) }}">History</a></td>
            </tr>
        @empty
            <tr><td colspan="5">No residents in this mess yet.</td></tr>
        @endforelse
    </table>
    </div>

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
