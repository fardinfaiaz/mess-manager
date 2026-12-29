<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ExpenseShare extends Model
{
    // All financial and posting fields are intentionally excluded from mass
    // assignment and must only be written server-side by ExpenseAllocation::confirm().
    protected $fillable = [];

    protected $attributes = [
        'posted' => false,
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'posted' => 'boolean',
    ];

    public function allocation()
    {
        return $this->belongsTo(ExpenseAllocation::class, 'expense_allocation_id');
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    public function billingPeriod()
    {
        return $this->belongsTo(BillingPeriod::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function scopeUnposted(Builder $query): Builder
    {
        return $query->where('posted', false);
    }

    public function scopeForMembership(Builder $query, int $membershipId): Builder
    {
        return $query->where('membership_id', $membershipId);
    }

    public function scopeForBillingPeriod(Builder $query, int $billingPeriodId): Builder
    {
        return $query->where('billing_period_id', $billingPeriodId);
    }
}
