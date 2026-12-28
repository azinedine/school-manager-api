<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentNote extends Model
{
    public const POSITIVE = 'positive';

    public const NEGATIVE = 'negative';

    /** Visible and writable by institution staff (admin/manager/super_admin) only. */
    public const ADMINISTRATIVE = 'administrative';

    public const CATEGORIES = [self::POSITIVE, self::NEGATIVE, self::ADMINISTRATIVE];

    protected $fillable = ['grade_student_id', 'author_id', 'category', 'content', 'noted_on'];

    protected $casts = ['noted_on' => 'date'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(GradeStudent::class, 'grade_student_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
