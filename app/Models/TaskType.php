<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TaskType extends Model
{
    protected $fillable = [
        'mess_id',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function mess()
    {
        return $this->belongsTo(Mess::class);
    }

    public function assignments()
    {
        return $this->hasMany(TaskAssignment::class);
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
     * Check case-insensitive name uniqueness within a mess using UTF-8 case
     * folding in PHP so SQLite and MySQL behave identically.
     */
    public static function nameExistsInMess(int $messId, string $name, ?int $ignoreId = null): bool
    {
        $normalized = mb_strtolower(trim($name), 'UTF-8');

        if ($normalized === '') {
            return false;
        }

        return self::where('mess_id', $messId)
            ->when($ignoreId !== null, fn (Builder $q) => $q->where('id', '!=', $ignoreId))
            ->get(['name'])
            ->contains(fn (self $type) => mb_strtolower(trim($type->name), 'UTF-8') === $normalized);
    }
}
