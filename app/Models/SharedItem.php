<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class SharedItem extends Model
{
    // Allowed conditions (shown in the forms and used for validation)
    public const CONDITIONS = [
        'good'    => 'Good',
        'worn'    => 'Worn',
        'damaged' => 'Damaged',
    ];

    // Longest time a member may keep an item
    public const MAX_LOAN_DAYS = 14;

    protected $fillable = ['mess_id', 'name', 'condition', 'is_available'];

    protected $casts = [
        'is_available' => 'boolean',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function borrowRecords()
    {
        return $this->hasMany(BorrowRecord::class);
    }

    // The loan that is still open, or null when nobody has the item
    public function currentLoan()
    {
        return $this->hasOne(BorrowRecord::class)->whereNull('returned_at');
    }

    // Lend the item. Returns null when it is not available.
    // The row is locked, so two members cannot borrow the same item at the same moment.
    public function lendTo(Membership $membership, string $dueDate): ?BorrowRecord
    {
        return DB::transaction(function () use ($membership, $dueDate) {
            $item = self::whereKey($this->id)->lockForUpdate()->first();

            if (! $item->is_available) {
                return null;
            }

            $item->update(['is_available' => false]);

            return $item->borrowRecords()->create([
                'membership_id' => $membership->id,
                'borrowed_at'   => now(),
                'due_date'      => $dueDate,
            ]);
        });
    }

    // Manager updates the condition, e.g. after a repair. Returns false while the item is on loan.
    public function changeCondition(string $condition): bool
    {
        return DB::transaction(function () use ($condition) {
            $item = self::whereKey($this->id)->lockForUpdate()->first();

            if ($item->currentLoan()->exists()) {
                return false;
            }

            return $item->update([
                'condition'    => $condition,
                'is_available' => $condition !== 'damaged',   // damaged items cannot be borrowed
            ]);
        });
    }

    public function conditionLabel(): string
    {
        return self::CONDITIONS[$this->condition] ?? ucfirst($this->condition);
    }

    // Label shown to users: Available, Borrowed, Overdue or Damaged
    public function statusLabel(): string
    {
        if ($this->currentLoan) {
            return $this->currentLoan->isOverdue() ? 'Overdue' : 'Borrowed';
        }

        return $this->is_available ? 'Available' : 'Damaged';
    }
}
