<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudentProfile\ImportAttendanceRequest;
use App\Http\Requests\StudentProfile\StoreAttendanceRecordRequest;
use App\Http\Requests\StudentProfile\UpdateAttendanceRecordRequest;
use App\Http\Resources\StudentAttendanceRecordResource;
use App\Models\GradeStudent;
use App\Models\StudentAttendanceRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server-side attendance. The grade sheet's browser store writes through here using the same UUIDs,
 * so every call is idempotent.
 */
class StudentAttendanceController extends Controller
{
    public function store(StoreAttendanceRecordRequest $request, GradeStudent $gradeStudent): JsonResponse
    {
        $gradeStudent->gradeClass->assertWritable();
        $data = $request->validated();
        $id = $data['id'] ?? (string) Str::uuid();

        $existing = StudentAttendanceRecord::find($id);
        if ($existing) {
            abort_if($existing->grade_student_id !== $gradeStudent->id, 409, 'Record id already used.');

            return (new StudentAttendanceRecordResource($existing))->response();
        }

        $record = StudentAttendanceRecord::create([
            ...$data,
            'id' => $id,
            'grade_student_id' => $gradeStudent->id,
            'recorded_by' => $request->user()->id,
        ]);

        $termCount = StudentAttendanceRecord::where('grade_student_id', $gradeStudent->id)
            ->where('term', $record->term)
            ->where('type', $record->type)
            ->count();
        app(\App\Services\NotificationDispatcherService::class)->notifyAttendanceRecorded($gradeStudent, $record->type, $termCount);

        return (new StudentAttendanceRecordResource($record))->response()->setStatusCode(201);
    }

    /** Import records that only existed in the browser. Already-known ids are skipped. */
    public function import(ImportAttendanceRequest $request, GradeStudent $gradeStudent): JsonResponse
    {
        $gradeStudent->gradeClass->assertWritable();
        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($request, $gradeStudent, &$created, &$skipped) {
            foreach ($request->validated('records') as $r) {
                if (StudentAttendanceRecord::whereKey($r['id'])->exists()) {
                    $skipped++;

                    continue;
                }
                StudentAttendanceRecord::create($r + [
                    'grade_student_id' => $gradeStudent->id,
                    'recorded_by' => $request->user()->id,
                ]);
                $created++;
            }
        });

        return response()->json(['data' => ['created' => $created, 'skipped' => $skipped]]);
    }

    public function update(UpdateAttendanceRecordRequest $request, StudentAttendanceRecord $attendanceRecord)
    {
        $attendanceRecord->student->gradeClass->assertWritable();
        $data = $request->validated();
        if (array_key_exists('justified', $data) && ! $data['justified']) {
            $data['justification_reason'] = null;
        }
        $attendanceRecord->update($data);

        return new StudentAttendanceRecordResource($attendanceRecord->refresh());
    }

    public function destroy(StudentAttendanceRecord $attendanceRecord): JsonResponse
    {
        $this->authorize('manageRecords', $attendanceRecord->student);
        $attendanceRecord->student->gradeClass->assertWritable();

        $attendanceRecord->delete();

        return response()->json(['message' => 'Attendance record deleted.']);
    }
}
