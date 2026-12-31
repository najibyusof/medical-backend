<?php

use App\Http\Controllers\Api\AdverseReactionController;
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AllergyController;
use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClinicController;
use App\Http\Controllers\Api\ClinicalReferenceRangeController;
use App\Http\Controllers\Api\ConsultationNoteController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\DoctorSummaryController;
use App\Http\Controllers\Api\DocumentCategoryController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\FollowUpActionController;
use App\Http\Controllers\Api\HealthMeasurementController;
use App\Http\Controllers\Api\HospitalAdmissionController;
use App\Http\Controllers\Api\HospitalController;
use App\Http\Controllers\Api\LabCatalogController;
use App\Http\Controllers\Api\LabReportController;
use App\Http\Controllers\Api\LabResultController;
use App\Http\Controllers\Api\MedicalConditionController;
use App\Http\Controllers\Api\MedicalHistoryController;
use App\Http\Controllers\Api\MedicalProcedureController;
use App\Http\Controllers\Api\MedicationCatalogController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PatientAccessController;
use App\Http\Controllers\Api\PatientContactController;
use App\Http\Controllers\Api\PatientConsentController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\PatientMedicationController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TimelineController;
use App\Http\Controllers\Api\TreatmentPlanController;
use App\Http\Controllers\Api\TreatmentRecordController;
use App\Http\Controllers\Api\VitalSignController;
use App\Http\Controllers\Api\FamilyController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public auth endpoints
|--------------------------------------------------------------------------
*/
Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

