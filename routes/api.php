<?php

use App\Http\Controllers\Api\V1\InstitutionController;
use App\Http\Controllers\Api\V1\WilayaController;
use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1,register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1,login');

// Health check endpoint (public)
Route::get('/health', function () {
    return response()->json([
        'status' => 'healthy',
        'timestamp' => now()->toISOString(),
    ]);
});

Route::middleware(['auth:sanctum', 'check.suspended'])->group(function () {
    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::delete('/user', [AuthController::class, 'destroy']);

    // Timetable Routes (at root level to match frontend)
    Route::get('/timetable', [\App\Http\Controllers\Api\V1\TimetableEntryController::class, 'index']);
    Route::post('/timetable', [\App\Http\Controllers\Api\V1\TimetableEntryController::class, 'store']);

    // V1 API Routes
    Route::prefix('v1')->group(function () {
        // Academic years (institution-scoped; authorization via AcademicYearPolicy)
        Route::get('academic-years/current', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'current'])
            ->name('academic-years.current');
        Route::apiResource('academic-years', \App\Http\Controllers\Api\V1\AcademicYearController::class)
            ->parameters(['academic-years' => 'academicYear']);
        Route::post('academic-years/{academicYear}/activate', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'activate'])
            ->name('academic-years.activate');
        Route::post('academic-years/{academicYear}/close', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'close'])
            ->name('academic-years.close');
        Route::post('academic-years/{academicYear}/archive', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'archive'])
            ->name('academic-years.archive');
        Route::post('academic-years/{academicYear}/unarchive', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'unarchive'])
            ->name('academic-years.unarchive');
        Route::get('academic-years/{academicYear}/transition/preview', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'transitionPreview'])
            ->name('academic-years.transition.preview');
        Route::post('academic-years/{academicYear}/transition', [\App\Http\Controllers\Api\V1\AcademicYearController::class, 'transition'])
            ->name('academic-years.transition');

        // Student 360 profile (policy: GradeStudentPolicy)
        $profile = \App\Http\Controllers\Api\V1\StudentProfileController::class;
        Route::get('student-profiles', [$profile, 'index'])->name('student-profiles.index');
        Route::get('grade-students/{gradeStudent}/profile', [$profile, 'show'])->name('student-profiles.show');
        Route::get('grade-students/{gradeStudent}/profile/academics', [$profile, 'academics']);
        Route::get('grade-students/{gradeStudent}/profile/attendance', [$profile, 'attendance']);
        Route::get('grade-students/{gradeStudent}/profile/behavior', [$profile, 'behavior']);
        Route::get('grade-students/{gradeStudent}/profile/documents', [$profile, 'documents']);
        Route::get('grade-students/{gradeStudent}/profile/timeline', [$profile, 'timeline']);

        $attendance = \App\Http\Controllers\Api\V1\StudentAttendanceController::class;
        Route::post('grade-students/{gradeStudent}/attendance', [$attendance, 'store']);
        Route::post('grade-students/{gradeStudent}/attendance/import', [$attendance, 'import']);
        Route::patch('attendance-records/{attendanceRecord}', [$attendance, 'update']);
        Route::delete('attendance-records/{attendanceRecord}', [$attendance, 'destroy']);

        Route::post('grade-students/{gradeStudent}/notes', [\App\Http\Controllers\Api\V1\StudentNoteController::class, 'store']);
        Route::delete('student-notes/{studentNote}', [\App\Http\Controllers\Api\V1\StudentNoteController::class, 'destroy']);

        $docs = \App\Http\Controllers\Api\V1\StudentDocumentController::class;
        Route::post('grade-students/{gradeStudent}/documents', [$docs, 'store']);
        Route::get('student-documents/{studentDocument}/download', [$docs, 'download']);
        Route::delete('student-documents/{studentDocument}', [$docs, 'destroy']);

        // Competency Tracking (Domains, Competencies, Evaluations, Analytics, Remediation)
        $domainCtrl = \App\Http\Controllers\Api\V1\LearningDomainController::class;
        Route::apiResource('learning-domains', $domainCtrl)->except(['show'])
            ->parameters(['learning-domains' => 'learningDomain']);

        $compCtrl = \App\Http\Controllers\Api\V1\CompetencyController::class;
        Route::apiResource('competencies', $compCtrl);
        Route::post('competencies/{competency}/objectives', [$compCtrl, 'storeObjective']);
        Route::delete('competency-objectives/{competencyObjective}', [$compCtrl, 'destroyObjective']);
        Route::post('competencies/{competency}/criteria', [$compCtrl, 'storeCriterion']);
        Route::delete('competency-criteria/{competencyCriterion}', [$compCtrl, 'destroyCriterion']);

        $evalCtrl = \App\Http\Controllers\Api\V1\CompetencyEvaluationController::class;
        Route::get('grade-classes/{gradeClass}/competency-evaluations', [$evalCtrl, 'index']);
        Route::post('grade-classes/{gradeClass}/competency-evaluations/bulk', [$evalCtrl, 'bulkStore']);
        Route::get('competency-evaluations/{studentCompetencyEvaluation}/audits', [$evalCtrl, 'audits']);
        Route::get('grade-students/{gradeStudent}/competency-progress', [$evalCtrl, 'studentProgress']);
        Route::get('grade-classes/{gradeClass}/competency-analytics', [$evalCtrl, 'classAnalytics']);

        $remCtrl = \App\Http\Controllers\Api\V1\RemediationActivityController::class;
        Route::get('grade-classes/{gradeClass}/remediations', [$remCtrl, 'index']);
        Route::post('grade-classes/{gradeClass}/remediations', [$remCtrl, 'store']);
        Route::patch('remediations/{remediationActivity}', [$remCtrl, 'update']);
        Route::patch('remediations/{remediationActivity}/students/{gradeStudent}', [$remCtrl, 'updateStudentProgress']);

        // Parent Portal (strict ParentChildPolicy on every child endpoint)
        $parentCtrl = \App\Http\Controllers\Api\V1\ParentPortalController::class;
        Route::prefix('parent')->name('parent.')->group(function () use ($parentCtrl) {
            Route::get('children', [$parentCtrl, 'children'])->name('children');
            Route::get('children/{gradeStudent}/overview', [$parentCtrl, 'overview'])->name('children.overview');
            Route::get('children/{gradeStudent}/academics', [$parentCtrl, 'academics'])->name('children.academics');
            Route::get('children/{gradeStudent}/attendance', [$parentCtrl, 'attendance'])->name('children.attendance');
            Route::get('children/{gradeStudent}/behavior', [$parentCtrl, 'behavior'])->name('children.behavior');
            Route::get('children/{gradeStudent}/report', [$parentCtrl, 'report'])->name('children.report');
            Route::get('notifications', [$parentCtrl, 'notifications'])->name('notifications');
            Route::get('announcements', [$parentCtrl, 'announcements'])->name('announcements');
            Route::get('messages', [$parentCtrl, 'messages'])->name('messages');
            Route::post('messages', [$parentCtrl, 'sendMessage'])->name('messages.send');
        });

        // Admin parent-child linking & announcements
        $linkCtrl = \App\Http\Controllers\Api\V1\ParentLinkController::class;
        Route::post('admin/parent-links', [$linkCtrl, 'store']);
        Route::delete('admin/parent-links/{parentStudentLink}', [$linkCtrl, 'destroy']);
        Route::post('admin/announcements', [$linkCtrl, 'storeAnnouncement']);

        // AI Teacher Assistant (Teacher-only, quota-limited, teacher-approved drafts)
        $aiCtrl = \App\Http\Controllers\Api\V1\AiTeacherAssistantController::class;
        Route::prefix('ai-assistant')->name('ai-assistant.')->group(function () use ($aiCtrl) {
            Route::get('usage', [$aiCtrl, 'usage'])->name('usage');
            Route::get('history', [$aiCtrl, 'history'])->name('history');
            Route::post('lesson-preparation', [$aiCtrl, 'lessonPreparation'])->name('lesson-preparation');
            Route::post('assessment', [$aiCtrl, 'assessment'])->name('assessment');
            Route::post('educational-content', [$aiCtrl, 'educationalContent'])->name('educational-content');
            Route::post('student-analysis', [$aiCtrl, 'studentAnalysis'])->name('student-analysis');
            Route::patch('generations/{aiGeneration}', [$aiCtrl, 'updateDraft'])->name('update');
            Route::post('generations/{aiGeneration}/approve', [$aiCtrl, 'approve'])->name('approve');
            Route::post('generations/{aiGeneration}/save-lesson-prep', [$aiCtrl, 'saveAsLessonPrep'])->name('save-lesson-prep');
            Route::delete('generations/{aiGeneration}', [$aiCtrl, 'destroy'])->name('destroy');
        });

        // Centralized Notification Center
        $notifCtrl = \App\Http\Controllers\Api\V1\NotificationController::class;
        Route::prefix('notifications')->name('notifications.')->group(function () use ($notifCtrl) {
            Route::get('/', [$notifCtrl, 'index'])->name('index');
            Route::get('unread-count', [$notifCtrl, 'unreadCount'])->name('unread-count');
            Route::post('read-all', [$notifCtrl, 'markAllAsRead'])->name('read-all');
            Route::post('{id}/read', [$notifCtrl, 'markAsRead'])->name('read');
            Route::get('preferences', [$notifCtrl, 'preferences'])->name('preferences');
            Route::put('preferences', [$notifCtrl, 'updatePreferences'])->name('preferences.update');
        });

        // Institutions (Write operations & Restore)
        Route::get('institutions/data-quality', [InstitutionController::class, 'dataQuality'])
            ->name('institutions.data-quality');
        Route::get('institutions/export', [InstitutionController::class, 'export'])
            ->name('institutions.export');
        Route::apiResource('institutions', InstitutionController::class)->except(['index', 'show']);
        Route::post('institutions/import', [InstitutionController::class, 'import'])
            ->name('institutions.import');

        Route::post('institutions/{id}/restore', [InstitutionController::class, 'restore'])
            ->name('institutions.restore');

        // Lesson Preparation Routes (Teacher only)
        Route::apiResource('lesson-preparations', \App\Http\Controllers\Api\V1\LessonPreparationController::class);
        Route::get('lesson-preparations/statistics/summary', [\App\Http\Controllers\Api\V1\LessonPreparationController::class, 'statistics'])
            ->name('lesson-preparations.statistics');

        // Lessons CRUD Routes (Teacher only)
        Route::apiResource('lessons', \App\Http\Controllers\Api\V1\LessonController::class);
        Route::get('lessons/statistics/summary', [\App\Http\Controllers\Api\V1\LessonController::class, 'statistics'])
            ->name('lessons.statistics');

        // Timetable Routes
        Route::get('timetable', [\App\Http\Controllers\Api\V1\TimetableEntryController::class, 'index']);
        Route::post('timetable', [\App\Http\Controllers\Api\V1\TimetableEntryController::class, 'store']);

        // Legacy routes for backward compatibility
        Route::apiResource('teachers', \App\Http\Controllers\Api\V1\TeacherController::class)->only(['index', 'destroy']);
        Route::apiResource('users', \App\Http\Controllers\Api\V1\UserController::class);
        Route::apiResource('roles', \App\Http\Controllers\Api\V1\RoleController::class);
        // Admin Scope Routes
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::get('dashboard', [\App\Http\Controllers\Api\V1\AdminDashboardController::class, 'index'])->name('dashboard');
            Route::get('users', [\App\Http\Controllers\Api\V1\AdminUserController::class, 'index'])->name('users.index');
        });

        // Super Admin Scope Routes
        Route::prefix('super-admin')->name('super-admin.')->group(function () {
            Route::get('users', [\App\Http\Controllers\Api\V1\SuperAdminUserController::class, 'index'])->name('users.index');
        });

        // Grading Rules, Reports & Grade Audits
        Route::get('grading-rules', [\App\Http\Controllers\Api\V1\GradingRuleController::class, 'show']);
        Route::put('grading-rules', [\App\Http\Controllers\Api\V1\GradingRuleController::class, 'update']);
        Route::get('grade-classes/{gradeClass}/report', [\App\Http\Controllers\Api\V1\GradeClassController::class, 'report'])
            ->name('grade-classes.report');
        Route::get('grade-students/{gradeStudent}/grade-audits', [\App\Http\Controllers\Api\V1\StudentGradeController::class, 'audits'])
            ->name('grade-students.grade-audits');

        // Grades Management Routes (Teacher)
        Route::apiResource('grade-classes', \App\Http\Controllers\Api\V1\GradeClassController::class);
        Route::delete('grade-classes', [\App\Http\Controllers\Api\V1\GradeClassController::class, 'destroyAll'])
            ->name('grade-classes.destroy-all');

        // Students within a class
        Route::get('grade-classes/{gradeClass}/students', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'index'])
            ->name('grade-classes.students.index');
        Route::post('grade-classes/{gradeClass}/students', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'store'])
            ->name('grade-classes.students.store');
        Route::post('grade-classes/{gradeClass}/students/batch', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'batchStore'])
            ->name('grade-classes.students.batch');
        Route::post('grade-classes/{gradeClass}/students/reorder', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'reorder'])
            ->name('grade-classes.students.reorder');

        // Individual student operations
        Route::put('grade-students/{gradeStudent}', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'update'])
            ->name('grade-students.update');
        Route::delete('grade-students/{gradeStudent}', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'destroy'])
            ->name('grade-students.destroy');
        Route::post('grade-students/{gradeStudent}/move', [\App\Http\Controllers\Api\V1\GradeStudentController::class, 'move'])
            ->name('grade-students.move');

        // Student grades
        Route::put('grade-students/{gradeStudent}/grades', [\App\Http\Controllers\Api\V1\StudentGradeController::class, 'update'])
            ->name('grade-students.grades.update');
        Route::post('grades/batch', [\App\Http\Controllers\Api\V1\StudentGradeController::class, 'batchUpdate'])
            ->name('grades.batch');

        // Pedagogical tracking
        Route::put('grade-students/{gradeStudent}/tracking', [\App\Http\Controllers\Api\V1\StudentPedagogicalTrackingController::class, 'update'])
            ->name('grade-students.tracking.update');

        // Student Reports
        Route::apiResource('student-reports', \App\Http\Controllers\StudentReportController::class);

        // Weekly Reviews (Pedagogical Tracking)
        Route::get('grade-classes/{gradeClass}/weekly-reviews/summary', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'summary'])
            ->name('grade-classes.weekly-reviews.summary');
        Route::get('grade-classes/{gradeClass}/weekly-reviews', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'index'])
            ->name('grade-classes.weekly-reviews.index');
        Route::post('grade-classes/{gradeClass}/weekly-reviews/batch', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'batchStore'])
            ->name('grade-classes.weekly-reviews.batch');
        Route::put('weekly-reviews/{studentWeeklyReview}', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'update'])
            ->name('weekly-reviews.update');
        Route::post('weekly-reviews/{studentWeeklyReview}/resolve', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'resolve'])
            ->name('weekly-reviews.resolve');
        Route::delete('weekly-reviews/{studentWeeklyReview}', [\App\Http\Controllers\Api\V1\StudentWeeklyReviewController::class, 'destroy'])
            ->name('weekly-reviews.destroy');
    });
});

