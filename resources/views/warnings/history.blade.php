@extends('layouts.app')

@section('title', 'Warning history')

@php $isManager = auth()->user()->activeMembership->isManager(); @endphp

@section('content')
    <h2>{{ $isManager ? 'Warning history: ' . $member->user->name : 'My warnings and strikes' }}</h2>

    <div class="card">
        <strong>Strikes: {{ $strikeCount }} of {{ \App\Models\Warning::STRIKE_LIMIT }}</strong>
        @if ($strikeCount >= \App\Models\Warning::STRIKE_LIMIT)
            <div class="error">The strike limit has been reached.</div>
        @endif
    </div>

    <table>
        <tr><th>Date</th><th>Reason</th><th>Given by</th><th>Strike</th></tr>
        @forelse ($warnings as $warning)
            <tr>
                <td>{{ $warning->date->format('d M Y') }}</td>
                <td>{{ $warning->reason }}</td>
                <td>{{ $warning->issuer->name }}</td>
                <td>
                    {{ $warning->counted_in_strike ? 'Yes' : 'No' }}
                    @if ($isManager)
                        <form method="POST" action="{{ route('warnings.strike', $warning) }}">
                            @csrf
                            <button type="submit" class="btn btn-sm">{{ $warning->counted_in_strike ? 'Remove strike' : 'Count as strike' }}</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="4">No warnings recorded.</td></tr>
        @endforelse
    </table>

    <p>
        @if ($isManager) <a href="{{ route('warnings.index') }}">Back to all residents</a> &middot; @endif
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
    </p>
@endsection
