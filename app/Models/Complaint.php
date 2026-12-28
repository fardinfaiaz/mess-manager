<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Complaint extends Model
{
    // What a resident can submit (shown in the form and used for validation)
    public const TYPES = [
        'complaint'  => 'Complaint',
        'feedback'   => 'Feedback',
        'suggestion' => 'Suggestion',
    ];

    public const STATUSES = [
        'open'      => 'Open',
        'in_review' => 'In review',
        'resolved'  => 'Resolved',
        'dismissed' => 'Dismissed',
        'withdrawn' => 'Withdrawn',
    ];

    // Which statuses the manager may choose next. A closed complaint has no next status.
    public const NEXT_STATUSES = [
        'open'      => ['in_review', 'resolved', 'dismissed'],
        'in_review' => ['resolved', 'dismissed'],
    ];

    protected $fillable = [
        'mess_id', 'membership_id', 'type', 'subject', 'body',
        'status', 'response', 'responded_by', 'responded_at',
    ];

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    // The resident who submitted it
    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function responder()
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    // The manager reads every complaint of the mess, a resident only their own
    public function scopeVisibleTo(Builder $query, Membership $membership): Builder
    {
        return $query->where('mess_id', $membership->mess_id)
            ->when(! $membership->isManager(), fn ($q) => $q->where('membership_id', $membership->id));
    }

    public function nextStatuses(): array
    {
        return self::NEXT_STATUSES[$this->status] ?? [];
    }

    public function isClosed(): bool
    {
        return $this->nextStatuses() === [];
    }

    // Manager replies and moves the complaint forward. Returns false for a step that is not allowed.
    public function respond(User $manager, string $status, string $response): bool
    {
        if (! in_array($status, $this->nextStatuses(), true)) {
            return false;
        }

        return $this->update([
            'status'       => $status,
            'response'     => $response,
            'responded_by' => $manager->id,
            'responded_at' => now(),
        ]);
    }

    // A resident may take it back only before the manager has started on it
    public function withdraw(): bool
    {
        return $this->status === 'open' && $this->update(['status' => 'withdrawn']);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