/*
|--------------------------------------------------------------------------
| Authenticated API
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'active', 'locale', 'throttle:api'])->group(function () {

    // ---------- Auth & devices ----------
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/refresh', [AuthController::class, 'refresh']);
    Route::put('auth/password', [AuthController::class, 'changePassword']);
    Route::get('auth/devices', [AuthController::class, 'devices']);
    Route::delete('auth/devices/{device}', [AuthController::class, 'revokeDevice']);
    Route::get('users/search', [AuthController::class, 'searchUsers']);

    // ---------- Families ----------
    Route::get('families', [FamilyController::class, 'index']);
    Route::post('families', [FamilyController::class, 'store']);
    Route::get('families/{family}', [FamilyController::class, 'show']);
    Route::put('families/{family}', [FamilyController::class, 'update']);
    Route::get('families/{family}/members', [FamilyController::class, 'members']);
    Route::put('families/{family}/members/{member}', [FamilyController::class, 'updateMember']);
    Route::delete('families/{family}/members/{member}', [FamilyController::class, 'removeMember']);
    Route::get('families/{family}/invitations', [FamilyController::class, 'invitations']);
    Route::post('families/{family}/invitations', [FamilyController::class, 'invite']);
    Route::delete('families/{family}/invitations/{invitation}', [FamilyController::class, 'revokeInvitation']);
    Route::post('invitations/accept', [FamilyController::class, 'acceptInvitation']);
    Route::post('families/{family}/ownership-transfer', [FamilyController::class, 'transferOwnership']);
    Route::get('families/{family}/owner-recovery', [FamilyController::class, 'recoveryRequests']);
    Route::post('families/{family}/owner-recovery', [FamilyController::class, 'requestRecovery']);
    Route::post('owner-recovery/{recoveryRequest}/approve', [FamilyController::class, 'approveRecovery']);
    Route::post('owner-recovery/{recoveryRequest}/reject', [FamilyController::class, 'rejectRecovery']);

    // ---------- Patients & access ----------
    Route::get('patients', [PatientController::class, 'index']);
    Route::post('patients', [PatientController::class, 'store']);
    Route::get('patients/{patient}', [PatientController::class, 'show']);
    Route::put('patients/{patient}', [PatientController::class, 'update']);
    Route::delete('patients/{patient}', [PatientController::class, 'destroy']);
    Route::get('patients/{patient}/dashboard', [PatientController::class, 'dashboard']);
    Route::get('patients/{patient}/contacts', [PatientContactController::class, 'index']);
    Route::post('patients/{patient}/contacts', [PatientContactController::class, 'store']);
    Route::put('patients/{patient}/contacts/{contact}', [PatientContactController::class, 'update']);
    Route::delete('patients/{patient}/contacts/{contact}', [PatientContactController::class, 'destroy']);
    Route::get('patients/{patient}/consents', [PatientConsentController::class, 'index']);
    Route::post('patients/{patient}/consents', [PatientConsentController::class, 'store']);
    Route::get('patients/{patient}/access', [PatientAccessController::class, 'index']);
    Route::post('patients/{patient}/access', [PatientAccessController::class, 'store']);
    Route::put('patients/{patient}/access/{user}', [PatientAccessController::class, 'update']);
    Route::delete('patients/{patient}/access/{user}', [PatientAccessController::class, 'destroy']);

    // ---------- Medical records ----------
    Route::get('patients/{patient}/medical-history', [MedicalHistoryController::class, 'index']);
    Route::post('patients/{patient}/medical-history', [MedicalHistoryController::class, 'store']);
    Route::get('medical-history/{medicalHistory}', [MedicalHistoryController::class, 'show']);
    Route::put('medical-history/{medicalHistory}', [MedicalHistoryController::class, 'update']);
    Route::delete('medical-history/{medicalHistory}', [MedicalHistoryController::class, 'destroy']);

    Route::get('patients/{patient}/conditions', [MedicalConditionController::class, 'index']);
    Route::post('patients/{patient}/conditions', [MedicalConditionController::class, 'store']);
    Route::get('conditions/{medicalCondition}', [MedicalConditionController::class, 'show']);
    Route::put('conditions/{medicalCondition}', [MedicalConditionController::class, 'update']);
    Route::delete('conditions/{medicalCondition}', [MedicalConditionController::class, 'destroy']);
    Route::post('conditions/{medicalCondition}/verify', [MedicalConditionController::class, 'verify']);

    Route::get('patients/{patient}/allergies', [AllergyController::class, 'index']);
    Route::post('patients/{patient}/allergies', [AllergyController::class, 'store']);
    Route::get('allergies/{allergy}', [AllergyController::class, 'show']);
    Route::put('allergies/{allergy}', [AllergyController::class, 'update']);
    Route::delete('allergies/{allergy}', [AllergyController::class, 'destroy']);

    Route::get('patients/{patient}/procedures', [MedicalProcedureController::class, 'index']);
    Route::post('patients/{patient}/procedures', [MedicalProcedureController::class, 'store']);
    Route::get('procedures/{medicalProcedure}', [MedicalProcedureController::class, 'show']);
    Route::put('procedures/{medicalProcedure}', [MedicalProcedureController::class, 'update']);
    Route::delete('procedures/{medicalProcedure}', [MedicalProcedureController::class, 'destroy']);

    Route::get('patients/{patient}/admissions', [HospitalAdmissionController::class, 'index']);
    Route::post('patients/{patient}/admissions', [HospitalAdmissionController::class, 'store']);
    Route::get('admissions/{hospitalAdmission}', [HospitalAdmissionController::class, 'show']);
    Route::put('admissions/{hospitalAdmission}', [HospitalAdmissionController::class, 'update']);
    Route::delete('admissions/{hospitalAdmission}', [HospitalAdmissionController::class, 'destroy']);

    Route::get('patients/{patient}/consultations', [ConsultationNoteController::class, 'index']);
    Route::post('patients/{patient}/consultations', [ConsultationNoteController::class, 'store']);
    Route::get('consultations/{consultationNote}', [ConsultationNoteController::class, 'show']);
    Route::put('consultations/{consultationNote}', [ConsultationNoteController::class, 'update']);
    Route::delete('consultations/{consultationNote}', [ConsultationNoteController::class, 'destroy']);

    Route::get('patients/{patient}/follow-ups', [FollowUpActionController::class, 'index']);
    Route::post('patients/{patient}/follow-ups', [FollowUpActionController::class, 'store']);
    Route::put('follow-ups/{followUp}', [FollowUpActionController::class, 'update']);
    Route::delete('follow-ups/{followUp}', [FollowUpActionController::class, 'destroy']);

    // ---------- Medication ----------
    Route::get('medication-catalog', [MedicationCatalogController::class, 'index']);
    Route::post('medication-catalog', [MedicationCatalogController::class, 'store']);
    Route::get('patients/{patient}/medications', [PatientMedicationController::class, 'index']);
    Route::post('patients/{patient}/medications', [PatientMedicationController::class, 'store']);
    Route::get('medications/{patientMedication}', [PatientMedicationController::class, 'show']);
    Route::put('medications/{patientMedication}', [PatientMedicationController::class, 'update']);
    Route::delete('medications/{patientMedication}', [PatientMedicationController::class, 'destroy']);
    Route::get('medications/{patientMedication}/history', [PatientMedicationController::class, 'history']);
    Route::post('medications/{patientMedication}/changes', [PatientMedicationController::class, 'change']);
    Route::post('medications/{patientMedication}/discontinue', [PatientMedicationController::class, 'discontinue']);
    Route::get('medications/{patientMedication}/schedules', [PatientMedicationController::class, 'schedules']);
    Route::post('medications/{patientMedication}/schedules', [PatientMedicationController::class, 'storeSchedule']);
    Route::delete('medication-schedules/{schedule}', [PatientMedicationController::class, 'destroySchedule']);
    Route::get('medications/{patientMedication}/administrations', [PatientMedicationController::class, 'administrations']);
    Route::post('medications/{patientMedication}/administrations', [PatientMedicationController::class, 'storeAdministration']);
    Route::get('patients/{patient}/adverse-reactions', [AdverseReactionController::class, 'index']);
    Route::post('patients/{patient}/adverse-reactions', [AdverseReactionController::class, 'store']);
    Route::get('adverse-reactions/{adverseReaction}', [AdverseReactionController::class, 'show']);
    Route::put('adverse-reactions/{adverseReaction}', [AdverseReactionController::class, 'update']);
    Route::delete('adverse-reactions/{adverseReaction}', [AdverseReactionController::class, 'destroy']);

    // ---------- Reference data ----------
    Route::get('hospitals', [HospitalController::class, 'index']);
    Route::post('hospitals', [HospitalController::class, 'store']);
    Route::put('hospitals/{hospital}', [HospitalController::class, 'update']);
    Route::delete('hospitals/{hospital}', [HospitalController::class, 'destroy']);
    Route::get('clinics', [ClinicController::class, 'index']);
    Route::post('clinics', [ClinicController::class, 'store']);
    Route::put('clinics/{clinic}', [ClinicController::class, 'update']);
    Route::delete('clinics/{clinic}', [ClinicController::class, 'destroy']);
    Route::get('doctors', [DoctorController::class, 'index']);
    Route::post('doctors', [DoctorController::class, 'store']);
    Route::put('doctors/{doctor}', [DoctorController::class, 'update']);
    Route::delete('doctors/{doctor}', [DoctorController::class, 'destroy']);

    // ---------- Appointments & treatment ----------
    Route::get('patients/{patient}/appointments', [AppointmentController::class, 'index']);
    Route::post('patients/{patient}/appointments', [AppointmentController::class, 'store']);
    Route::get('appointments/{appointment}', [AppointmentController::class, 'show']);
    Route::put('appointments/{appointment}', [AppointmentController::class, 'update']);
    Route::delete('appointments/{appointment}', [AppointmentController::class, 'destroy']);
    Route::post('appointments/{appointment}/procedures', [AppointmentController::class, 'storeProcedure']);
    Route::delete('appointment-procedures/{procedure}', [AppointmentController::class, 'destroyProcedure']);

    Route::get('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'index']);
    Route::post('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'store']);
    Route::get('treatment-plans/{treatmentPlan}', [TreatmentPlanController::class, 'show']);
    Route::put('treatment-plans/{treatmentPlan}', [TreatmentPlanController::class, 'update']);
    Route::delete('treatment-plans/{treatmentPlan}', [TreatmentPlanController::class, 'destroy']);

    Route::get('patients/{patient}/treatment-records', [TreatmentRecordController::class, 'index']);
    Route::post('patients/{patient}/treatment-records', [TreatmentRecordController::class, 'store']);
    Route::get('treatment-records/{treatmentRecord}', [TreatmentRecordController::class, 'show']);
    Route::put('treatment-records/{treatmentRecord}', [TreatmentRecordController::class, 'update']);
    Route::delete('treatment-records/{treatmentRecord}', [TreatmentRecordController::class, 'destroy']);

    // ---------- Documents ----------
    Route::get('document-categories', [DocumentCategoryController::class, 'index']);
    Route::get('patients/{patient}/documents', [DocumentController::class, 'index']);
    Route::post('patients/{patient}/documents', [DocumentController::class, 'store']);
    Route::get('documents/{document}', [DocumentController::class, 'show']);
    Route::put('documents/{document}', [DocumentController::class, 'update']);
    Route::delete('documents/{document}', [DocumentController::class, 'destroy']);
    Route::get('documents/{document}/versions', [DocumentController::class, 'versions']);
    Route::post('documents/{document}/versions', [DocumentController::class, 'storeVersion']);
    Route::get('documents/{document}/preview', [DocumentController::class, 'preview']);
    Route::get('documents/{document}/download', [DocumentController::class, 'download']);
    Route::get('documents/{document}/versions/{version}/download', [DocumentController::class, 'downloadVersion']);
    Route::get('documents/{document}/records', [DocumentController::class, 'records']);
    Route::get('documents/{document}/processing', [DocumentController::class, 'processing']);
    Route::post('documents/{document}/ocr', [AiController::class, 'ocr']);

    // ---------- Laboratory ----------
    Route::get('lab-categories', [LabCatalogController::class, 'categories']);
    Route::get('lab-test-catalog', [LabCatalogController::class, 'tests']);
    Route::get('patients/{patient}/lab-reports', [LabReportController::class, 'index']);
    Route::post('patients/{patient}/lab-reports', [LabReportController::class, 'store']);
    Route::get('lab-reports/{labReport}', [LabReportController::class, 'show']);
    Route::put('lab-reports/{labReport}', [LabReportController::class, 'update']);
    Route::delete('lab-reports/{labReport}', [LabReportController::class, 'destroy']);
    Route::get('lab-reports/{labReport}/results', [LabReportController::class, 'results']);
    Route::post('lab-reports/{labReport}/results', [LabReportController::class, 'storeResult']);
    Route::put('lab-results/{labResult}', [LabResultController::class, 'update']);
    Route::delete('lab-results/{labResult}', [LabResultController::class, 'destroy']);
    Route::post('lab-results/{labResult}/corrections', [LabResultController::class, 'correct']);
    Route::get('patients/{patient}/lab-comparison', [LabReportController::class, 'comparison']);

    // ---------- Vital signs ----------
    Route::get('patients/{patient}/vital-signs', [VitalSignController::class, 'index']);
    Route::post('patients/{patient}/vital-signs', [VitalSignController::class, 'store']);
    Route::get('patients/{patient}/vital-signs/trends', [VitalSignController::class, 'trends']);
    Route::get('vital-signs/{vitalSign}', [VitalSignController::class, 'show']);
    Route::put('vital-signs/{vitalSign}', [VitalSignController::class, 'update']);
    Route::delete('vital-signs/{vitalSign}', [VitalSignController::class, 'destroy']);
    Route::get('patients/{patient}/measurements', [HealthMeasurementController::class, 'index']);
    Route::post('patients/{patient}/measurements', [HealthMeasurementController::class, 'store']);
    Route::delete('measurements/{measurement}', [HealthMeasurementController::class, 'destroy']);
    Route::get('clinical-reference-ranges', [ClinicalReferenceRangeController::class, 'index']);
    Route::put('clinical-reference-ranges/{range}', [ClinicalReferenceRangeController::class, 'update']);

    // ---------- Timeline & summary ----------
    Route::get('patients/{patient}/medical-timeline', [TimelineController::class, 'index']);
    Route::get('patients/{patient}/doctor-summary', [DoctorSummaryController::class, 'show']);

    // ---------- AI ----------
    Route::post('ai/ocr', [AiController::class, 'ocr']);
    Route::get('ai/jobs', [AiController::class, 'jobs']);
    Route::get('ai/jobs/{aiJob}', [AiController::class, 'showJob']);
    Route::post('ai/jobs/{aiJob}/retry', [AiController::class, 'retryJob']);
    Route::get('ai/usage', [AiController::class, 'usage']);
    Route::get('ai/options', [AiController::class, 'options']);
    Route::get('ai/extractions/{aiExtraction}', [AiController::class, 'showExtraction']);
    Route::post('ai/extractions/{aiExtraction}/verify', [AiController::class, 'verifyExtraction']);
    Route::post('ai/extractions/{aiExtraction}/reject', [AiController::class, 'rejectExtraction']);
    Route::post('ai/summaries', [AiController::class, 'summarize']);
    Route::get('ai/summaries', [AiController::class, 'summaries']);
    Route::post('ai/summaries/{aiSummary}/accept', [AiController::class, 'acceptSummary']);
    Route::post('ai/summaries/{aiSummary}/reject', [AiController::class, 'rejectSummary']);
    Route::post('ai/comparisons', [AiController::class, 'compare']);
    Route::get('ai/comparisons/{aiComparison}', [AiController::class, 'showComparison']);
    Route::post('ai/doctor-questions', [AiController::class, 'questions']);
    Route::get('ai/question-sets', [AiController::class, 'questionSets']);

    // ---------- Offline sync ----------
    Route::get('sync/bootstrap', [SyncController::class, 'bootstrap']);
    Route::get('sync/changes', [SyncController::class, 'changes']);
    Route::post('sync/acknowledge', [SyncController::class, 'acknowledge']);

    // ---------- System ----------
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::get('audit-logs', [AuditLogController::class, 'index']);
    Route::get('settings', [SettingsController::class, 'index']);
    Route::put('settings/profile', [SettingsController::class, 'updateProfile']);
    Route::get('system-settings', [SettingsController::class, 'systemSettings']);
    Route::put('system-settings', [SettingsController::class, 'updateSystemSettings'])->middleware('permission:system.manage');
});
