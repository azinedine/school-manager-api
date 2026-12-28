<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GradeAudit extends Model
{
    protected $fillable = [
        'student_grade_id',
        'grade_student_id',
        'term',
        'field',
        'previous_value',
        'new_value',
        'changed_by',
        'changed_at',
        'reason',
    ];

    protected $casts = [
        'term' => 'integer',
        'previous_value' => 'float',
        'new_value' => 'float',
        'changed_at' => 'datetime',
    ];

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