// Public Location API Routes (direct /api/* aliases as well as /api/v1/*)
Route::get('education-levels', [WilayaController::class, 'educationLevels']);
Route::get('wilayas', [WilayaController::class, 'index']);
Route::get('wilayas/{wilaya}/communes', [WilayaController::class, 'municipalities']);
Route::get('communes/{municipality}/institutions', [InstitutionController::class, 'getByCommune']);

// Public V1 API Routes
Route::prefix('v1')->group(function () {
    // Location Data
    Route::get('education-levels', [WilayaController::class, 'educationLevels']);
    Route::get('wilayas', [WilayaController::class, 'index']);
    Route::get('wilayas/{wilaya}/municipalities', [WilayaController::class, 'municipalities']);
    Route::get('wilayas/{wilaya}/communes', [WilayaController::class, 'municipalities']);
    Route::get('communes/{municipality}/institutions', [InstitutionController::class, 'getByCommune']);

    // Core Data
    Route::get('subjects', [\App\Http\Controllers\Api\V1\SubjectController::class, 'index']);
    Route::get('levels', [\App\Http\Controllers\Api\V1\LevelController::class, 'index']);
    Route::get('materials', [\App\Http\Controllers\Api\V1\MaterialController::class, 'index']);
    Route::get('references', [\App\Http\Controllers\Api\V1\ReferenceController::class, 'index']);
    Route::get('learning-objectives', [\App\Http\Controllers\Api\V1\LearningObjectiveController::class, 'index']);
    Route::get('teaching-methods', [\App\Http\Controllers\Api\V1\TeachingMethodController::class, 'index']);

    // Institutions Read (for selection in registration)
    Route::get('institutions', [InstitutionController::class, 'index']);
    Route::get('institutions/{institution}', [InstitutionController::class, 'show']);
    // Dedicated route for filtering by location
    Route::get('wilayas/{wilaya}/municipalities/{municipality}/institutions', [InstitutionController::class, 'getByLocation']);
});
