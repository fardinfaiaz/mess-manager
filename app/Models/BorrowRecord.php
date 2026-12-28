<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class BorrowRecord extends Model
{
    protected $fillable = [
        'shared_item_id', 'membership_id', 'borrowed_at',
        'due_date', 'returned_at', 'return_condition',
    ];

    protected $casts = [
        'borrowed_at' => 'datetime',
        'due_date'    => 'date',
        'returned_at' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(SharedItem::class, 'shared_item_id');
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    // Late only from the day after the due date
    public function isOverdue(): bool
    {
        return $this->returned_at === null && $this->due_date->lt(today());
    }

    // Close the loan and free the item. Returns false if it was already returned.
    public function markReturned(string $condition): bool
    {
        return DB::transaction(function () use ($condition) {
            $record = self::whereKey($this->id)->lockForUpdate()->first();

            if ($record->returned_at !== null) {
                return false;
            }

            $record->update([
                'returned_at'      => now(),
                'return_condition' => $condition,
            ]);

            // A damaged item stays unavailable until the manager updates its condition
            return $record->item->update([
                'condition'    => $condition,
                'is_available' => $condition !== 'damaged',
            ]);
        });
    }
}
