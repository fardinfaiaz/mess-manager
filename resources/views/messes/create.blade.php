@extends('layouts.app')

@section('title', 'Create a mess')

@section('content')
    <div style="max-width:540px;margin:0 auto">
        <div class="card" style="padding:24px">
            <h2 style="margin-bottom:4px">Create a mess</h2>
            <p class="meta" style="margin-bottom:16px">You will become the manager of this mess and can add rooms, approve join requests, and coordinate expenses.</p>
            <form method="POST" action="{{ route('messes.store') }}">
                @csrf
                <label for="name">Mess name</label>
                <input type="text" id="name" name="name" value="{{ old('name') }}" placeholder="e.g. Green Valley Mess" required>
                @error('name') <div class="error">{{ $message }}</div> @enderror

                <label for="address">Address</label>
                <input type="text" id="address" name="address" value="{{ old('address') }}" placeholder="House, road, and block" required>
                @error('address') <div class="error">{{ $message }}</div> @enderror

                <label for="area">Area</label>
                <input type="text" id="area" name="area" value="{{ old('area') }}" placeholder="e.g. Mohakhali" required>
                @error('area') <div class="error">{{ $message }}</div> @enderror

                <button type="submit" class="btn btn-full">Create mess</button>
            </form>
        </div>
    </div>
@endsection
