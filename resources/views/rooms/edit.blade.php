@extends('layouts.app')

@section('title', 'Edit room')

@section('content')
    <div style="max-width:520px;margin:0 auto">
        <div class="card" style="padding:24px">
            <h2 style="margin-bottom:4px">Edit room {{ $room->name }}</h2>
            <p class="meta" style="margin-bottom:14px">Currently occupied: <strong>{{ $room->occupancy() }}</strong> of <strong>{{ $room->capacity }}</strong> seat(s).</p>

            <form method="POST" action="{{ route('rooms.update', $room) }}">
                @csrf
                @method('PUT')
                <label for="name">Room name</label>
                <input type="text" id="name" name="name" value="{{ old('name', $room->name) }}" required>
                @error('name') <div class="error">{{ $message }}</div> @enderror

                <label for="capacity">Capacity (seats)</label>
                <input type="number" id="capacity" name="capacity" value="{{ old('capacity', $room->capacity) }}" min="{{ max(1, $room->occupancy()) }}" max="20" required>
                @error('capacity') <div class="error">{{ $message }}</div> @enderror

                <div class="mm-actions" style="margin-top:16px">
                    <button type="submit" class="btn" style="margin-top:0">Save</button>
                    <a href="{{ route('rooms.index') }}" class="btn mm-btn-secondary" style="margin-top:0">Back to rooms</a>
                </div>
            </form>
        </div>
    </div>
@endsection
