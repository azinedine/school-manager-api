<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompetencyCriterion extends Model
{
    protected $table = 'competency_criteria';

    protected $fillable = ['competency_id', 'competency_objective_id', 'title', 'title_ar', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function objective(): BelongsTo
    {
        return $this->belongsTo(CompetencyObjective::class, 'competency_objective_id');
    }
}
