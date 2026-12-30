@extends('layouts.app')

@section('title', 'Welcome')

@section('content')
    <div class="mm-auth-card" style="text-align:center;max-width:560px;margin:40px auto">
        <div style="display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:10px;background:var(--mm-accent);color:#fff;margin-bottom:14px">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></svg>
        </div>
        <h1 style="margin:0 0 8px">Welcome to Mess Manager</h1>
        <p class="meta" style="font-size:14.5px;margin:0 0 22px">
            Organize meals, shared expenses, deposits, household duties, rooms, and notices for your shared student mess in one place.
        </p>
        <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
            @auth
                <a href="{{ route('dashboard') }}" class="btn">Go to Dashboard</a>
            @else
                <a href="{{ route('login') }}" class="btn">Log in</a>
                <a href="{{ route('register') }}" class="btn mm-btn-accent">Get Started / Register</a>
            @endauth
        </div>
    </div>
@endsection
