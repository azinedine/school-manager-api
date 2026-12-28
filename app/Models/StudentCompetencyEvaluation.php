<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentCompetencyEvaluation extends Model
{
    public const LEVEL_NON_ACQUIRED = 'non_acquired';

    public const LEVEL_IN_PROGRESS = 'in_progress';

    public const LEVEL_ACQUIRED = 'acquired';

    public const LEVEL_MASTERED = 'mastered';

    public const LEVELS = [
        self::LEVEL_NON_ACQUIRED,
        self::LEVEL_IN_PROGRESS,
        self::LEVEL_ACQUIRED,
        self::LEVEL_MASTERED,
    ];

    public const LEVEL_SCORE = [
        self::LEVEL_NON_ACQUIRED => 0,
        self::LEVEL_IN_PROGRESS => 1,
        self::LEVEL_ACQUIRED => 2,
        self::LEVEL_MASTERED => 3,
    ];

    protected $fillable = [
        'grade_student_id',
        'grade_class_id',
        'competency_id',
        'academic_year_id',
        'term',
        'level',
        'observation',
        'evaluated_by',
        'evaluated_at',
    ];

    protected $casts = [
        'term' => 'integer',
        'evaluated_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'grade_student_id');
    }

    public function gradeClass(): BelongsTo
    {
        return $this->belongsTo(GradeClass::class, 'grade_class_id');
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(CompetencyEvaluationAudit::class, 'evaluation_id')->orderByDesc('changed_at')->orderByDesc('id');
    }
}
