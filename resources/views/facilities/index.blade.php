@extends('layouts.app')

@section('title', 'Facility booking')

@section('content')
    <h2>Facility booking</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    <h3>Facilities</h3>
    @forelse ($facilities as $facility)
        <div class="card">
            <strong>{{ $facility->name }}</strong>
            <span class="badge {{ $facility->is_open ? 'badge-resolved' : 'badge-rejected' }}">{{ $facility->is_open ? 'Open' : 'Closed' }}</span>
            <div class="meta">
                {{ $facility->hoursLabel() }} &middot; {{ $facility->slot_minutes }} minutes per slot
                &middot; at most {{ $facility->max_per_day }} per day each
            </div>
            <a class="btn btn-sm" style="display:inline-block" href="{{ route('facilities.show', $facility) }}">See time slots</a>
            @if ($membership->isManager())
                <form method="POST" action="{{ route('facilities.toggle', $facility) }}" style="display:inline">
                    @csrf
                    <button type="submit" class="btn btn-sm">{{ $facility->is_open ? 'Close booking' : 'Open booking' }}</button>
                </form>
            @endif
        </div>
    @empty
        <p>No facilities have been added yet.</p>
    @endforelse

    <h3>My coming bookings</h3>
    <table>
        <tr><th>Facility</th><th>Time</th><th></th></tr>
        @forelse ($myBookings as $booking)
            <tr>
                <td>{{ $booking->facility->name }}</td>
                <td>{{ $booking->starts_at->format('D, d M, H:i') }} to {{ $booking->ends_at->format('H:i') }}</td>
                <td>
                    @if ($booking->canBeCancelled())
                        <form method="POST" action="{{ route('bookings.cancel', $booking) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm" style="margin-top:0">Cancel</button>
                        </form>
                    @else
                        In use now
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="3">You have no coming bookings.</td></tr>
        @endforelse
    </table>

    @if ($membership->isManager())
        <div class="card">
            <h3 style="margin-top:0">Add a facility</h3>
            <form method="POST" action="{{ route('facilities.store') }}">
                @csrf
                <label for="name">Name</label>
                <input type="text" id="name" name="name" maxlength="100" value="{{ old('name') }}" placeholder="e.g. Laundry, Reading room" required>

                <label for="open_time">Opens at</label>
                <input type="time" id="open_time" name="open_time" value="{{ old('open_time', '08:00') }}" required style="padding:8px;margin-top:4px;border:1px solid #bbb;border-radius:4px">

                <label for="close_time">Closes at</label>
                <input type="time" id="close_time" name="close_time" value="{{ old('close_time', '22:00') }}" required style="padding:8px;margin-top:4px;border:1px solid #bbb;border-radius:4px">

                <label for="slot_minutes">Slot length</label>
                <select id="slot_minutes" name="slot_minutes" required>
                    @foreach (\App\Models\Facility::SLOT_LENGTHS as $minutes => $label)
                        <option value="{{ $minutes }}" @selected((int) old('slot_minutes', 60) === $minutes)>{{ $label }}</option>
                    @endforeach
                </select>

                <label for="max_per_day">Slots one person can book per day</label>
                <input type="number" id="max_per_day" name="max_per_day" min="1" max="10" value="{{ old('max_per_day', 2) }}" required>

                <button type="submit" class="btn">Add facility</button>
            </form>
        </div>
    @endif

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
