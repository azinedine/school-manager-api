<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudentProfile\StoreStudentDocumentRequest;
use App\Http\Resources\StudentDocumentResource;
use App\Models\GradeStudent;
use App\Models\StudentDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentDocumentController extends Controller
{
    public function store(StoreStudentDocumentRequest $request, GradeStudent $gradeStudent): JsonResponse
    {
        $file = $request->file('file');
        // Private disk: never publicly reachable, only through the authorized download route.
        $path = $file->store("student-documents/{$gradeStudent->id}", 'local');

        $doc = StudentDocument::create([
            'grade_student_id' => $gradeStudent->id,
            'uploaded_by' => $request->user()->id,
            'type' => $request->validated('type'),
            'title' => $request->validated('title'),
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType() ?? 'application/octet-stream',
            'size' => $file->getSize(),
        ]);

        return (new StudentDocumentResource($doc->load('uploader:id,name')))->response()->setStatusCode(201);
    }

    public function download(StudentDocument $studentDocument): StreamedResponse
    {
        $this->authorize('viewProfile', $studentDocument->student);

        return Storage::disk('local')->download($studentDocument->path, $studentDocument->original_name);
    }

    public function destroy(StudentDocument $studentDocument): JsonResponse
    {
        $this->authorize('manageRecords', $studentDocument->student);

        Storage::disk('local')->delete($studentDocument->path);
        $studentDocument->delete();

        return response()->json(['message' => 'Document deleted.']);
    }
}
