<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MoveOutRequest extends Model
{
    public const STATUSES = [
        'requested' => 'Requested',
        'settled'   => 'Settlement ready',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    public const OPEN_STATUSES = ['requested', 'settled'];

    protected $fillable = [
        'mess_id', 'membership_id', 'planned_date', 'reason', 'status',
        'deposit', 'reimbursement', 'dues', 'final_amount',
        'settlement_note', 'settled_by', 'settled_at', 'payment_settled_at', 'completed_at',
    ];

    protected $attributes = ['status' => 'requested'];

    protected $casts = [
        'planned_date'  => 'date',
        'deposit'       => 'decimal:2',
        'reimbursement' => 'decimal:2',
        'dues'          => 'decimal:2',
        'final_amount'  => 'decimal:2',
        'settled_at'    => 'datetime',
        'payment_settled_at' => 'datetime',
        'completed_at'  => 'datetime',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function settler()
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    // The last finished move-out of a user, so they can still read it after leaving
    public static function latestCompletedFor(User $user): ?self
    {
        return self::where('status', 'completed')
            ->whereIn('membership_id', $user->memberships()->select('id'))
            ->latest('completed_at')
            ->first();
    }

    // What must be finished before the resident can leave (uses F15, F9 and F2)
    public function generateChecklist(): array
    {
        $items = BorrowRecord::where('membership_id', $this->membership_id)->whereNull('returned_at')->count();
        $tasks = TaskAssignment::where('membership_id', $this->membership_id)
            ->whereIn('status', [TaskAssignment::STATUS_PENDING, TaskAssignment::STATUS_IN_PROGRESS])->count();
        $expenses = Expense::where('membership_id', $this->membership_id)->where('status', 'pending')->count();

        return [
            ['label' => 'Borrowed items returned', 'left' => $items],
            ['label' => 'Household tasks finished', 'left' => $tasks],
            ['label' => 'Submitted expenses reviewed', 'left' => $expenses],
        ];
    }

    public function isClear(): bool
    {
        return collect($this->generateChecklist())->sum('left') === 0;
    }

    // Approved expenses the resident paid from their own pocket that have not yet been reimbursed via F2/F4
    public function outOfPocketTotal(): float
    {
        $query = Expense::where('membership_id', $this->membership_id)
            ->where('status', 'approved')
            ->where('paid_out_of_pocket', true);

        if (Schema::hasTable('ledger_entries')) {
            $reimbursedIds = LedgerEntry::where('reference_type', 'expense_reimbursement')
                ->where('type', LedgerEntry::TYPE_REIMBURSEMENT)
                ->where('membership_id', $this->membership_id)
                ->pluck('reference_id')
                ->filter()
                ->map('intval')
                ->all();

            if ($reimbursedIds !== []) {
                $query->whereNotIn('id', $reimbursedIds);
            }
        }

        return (float) $query->sum('amount');
    }

    // Save the summary: deposit + reimbursement - dues. It may be corrected until completion.
    public function settle(User $manager, array $data): bool
    {
        return $this->changeWhileOpen(fn (self $request) => $request->update([
            'status'          => 'settled',
            'deposit'         => $data['deposit'],
            'reimbursement'   => $data['reimbursement'],
            'dues'            => $data['dues'],
            'final_amount'    => round($data['deposit'] + $data['reimbursement'] - $data['dues'], 2),
            'settlement_note' => $data['settlement_note'] ?? null,
            'settled_by'      => $manager->id,
            'settled_at'      => now(),
        ]));
    }

    public function cancel(): bool
    {
        return $this->changeWhileOpen(fn (self $request) => $request->update(['status' => 'cancelled']));
    }

    // Why the membership cannot be closed yet, or null when it can
    public function completionProblem(): ?string
    {
        return match (true) {
            $this->status !== 'settled'         => 'Save the settlement summary first.',
            $this->planned_date->isFuture()     => 'The move-out date has not come yet.',
            ! $this->isClear()                  => 'The clearance checklist is not finished.',
            default                             => null,
        };
    }

    // A refund or a debt must be paid before the membership is closed
    public function needsPayment(): bool
    {
        return (float) $this->final_amount !== 0.0;
    }

    // Close the membership. This frees the seat, because rooms only count active members (F8).
    public function complete(bool $paymentSettled): bool
    {
        return $this->changeWhileOpen(function (self $request) use ($paymentSettled) {
            if ($request->completionProblem() !== null || ($request->needsPayment() && ! $paymentSettled)) {
                return false;
            }

            $request->membership->update(['status' => 'left', 'left_at' => now()->toDateString()]);

            return $request->update([
                'status'             => 'completed',
                'payment_settled_at' => $request->needsPayment() ? now() : null,
                'completed_at'       => now(),
            ]);
        });
    }

    // Lock the row and run the change only if the request is still open
    private function changeWhileOpen(callable $change): bool
    {
        return DB::transaction(function () use ($change) {
            $request = self::whereKey($this->id)->lockForUpdate()->first();

            return $request->isOpen() && $change($request);
        });
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function resultLabel(): string
    {
        return match (true) {
            $this->final_amount > 0 => $this->payment_settled_at ? 'Refund paid' : 'Refund to resident',
            $this->final_amount < 0 => $this->payment_settled_at ? 'Paid by resident' : 'Resident still owes',
            default                 => 'Nothing to pay',
        };
    }
}
