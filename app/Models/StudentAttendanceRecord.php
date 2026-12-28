<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentAttendanceRecord extends Model
{
    public const ABSENCE = 'absence';

    public const TARDINESS = 'tardiness';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'grade_student_id',
        'term',
        'date',
        'time',
        'type',
        'justified',
        'justification_reason',
        'recorded_by',
    ];

    protected $casts = [
        'term' => 'integer',
        'date' => 'date',
        'justified' => 'boolean',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'grade_student_id');
    }
}
