<?php

namespace App\Http\Controllers\Api;

use App\Models\Patient;
use App\Services\AuditService;
use App\Services\DoctorSummaryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DoctorSummaryController extends ApiController
{
    public function __construct(
        protected DoctorSummaryService $summaries,
        protected AuditService $audit,
    ) {}

    public function show(Request $request, Patient $patient): JsonResponse|Response
    {
        $this->authorizePatient($patient, 'generateSummary');

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'format' => ['nullable', 'in:pdf,json'],
            'include_questions' => ['nullable', 'boolean'],
            'questions' => ['nullable', 'string'],
        ]);

        $extraQuestions = [];
        if (! empty($validated['questions'])) {
            $extraQuestions = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $validated['questions']))));
        }

        $data = $this->summaries->build(
            $patient,
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null,
            filter_var($validated['include_questions'] ?? true, FILTER_VALIDATE_BOOLEAN),
            $extraQuestions
        );

        $this->audit->logSensitiveRead('doctor_summary.generated', $patient, 'Format: '.($validated['format'] ?? 'pdf'));

        if (($validated['format'] ?? 'pdf') === 'json') {
            return $this->ok($data);
        }

        $pdf = Pdf::loadView('reports.doctor-summary', $data)->setPaper('a4');
        $filename = 'doctor-summary-'.$patient->patient_code.'-'.now()->format('Ymd-His').'.pdf';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
