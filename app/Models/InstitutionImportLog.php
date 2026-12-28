<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstitutionImportLog extends Model
{
    protected $fillable = [
        'source',
        'source_url',
        'total_records',
        'middle_count',
        'secondary_count',
        'created_count',
        'updated_count',
        'skipped_count',
        'duplicate_count',
        'unmatched_count',
        'unmatched_samples',
        'errors',
        'synced_at',
    ];

    protected $casts = [
        'unmatched_samples' => 'array',
        'errors' => 'array',
        'synced_at' => 'datetime',
    ];
}
