<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicYearTransition extends Model
{
    protected $fillable = [
        'institution_id',
        'from_year_id',
        'to_year_id',
        'performed_by',
        'summary',
    ];

    protected $casts = [
        'summary' => 'array',
    ];

    public function fromYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'from_year_id');
    }

    public function toYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'to_year_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function promotions(): HasMany
    {
        return $this->hasMany(StudentPromotion::class, 'transition_id');
    }
}
