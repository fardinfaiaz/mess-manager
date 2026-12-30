@extends('layouts.app')

@section('title', 'Register')

@section('content')
    <div style="max-width:460px;margin:0 auto">
        <div class="mm-auth-card">
            <div class="mm-auth-brand">
                <span class="mm-brand-mark" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></svg>
                </span>
                <div>
                    <h2 style="margin:0;font-size:20px">Create an account</h2>
                    <div class="meta" style="margin:0">Get started with Mess Manager</div>
                </div>
            </div>

            <div class="flash flash-info" style="font-size:12.5px;margin-bottom:14px">
                After signing up, you can <strong>browse available messes</strong> and send a request to join one. New messes are created by the Global System Administrator.
            </div>

            <form method="POST" action="{{ route('register') }}">
                @csrf
                <label for="name">Full name</label>
                <input type="text" id="name" name="name" value="{{ old('name') }}" autocomplete="name" placeholder="Your full name" required>
                @error('name') <div class="error">{{ $message }}</div> @enderror

                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="email" placeholder="you@example.com" required>
                @error('email') <div class="error">{{ $message }}</div> @enderror

                <label for="password">Password (at least 8 characters)</label>
                <input type="password" id="password" name="password" autocomplete="new-password" placeholder="At least 8 characters" required>
                @error('password') <div class="error">{{ $message }}</div> @enderror

                <label for="password_confirmation">Confirm password</label>
                <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" placeholder="Repeat your password" required>

                <button type="submit" class="btn btn-full mm-btn-accent">Register</button>
            </form>

            <p class="meta" style="text-align:center;margin:16px 0 0">
                Already have an account? <a href="{{ route('login') }}" style="font-weight:600">Log in</a>
            </p>
        </div>
    </div>
@endsection
