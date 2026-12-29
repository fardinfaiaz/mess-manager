<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DutyRotation extends Model
{
    public const FREQUENCY_DAILY = 'daily';
    public const FREQUENCY_WEEKLY = 'weekly';
    public const FREQUENCY_BIWEEKLY = 'biweekly';
    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCIES = [
        self::FREQUENCY_DAILY    => 'Daily',
        self::FREQUENCY_WEEKLY   => 'Weekly',
        self::FREQUENCY_BIWEEKLY => 'Biweekly',
        self::FREQUENCY_MONTHLY  => 'Monthly',
    ];

    public const DEFAULT_UPCOMING_COUNT = 6;

    // Rotation cursor, cycle count, next due date, and active state are
    // intentionally excluded from mass assignment and must only change
    // through explicit domain methods below.
    protected $fillable = [
        'mess_id',
        'room_id',
        'task_type_id',
        'created_by_membership_id',
        'frequency',
        'start_date',
        'notes',
    ];

    protected $attributes = [
        'current_index'    => 0,
        'cycles_generated' => 0,
        'is_active'        => true,
    ];

    protected $casts = [
        'start_date'       => 'date',
        'next_due_date'    => 'date',
        'current_index'    => 'integer',
        'cycles_generated' => 'integer',
        'is_active'        => 'boolean',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function room()
    {
        return $this->belongsTo(Room::class);
    }

    public function taskType()
    {
        return $this->belongsTo(TaskType::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(Membership::class, 'created_by_membership_id');
    }

    public function participants()
    {
        return $this->hasMany(DutyRotationParticipant::class)->orderBy('position');
    }

    public function generatedAssignments()
    {
        return $this->hasMany(TaskAssignment::class)->orderByDesc('rotation_cycle_date')->orderByDesc('id');
    }

    public function scopeForMess(Builder $query, int $messId): Builder
    {
        return $query->where('mess_id', $messId);
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    public function frequencyLabel(): string
    {
        return self::FREQUENCIES[$this->frequency] ?? ucfirst($this->frequency);
    }

    public function scopeLabel(): string
    {
        return $this->room ? 'Room ' . $this->room->name : 'Whole mess';
    }

    public function isOverdue(): bool
    {
        return $this->isActive() && $this->next_due_date->lt(today());
    }

    public function canStartDateBeEdited(): bool
    {
        return $this->cycles_generated === 0;
    }

    public function canFrequencyBeEdited(): bool
    {
        return $this->cycles_generated === 0;
    }

    public function canBeManagedBy(Membership $actor): bool
    {
        if ($actor->status !== 'active' || (int) $actor->mess_id !== (int) $this->mess_id) {
            return false;
        }

        if ($actor->role === 'manager') {
            return true;
        }

        if ($actor->role === 'room_leader') {
            return $actor->room_id !== null
                && $this->room_id !== null
                && (int) $this->room_id === (int) $actor->room_id;
        }

        return false;
    }

    /**
     * Single isolated eligibility rule for rotation participants.
     * Future AwayPeriod checks (SRS Figure 5) can be added here cleanly.
     */
    public function isParticipantEligible(Membership $membership): bool
    {
        if ($membership->status !== 'active') {
            return false;
        }

        if ((int) $membership->mess_id !== (int) $this->mess_id) {
            return false;
        }

        if ($membership->role === 'manager') {
            return false;
        }

        if ($this->room_id !== null) {
            return $membership->room_id !== null
                && (int) $membership->room_id === (int) $this->room_id;
        }

        return true;
    }

    /**
     * Compute the exact cycle date for a 0-based step offset from start_date.
     * Always anchored to start_date to prevent end-of-month drift
     * (e.g., Jan 31 -> Feb 28 -> Mar 31).
     */
    public function cycleDateForStep(int $step): Carbon
    {
        $base = $this->start_date->copy()->startOfDay();

        return match ($this->frequency) {
            self::FREQUENCY_DAILY    => $base->addDays($step),
            self::FREQUENCY_WEEKLY   => $base->addDays(7 * $step),
            self::FREQUENCY_BIWEEKLY => $base->addDays(14 * $step),
            self::FREQUENCY_MONTHLY  => $base->addMonthsNoOverflow($step),
            default                  => $base->addDays(7 * $step),
        };
    }

    /**
     * SRS operation: +nextEligible() Membership
     *
     * Returns the next eligible Membership (or null if none remain).
     */
    public function nextEligible(?int $fromIndex = null, ?Collection $orderedParticipants = null): ?Membership
    {
        $slot = $this->nextEligibleSlot($fromIndex, $orderedParticipants);

        return $slot['membership'] ?? null;
    }

    /**
     * Resolves both the next eligible Membership and its 0-based participant position.
     *
     * @return array{membership: Membership, position: int}|null
     */
    public function nextEligibleSlot(?int $fromIndex = null, ?Collection $orderedParticipants = null): ?array
    {
        $ordered = $orderedParticipants ?? $this->orderedParticipants();
        $count = $ordered->count();

        if ($count === 0) {
            return null;
        }

        $rawStart = $fromIndex ?? $this->current_index;
        $start = (($rawStart % $count) + $count) % $count;

        for ($offset = 0; $offset < $count; $offset++) {
            $position = ($start + $offset) % $count;
            $membership = $ordered[$position]->membership;

            if ($membership && $this->isParticipantEligible($membership)) {
                return [
                    'membership' => $membership,
                    'position'   => $position,
                ];
            }
        }

        return null;
    }

    /**
     * Read-only dynamic projection of upcoming duties without inserting TaskAssignment rows.
     * Protects F18 MoveOutRequest::generateChecklist() from far-future tasks.
     *
     * @return array<int, array{step: int, cycle_date: Carbon, membership: Membership, position: int, is_next: bool, is_overdue: bool}>
     */
    public function upcomingSchedule(int $count = self::DEFAULT_UPCOMING_COUNT): array
    {
        if ($count <= 0) {
            return [];
        }

        $ordered = $this->orderedParticipants();
        $participantCount = $ordered->count();

        if ($participantCount === 0 || $this->nextEligibleSlot(null, $ordered) === null) {
            return [];
        }

        $schedule = [];
        $simIndex = $this->current_index;

        for ($step = 0; $step < $count; $step++) {
            $slot = $this->nextEligibleSlot($simIndex, $ordered);

            if ($slot === null) {
                break;
            }

            $cycleDate = $this->cycleDateForStep($this->cycles_generated + $step);

            $schedule[] = [
                'step'       => $step,
                'cycle_date' => $cycleDate,
                'membership' => $slot['membership'],
                'position'   => $slot['position'],
                'is_next'    => $step === 0,
                'is_overdue' => $step === 0 && $cycleDate->lt(today()),
            ];

            $simIndex = ($slot['position'] + 1) % $participantCount;
        }

        return $schedule;
    }

    /**
     * Atomically create a new rotation with its initial ordered participant list.
     *
     * @param  array<int, int>  $orderedMembershipIds
     */
    public static function createWithParticipants(array $attributes, array $orderedMembershipIds): self
    {
        return DB::transaction(function () use ($attributes, $orderedMembershipIds) {
            $startDate = Carbon::parse($attributes['start_date'])->startOfDay();

            $rotation = new self([
                'mess_id'                  => $attributes['mess_id'],
                'room_id'                  => $attributes['room_id'] ?? null,
                'task_type_id'             => $attributes['task_type_id'],
                'created_by_membership_id' => $attributes['created_by_membership_id'],
                'frequency'                => $attributes['frequency'],
                'start_date'               => $startDate->toDateString(),
                'notes'                    => $attributes['notes'] ?? null,
            ]);

            $rotation->next_due_date = $startDate->toDateString();
            $rotation->current_index = 0;
            $rotation->cycles_generated = 0;
            $rotation->is_active = true;
            $rotation->save();

            foreach (array_values($orderedMembershipIds) as $position => $membershipId) {
                DutyRotationParticipant::create([
                    'duty_rotation_id' => $rotation->id,
                    'membership_id'    => (int) $membershipId,
                    'position'         => $position,
                ]);
            }

            return $rotation;
        });
    }

    /**
     * Synchronize the ordered participant list with anchor-preserving current_index
     * inside a caller- or self-managed transaction holding lockForUpdate().
     *
     * @param  array<int, int>  $orderedMembershipIds
     */
    public function syncParticipants(array $orderedMembershipIds): void
    {
        DB::transaction(function () use ($orderedMembershipIds) {
            /** @var self $locked */
            $locked = self::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $locked->syncParticipantsWhileLocked($orderedMembershipIds);

            $this->refresh();
        });
    }

    /**
     * Replace participants while the caller already holds lockForUpdate() on this rotation row.
     *
     * @param  array<int, int>  $orderedMembershipIds
     */
    public function syncParticipantsWhileLocked(array $orderedMembershipIds): void
    {
        $normalized = array_values(array_map('intval', $orderedMembershipIds));
        $newCount = count($normalized);

        if ($newCount === 0) {
            throw new \InvalidArgumentException('At least one eligible participant is required.');
        }

        // Lock participant membership rows in deterministic ascending ID order
        // (same lock order as generateNext) to serialize cleanly without deadlocks.
        $lockedMemberships = Membership::whereIn('id', $normalized)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($normalized as $memberId) {
            $member = $lockedMemberships->get($memberId);
            if (! $member || (int) $member->mess_id !== (int) $this->mess_id) {
                throw new \InvalidArgumentException('All selected participants must belong to your mess.');
            }
            if ($member->status !== 'active') {
                throw new \InvalidArgumentException('Inactive or departed residents cannot be added to a rotation.');
            }
            if ($member->role === 'manager') {
                throw new \InvalidArgumentException('Managers cannot be added as rotation participants.');
            }
            if ($this->room_id !== null && ($member->room_id === null || (int) $member->room_id !== (int) $this->room_id)) {
                throw new \InvalidArgumentException('Room-scoped rotations can only include active residents of that room.');
            }
        }

        $oldOrdered = $this->orderedParticipants();
        $oldIndex = (int) $this->current_index;
        $anchorSlot = $this->nextEligibleSlot($oldIndex, $oldOrdered);
        $anchorMembershipId = $anchorSlot ? (int) $anchorSlot['membership']->id : null;

        DutyRotationParticipant::where('duty_rotation_id', $this->id)->delete();

        foreach ($normalized as $position => $membershipId) {
            DutyRotationParticipant::create([
                'duty_rotation_id' => $this->id,
                'membership_id'    => $membershipId,
                'position'         => $position,
            ]);
        }

        if ($anchorMembershipId !== null) {
            $newPosition = array_search($anchorMembershipId, $normalized, true);

            if ($newPosition !== false) {
                $this->current_index = (int) $newPosition;
            } else {
                // Anchor was removed: preserve the next surviving member in the
                // old circular turn order, even if the remaining list was reordered.
                $resolvedIndex = 0;
                $oldCount = $oldOrdered->count();
                $anchorPos = (int) $anchorSlot['position'];

                for ($offset = 1; $offset < $oldCount; $offset++) {
                    $candidateId = (int) $oldOrdered[($anchorPos + $offset) % $oldCount]->membership_id;
                    $candidateNewPos = array_search($candidateId, $normalized, true);

                    if ($candidateNewPos !== false) {
                        $resolvedIndex = (int) $candidateNewPos;
                        break;
                    }
                }

                $this->current_index = $resolvedIndex;
            }
        } else {
            $this->current_index = 0;
        }

        $this->save();
    }

    /**
     * SRS operation: +generateNext() TaskAssignment
     *
     * Generates a single TaskAssignment for the current cycle date atomically,
     * returning the created assignment or null if generation cannot proceed.
     */
    public function generateNext(Membership $actor, ?string $expectedCycleDate = null): ?TaskAssignment
    {
        return $this->generateNextWithReason($actor, $expectedCycleDate)['assignment'];
    }

    /**
     * Generates the next cycle assignment inside a serialized transaction,
     * returning the created TaskAssignment (if any), error reason, and authorization flag.
     *
     * @return array{assignment: ?TaskAssignment, error: ?string, forbidden: bool}
     */
    public function generateNextWithReason(Membership $actor, ?string $expectedCycleDate = null): array
    {
        return DB::transaction(function () use ($actor, $expectedCycleDate) {
            /** @var self $locked */
            $locked = self::whereKey($this->id)->lockForUpdate()->firstOrFail();

            $rawParticipants = DutyRotationParticipant::where('duty_rotation_id', $locked->id)
                ->orderBy('position')
                ->get();

            // Lock the actor and all participant membership rows together in deterministic
            // ascending ID order so concurrent demotions, room moves, or edits serialize cleanly.
            $memberIds = $rawParticipants
                ->pluck('membership_id')
                ->push($actor->id)
                ->map('intval')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedMembers = Membership::whereIn('id', $memberIds)
                ->with(['user', 'room'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $freshActor = $lockedMembers->get((int) $actor->id);
            if (! $freshActor || ! in_array($freshActor->role, ['manager', 'room_leader'], true) || ! $locked->canBeManagedBy($freshActor)) {
                return [
                    'assignment' => null,
                    'error'      => 'You are not authorized to generate duties for this rotation.',
                    'forbidden'  => true,
                ];
            }

            if (! $locked->isActive()) {
                return [
                    'assignment' => null,
                    'error'      => 'This rotation is paused. Resume it before generating a duty.',
                    'forbidden'  => false,
                ];
            }

            $cycleDate = $locked->next_due_date->copy()->startOfDay();
            $cycleDateString = $cycleDate->toDateString();

            if ($expectedCycleDate !== null && $expectedCycleDate !== $cycleDateString) {
                return [
                    'assignment' => null,
                    'error'      => 'That cycle has already been generated. Showing the latest schedule.',
                    'forbidden'  => false,
                ];
            }

            $taskType = TaskType::whereKey($locked->task_type_id)
                ->where('mess_id', $locked->mess_id)
                ->lockForUpdate()
                ->first();

            if (! $taskType || ! $taskType->isActive()) {
                return [
                    'assignment' => null,
                    'error'      => 'The task type for this rotation is inactive. Reactivate it before generating a duty.',
                    'forbidden'  => false,
                ];
            }

            $alreadyExists = TaskAssignment::where('duty_rotation_id', $locked->id)
                ->whereDate('rotation_cycle_date', $cycleDateString)
                ->exists();

            if ($alreadyExists) {
                return [
                    'assignment' => null,
                    'error'      => 'A task has already been generated for this cycle date.',
                    'forbidden'  => false,
                ];
            }

            if ($rawParticipants->isEmpty()) {
                return [
                    'assignment' => null,
                    'error'      => 'This rotation has no participants.',
                    'forbidden'  => false,
                ];
            }

            $ordered = $rawParticipants->each(function (DutyRotationParticipant $p) use ($lockedMembers) {
                $p->setRelation('membership', $lockedMembers->get((int) $p->membership_id));
            });

            $slot = $locked->nextEligibleSlot(null, $ordered);

            if ($slot === null) {
                return [
                    'assignment' => null,
                    'error'      => 'No eligible active residents remain in this rotation.',
                    'forbidden'  => false,
                ];
            }

            $assignee = $slot['membership'];
            $assignment = TaskAssignment::createFromRotation($locked, $assignee, $freshActor, $cycleDate);

            $participantCount = $ordered->count();
            $locked->cycles_generated = (int) $locked->cycles_generated + 1;
            $locked->current_index = ($slot['position'] + 1) % $participantCount;
            $locked->next_due_date = $locked->cycleDateForStep($locked->cycles_generated)->toDateString();
            $locked->save();

            $this->refresh();

            $assignment->setRelation('taskType', $taskType);
            $assignment->setRelation('assignee', $assignee);

            return [
                'assignment' => $assignment,
                'error'      => null,
                'forbidden'  => false,
            ];
        });
    }

    /**
     * Toggles active/paused state inside a locked transaction.
     * When $actor is provided, re-fetches and locks the actor's membership
     * and returns false (without mutating state) if no longer authorized.
     */
    public function toggleActive(?Membership $actor = null): bool
    {
        return DB::transaction(function () use ($actor) {
            /** @var self $locked */
            $locked = self::whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($actor !== null) {
                $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();

                if (! $freshActor || ! in_array($freshActor->role, ['manager', 'room_leader'], true) || ! $locked->canBeManagedBy($freshActor)) {
                    return false;
                }
            }

            $locked->is_active = ! $locked->is_active;
            $saved = $locked->save();

            $this->refresh();

            return $saved;
        });
    }

    /**
     * Load ordered participants with membership, user, and room relations.
     *
     * @return Collection<int, DutyRotationParticipant>
     */
    private function orderedParticipants(): Collection
    {
        if ($this->relationLoaded('participants')) {
            $participants = $this->getRelation('participants')->sortBy('position')->values();
            $participants->loadMissing(['membership.user', 'membership.room']);

            return $participants;
        }

        return $this->participants()
            ->with(['membership.user', 'membership.room'])
            ->get();
    }
}
