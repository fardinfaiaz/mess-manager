<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class LedgerEntry extends Model
{
    public const TYPE_DEPOSIT = 'DEPOSIT';
    public const TYPE_DEDUCTION = 'DEDUCTION';
    public const TYPE_PAYMENT = 'PAYMENT';
    public const TYPE_FINE = 'FINE';
    public const TYPE_FINE_REVERSAL = 'FINE_REVERSAL';
    public const TYPE_REIMBURSEMENT = 'REIMBURSEMENT';

    public const DEPOSIT_TYPES = [
        self::TYPE_DEPOSIT   => 'Deposit',
        self::TYPE_DEDUCTION => 'Authorized Deduction',
    ];

    public const ALL_TYPES = [
        self::TYPE_DEPOSIT   => 'Deposit',
        self::TYPE_DEDUCTION => 'Authorized Deduction',
        self::TYPE_PAYMENT   => 'Bill Payment',
        self::TYPE_FINE          => 'Rule Violation Fine',
        self::TYPE_FINE_REVERSAL => 'Rule Violation Fine Reversal',
        self::TYPE_REIMBURSEMENT => 'Out-of-Pocket Reimbursement',
    ];

    private const MAX_CENTS = 9999999999;

    protected $fillable = [];

    protected $casts = [
        'amount'     => 'decimal:2',
        'entry_date' => 'date',
    ];

    public function mess() { return $this->belongsTo(Mess::class); }
    public function membership() { return $this->belongsTo(Membership::class); }
    public function billingPeriod() { return $this->belongsTo(BillingPeriod::class); }
    public function recordedBy() { return $this->belongsTo(Membership::class, 'recorded_by_membership_id'); }

    public function scopeForMess(Builder $query, int $messId): Builder { return $query->where('mess_id', $messId); }
    public function scopeForMembership(Builder $query, int $membershipId): Builder { return $query->where('membership_id', $membershipId); }
    public function scopeForBillingPeriod(Builder $query, int $billingPeriodId): Builder { return $query->where('billing_period_id', $billingPeriodId); }
    public function scopeDepositFund(Builder $query): Builder { return $query->whereIn('type', [self::TYPE_DEPOSIT, self::TYPE_DEDUCTION]); }
    public function scopePayments(Builder $query): Builder { return $query->where('type', self::TYPE_PAYMENT); }
    public function scopeFines(Builder $query): Builder { return$query->where('type', self::TYPE_FINE); }
    public function scopeChronological(Builder $query): Builder { return$query->orderBy('entry_date')->orderBy('id'); }

    public function typeLabel(): string
    {
        return self::ALL_TYPES[$this->type] ?? ucfirst(strtolower(str_replace('_', ' ', $this->type)));
    }

    public function amountCents(): int
    {
        return self::toCents($this->amount);
    }

    public static function toCents(mixed $raw, string $errorKey = 'amount', string$label = 'Amount'): int
    {
        if (is_bool($raw) || is_array($raw) || is_object($raw) ||$raw === null) {
            throw ValidationException::withMessages([$errorKey => "{$label} must be a valid number with at most 2 decimal places."]);
        }
        $value = trim((string)$raw);
        if ($value === '' || ! preg_match('/^\d+(?:\.(\d{1,2}))?$/',$value)) {
            throw ValidationException::withMessages([$errorKey => "{$label} must be a non-negative number with at most 2 decimal places."]);
        }
        $parts = explode('.', $value, 2);$whole = ltrim($parts[0], '0');$whole = $whole === '' ? '0' :$whole;
        $fraction = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);
        if (strlen($whole) > 8) {
            throw ValidationException::withMessages([$errorKey => "{$label} exceeds the maximum supported amount."]);
        }
        $cents = ((int) $whole * 100) + (int)$fraction;
        if ($cents > self::MAX_CENTS) {
            throw ValidationException::withMessages([$errorKey => "{$label} exceeds the maximum supported amount."]);
        }
        return $cents;
    }

    public static function fromCents(int $cents): string
    {
        $sign =$cents < 0 ? '-' : '';
        $abs = abs($cents);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100),$abs % 100);
    }

    public static function depositBalanceCents(int $messId, int $membershipId, bool$lock = false): int
    {
        $query = self::query()->forMess($messId)->forMembership($membershipId)->depositFund()->chronological();
        if ($lock) { $query->lockForUpdate(); }$balance = 0;
        foreach ($query->get(['type', 'amount']) as$entry) {
            $cents = self::toCents($entry->amount);
            $balance +=$entry->type === self::TYPE_DEPOSIT ? $cents : -$cents;
        }
        return $balance;
    }

    public static function recordDepositTransaction(Membership $actor, int $targetMembershipId, string$type, mixed $rawAmount, string$entryDate, ?string $note = null): array
    {
        if (! array_key_exists($type, self::DEPOSIT_TYPES)) {
            throw ValidationException::withMessages(['type' => 'Choose Deposit or Authorized Deduction.']);
        }
        $amountCents = self::toCents($rawAmount, 'amount', 'Amount');
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than 0.00 BDT.']);
        }
        $date = Carbon::createFromFormat('!Y-m-d',$entryDate);
        if (! $date ||$date->toDateString() !== $entryDate) {
            throw ValidationException::withMessages(['entry_date' => 'Enter a valid date in YYYY-MM-DD format.']);
        }$trimmedNote = trim((string) ($note ?? ''));
        if ($type === self::TYPE_DEDUCTION &&$trimmedNote === '') {
            throw ValidationException::withMessages(['note' => 'Enter a reason for the authorized deduction.']);
        }
        if (mb_strlen($trimmedNote) > 255) {
            throw ValidationException::withMessages(['note' => 'Note cannot exceed 255 characters.']);
        }

        return DB::transaction(function () use ($actor, $targetMembershipId,$type, $amountCents,$date, $trimmedNote) {$idsToLock = collect([(int) $actor->id,$targetMembershipId])->unique()->sort()->values()->all();
            $locked = Membership::whereIn('id',$idsToLock)->with('user')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $freshActor = $locked->get((int)$actor->id);
            if (! $freshActor || $freshActor->status !== 'active' || !$freshActor->isManager()) {
                return ['entry' => null, 'error' => 'Only the active mess manager can record deposit transactions.', 'status' => 403];
            }
            $messId = (int)$freshActor->mess_id;
            $target = $locked->get($targetMembershipId);
            if (! $target || (int) $target->mess_id !==$messId) {
                return ['entry' => null, 'error' => 'Resident not found in your mess.', 'status' => 404];
            }
            if ($target->status !== 'active') {
                throw ValidationException::withMessages(['membership_id' => 'Deposit transactions can only be recorded for active residents.']);
            }

            $period = BillingPeriod::where('mess_id',$messId)->where('month', $date->month)->where('year',$date->year)->lockForUpdate()->first();
            if (! $period) {
                $period = BillingPeriod::firstOrCreate(['mess_id' =>$messId, 'month' => $date->month, 'year' =>$date->year], ['status' => 'open']);
                $period = BillingPeriod::whereKey($period->id)->lockForUpdate()->first();
            }
            if ($period->isClosed()) {
                throw ValidationException::withMessages(['entry_date' => "Billing period {$period->label()} is closed. Deposit transactions cannot be recorded in a closed period."]);
            }
            if ($type === self::TYPE_DEDUCTION) {$currentBalanceCents = self::depositBalanceCents($messId, (int)$target->id, true);
                if ($amountCents >$currentBalanceCents) {
                    $available = self::fromCents($currentBalanceCents);
                    throw ValidationException::withMessages(['amount' => "Deduction exceeds {$target->user->name}'s current deposit balance of {$available} BDT."]);
                }
            }

            $entry = new self();
            $entry->mess_id =$messId;
            $entry->membership_id =$target->id;
            $entry->billing_period_id =$period->id;
            $entry->type =$type;
            $entry->amount = self::fromCents($amountCents);$entry->entry_date = $date->toDateString();$entry->note = $trimmedNote !== '' ?$trimmedNote : null;
            $entry->recorded_by_membership_id =$freshActor->id;
            $entry->save();
            $entry->setRelation('membership',$target);

            return ['entry' => $entry, 'error' => null, 'status' => 200];
        });
    }

    public static function recordPayment(Membership $actor, int $targetMembershipId, int$billingPeriodId, mixed $rawAmount, string$entryDate, ?string $note = null): array
    {
        $amountCents = self::toCents($rawAmount, 'amount', 'Payment amount');
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than 0.00 BDT.']);
        }
        $date = Carbon::createFromFormat('!Y-m-d',$entryDate);
        if (! $date ||$date->toDateString() !== $entryDate) {
            throw ValidationException::withMessages(['entry_date' => 'Enter a valid date in YYYY-MM-DD format.']);
        }$trimmedNote = trim((string) ($note ?? ''));
        if (mb_strlen($trimmedNote) > 255) {
            throw ValidationException::withMessages(['note' => 'Note cannot exceed 255 characters.']);
        }

        return DB::transaction(function () use ($actor, $targetMembershipId,$billingPeriodId, $amountCents,$date, $trimmedNote) {$idsToLock = collect([(int) $actor->id,$targetMembershipId])->unique()->sort()->values()->all();
            $locked = Membership::whereIn('id',$idsToLock)->with('user')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $freshActor = $locked->get((int)$actor->id);
            if (! $freshActor || $freshActor->status !== 'active' || !$freshActor->isManager()) {
                return ['entry' => null, 'error' => 'Only the active mess manager can record bill payments.', 'status' => 403];
            }
            $messId = (int)$freshActor->mess_id;
            $target = $locked->get($targetMembershipId);
            if (! $target || (int) $target->mess_id !==$messId) {
                return ['entry' => null, 'error' => 'Resident not found in your mess.', 'status' => 404];
            }
            $period = BillingPeriod::whereKey($billingPeriodId)->lockForUpdate()->first();
            if (! $period || (int) $period->mess_id !==$messId) {
                return ['entry' => null, 'error' => 'Billing period not found in your mess.', 'status' => 404];
            }
            if ($period->isClosed()) {
                throw ValidationException::withMessages(['billing_period_id' => "Billing period {$period->label()} is closed. Payments cannot be recorded for a closed period."]);
            }

            $entry = new self();
            $entry->mess_id =$messId;
            $entry->membership_id =$target->id;
            $entry->billing_period_id =$period->id;
            $entry->type = self::TYPE_PAYMENT;
            $entry->amount = self::fromCents($amountCents);$entry->entry_date = $date->toDateString();$entry->note = $trimmedNote !== '' ?$trimmedNote : null;
            $entry->recorded_by_membership_id =$freshActor->id;
            $entry->save();
            $entry->setRelation('membership',$target);
            $entry->setRelation('billingPeriod',$period);

            return ['entry' => $entry, 'error' => null, 'status' => 200];
        });
    }

    public static function postPendingCharges(Membership $actor, int$billingPeriodId): array
    {
        return DB::transaction(function () use ($actor,$billingPeriodId) {
            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || !$freshActor->isManager()) {
                return ['posted_shares' => 0, 'posted_fines' => 0, 'error' => 'Only the active mess manager can post pending charges.', 'status' => 403];
            }
            $messId = (int)$freshActor->mess_id;
            $period = BillingPeriod::whereKey($billingPeriodId)->lockForUpdate()->first();
            if (! $period || (int) $period->mess_id !==$messId) {
                return ['posted_shares' => 0, 'posted_fines' => 0, 'error' => 'Billing period not found in your mess.', 'status' => 404];
            }
            if ($period->isClosed()) {
                throw ValidationException::withMessages(['billing_period_id' => "Billing period {$period->label()} is closed."]);
            }

            $postedShares = 0;
            $postedFines = 0;

            if (Schema::hasTable('expense_shares')) {
                $messMemberIds = Membership::where('mess_id',$messId)->pluck('id')->all();
                if ($messMemberIds !== []) {$postedShares = DB::table('expense_shares')
                        ->where('billing_period_id', $period->id)
                        ->whereIn('membership_id', $messMemberIds)
                        ->where('posted', false)
                        ->update(['posted' => true, 'updated_at' => now()]);
                }
            }

            if (Schema::hasTable('violations')) {
                $start = Carbon::create((int)$period->year, (int) $period->month, 1)->startOfDay()->toDateString();$monthEnd = Carbon::create((int) $period->year, (int)$period->month, 1)->endOfMonth()->toDateString();

                $pendingFines = DB::table('violations')
                    ->where('mess_id', $messId)
                    ->where('status', 'fine_applied')
                    ->where('fine_posted', false)
                    ->whereDate('date', '>=', $start)
                    ->whereDate('date', '<=', $monthEnd)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($pendingFines as$fine) {
                    $fineCents = self::toCents($fine->fine_amount);
                    if ($fineCents <= 0) { continue; }
                    if (! self::where('reference_type', 'violation')->where('reference_id', $fine->id)->exists()) {
                        $noteBase = 'Rule violation fine #' . $fine->id;
                        $detail = trim((string) ($fine->note ?? ''));
                        $entry = new self();
                        $entry->mess_id =$messId;
                        $entry->membership_id = (int)$fine->membership_id;
                        $entry->billing_period_id =$period->id;
                        $entry->type = self::TYPE_FINE;
                        $entry->amount = self::fromCents($fineCents);$entry->entry_date = Carbon::parse($fine->date)->toDateString();$entry->note = mb_substr($detail !== '' ? $noteBase . ': ' . $detail : $noteBase, 0, 255);
                        $entry->recorded_by_membership_id =$freshActor->id;
                        $entry->reference_type = 'violation';
                        $entry->reference_id = (int)$fine->id;
                        $entry->save();$postedFines++;
                    }
                    DB::table('violations')->where('id', $fine->id)->update(['fine_posted' => true, 'updated_at' => now()]);
                }
            }

            return ['posted_shares' => $postedShares, 'posted_fines' =>$postedFines, 'error' => null, 'status' => 200];
        });
    }

    public static function recordExpenseReimbursement(Membership $actor, int $expenseId): array
    {
        return DB::transaction(function () use ($actor, $expenseId) {
            // Consistent lock order matching ExpenseAllocation::confirm() & ExpenseController:
            // Membership -> Expense -> BillingPeriod -> LedgerEntry.
            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return ['entry' => null, 'error' => 'Only the active mess manager can reimburse expenses.', 'status' => 403];
            }

            $messId = (int) $freshActor->mess_id;
            $lockedExpense = Expense::whereKey($expenseId)->lockForUpdate()->first();
            if (! $lockedExpense) {
                return ['entry' => null, 'error' => 'Expense not found.', 'status' => 404];
            }

            $originalPeriod = BillingPeriod::whereKey($lockedExpense->billing_period_id)->lockForUpdate()->first();
            if (! $originalPeriod || (int) $originalPeriod->mess_id !== $messId) {
                return ['entry' => null, 'error' => 'Expense not found in your mess.', 'status' => 403];
            }

            if ($lockedExpense->status !== 'approved') {
                return ['entry' => null, 'error' => 'Only approved expenses can be reimbursed.', 'status' => 422];
            }

            if (! $lockedExpense->paid_out_of_pocket) {
                return ['entry' => null, 'error' => 'Only out-of-pocket expenses can be reimbursed.', 'status' => 422];
            }

            $amountCents = self::toCents($lockedExpense->amount, 'amount', 'Reimbursement amount');
            if ($amountCents <= 0) {
                return ['entry' => null, 'error' => 'Reimbursement amount must be greater than 0.00 BDT.', 'status' => 422];
            }

            $existing = self::where('reference_type', 'expense_reimbursement')
                ->where('reference_id', $lockedExpense->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return ['entry' => null, 'error' => 'This expense has already been reimbursed.', 'status' => 422];
            }

            $targetPeriod = $originalPeriod;
            if ($targetPeriod->isClosed()) {
                $currentPeriod = BillingPeriod::where('mess_id', $messId)
                    ->where('month', now()->month)
                    ->where('year', now()->year)
                    ->lockForUpdate()
                    ->first();

                if (! $currentPeriod || $currentPeriod->isClosed()) {
                    return ['entry' => null, 'error' => 'No open billing period is available to record this reimbursement credit.', 'status' => 422];
                }

                $targetPeriod = $currentPeriod;
            }

            $targetMember = Membership::whereKey($lockedExpense->membership_id)->lockForUpdate()->first();
            if (! $targetMember || (int) $targetMember->mess_id !== $messId) {
                return ['entry' => null, 'error' => 'Resident not found in your mess.', 'status' => 422];
            }

            $entry = new self();
            $entry->mess_id = $messId;
            $entry->membership_id = (int) $lockedExpense->membership_id;
            $entry->billing_period_id = (int) $targetPeriod->id;
            $entry->type = self::TYPE_REIMBURSEMENT;
            $entry->amount = self::fromCents($amountCents);
            $entry->entry_date = now()->toDateString();
            $entry->note = mb_substr("Reimbursement for {$lockedExpense->category} expense #{$lockedExpense->id}", 0, 255);
            $entry->recorded_by_membership_id = (int) $freshActor->id;
            $entry->reference_type = 'expense_reimbursement';
            $entry->reference_id = (int) $lockedExpense->id;
            $entry->save();
            $entry->setRelation('membership', $targetMember);
            $entry->setRelation('billingPeriod', $targetPeriod);

            return ['entry' => $entry, 'error' => null, 'status' => 200];
        });
    }
}
