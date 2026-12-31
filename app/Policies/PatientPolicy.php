<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;
use App\Services\PatientAccessService;

class PatientPolicy
{
    public function __construct(protected PatientAccessService $access) {}

    public function view(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'view');
    }

    public function viewDocuments(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'viewDocuments');
    }

    public function downloadDocument(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'downloadDocument');
    }

    public function generateSummary(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'generateSummary');
    }

    public function useAi(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'useAi');
    }

    public function createRecord(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'createRecord');
    }

    public function updateRecord(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'updateRecord');
    }

    public function verifyRecord(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'verifyRecord');
    }

    public function deleteRecord(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'deleteRecord');
    }

    public function uploadDocument(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'uploadDocument');
    }

    public function runAi(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'runAi');
    }

    public function applyExtraction(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'applyExtraction');
    }

    public function manageAccess(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'manageAccess');
    }

    public function update(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'managePatient');
    }

    public function managePatient(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'managePatient');
    }

    public function delete(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'managePatient');
    }

    public function viewAudit(User $user, Patient $patient): bool
    {
        return $this->access->can($user, $patient, 'viewAudit');
    }
}
