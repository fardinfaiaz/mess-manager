@extends('layouts.app')

@section('title', 'Shared items')

@section('content')
    <h2>Shared items: {{ $mess->name }}</h2>

    @if ($errors->any()) <div class="flash flash-error">{{ $errors->first() }}</div> @endif

    @if ($membership->isManager())
        <div class="card">
            <h3 style="margin-top:0">Add an item</h3>
            <form method="POST" action="{{ route('items.store') }}">
                @csrf
                <label for="name">Item name</label>
                <input type="text" id="name" name="name" maxlength="100" value="{{ old('name') }}" placeholder="e.g. Hammer, iron, ladder" required>

                <label for="condition">Condition</label>
                <select id="condition" name="condition" required>
                    @foreach (\App\Models\SharedItem::CONDITIONS as $value => $label)
                        <option value="{{ $value }}" @selected(old('condition', 'good') === $value)>{{ $label }}</option>
                    @endforeach
                </select>

                <button type="submit" class="btn">Add item</button>
            </form>
        </div>
    @endif

    <h3>All items</h3>
    @forelse ($items as $item)
        @php $loan = $item->currentLoan; @endphp
        <div class="card">
            <strong>{{ $item->name }}</strong>
            &middot; {{ $item->statusLabel() }}
            <div style="font-size:13px;color:#555;margin-top:2px">Condition: {{ $item->conditionLabel() }}</div>

            @if ($loan)
                <p style="margin:8px 0">
                    Borrowed by {{ $loan->membership->user->name }}
                    on {{ $loan->borrowed_at->format('d M Y') }},
                    <span @if ($loan->isOverdue()) class="error" @endif>due {{ $loan->due_date->format('d M Y') }}</span>
                </p>

                @if ($membership->isManager() || $loan->membership_id == $membership->id)
                    <form method="POST" action="{{ route('items.return', $loan) }}">
                        @csrf
                        <label for="return_{{ $loan->id }}">Condition on return</label>
                        <select id="return_{{ $loan->id }}" name="return_condition" required>
                            @foreach (\App\Models\SharedItem::CONDITIONS as $value => $label)
                                <option value="{{ $value }}" @selected($item->condition === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm">Mark as returned</button>
                    </form>
                @endif
            @else
                @if ($item->is_available)
                    <form method="POST" action="{{ route('items.borrow', $item) }}">
                        @csrf
                        <label for="due_{{ $item->id }}">Return date</label>
                        <input type="date" id="due_{{ $item->id }}" name="due_date" required
                               min="{{ today()->toDateString() }}"
                               max="{{ today()->addDays(\App\Models\SharedItem::MAX_LOAN_DAYS)->toDateString() }}"
                               style="padding:8px;margin-top:4px;border:1px solid #bbb;border-radius:4px">
                        <button type="submit" class="btn btn-sm">Borrow</button>
                    </form>
                @endif

                @if ($membership->isManager())
                    <form method="POST" action="{{ route('items.condition', $item) }}">
                        @csrf
                        <label for="condition_{{ $item->id }}">Update condition</label>
                        <select id="condition_{{ $item->id }}" name="condition" required>
                            @foreach (\App\Models\SharedItem::CONDITIONS as $value => $label)
                                <option value="{{ $value }}" @selected($item->condition === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm">Save condition</button>
                    </form>
                @endif
            @endif
        </div>
    @empty
        <p>No shared items yet.</p>
    @endforelse

    <h3>{{ $membership->isManager() ? 'Recent returns' : 'My past loans' }}</h3>
    <table>
        <tr><th>Item</th><th>Borrower</th><th>Borrowed</th><th>Returned</th><th>Condition</th></tr>
        @forelse ($history as $record)
            <tr>
                <td>{{ $record->item->name }}</td>
                <td>{{ $record->membership->user->name }}</td>
                <td>{{ $record->borrowed_at->format('d M Y') }}</td>
                <td>{{ $record->returned_at->format('d M Y') }}</td>
                <td>{{ \App\Models\SharedItem::CONDITIONS[$record->return_condition] ?? '-' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">Nothing has been returned yet.</td></tr>
        @endforelse
    </table>

    <p><a href="{{ route('dashboard') }}">Back to dashboard</a></p>
@endsection
