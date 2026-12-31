<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

class GenerateOpenApi extends Command
{
    protected $signature = 'openapi:generate {--output=public/openapi.yaml}';

    protected $description = 'Generate the OpenAPI 3.0 specification from the registered API routes';

    public function handle(): int
    {
        $paths = [];
        $tags = [];
        $skipped = ['HEAD', 'OPTIONS'];

        /** @var Route $route */
        foreach (RouteFacade::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $path = '/'.substr($uri, strlen('api/v1'));
            $action = $route->getActionName();
            $controller = class_basename(Str::before($action, '@'));
            $methodName = Str::after($action, '@');
            $middleware = implode(',', $route->gatherMiddleware());
            $authenticated = str_contains($middleware, 'auth:sanctum');

            foreach ($route->methods() as $method) {
                if (in_array($method, $skipped, true)) {
                    continue;
                }

                $segments = explode('/', trim($path, '/'));
                $tag = $this->tagFor($segments);
                $tags[$tag] = $tags[$tag] ?? $this->tagDescription($tag);

                $parameters = [];
                if (preg_match_all('/\{([^}]+)\}/', $path, $m)) {
                    foreach ($m[1] as $param) {
                        $parameters[] = [
                            'name' => $param,
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string'],
                            'description' => 'Public ULID (or numeric id for reference data) of the '.$param,
                        ];
                    }
                }

                $operation = [
                    'tags' => [$tag],
                    'summary' => $this->summary($method, $methodName, $controller),
                    'operationId' => lcfirst($controller).'_'.$methodName.'_'.substr(md5($method.$path), 0, 6),
                    'parameters' => $parameters,
                ];

                if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                    $operation['requestBody'] = [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => ['type' => 'object'],
                            ],
                            'multipart/form-data' => [
                                'schema' => ['type' => 'object'],
                            ],
                        ],
                    ];
                    if (str_contains($middleware, 'throttle:login') || str_contains($uri, 'auth/register')) {
                        $operation['security'] = [];
                    }
                } elseif ($authenticated) {
                    $operation['security'] = [['bearerAuth' => []]];
                }

                $operation['responses'] = $this->responses($method, $controller, $methodName, $authenticated);

