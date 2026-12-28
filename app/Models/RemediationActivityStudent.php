<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RemediationActivityStudent extends Model
{
    protected $fillable = [
        'remediation_activity_id',
        'grade_student_id',
        'initial_level',
        'post_level',
        'notes',
        'completed',
    ];

    protected $casts = [
        'completed' => 'boolean',
    ];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(RemediationActivity::class, 'remediation_activity_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'grade_student_id');
    }
}
