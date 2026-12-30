@extends('layouts.app')

@section('title', $facility->name)

@section('content')
    <h2>{{ $facility->name }}</h2>
    <p class="meta">{{ $facility->hoursLabel() }} &middot; at most {{ $facility->max_per_day }} slot(s) per person per day</p>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif
    @unless ($facility->is_open) <div class="flash flash-error">This facility is closed for new bookings.</div> @endunless

    <form method="GET" action="{{ route('facilities.show', $facility) }}">
        <label for="date">Date</label>
        <input type="date" id="date" name="date" value="{{ $date->toDateString() }}"
               min="{{ today()->toDateString() }}" max="{{ $lastDay->toDateString() }}"
               onchange="this.form.submit()" style="padding:8px;margin-top:4px;border:1px solid #bbb;border-radius:4px">
    </form>

    <h3>{{ $date->format('l, d M Y') }}</h3>
    <div class="table-wrap">
    <table>
        <tr><th>Time</th><th>Status</th><th></th></tr>
        @foreach ($schedule as $slot)
            @php $booking = $slot['booking']; @endphp
            <tr>
                <td>{{ $slot['start']->format('H:i') }} to {{ $slot['end']->format('H:i') }}</td>
                <td>
                    @if ($booking)
                        <span class="badge badge-rejected" style="margin-left:0">Booked</span> {{ $booking->membership->user->name }}
                    @elseif (! $slot['start']->isFuture())
                        <span class="badge badge-cancelled" style="margin-left:0">Passed</span>
                    @else
                        <span class="badge badge-resolved" style="margin-left:0">Free</span>
                    @endif
                </td>
                <td>
                    @if ($booking && $booking->canBeCancelled() && ($membership->isManager() || $booking->membership_id == $membership->id))
                        <form method="POST" action="{{ route('bookings.cancel', $booking) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm" style="margin-top:0">Cancel</button>
                        </form>
                    @elseif (! $booking && $facility->is_open && $slot['start']->isFuture())
                        <form method="POST" action="{{ route('facilities.book', $facility) }}">
                            @csrf
                            <input type="hidden" name="starts_at" value="{{ $slot['start']->format('Y-m-d H:i') }}">
                            <button type="submit" class="btn btn-sm" style="margin-top:0">Book</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
    </div>

    <p><a href="{{ route('facilities.index') }}">All facilities</a> &middot; <a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
