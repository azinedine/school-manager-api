<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RemediationActivity extends Model
{
    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
    ];

    protected $fillable = [
        'grade_class_id',
        'competency_id',
        'teacher_id',
        'title',
        'description',
        'activity_date',
        'status',
    ];

    protected $casts = [
        'activity_date' => 'date',
    ];

    public function gradeClass(): BelongsTo
    {
        return $this->belongsTo(GradeClass::class, 'grade_class_id');
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function students(): HasMany
    {
        return $this->hasMany(RemediationActivityStudent::class, 'remediation_activity_id');
    }
}
