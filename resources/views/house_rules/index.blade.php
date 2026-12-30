@extends('layouts.app')

@section('title', 'House rules')

@section('content')
    <style>
        .f12-meta { color: #555; font-size: 13px; margin: 4px 0; }
        .f12-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
        .f12-badge-active { background: #e5f4e4; color: #1b5e20; }
        .f12-badge-inactive { background: #eee; color: #555; }
        .f12-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .f12-actions form { margin: 0; }
        .f12-edit-details { margin-top: 10px; }
        .f12-edit-details summary { cursor: pointer; font-weight: bold; color: #1f3b57; }
    </style>

    <h2>House rules &mdash; {{ $mess->name }}</h2>
    <p class="f12-meta">
        Define house rules and default fine amounts (in BDT, use <code>0.00</code> when no fine applies).
        Only active rules can be selected when recording a violation.
    </p>

    @if ($errors->any())
        <div class="flash flash-error">
            <ul style="margin:0;padding-left:18px">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        $isCreateOld = old('form_type') !== 'edit';
    @endphp

    <div class="card">
        <h3 style="margin-top:0">Add a house rule</h3>
        <form method="POST" action="{{ route('house-rules.store') }}">
            @csrf
            <input type="hidden" name="form_type" value="create">

            <label for="new_title">Rule title</label>
            <input
                type="text"
                id="new_title"
                name="title"
                maxlength="120"
                placeholder="e.g. Quiet hours after 11 PM"
                value="{{ $isCreateOld && is_scalar(old('title')) ? old('title') : '' }}"
                required
            >

            <label for="new_description">Description (optional)</label>
            <textarea id="new_description" name="description" rows="2" maxlength="1000">{{ $isCreateOld && is_scalar(old('description')) ? old('description') : '' }}</textarea>

            <label for="new_default_fine">Default fine (BDT)</label>
            <input
                type="text"
                id="new_default_fine"
                name="default_fine"
                inputmode="decimal"
                placeholder="0.00"
                value="{{ $isCreateOld && is_scalar(old('default_fine')) ? old('default_fine') : '0.00' }}"
                required
            >

            <button type="submit" class="btn">Add house rule</button>
        </form>
    </div>

    <h3>Existing house rules</h3>

    @forelse ($rules as $rule)
        @php
            $isEditingThis = old('form_type') === 'edit' && (string) old('editing_rule_id') === (string) $rule->id;
            $editTitle = $isEditingThis && is_scalar(old('title')) ? old('title') : $rule->title;
            $editDesc = $isEditingThis && is_scalar(old('description')) ? old('description') : $rule->description;
            $editFine = $isEditingThis && is_scalar(old('default_fine')) ? old('default_fine') : $rule->default_fine;
        @endphp
        <div class="card">
            <p style="margin-top:0">
                <strong>{{ $rule->title }}</strong>
                @if ($rule->isActive())
                    <span class="f12-badge f12-badge-active">Active</span>
                @else
                    <span class="f12-badge f12-badge-inactive">Inactive</span>
                @endif
            </p>
            @if ($rule->description)
                <p class="f12-meta">{{ $rule->description }}</p>
            @endif
            <p class="f12-meta">
                Default fine: <strong>{{ number_format((float) $rule->default_fine, 2) }} BDT</strong>
                &middot; Recorded violations: <strong>{{ $rule->violations_count }}</strong>
            </p>

            <div class="f12-actions">
                <form method="POST" action="{{ route('house-rules.toggle', $rule) }}">
                    @csrf
                    @if ($rule->isActive())
                        <button type="submit" class="btn btn-sm" style="background:#555">Deactivate</button>
                    @else
                        <button type="submit" class="btn btn-sm">Activate</button>
                    @endif
                </form>
            </div>

            <details class="f12-edit-details"{{ $isEditingThis ? ' open' : '' }}>
                <summary>Edit rule</summary>
                <form method="POST" action="{{ route('house-rules.update', $rule) }}" style="margin-top:8px">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="form_type" value="edit">
                    <input type="hidden" name="editing_rule_id" value="{{ $rule->id }}">

                    <label for="edit_title_{{ $rule->id }}">Rule title</label>
                    <input type="text" id="edit_title_{{ $rule->id }}" name="title" maxlength="120" value="{{ $editTitle }}" required>

                    <label for="edit_desc_{{ $rule->id }}">Description (optional)</label>
                    <textarea id="edit_desc_{{ $rule->id }}" name="description" rows="2" maxlength="1000">{{ $editDesc }}</textarea>

                    <label for="edit_fine_{{ $rule->id }}">Default fine (BDT)</label>
                    <input type="text" id="edit_fine_{{ $rule->id }}" name="default_fine" inputmode="decimal" value="{{ $editFine }}" required>

                    <button type="submit" class="btn btn-sm">Save changes</button>
                </form>
            </details>
        </div>
    @empty
        <p class="f12-meta">No house rules have been added yet.</p>
    @endforelse

    <p>
        <a href="{{ route('violations.index') }}">Violations &amp; fines</a>
        &middot;
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
    </p>
@endsection
