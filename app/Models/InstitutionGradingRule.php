<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstitutionGradingRule extends Model
{
    protected $fillable = [
        'institution_id',
        'continuous_weight',
        'assignment_weight',
        'exam_weight',
        'passing_threshold',
        'allow_class_ranking',
    ];

    protected $casts = [
        'continuous_weight' => 'float',
        'assignment_weight' => 'float',
        'exam_weight' => 'float',
        'passing_threshold' => 'float',
        'allow_class_ranking' => 'boolean',
    ];

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public static function forInstitution(?int $institutionId): self
    {
        if (! $institutionId) {
            return new self([
                'continuous_weight' => 1.0,
                'assignment_weight' => 1.0,
                'exam_weight' => 1.0,
                'passing_threshold' => 10.0,
                'allow_class_ranking' => true,
            ]);
        }

        return self::firstOrCreate(
            ['institution_id' => $institutionId],
            [
                'continuous_weight' => 1.0,
                'assignment_weight' => 1.0,
                'exam_weight' => 1.0,
                'passing_threshold' => 10.0,
                'allow_class_ranking' => true,
            ]
        );
    }
}
