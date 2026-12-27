<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentPromotion extends Model
{
    public const PROMOTED = 'promoted';

    public const REPEATED = 'repeated';

    public const GRADUATED = 'graduated';

    public const LEFT = 'left';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'transition_id',
        'source_student_id',
        'target_student_id',
        'source_class_id',
        'target_class_id',
        'outcome',
        'note',
    ];

    public function transition(): BelongsTo
    {
        return $this->belongsTo(AcademicYearTransition::class, 'transition_id');
    }

    public function sourceStudent(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'source_student_id');
    }

    public function targetStudent(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'target_student_id');
    }
}
