@extends('layouts.app')

@section('title', 'Log in')

@section('content')
    <div class="mm-welcome-split">
        <div class="mm-welcome-panel">
            <span class="mm-role-pill" style="font-size:12px;padding:4px 10px">Shared Mess Management</span>
            <h1 class="mm-welcome-title">Welcome to Mess Manager</h1>
            <p class="mm-welcome-lead">
                A simple workspace to manage daily meals, shared expenses, deposits, household duties, rooms, and notices for student messes.
            </p>
            <ul class="mm-welcome-list">
                <li><span class="mm-welcome-dot"></span>Track daily meals, dynamic meal rates, and monthly statements</li>
                <li><span class="mm-welcome-dot"></span>Approve expenses, split bills fairly, and manage resident deposits</li>
                <li><span class="mm-welcome-dot"></span>Coordinate rooms, rotating tasks, repairs, notices, and move-outs</li>
            </ul>
            <a href="{{ route('register') }}" class="btn mm-btn-accent" style="margin-top:0">Get Started &mdash; Register</a>
        </div>

        <div class="mm-auth-card">
            <div class="mm-auth-brand">
                <span class="mm-brand-mark" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></svg>
                </span>
                <div>
                    <h2 style="margin:0;font-size:20px">Log in</h2>
                    <div class="meta" style="margin:0">Sign in with your account to continue</div>
                </div>
            </div>

            <form method="POST" action="{{ route('login') }}">
                @csrf
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="username" placeholder="you@example.com" required autofocus>
                @error('email') <div class="error">{{ $message }}</div> @enderror

                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" placeholder="Enter your password" required>

                <label style="display:flex;align-items:center;gap:8px;font-weight:500;margin-top:12px">
                    <input type="checkbox" name="remember" style="width:auto"> Remember me
                </label>

                <button type="submit" class="btn btn-full">Log in</button>
            </form>

            <p class="meta" style="text-align:center;margin:16px 0 0">
                New here? <a href="{{ route('register') }}" style="font-weight:600">Create an account</a>
            </p>
        </div>
    </div>
@endsection
