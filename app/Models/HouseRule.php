<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class HouseRule extends Model
{
    // Activation state is intentionally excluded from mass assignment and must
    // only change through toggleActive().
    protected $fillable = [
        'mess_id',
        'title',
        'description',
        'default_fine',
    ];

    protected $attributes = [
        'default_fine' => '0.00',
        'is_active'    => true,
    ];

    protected $casts = [
        'default_fine' => 'decimal:2',
        'is_active'    => 'boolean',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function violations()
    {
        return $this->hasMany(Violation::class);
    }

    public function scopeForMess(Builder $query, int $messId): Builder
    {
        return $query->where('mess_id', $messId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    /**
     * Toggle active/inactive inside a locked transaction while rechecking
     * manager authorization on the fresh Membership row.
     */
    public function toggleActive(Membership $actor): bool
    {
        return DB::transaction(function () use ($actor) {
            $freshActor = Membership::whereKey($actor->id)->lockForUpdate()->first();
            $locked = self::whereKey($this->id)->lockForUpdate()->first();

            if (! $freshActor || $freshActor->status !== 'active' || ! $freshActor->isManager()) {
                return false;
            }

            if (! $locked || (int) $locked->mess_id !== (int) $freshActor->mess_id) {
                return false;
            }

            $locked->is_active = ! $locked->is_active;
            $saved = $locked->save();

            $this->refresh();

            return $saved;
        });
    }

    /**
     * Check case-insensitive title uniqueness within a mess (works consistently
     * across both SQLite and MySQL).
     */
    public static function titleExistsInMess(int $messId, string $title, ?int $ignoreId = null): bool
    {
        return self::where('mess_id', $messId)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower(trim($title))])
            ->when($ignoreId !== null, fn (Builder $q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }
}
