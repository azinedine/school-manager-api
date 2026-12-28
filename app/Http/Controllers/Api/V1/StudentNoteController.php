<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudentProfile\StoreStudentNoteRequest;
use App\Http\Resources\StudentNoteResource;
use App\Models\GradeStudent;
use App\Models\StudentNote;
use Illuminate\Http\JsonResponse;

class StudentNoteController extends Controller
{
    public function store(StoreStudentNoteRequest $request, GradeStudent $gradeStudent): JsonResponse
    {
        $note = StudentNote::create($request->validated() + [
            'grade_student_id' => $gradeStudent->id,
            'author_id' => $request->user()->id,
        ]);

        return (new StudentNoteResource($note->load('author:id,name')))->response()->setStatusCode(201);
    }

    public function destroy(StudentNote $studentNote): JsonResponse
    {
        $ability = $studentNote->category === StudentNote::ADMINISTRATIVE ? 'manageAdministrativeNotes' : 'manageRecords';
        $this->authorize($ability, $studentNote->student);

        $studentNote->delete();

        return response()->json(['message' => 'Note deleted.']);
    }
}
