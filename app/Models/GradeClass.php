<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradeClass extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'name',
        'subject',
        'grade_level',
        'coefficient',
        'academic_year',
        'academic_year_id',
    ];

    /**
     * Academic year this class belongs to (nullable for legacy rows without institution).
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Reject writes on classes of closed/archived academic years.
     *
     * @throws \App\Exceptions\AcademicYearException
     */
    public function assertWritable(): void
    {
        $year = $this->academicYear;
        if ($year && $year->isLocked()) {
            throw \App\Exceptions\AcademicYearException::locked();
        }
    }

    protected $casts = [
        'coefficient' => 'float',
    ];

    /**
     * Get the teacher that owns this class.
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the students in this class.
     */
    public function students(): HasMany
    {
        return $this->hasMany(GradeStudent::class)->orderBy('sort_order');
    }

    /**
     * Scope to filter by academic year.
     */
    public function scopeForYear($query, string $year)
    {
        return $query->where('academic_year', $year);
    }

    /**
     * Scope to filter by teacher.
     */
    public function scopeForTeacher($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }
}
