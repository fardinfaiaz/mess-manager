<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * F12 House Rule Violation and Fine Assessment.
 *
 * NOTE: LedgerEntry / BalanceStatement (F3/F4) are not yet implemented on main.
 * Applied fines stay represented here with fine_posted = false awaiting future
 * F3/F4 ledger posting (LedgerType::FINE). This model is strictly separate from
 * Labonno's F13 Warning and Strike System.
 */
class Violation extends Model
{
    public const STATUS_RECORDED = 'recorded';
    public const STATUS_FINE_APPLIED = 'fine_applied';
    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [
        self::STATUS_RECORDED     => 'Recorded',
        self::STATUS_FINE_APPLIED => 'Fine applied',
        self::STATUS_REVERSED     => 'Reversed',
    ];

    // Maximum amount representable by decimal(10, 2) in integer paisa.
    private const MAX_CENTS = 9999999999;

    // Status, posting flag, and all audit fields are intentionally excluded from
    // mass assignment and may only change through explicit domain methods below.
    protected $fillable = [
        'mess_id',
        'house_rule_id',
        'membership_id',
        'task_assignment_id',
        'date',
        'note',
        'fine_amount',
    ];

    protected $attributes = [
        'fine_amount' => '0.00',
        'status'      => self::STATUS_RECORDED,
        'fine_posted' => false,
    ];

