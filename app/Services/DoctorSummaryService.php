<?php

namespace App\Services;

use App\Models\AiQuestionSet;
use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\ConsultationNote;
use App\Models\HospitalAdmission;
use App\Models\LabResult;
use App\Models\MedicalCondition;
use App\Models\MedicationHistory;
use App\Models\Patient;
use App\Models\PatientMedication;
use App\Models\VitalSign;
use Illuminate\Support\Carbon;

class DoctorSummaryService
{
    /**
     * Build the data used by both the JSON and PDF Doctor Visit Summary.
     */
    public function build(Patient $patient, ?string $from = null, ?string $to = null, bool $includeQuestions = true, array $extraQuestions = []): array
    {
        $fromDate = $from ? Carbon::parse($from)->startOfDay() : null;
        $toDate = $to ? Carbon::parse($to)->endOfDay() : null;

        $inRange = function ($query, string $column) use ($fromDate, $toDate) {
            if ($fromDate) {
                $query->whereDate($column, '>=', $fromDate->toDateString());
            }
            if ($toDate) {
                $query->whereDate($column, '<=', $toDate->toDateString());
            }

            return $query;
        };

        $conditions = MedicalCondition::query()
            ->where('patient_id', $patient->id)
            ->when($fromDate || $toDate, function ($q) use ($fromDate, $toDate) {
                $q->where(function ($inner) use ($fromDate, $toDate) {
                    $inner->whereIn('status', ['active', 'chronic']);
                    $inner->orWhere(function ($d) use ($fromDate, $toDate) {
                        if ($fromDate) {
                            $d->whereDate('diagnosed_date', '>=', $fromDate->toDateString());
                        }
                        if ($toDate) {
                            $d->whereDate('diagnosed_date', '<=', $toDate->toDateString());
                        }
                    });
                });
            })
            ->orderByDesc('diagnosed_date')
            ->get();

        $allergies = Allergy::query()->where('patient_id', $patient->id)->orderByDesc('severity')->get();

        $currentMedications = PatientMedication::query()
            ->where('patient_id', $patient->id)
            ->where('status', 'active')
            ->with('activeDosage')
            ->orderBy('medication_name')
            ->get();

        $changesQuery = MedicationHistory::query()
            ->whereHas('medication', fn ($q) => $q->withTrashed()->where('patient_id', $patient->id))
            ->with(['medication' => fn ($q) => $q->withTrashed()]);
        $inRange($changesQuery, 'effective_date');
        $medicationChanges = $changesQuery->orderByDesc('effective_date')->orderByDesc('id')->limit(20)->get();

        $labsQuery = LabResult::query()
            ->where('patient_id', $patient->id)
            ->with(['report' => fn ($q) => $q->withTrashed()]);
        $inRange($labsQuery, 'test_date');
        $labResults = $labsQuery->orderByDesc('test_date')->orderBy('parameter_name')->limit(50)->get();

        $vitalsQuery = VitalSign::query()->where('patient_id', $patient->id);
        $inRange($vitalsQuery, 'measured_at');
        $vitalSigns = $vitalsQuery->orderByDesc('measured_at')->limit(20)->get();

        $appointmentsQuery = Appointment::query()
            ->where('patient_id', $patient->id)
            ->with(['hospital', 'clinic', 'doctor']);
        $inRange($appointmentsQuery, 'appointment_date');
        $appointments = $appointmentsQuery->orderByDesc('appointment_date')->limit(10)->get();

        $admissionsQuery = HospitalAdmission::query()
            ->where('patient_id', $patient->id)
            ->with('hospital');
        $inRange($admissionsQuery, 'admission_date');
        $admissions = $admissionsQuery->orderByDesc('admission_date')->limit(10)->get();

        $consultationsQuery = ConsultationNote::query()
            ->where('patient_id', $patient->id)
            ->with(['hospital', 'clinic']);
        $inRange($consultationsQuery, 'consultation_date');
        $consultations = $consultationsQuery->orderByDesc('consultation_date')->limit(10)->get();

        $questions = [];

        if ($includeQuestions) {
            $saved = AiQuestionSet::query()
                ->where('patient_id', $patient->id)
                ->where('status', '!=', 'rejected')
                ->orderByDesc('generated_at')
                ->first();

            foreach (($saved->questions ?? []) as $q) {
                $questions[] = is_array($q) ? ($q['question'] ?? '') : (string) $q;
            }
        }

        foreach ($extraQuestions as $q) {
            $questions[] = (string) $q;
        }

        $questions = array_values(array_unique(array_filter(array_map('trim', $questions))));

        $sources = [];
        $add = function (string $type, $record, ?string $label = null) use (&$sources) {
            if (! $record) {
                return;
            }
            $sources[] = [
                'type' => $type,
                'reference' => class_basename($record).':'.($record->ulid ?? $record->id),
                'label' => $label ?? '',
            ];
        };

        foreach ($conditions as $r) {
            $add('condition', $r, $r->condition_name);
        }
        foreach ($allergies as $r) {
            $add('allergy', $r, $r->allergen);
        }
        foreach ($currentMedications as $r) {
            $add('medication', $r, $r->medication_name);
        }
        foreach ($medicationChanges as $r) {
            $add('medication_change', $r, $r->change_type.' '.$r->effective_date?->toDateString());
        }
        foreach ($labResults as $r) {
            $add('lab_result', $r, $r->parameter_name.' '.$r->result_value.' '.$r->unit);
        }
        foreach ($vitalSigns as $r) {
            $add('vital_signs', $r, $r->measured_at?->toDateString());
        }
        foreach ($appointments as $r) {
            $add('appointment', $r, $r->title);
        }
        foreach ($admissions as $r) {
            $add('hospital_admission', $r, $r->reason);
        }
        foreach ($consultations as $r) {
            $add('consultation', $r, $r->consultation_date?->toDateString());
        }

        return [
            'title' => __('api.labels.doctor_summary_title'),
            'patient' => $patient->load(['preferredHospital', 'preferredClinic', 'contacts']),
            'age' => $patient->age,
            'date_from' => $fromDate?->toDateString(),
            'date_to' => $toDate?->toDateString(),
            'generated_at' => now()->setTimezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i:s'),
            'generated_at_iso' => now()->toIso8601String(),
            'timezone' => 'Asia/Kuala_Lumpur',
            'disclaimer' => __('api.labels.doctor_summary_disclaimer'),
            'conditions' => $conditions,
            'allergies' => $allergies,
            'current_medications' => $currentMedications,
            'medication_changes' => $medicationChanges,
            'lab_results' => $labResults,
            'vital_signs' => $vitalSigns,
            'appointments' => $appointments,
            'admissions' => $admissions,
            'consultations' => $consultations,
            'questions' => $questions,
            'sources' => $sources,
        ];
    }
}
