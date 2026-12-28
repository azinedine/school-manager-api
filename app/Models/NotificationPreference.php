<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    public const CATEGORIES = ['attendance', 'academic', 'administrative', 'tasks'];

    protected $fillable = [
        'user_id',
        'attendance',
        'academic',
        'administrative',
        'tasks',
        'in_app_enabled',
        'email_enabled',
    ];

    protected $casts = [
        'attendance' => 'boolean',
        'academic' => 'boolean',
        'administrative' => 'boolean',
        'tasks' => 'boolean',
        'in_app_enabled' => 'boolean',
        'email_enabled' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function forUser(User $user): self
    {
        return self::firstOrCreate(
            ['user_id' => $user->id],
            [
                'attendance' => true,
                'academic' => true,
                'administrative' => true,
                'tasks' => true,
                'in_app_enabled' => true,
                'email_enabled' => false,
            ]
        );
    }
}
