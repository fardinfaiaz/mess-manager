<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LedgerEntry extends Model
{
    public const TYPE_DEPOSIT = 'DEPOSIT';
    public const TYPE_DEDUCTION = 'DEDUCTION';
    public const TYPE_PAYMENT = 'PAYMENT';
    public const TYPE_FINE = 'FINE';

    public const DEPOSIT_TYPES = [
        self::TYPE_DEPOSIT   => 'Deposit',
        self::TYPE_DEDUCTION => 'Authorized Deduction',
    ];

    public const ALL_TYPES = [
        self::TYPE_DEPOSIT   => 'Deposit',
        self::TYPE_DEDUCTION => 'Authorized Deduction',
        self::TYPE_PAYMENT   => 'Bill Payment',
        self::TYPE_FINE      => 'Rule Violation Fine',
    ];

    // Maximum amount representable by decimal(10, 2) in integer paisa.
    private const MAX_CENTS = 9999999999;

    // Financial and audit columns are intentionally guarded against mass assignment
    // and written only inside transactional model methods.
    protected $fillable = [];

    protected $casts = [
        'amount'     => 'decimal:2',
        'entry_date' => 'date',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function billingPeriod()
    {
        return $this->belongsTo(BillingPeriod::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(Membership::class, 'recorded_by_membership_id');
    }

    public function scopeForMess(Builder $query, int $messId): Builder
    {
        return $query->where('mess_id', $messId);
    }

    public function scopeForMembership(Builder $query, int $membershipId): Builder
    {
        return $query->where('membership_id', $membershipId);
    }

    public function scopeDepositFund(Builder $query): Builder
    {
        return $query->whereIn('type', [self::TYPE_DEPOSIT, self::TYPE_DEDUCTION]);
    }

    public function scopeChronological(Builder $query): Builder
    {
        return $query->orderBy('entry_date')->orderBy('id');
    }

    public function typeLabel(): string
    {
        return self::ALL_TYPES[$this->type] ?? ucfirst(strtolower(str_replace('_', ' ', $this->type)));
    }

    public function amountCents(): int
    {
        return self::toCents($this->amount);
    }

    /**
     * Strictly parse a non-negative decimal string into integer paisa (no floats).
     *
     * @throws ValidationException
     */
    public static function toCents(mixed $raw, string $errorKey = 'amount', string $label = 'Amount'): int
    {
        if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} must be a valid number with at most 2 decimal places.",
            ]);
        }

        $value = trim((string) $raw);

        if ($value === '' || ! preg_match('/^\d+(?:\.(\d{1,2}))?$/', $value)) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} must be a non-negative number with at most 2 decimal places.",
            ]);
        }

        $parts = explode('.', $value, 2);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($parts[1] ?? '', 2, '0', STR_PAD_RIGHT);

        if (strlen($whole) > 8) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} exceeds the maximum supported amount.",
            ]);
        }

        $cents = ((int) $whole * 100) + (int) $fraction;

        if ($cents > self::MAX_CENTS) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} exceeds the maximum supported amount.",
            ]);
        }

        return $cents;
    }

    /**
     * Format signed integer paisa as an exact decimal string (e.g., -45050 -> "-450.50").
     */
    public static function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /**
     * Exact deposit fund balance (DEPOSIT minus DEDUCTION) in integer paisa.
     */
    public static function depositBalanceCents(int $messId, int $membershipId, bool $lock = false): int
    {
        $query = self::query()
            ->forMess($messId)
            ->forMembership($membershipId)
            ->depositFund()
            ->chronological();

        if ($lock) {
            $query->lockForUpdate();
        }

        $balance = 0;
        foreach ($query->get(['type', 'amount']) as $entry) {
            $cents = self::toCents($entry->amount);
            $balance += $entry->type === self::TYPE_DEPOSIT ? $cents : -$cents;
        }

        return $balance;
    }

    /**
     * Transactionally record a DEPOSIT or authorized DEDUCTION for an active resident.
     *
     * @return array{entry: ?self, error: ?string, status: int}
     *
     * @throws ValidationException
     */
    public static function recordDepositTransaction(
        Membership $actor,
        int $targetMembershipId,
        string $type,
        mixed $rawAmount,
        string $entryDate,
        ?string $note = null
    ): array {
        if (! array_key_exists($type, self::DEPOSIT_TYPES)) {
            throw ValidationException::withMessages([
                'type' => 'Choose Deposit or Authorized Deduction.',
            ]);
        }

        $amountCents = self::toCents($rawAmount, 'amount', 'Amount');
        if ($amountCents <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be greater than 0.00 BDT.',
            ]);
        }

        $date = Carbon::createFromFormat('!Y-m-d', $entryDate);
        if (! $date || $date->toDateString() !== $entryDate) {
            throw ValidationException::withMessages([
                'entry_date' => 'Enter a valid date in YYYY-MM-DD format.',
            ]);
        }

        $trimmedNote = trim((string) ($note ?? ''));
        if ($type === self::TYPE_DEDUCTION && $trimmedNote === '') {
            throw ValidationException::withMessages([
                'note' => 'Enter a reason for the authorized deduction.',
            ]);
        }

        if (mb_strlen($trimmedNote) > 255) {
            throw ValidationException::withMessages([
                'note' => 'Note cannot exceed 255 characters.',
            ]);
        }

        return DB::transaction(function () use ($actor, $targetMembershipId, $type, $amountCents, $date, $trimmedNote) {
            // Lock actor and target memberships in ascending ID order to avoid deadlocks.
            $idsToLock = collect([(int) $actor->id, $targetMembershipId])
                ->unique()
                ->sort()
                ->values()
                ->all();

            $locked = Membership::whereIn('id', $idsToLock)
                ->with('user')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $freshActor = $locked->get((int) $actor->id);
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return [
                    'entry'  => null,
                    'error'  => 'Only the active mess manager can record deposit transactions.',
                    'status' => 403,
                ];
            }

            $messId = (int) $freshActor->mess_id;
            $target = $locked->get($targetMembershipId);

            if (! $target || (int) $target->mess_id !== $messId) {
                return [
                    'entry'  => null,
                    'error'  => 'Resident not found in your mess.',
                    'status' => 404,
                ];
            }

            if ($target->status !== 'active') {
                throw ValidationException::withMessages([
                    'membership_id' => 'Deposit transactions can only be recorded for active residents.',
                ]);
            }

            $period = BillingPeriod::where('mess_id', $messId)
                ->where('month', $date->month)
                ->where('year', $date->year)
                ->lockForUpdate()
                ->first();

            if (! $period) {
                $period = BillingPeriod::firstOrCreate(
                    ['mess_id' => $messId, 'month' => $date->month, 'year' => $date->year],
                    ['status' => 'open']
                );
                $period = BillingPeriod::whereKey($period->id)->lockForUpdate()->first();
            }

            if ($period->isClosed()) {
                throw ValidationException::withMessages([
                    'entry_date' => "Billing period {$period->label()} is closed. Deposit transactions cannot be recorded in a closed period.",
                ]);
            }

            if ($type === self::TYPE_DEDUCTION) {
                $currentBalanceCents = self::depositBalanceCents($messId, (int) $target->id, true);
                if ($amountCents > $currentBalanceCents) {
                    $available = self::fromCents($currentBalanceCents);
                    throw ValidationException::withMessages([
                        'amount' => "Deduction exceeds {$target->user->name}'s current deposit balance of {$available} BDT.",
                    ]);
                }
            }

            $entry = new self();
            $entry->mess_id = $messId;
            $entry->membership_id = $target->id;
            $entry->billing_period_id = $period->id;
            $entry->type = $type;
            $entry->amount = self::fromCents($amountCents);
            $entry->entry_date = $date->toDateString();
            $entry->note = $trimmedNote !== '' ? $trimmedNote : null;
            $entry->recorded_by_membership_id = $freshActor->id;
            $entry->save();

            $entry->setRelation('membership', $target);

            return [
                'entry'  => $entry,
                'error'  => null,
                'status' => 200,
            ];
        });
    }
}
