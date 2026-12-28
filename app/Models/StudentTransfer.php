<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentTransfer extends Model
{
    protected $fillable = ['grade_student_id', 'from_class_id', 'to_class_id', 'performed_by'];

    public function fromClass(): BelongsTo
    {
        return $this->belongsTo(GradeClass::class, 'from_class_id');
    }

    public function toClass(): BelongsTo
    {
        return $this->belongsTo(GradeClass::class, 'to_class_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
