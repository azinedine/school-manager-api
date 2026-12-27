<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Domain error for the academic year module. Rendered as JSON with a stable error_code
 * so the frontend can react to it (e.g. ACADEMIC_YEAR_LOCKED).
 */
class AcademicYearException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'ACADEMIC_YEAR_ERROR',
        private readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    public static function locked(): self
    {
        return new self(
            'This academic year is closed or archived. Its records are read-only.',
            'ACADEMIC_YEAR_LOCKED',
            423
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error_code' => $this->errorCode,
        ], $this->status);
    }
}
