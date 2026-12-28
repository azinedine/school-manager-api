<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGeneration extends Model
{
    public const FEATURE_LESSON_PREP = 'lesson_prep';

    public const FEATURE_ASSESSMENT = 'assessment';

    public const FEATURE_EDUCATIONAL_CONTENT = 'educational_content';

    public const FEATURE_STUDENT_ANALYSIS = 'student_analysis';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISCARDED = 'discarded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'institution_id',
        'feature',
        'provider',
        'model',
        'language',
        'input_params',
        'generated_content',
        'edited_content',
        'status',
        'prompt_tokens',
        'completion_tokens',
        'error_message',
        'approved_at',
    ];

    protected $casts = [
        'input_params' => 'array',
        'generated_content' => 'array',
        'edited_content' => 'array',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
