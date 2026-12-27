<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicYear extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_CLOSED,
        self::STATUS_ARCHIVED,
    ];

    protected $fillable = [
        'institution_id',
        'name',
        'start_date',
        'end_date',
        'status',
        'closed_at',
        'archived_at',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'closed_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Keep the "one active year per institution" guard column in sync with status.
        // The UNIQUE index on active_institution_id makes violations impossible even under races.
        static::saving(function (AcademicYear $year) {
            $year->active_institution_id = $year->status === self::STATUS_ACTIVE
                ? $year->institution_id
                : null;
        });
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function gradeClasses(): HasMany
    {
        return $this->hasMany(GradeClass::class);
    }

    public function fromTransitions(): HasMany
    {
        return $this->hasMany(AcademicYearTransition::class, 'from_year_id');
    }

    public function toTransitions(): HasMany
    {
        return $this->hasMany(AcademicYearTransition::class, 'to_year_id');
    }

    public function scopeForInstitution($query, int $institutionId)
    {
        return $query->where('institution_id', $institutionId);
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Closed and archived years are read-only. */
    public function isLocked(): bool
    {
        return in_array($this->status, [self::STATUS_CLOSED, self::STATUS_ARCHIVED], true);
    }

    public function hasRecords(): bool
    {
        return $this->gradeClasses()->exists()
            || $this->fromTransitions()->exists()
            || $this->toTransitions()->exists();
    }

    /**
     * Parse "2026/2027" or "2026-2027". Returns [start, end] or null when invalid.
     *
     * @return array{0:int,1:int}|null
     */
    public static function parseName(string $name): ?array
    {
        if (! preg_match('/^(\d{4})\s*[-\/]\s*(\d{4})$/', trim($name), $m)) {
            return null;
        }
        $start = (int) $m[1];
        $end = (int) $m[2];

        return $end === $start + 1 ? [$start, $end] : null;
    }

    /** Canonical form: "2026/2027". */
    public static function normalizeName(string $name): ?string
    {
        $parsed = self::parseName($name);

        return $parsed ? "{$parsed[0]}/{$parsed[1]}" : null;
    }
}
