<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompetencyObjective extends Model
{
    protected $fillable = ['competency_id', 'title', 'title_ar', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }
}