                $paths[$path][strtolower($method)] = $operation;
            }
        }

        ksort($paths);
        $tagList = [];
        foreach ($tags as $name => $description) {
            $tagList[] = ['name' => $name, 'description' => $description];
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'MyFamily Health API',
                'version' => '1.0.0',
                'description' => 'REST API for the MyFamily Health family medical records management system. '
                    .'All endpoints are versioned under /api/v1. Authentication uses Laravel Sanctum bearer tokens. '
                    .'Access is enforced on the backend with family membership and patient-level roles (admin, editor, viewer).',
                'contact' => ['name' => 'MyFamily Health'],
            ],
            'servers' => [
                ['url' => 'https://api.example.com/api/v1', 'description' => 'Production'],
                ['url' => 'http://127.0.0.1:8077/api/v1', 'description' => 'Local development'],
            ],
            'tags' => $tagList,
            'security' => [['bearerAuth' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'Sanctum token'],
                ],
                'schemas' => $this->schemas(),
            ],
        ];

        $output = base_path($this->option('output'));
        @mkdir(dirname($output), 0775, true);
        file_put_contents($output, "# Generated by `php artisan openapi:generate`. Do not edit by hand.\n".Yaml::dump($spec, 4, 2));

        $this->info('OpenAPI specification written to '.$output.' with '.count($paths).' paths.');

        return self::SUCCESS;
    }

    protected function tagFor(array $segments): string
    {
        $map = [
            'auth' => 'Authentication',
            'families' => 'Families',
            'invitations' => 'Families',
            'owner-recovery' => 'Families',
            'patients' => 'Patients',
            'conditions' => 'Medical records',
            'medical-history' => 'Medical records',
            'allergies' => 'Medical records',
            'procedures' => 'Medical records',
            'admissions' => 'Medical records',
            'consultations' => 'Medical records',
            'follow-ups' => 'Medical records',
            'medications' => 'Medications',
            'medication-catalog' => 'Medications',
            'medication-schedules' => 'Medications',
            'adverse-reactions' => 'Medications',
            'appointments' => 'Appointments',
            'appointment-procedures' => 'Appointments',
            'treatment-plans' => 'Appointments',
            'treatment-records' => 'Appointments',
            'hospitals' => 'Reference data',
            'clinics' => 'Reference data',
            'doctors' => 'Reference data',
            'documents' => 'Documents',
            'document-categories' => 'Documents',
            'lab-categories' => 'Laboratory',
            'lab-test-catalog' => 'Laboratory',
            'lab-reports' => 'Laboratory',
            'lab-results' => 'Laboratory',
            'vital-signs' => 'Vital signs',
            'measurements' => 'Vital signs',
            'clinical-reference-ranges' => 'Vital signs',
            'ai' => 'AI',
            'sync' => 'Offline sync',
            'notifications' => 'System',
            'audit-logs' => 'System',
            'settings' => 'System',
            'system-settings' => 'System',
            'users' => 'Authentication',
        ];

        return $map[$segments[0]] ?? 'Other';
    }

    protected function tagDescription(string $tag): string
    {
        return [
            'Authentication' => 'Registration, login, logout, token refresh, password recovery and device sessions.',
            'Families' => 'Family membership, invitations, ownership transfer and owner recovery.',
            'Patients' => 'Patient profiles, contacts, consents, dashboard and patient-level access control.',
            'Medical records' => 'Medical history, conditions, allergies, procedures, admissions, consultation notes and follow-ups.',
            'Medications' => 'Medication records, dosage history, schedules, administrations and adverse reactions.',
            'Appointments' => 'Appointments, procedures, treatment plans and treatment records.',
            'Reference data' => 'Hospitals, clinics and doctors (global or family-scoped).',
            'Documents' => 'Private medical documents, versions, preview, download and OCR trigger.',
            'Laboratory' => 'Laboratory reports, results, corrections and historical comparison.',
            'Vital signs' => 'Vital signs, trends, extra health measurements and clinical reference ranges.',
            'AI' => 'OCR extraction, verification workflow, health summaries, lab comparisons and suggested doctor questions.',
            'Offline sync' => 'Incremental, authorization-filtered synchronization for the mobile offline cache.',
            'System' => 'Notifications, audit logs, profile settings and system settings.',
            'Other' => 'Other endpoints.',
        ][$tag] ?? $tag;
    }

    protected function summary(string $method, string $methodName, string $controller): string
    {
        $resource = trim(Str::headline(Str::replaceLast('Controller', '', $controller)));

        $special = [
            'index' => 'List '.Str::plural(lcfirst($resource)),
            'store' => 'Create '.Str::lower($resource),
            'show' => 'Get '.Str::lower($resource).' details',
            'update' => 'Update '.Str::lower($resource),
            'destroy' => 'Delete '.Str::lower($resource),
            'me' => 'Get the authenticated user profile',
            'login' => 'Log in and issue a token',
            'logout' => 'Log out the current device and revoke its token',
            'refresh' => 'Rotate the current bearer token',
            'register' => 'Register a new user account',
            'forgotPassword' => 'Request a password reset link',
            'resetPassword' => 'Reset a password with a valid token',
            'changePassword' => 'Change the current user password',
            'devices' => 'List devices and sessions',
            'revokeDevice' => 'Revoke a device and its tokens',
            'searchUsers' => 'Search users by name or email',
            'bootstrap' => 'Download the authorized offline bundle',
            'changes' => 'Download incremental changes since a sync version',
            'acknowledge' => 'Acknowledge a completed synchronization',
            'verify' => 'Mark a record as verified',
            'correct' => 'Correct a laboratory result and keep the original value',
            'comparison' => 'Compare historical laboratory parameters',
            'trends' => 'Get vital sign trends',
            'preview' => 'Preview a document inline (audited)',
            'download' => 'Download a document (audited)',
            'downloadVersion' => 'Download a specific document version (audited)',
            'storeVersion' => 'Upload a new document version',
            'verifyExtraction' => 'Confirm an OCR extraction and save selected records',
            'rejectExtraction' => 'Reject an OCR extraction',
            'summarize' => 'Generate an AI health summary',
            'compare' => 'Generate an AI laboratory comparison',
            'questions' => 'Generate suggested doctor questions',
        ];

        if (isset($special[$methodName])) {
            return $special[$methodName];
        }

        return $method.' '.trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $methodName)).' ('.$resource.')';
    }

    protected function responses(string $method, string $controller, string $methodName, bool $authenticated): array
    {
        $successCode = in_array($method, ['POST'], true) ? '201' : '200';

        if (in_array($methodName, ['logout', 'destroy', 'revokeDevice', 'revokeInvitation', 'removeMember', 'rejectExtraction'], true)) {
            $successCode = '200';
        }

        $responses = [
            $successCode => [
                'description' => 'Successful response',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/SuccessEnvelope']]],
            ],
            '401' => ['description' => 'Unauthenticated', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '403' => ['description' => 'Forbidden (not a family member, no patient access or insufficient role)', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '404' => ['description' => 'Resource not found', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '422' => ['description' => 'Validation error', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ValidationError']]]],
            '429' => ['description' => 'Rate limit exceeded', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
        ];

        if (in_array($methodName, ['preview', 'download', 'downloadVersion'], true)) {
            $responses[$successCode] = [
                'description' => 'Private file stream',
                'content' => ['application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
            ];
        }

        if ($methodName === 'show' && $controller === 'DoctorSummaryController') {
            $responses[$successCode] = [
                'description' => 'PDF stream when format=pdf (default), JSON summary when format=json',
                'content' => [
                    'application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']],
                    'application/json' => ['schema' => ['$ref' => '#/components/schemas/SuccessEnvelope']],
                ],
            ];
            $responses = array_merge($responses, [
                '404' => $responses['404'],
            ]);
        }

        if (! $authenticated) {
            unset($responses['401']);
        }

        return $responses;
    }

    protected function schemas(): array
    {
        $envelope = fn (array $data) => [
            'type' => 'object',
            'properties' => [
                'success' => ['type' => 'boolean', 'example' => true],
                'message' => ['type' => 'string'],
                'data' => $data,
                'meta' => ['$ref' => '#/components/schemas/PaginationMeta'],
            ],
        ];

        return [
            'SuccessEnvelope' => $envelope(['type' => 'object', 'description' => 'Endpoint-specific payload; external references use ULIDs']),
            'ErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string'],
                    'errors' => ['type' => 'object', 'nullable' => true],
                ],
            ],
            'ValidationError' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string', 'example' => 'The given data was invalid.'],
                    'errors' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ],
            'PaginationMeta' => [
                'type' => 'object',
                'properties' => [
                    'current_page' => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                    'total' => ['type' => 'integer'],
                    'last_page' => ['type' => 'integer'],
                ],
            ],
            'User' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'ULID'],
                    'name' => ['type' => 'string'],
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'phone' => ['type' => 'string', 'nullable' => true],
                    'locale' => ['type' => 'string', 'enum' => ['en', 'ms']],
                    'status' => ['type' => 'string', 'enum' => ['active', 'suspended']],
                ],
            ],
            'Family' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'nullable' => true],
                    'timezone' => ['type' => 'string', 'example' => 'Asia/Kuala_Lumpur'],
                    'my_role' => ['type' => 'string', 'enum' => ['owner', 'admin', 'member']],
                ],
            ],
            'Patient' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'family_id' => ['type' => 'string'],
                    'patient_code' => ['type' => 'string', 'example' => 'PT-0001'],
                    'full_name' => ['type' => 'string'],
                    'identity_number_masked' => ['type' => 'string', 'nullable' => true],
                    'date_of_birth' => ['type' => 'string', 'format' => 'date'],
                    'gender' => ['type' => 'string'],
                    'blood_group' => ['type' => 'string', 'nullable' => true],
                    'my_role' => ['type' => 'string', 'nullable' => true, 'enum' => ['admin', 'editor', 'viewer']],
                ],
            ],
            'ClinicalRecord' => [
                'type' => 'object',
                'description' => 'Common fields of patient-scoped clinical records',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'patient_id' => ['type' => 'string'],
                    'verification_status' => ['type' => 'string', 'enum' => ['unverified', 'verified', 'corrected']],
                    'source' => ['type' => 'string', 'enum' => ['family', 'clinician', 'document']],
                    'created_by' => ['type' => 'string'],
                ],
            ],
            'Medication' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'medication_name' => ['type' => 'string'],
                    'current_dosage' => ['type' => 'string'],
                    'unit' => ['type' => 'string'],
                    'frequency' => ['type' => 'string', 'nullable' => true],
                    'status' => ['type' => 'string', 'enum' => ['active', 'discontinued', 'completed', 'on_hold']],
                    'dates' => ['type' => 'object', 'description' => 'Dosage versions; earlier versions are never overwritten'],
                ],
            ],
            'Appointment' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'title' => ['type' => 'string'],
                    'appointment_date' => ['type' => 'string', 'format' => 'date'],
                    'start_time' => ['type' => 'string', 'nullable' => true],
                    'status' => ['type' => 'string', 'enum' => ['scheduled', 'confirmed', 'completed', 'cancelled', 'missed']],
                ],
            ],
            'LabReport' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'laboratory_name' => ['type' => 'string'],
                    'report_date' => ['type' => 'string', 'format' => 'date'],
                    'results' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LabResult']],
                ],
            ],
            'LabResult' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'parameter_name' => ['type' => 'string'],
                    'parameter_code' => ['type' => 'string', 'nullable' => true],
                    'result_value' => ['type' => 'string'],
                    'unit' => ['type' => 'string', 'nullable' => true],
                    'flag' => ['type' => 'string', 'enum' => ['low', 'normal', 'high', 'abnormal', 'unknown']],
                    'verification_status' => ['type' => 'string', 'enum' => ['unverified', 'verified', 'corrected']],
                ],
            ],
            'VitalSign' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'measured_at' => ['type' => 'string', 'format' => 'date-time'],
                    'systolic' => ['type' => 'integer', 'nullable' => true],
                    'diastolic' => ['type' => 'integer', 'nullable' => true],
                    'heart_rate' => ['type' => 'integer', 'nullable' => true],
                    'blood_glucose' => ['type' => 'number', 'nullable' => true],
                    'weight_kg' => ['type' => 'number', 'nullable' => true],
                    'height_cm' => ['type' => 'number', 'nullable' => true],
                    'temperature_c' => ['type' => 'number', 'nullable' => true],
                    'spo2' => ['type' => 'integer', 'nullable' => true],
                    'bmi' => ['type' => 'number', 'nullable' => true],
                    'abnormal_flags' => ['type' => 'array', 'items' => ['type' => 'object']],
                ],
            ],
            'Document' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'title' => ['type' => 'string'],
                    'document_category_id' => ['type' => 'string'],
                    'document_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'current_version' => ['$ref' => '#/components/schemas/DocumentVersion'],
                ],
            ],
            'DocumentVersion' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'version_number' => ['type' => 'integer'],
                    'original_filename' => ['type' => 'string'],
                    'mime_type' => ['type' => 'string'],
                    'size_bytes' => ['type' => 'integer'],
                    'checksum_sha256' => ['type' => 'string'],
                ],
            ],
            'AiOutput' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'ai_generated' => ['type' => 'boolean', 'example' => true],
                    'provider' => ['type' => 'string'],
                    'model' => ['type' => 'string', 'nullable' => true],
                    'generated_at' => ['type' => 'string', 'format' => 'date-time'],
                    'disclaimer' => ['type' => 'string'],
                    'source_references' => ['type' => 'array', 'items' => ['type' => 'object']],
                ],
            ],
            'SyncBundle' => [
                'type' => 'object',
                'properties' => [
                    'sync_version' => ['type' => 'string', 'format' => 'date-time'],
                    'cache_ttl_hours' => ['type' => 'integer', 'example' => 72],
                    'reauth_hours' => ['type' => 'integer', 'example' => 168],
                    'patients' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Authorized patients only, with records, removed ids and my_role'],
                    'revoked_patient_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ];
    }
}
