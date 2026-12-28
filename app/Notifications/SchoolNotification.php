<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Queueable database notification. Payloads must never contain private student PII.
 */
class SchoolNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $category, // attendance | academic | administrative | tasks
        public readonly string $eventType, // student_absence | repeated_lateness | academic_alert | new_grades | announcement | pending_teacher_task | institutional_event
        public readonly string $titleKey,
        public readonly string $bodyKey,
        public readonly array $params = [],
        public readonly ?string $actionUrl = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'category' => $this->category,
            'event_type' => $this->eventType,
            'title_key' => $this->titleKey,
            'body_key' => $this->bodyKey,
            'params' => $this->params,
            'action_url' => $this->actionUrl,
        ];
    }
}
