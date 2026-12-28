<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Competency extends Model
{
    protected $fillable = [
        'learning_domain_id',
        'code',
        'title',
        'title_ar',
        'description',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function learningDomain(): BelongsTo
    {
        return $this->belongsTo(LearningDomain::class);
    }

    public function objectives(): HasMany
    {
        return $this->hasMany(CompetencyObjective::class)->orderBy('sort_order')->orderBy('id');
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(CompetencyCriterion::class)->orderBy('sort_order')->orderBy('id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(StudentCompetencyEvaluation::class);
    }

    public function remediations(): HasMany
    {
        return $this->hasMany(RemediationActivity::class);
    }
}
