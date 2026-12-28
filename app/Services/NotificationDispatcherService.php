<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\GradeStudent;
use App\Models\NotificationPreference;
use App\Models\ParentStudentLink;
use App\Models\User;
use App\Notifications\SchoolNotification;
use Illuminate\Support\Collection;

/**
 * Central role-based, preference-aware notification dispatcher.
 * Never leaks private student PII in notification payloads.
 */
class NotificationDispatcherService
{
    public function sendToUser(User $user, SchoolNotification $notification): bool
    {
        $pref = NotificationPreference::forUser($user);
        if (! $pref->in_app_enabled) {
            return false;
        }
        if (in_array($notification->category, NotificationPreference::CATEGORIES, true) && ! $pref->{$notification->category}) {
            return false;
        }

        $user->notify($notification);

        return true;
    }

    public function sendToUsers(Collection $users, SchoolNotification $notification): int
    {
        $sent = 0;
        foreach ($users->unique('id') as $user) {
            if ($this->sendToUser($user, $notification)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Notify linked parents when a student absence or lateness is recorded (no PII in preview).
     */
    public function notifyAttendanceRecorded(GradeStudent $student, string $type, int $termCount): void
    {
        $parentIds = ParentStudentLink::where('grade_student_id', $student->id)->pluck('parent_id');
        if ($parentIds->isNotEmpty()) {
            $parents = User::whereIn('id', $parentIds)->where('role', User::ROLE_PARENT)->get();
            $this->sendToUsers($parents, new SchoolNotification(
                category: 'attendance',
                eventType: $type === 'absence' ? 'student_absence' : 'repeated_lateness',
                titleKey: $type === 'absence' ? 'notifications.types.student_absence' : 'notifications.types.repeated_lateness',
                bodyKey: 'notifications.bodies.parent_attendance',
                params: ['class' => $student->gradeClass->name],
                actionUrl: '/parent/attendance',
            ));
        }

        // Notify institution admins on repeated lateness (>= 3 in term) without student name
        if ($type === 'tardiness' && $termCount >= 3) {
            $instId = $student->gradeClass->teacher?->institution_id;
            if ($instId) {
                $admins = User::where('institution_id', $instId)
                    ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_MANAGER])
                    ->get();
                $this->sendToUsers($admins, new SchoolNotification(
                    category: 'attendance',
                    eventType: 'repeated_lateness',
                    titleKey: 'notifications.types.repeated_lateness',
                    bodyKey: 'notifications.bodies.admin_repeated_lateness',
                    params: ['class' => $student->gradeClass->name, 'count' => $termCount],
                    actionUrl: '/admin/dashboard',
                ));
            }
        }
    }

    /**
     * Notify linked parents when new grades are published or an academic alert triggers.
     */
    public function notifyGradesUpdated(GradeStudent $student, ?float $average = null): void
    {
        $parentIds = ParentStudentLink::where('grade_student_id', $student->id)->pluck('parent_id');
        if ($parentIds->isEmpty()) {
            return;
        }

        $parents = User::whereIn('id', $parentIds)->where('role', User::ROLE_PARENT)->get();
        $this->sendToUsers($parents, new SchoolNotification(
            category: 'academic',
            eventType: 'new_grades',
            titleKey: 'notifications.types.new_grades',
            bodyKey: 'notifications.bodies.parent_new_grades',
            params: ['class' => $student->gradeClass->name],
            actionUrl: '/parent/grades',
        ));

        if ($average !== null && $average < 10.0) {
            $this->sendToUsers($parents, new SchoolNotification(
                category: 'academic',
                eventType: 'academic_alert',
                titleKey: 'notifications.types.academic_alert',
                bodyKey: 'notifications.bodies.parent_academic_alert',
                params: ['class' => $student->gradeClass->name],
                actionUrl: '/parent/grades',
            ));
        }
    }

    /**
     * Notify target audience in the institution when an announcement is published.
     */
    public function notifyAnnouncement(Announcement $announcement): void
    {
        $roles = match ($announcement->audience) {
            'parents' => [User::ROLE_PARENT],
            'teachers' => [User::ROLE_TEACHER],
            default => [User::ROLE_PARENT, User::ROLE_TEACHER, User::ROLE_ADMIN, User::ROLE_MANAGER],
        };

        $users = User::where('institution_id', $announcement->institution_id)
            ->whereIn('role', $roles)
            ->get();

        $this->sendToUsers($users, new SchoolNotification(
            category: 'administrative',
            eventType: 'announcement',
            titleKey: 'notifications.types.announcement',
            bodyKey: 'notifications.bodies.announcement',
            params: ['title' => $announcement->title],
            actionUrl: null,
        ));
    }

    /**
     * Notify institution members when a new academic year is activated.
     */
    public function notifyAcademicYearActivated(AcademicYear $year): void
    {
        $users = User::where('institution_id', $year->institution_id)->get();

        $this->sendToUsers($users, new SchoolNotification(
            category: 'administrative',
            eventType: 'institutional_event',
            titleKey: 'notifications.types.institutional_event',
            bodyKey: 'notifications.bodies.year_activated',
            params: ['year' => $year->name],
            actionUrl: null,
        ));
    }
}
