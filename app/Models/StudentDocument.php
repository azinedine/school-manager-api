<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends Model
{
    public const TYPES = ['certificate', 'identity', 'medical', 'transfer', 'other'];

    protected $fillable = [
        'grade_student_id', 'uploaded_by', 'type', 'title', 'path', 'original_name', 'mime', 'size',
    ];

    protected $hidden = ['path'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'grade_student_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