    protected $casts = [
        'date'            => 'date',
        'fine_amount'     => 'decimal:2',
        'fine_posted'     => 'boolean',
        'fine_applied_at' => 'datetime',
        'reversed_at'     => 'datetime',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function houseRule()
    {
        return $this->belongsTo(HouseRule::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function taskAssignment()
    {
        return $this->belongsTo(TaskAssignment::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(Membership::class, 'recorded_by_membership_id');
    }

    public function appliedBy()
    {
        return $this->belongsTo(Membership::class, 'applied_by_membership_id');
    }

    public function reversedBy()
    {
        return $this->belongsTo(Membership::class, 'reversed_by_membership_id');
    }

    public function scopeForMess(Builder $query, int $messId): Builder
    {
        return $query->where('mess_id', $messId);
    }

    public function scopeForMembership(Builder $query, int $membershipId): Builder
    {
        return $query->where('membership_id', $membershipId);
    }

    /**
     * Future F3/F4 contract: strictly approved positive fines (excludes recorded & reversed).
     */
    public function scopeWithAppliedFine(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_FINE_APPLIED)
            ->where('fine_amount', '>', 0);
    }

    /**
     * Future F3/F4 contract: approved positive fines not yet posted to LedgerEntry.
     */
    public function scopeUnpostedFines(Builder $query): Builder
    {
        return $query->withAppliedFine()
            ->where('fine_posted', false);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', $this->status));
    }

    public function fineCents(): int
    {
        return self::toCents($this->fine_amount, 'fine_amount', 'Fine amount');
    }

    public function canApplyFine(): bool
    {
        return $this->status === self::STATUS_RECORDED && $this->fineCents() > 0;
    }

    public function canBeReversed(): bool
    {
        return in_array($this->status, [self::STATUS_RECORDED, self::STATUS_FINE_APPLIED], true);
    }

    /**
     * Strictly parse a non-negative decimal string into integer paisa without floats.
     * Allows at most two decimal places and rejects negatives, signs, or malformed text.
     *
     * @throws ValidationException
     */
    public static function toCents(mixed $raw, string $errorKey = 'fine_amount', string $label = 'Fine amount'): int
    {
        if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
            throw ValidationException::withMessages([
                $errorKey => "{$label} must be a valid non-negative number with at most 2 decimal places.",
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

    public static function fromCents(int $cents): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Fine amounts cannot be negative.');
        }

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /**
     * Transactionally record a new violation, locking actor, target resident,
     * house rule, and optional task assignment in consistent order.
     *
     * @return array{violation: ?self, error: ?string, status: int}
     */
    public static function record(
        Membership $actor,
        int $houseRuleId,
        int $targetMembershipId,
        string $date,
        mixed $rawFineOverride,
        ?string $note = null,
        ?int $taskAssignmentId = null
    ): array {
        return DB::transaction(function () use (
            $actor,
            $houseRuleId,
            $targetMembershipId,
            $date,
            $rawFineOverride,
            $note,
            $taskAssignmentId
        ) {
            // Consistent lock order: memberships (ascending IDs) -> house_rules -> task_assignments -> violations.
            $memberIds = array_values(array_unique([(int) $actor->id, $targetMembershipId]));
            sort($memberIds);

            $lockedMembers = Membership::whereIn('id', $memberIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $freshActor = $lockedMembers->get((int) $actor->id);
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return [
                    'violation' => null,
                    'error'     => 'Only the active mess manager can record violations.',
                    'status'    => 403,
                ];
            }

            $messId = (int) $freshActor->mess_id;
            $target = $lockedMembers->get($targetMembershipId);

            if (! $target || (int) $target->mess_id !== $messId) {
                throw ValidationException::withMessages([
                    'membership_id' => 'Please select a resident from your mess.',
                ]);
            }

            if ($target->status !== 'active') {
                throw ValidationException::withMessages([
                    'membership_id' => 'Inactive or departed residents cannot be targeted for violations.',
                ]);
            }

            if ($target->isManager()) {
                throw ValidationException::withMessages([
                    'membership_id' => 'Managers cannot be targeted for house-rule violations.',
                ]);
            }

            $rule = HouseRule::whereKey($houseRuleId)->lockForUpdate()->first();
            if (! $rule || (int) $rule->mess_id !== $messId) {
                throw ValidationException::withMessages([
                    'house_rule_id' => 'Please select a house rule from your mess.',
                ]);
            }

            if (! $rule->isActive()) {
                throw ValidationException::withMessages([
                    'house_rule_id' => 'Inactive house rules cannot be used for new violations.',
                ]);
            }

            $resolvedTaskId = null;
            if ($taskAssignmentId !== null) {
                $task = TaskAssignment::whereKey($taskAssignmentId)->lockForUpdate()->first();
                if (! $task || (int) $task->mess_id !== $messId) {
                    throw ValidationException::withMessages([
                        'task_assignment_id' => 'The selected task assignment does not belong to your mess.',
                    ]);
                }

                if ((int) $task->membership_id !== (int) $target->id) {
                    throw ValidationException::withMessages([
                        'task_assignment_id' => 'The linked task assignment must belong to the selected resident.',
                    ]);
                }

                $resolvedTaskId = (int) $task->id;
            }

            $hasOverride = $rawFineOverride !== null && (! is_scalar($rawFineOverride) || trim((string) $rawFineOverride) !== '');
            $fineCents = $hasOverride
                ? self::toCents($rawFineOverride, 'fine_amount', 'Fine amount')
                : self::toCents($rule->default_fine, 'house_rule_id', 'Rule default fine');

            $violation = new self([
                'mess_id'            => $messId,
                'house_rule_id'      => $rule->id,
                'membership_id'      => $target->id,
                'task_assignment_id' => $resolvedTaskId,
                'date'               => $date,
                'note'               => $note,
                'fine_amount'        => self::fromCents($fineCents),
            ]);
            $violation->recorded_by_membership_id = $freshActor->id;
            $violation->status = self::STATUS_RECORDED;
            $violation->fine_posted = false;
            $violation->save();

            return [
                'violation' => $violation,
                'error'     => null,
                'status'    => 200,
            ];
        });
    }

    /**
     * SRS operation: +applyFine() LedgerEntry
     *
     * Approves the fine on a recorded violation with fine_amount > 0.00.
     * Leaves fine_posted = false until future F3/F4 LedgerEntry (FINE) exists.
     */
    public function applyFine(Membership $actor): bool
    {
        return $this->applyFineWithReason($actor)['ok'];
    }

    /**
     * @return array{ok: bool, error: ?string, status: int}
     */
    public function applyFineWithReason(Membership $actor): array
    {
        return DB::transaction(function () use ($actor) {
            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return [
                    'ok'     => false,
                    'error'  => 'Only the active mess manager can apply fines.',
                    'status' => 403,
                ];
            }

            /** @var self|null $locked */
            $locked = self::whereKey($this->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->mess_id !== (int) $freshActor->mess_id) {
                return [
                    'ok'     => false,
                    'error'  => 'Violation not found.',
                    'status' => 404,
                ];
            }

            if ($locked->status === self::STATUS_FINE_APPLIED) {
                return [
                    'ok'     => false,
                    'error'  => 'This fine has already been applied.',
                    'status' => 422,
                ];
            }

            if ($locked->status === self::STATUS_REVERSED) {
                return [
                    'ok'     => false,
                    'error'  => 'Reversed violations cannot have a fine applied.',
                    'status' => 422,
                ];
            }

            if ($locked->fineCents() <= 0) {
                return [
                    'ok'     => false,
                    'error'  => 'Zero-value violations remain recorded and cannot have a fine applied.',
                    'status' => 422,
                ];
            }

            $locked->status = self::STATUS_FINE_APPLIED;
            $locked->fine_posted = false;
            $locked->fine_applied_at = now();
            $locked->applied_by_membership_id = $freshActor->id;
            $locked->save();

            $this->refresh();

            return [
                'ok'     => true,
                'error'  => null,
                'status' => 200,
            ];
        });
    }

    /**
     * SRS operation: +reverse()
     *
     * Reverses a recorded or fine-applied violation with a required reason,
     * preserving the record permanently for audit history.
     */
    public function reverse(Membership $actor, string $reason): bool
    {
        return $this->reverseWithReason($actor, $reason)['ok'];
    }

    /**
     * @return array{ok: bool, error: ?string, status: int}
     */
    public function reverseWithReason(Membership $actor, string $reason): array
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            return [
                'ok'     => false,
                'error'  => 'A reversal reason is required.',
                'status' => 422,
            ];
        }

        return DB::transaction(function () use ($actor, $trimmedReason) {
            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return [
                    'ok'     => false,
                    'error'  => 'Only the active mess manager can reverse violations.',
                    'status' => 403,
                ];
            }

            /** @var self|null $locked */
            $locked = self::whereKey($this->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->mess_id !== (int) $freshActor->mess_id) {
                return [
                    'ok'     => false,
                    'error'  => 'Violation not found.',
                    'status' => 404,
                ];
            }

            if ($locked->status === self::STATUS_REVERSED) {
                return [
                    'ok'     => false,
                    'error'  => 'This violation has already been reversed.',
                    'status' => 422,
                ];
            }

            if ($locked->fine_posted && Schema::hasTable('ledger_entries')) {
                $originalFine = LedgerEntry::where('reference_type', 'violation')
                    ->where('reference_id', $locked->id)
                    ->where('type', LedgerEntry::TYPE_FINE)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $originalFine
                    || (int) $originalFine->mess_id !== (int) $locked->mess_id
                    || (int) $originalFine->membership_id !== (int) $locked->membership_id
                ) {
                    return [
                        'ok'     => false,
                        'error'  => 'Original fine ledger entry could not be found for reversal.',
                        'status' => 422,
                    ];
                }

                $existingReversal = LedgerEntry::where('reference_type', 'violation_reversal')
                    ->where('reference_id', $locked->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingReversal) {
                    return [
                        'ok'     => false,
                        'error'  => 'A reversal credit already exists for this fine.',
                        'status' => 422,
                    ];
                }

                $targetPeriod = BillingPeriod::whereKey($originalFine->billing_period_id)
                    ->lockForUpdate()
                    ->first();

                if (! $targetPeriod || $targetPeriod->isClosed()) {
                    $currentPeriod = BillingPeriod::where('mess_id', $locked->mess_id)
                        ->where('month', now()->month)
                        ->where('year', now()->year)
                        ->lockForUpdate()
                        ->first();

                    if (! $currentPeriod || $currentPeriod->isClosed()) {
                        return [
                            'ok'     => false,
                            'error'  => 'No open billing period is available to record the fine reversal credit.',
                            'status' => 422,
                        ];
                    }

                    $targetPeriod = $currentPeriod;
                }

                $reversal = new LedgerEntry();
                $reversal->mess_id = (int) $locked->mess_id;
                $reversal->membership_id = (int) $locked->membership_id;
                $reversal->billing_period_id = (int) $targetPeriod->id;
                $reversal->type = LedgerEntry::TYPE_FINE_REVERSAL;
                $reversal->amount = $originalFine->amount;
                $reversal->entry_date = now()->toDateString();
                $reversal->note = mb_substr("Reversal of fine #{$locked->id}: {$trimmedReason}", 0, 255);
                $reversal->recorded_by_membership_id = (int) $freshActor->id;
                $reversal->reference_type = 'violation_reversal';
                $reversal->reference_id = (int) $locked->id;
                $reversal->save();
            }

            $locked->status = self::STATUS_REVERSED;
            $locked->reversed_at = now();
            $locked->reversed_by_membership_id = $freshActor->id;
            $locked->reversal_reason = mb_substr($trimmedReason, 0, 255);
            $locked->save();

            $this->refresh();

            return [
                'ok'     => true,
                'error'  => null,
                'status' => 200,
            ];
        });
    }
}
