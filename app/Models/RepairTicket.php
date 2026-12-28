<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class RepairTicket extends Model
{
    public const CATEGORIES = [
        'electrical' => 'Electrical',
        'plumbing'   => 'Plumbing',
        'furniture'  => 'Furniture',
        'other'      => 'Other',
    ];

    public const PRIORITIES = [
        'normal' => 'Normal',
        'urgent' => 'Urgent',
    ];

    public const STATUSES = [
        'submitted'   => 'Submitted',
        'in_progress' => 'In progress',
        'resolved'    => 'Resolved',
        'rejected'    => 'Rejected',
    ];

    // Which statuses may follow. Resolved and rejected tickets are closed.
    public const NEXT_STATUSES = [
        'submitted'   => ['in_progress', 'rejected'],
        'in_progress' => ['resolved'],
    ];

    protected $fillable = [
        'mess_id', 'membership_id', 'room_id', 'category', 'priority',
        'description', 'status', 'assignee', 'cost', 'expense_id',
    ];

    protected $attributes = ['status' => 'submitted'];

    protected $casts = [
        'cost' => 'decimal:2',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    // The member who reported the problem
    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function room()
    {
        return $this->belongsTo(Room::class);
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    public function updates()
    {
        return $this->hasMany(RepairTicketUpdate::class);
    }

    // Manager: the whole mess. Resident: own tickets, their room's tickets and shared areas.
    public function scopeVisibleTo(Builder $query, Membership $membership): Builder
    {
        $query->where('mess_id', $membership->mess_id);

        if ($membership->isManager()) {
            return $query;
        }

        return $query->where(function ($q) use ($membership) {
            $q->where('membership_id', $membership->id)->orWhereNull('room_id');
            if ($membership->room_id) {
                $q->orWhere('room_id', $membership->room_id);
            }
        });
    }

    public function nextStatuses(): array
    {
        return self::NEXT_STATUSES[$this->status] ?? [];
    }

    // Save a new ticket together with the first line of its history
    public static function report(Membership $membership, array $data): self
    {
        return DB::transaction(function () use ($membership, $data) {
            $ticket = self::create($data + [
                'mess_id'       => $membership->mess_id,
                'membership_id' => $membership->id,
            ]);
            $ticket->updates()->create(['user_id' => $membership->user_id, 'status' => 'submitted']);

            return $ticket;
        });
    }

    // Manager moves the ticket one step forward. Returns false for a step that is not allowed.
    // The row is locked, so a double click cannot record the cost twice.
    public function updateStatus(Membership $manager, array $data): bool
    {
        return DB::transaction(function () use ($manager, $data) {
            $ticket = self::whereKey($this->id)->lockForUpdate()->first();

            if (! in_array($data['status'], $ticket->nextStatuses(), true)) {
                return false;
            }

            $ticket->status = $data['status'];
            $ticket->assignee = $data['assignee'] ?? $ticket->assignee;

            if ($data['status'] === 'resolved' && ($data['cost'] ?? 0) > 0) {
                $ticket->recordCost($manager, $data['cost']);
            }

            $ticket->save();
            $ticket->updates()->create([
                'user_id' => $manager->user_id,
                'status'  => $data['status'],
                'note'    => $data['note'] ?? null,
            ]);

            return true;
        });
    }

    // The repair cost becomes an approved REPAIR expense of this month (links F19 to F2)
    private function recordCost(Membership $manager, $cost): void
    {
        $expense = BillingPeriod::currentFor($this->mess_id)->expenses()->create([
            'membership_id' => $manager->id,
            'category'      => 'REPAIR',
            'amount'        => $cost,
            'date'          => now()->toDateString(),
            'note'          => "Repair ticket #{$this->id} ({$this->categoryLabel()}, {$this->locationLabel()})",
            'status'        => 'approved',
        ]);

        $this->cost = $cost;
        $this->expense_id = $expense->id;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function locationLabel(): string
    {
        return $this->room ? 'Room ' . $this->room->name : 'Shared area';
    }
}
