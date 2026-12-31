<?php

namespace App\Services;

use App\Models\AiJob;
use App\Models\AiUsageLog;
use App\Models\MedicalDocument;
use App\Models\Patient;
use App\Models\ProcessingError;
use App\Models\User;

class AiUsageService
{
    public function pricing(string $provider, string $model): array
    {
        $pricing = config("ai.pricing.{$provider}.{$model}", []);
        if (! is_array($pricing)) {
            $pricing = [];
        }

        return [
            'input_per_million' => (float) ($pricing['input_per_million'] ?? 0),
            'output_per_million' => (float) ($pricing['output_per_million'] ?? 0),
            'image' => (float) ($pricing['image'] ?? 0),
        ];
    }

    public function cost(string $provider, string $model, int $promptTokens, int $completionTokens, int $imageCount = 0): float
    {
        $rates = $this->pricing($provider, $model);
        $cost = ($promptTokens / 1000000) * $rates['input_per_million']
            + ($completionTokens / 1000000) * $rates['output_per_million']
            + ($imageCount * $rates['image']);

        return round($cost, 8);
    }

    public function estimateFromChars(string $provider, string $model, int $inputChars, int $maxOutputTokens = 1500, int $imageCount = 0): array
    {
        $promptTokens = max(1, (int) ceil($inputChars / 4));
        $completionTokens = max(0, $maxOutputTokens);
        $cost = $this->cost($provider, $model, $promptTokens, $completionTokens, $imageCount);

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'image_count' => $imageCount,
            'estimated_cost' => $cost,
        ];
    }

    public function record(
        ?AiJob $job,
        ?User $actor,
        ?Patient $patient,
        ?MedicalDocument $document,
        array $entry,
    ): AiUsageLog {
        $provider = (string) ($entry['provider'] ?? 'unknown');
        $model = (string) ($entry['model'] ?? '');
        $promptTokens = max(0, (int) ($entry['prompt_tokens'] ?? 0));
        $completionTokens = max(0, (int) ($entry['completion_tokens'] ?? 0));
        $totalTokens = max(0, (int) ($entry['total_tokens'] ?? ($promptTokens + $completionTokens)));
        $imageCount = max(0, (int) ($entry['image_count'] ?? 0));
        $cached = (bool) ($entry['cached'] ?? false);

        $actualCost = $cached ? 0.0 : (float) ($entry['actual_cost'] ?? $this->cost($provider, $model, $promptTokens, $completionTokens, $imageCount));
        $estimatedCost = $cached ? 0.0 : (float) ($entry['estimated_cost'] ?? $actualCost);

        return AiUsageLog::create([
            'ai_job_id' => $job?->id,
            'user_id' => $actor?->id,
            'patient_id' => $patient?->id,
            'medical_document_id' => $document?->id,
            'provider' => $provider,
            'model' => $model ?: null,
            'operation' => (string) ($entry['operation'] ?? 'unknown'),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'image_count' => $imageCount,
            'page_count' => max(0, (int) ($entry['page_count'] ?? 0)),
            'input_chars' => max(0, (int) ($entry['input_chars'] ?? 0)),
            'estimated_cost' => $estimatedCost,
            'actual_cost' => $actualCost,
            'currency' => (string) ($entry['currency'] ?? 'USD'),
            'cached' => $cached,
            'metadata' => $entry['metadata'] ?? null,
        ]);
    }

    public function documentUsage(?int $documentId): array
    {
        if (! $documentId) {
            return ['total_tokens' => 0, 'actual_cost' => 0.0, 'estimated_cost' => 0.0, 'image_count' => 0, 'calls' => 0];
        }

        $row = AiUsageLog::query()
            ->where('medical_document_id', $documentId)
            ->where('cached', false)
            ->selectRaw('COALESCE(SUM(total_tokens),0) as total_tokens, COALESCE(SUM(actual_cost),0) as actual_cost, COALESCE(SUM(estimated_cost),0) as estimated_cost, COALESCE(SUM(image_count),0) as image_count, COUNT(*) as calls')
            ->first();

        return [
            'total_tokens' => (int) ($row->total_tokens ?? 0),
            'actual_cost' => (float) ($row->actual_cost ?? 0),
            'estimated_cost' => (float) ($row->estimated_cost ?? 0),
            'image_count' => (int) ($row->image_count ?? 0),
            'calls' => (int) ($row->calls ?? 0),
        ];
    }

    public function summary(?Patient $patient = null, ?int $documentId = null, int $days = 30, ?array $patientIds = null): array
    {
        $since = now()->subDays(max(1, min(365, $days)));

        $usageQuery = AiUsageLog::query()->where('created_at', '>=', $since);
        $jobQuery = AiJob::query()->where('created_at', '>=', $since);
        if ($patient) {
            $usageQuery->where('patient_id', $patient->id);
            $jobQuery->where('patient_id', $patient->id);
        } elseif ($patientIds !== null) {
            $usageQuery->whereIn('patient_id', $patientIds);
            $jobQuery->whereIn('patient_id', $patientIds);
        }
        if ($documentId) {
            $usageQuery->where('medical_document_id', $documentId);
            $jobQuery->where('document_id', $documentId);
        }

        $usageRows = (clone $usageQuery)->get();
        $jobs = (clone $jobQuery)->get();

        $totals = [
            'prompt_tokens' => (int) $usageRows->sum('prompt_tokens'),
            'completion_tokens' => (int) $usageRows->sum('completion_tokens'),
            'total_tokens' => (int) $usageRows->sum('total_tokens'),
            'image_count' => (int) $usageRows->sum('image_count'),
            'page_count' => (int) $usageRows->sum('page_count'),
            'estimated_cost' => round((float) $usageRows->sum('estimated_cost'), 6),
            'actual_cost' => round((float) $usageRows->sum('actual_cost'), 6),
            'calls' => $usageRows->count(),
            'cached_calls' => $usageRows->where('cached', true)->count(),
            'jobs' => $jobs->count(),
            'completed_jobs' => $jobs->where('status', 'completed')->count(),
            'failed_jobs' => $jobs->where('status', 'failed')->count(),
            'cached_jobs' => $jobs->where('cached', true)->count(),
            'currency' => 'USD',
            'period_days' => $days,
        ];

        $group = function (string $column) use ($usageRows) {
            return $usageRows->groupBy(fn ($row) => (string) ($row->{$column} ?: 'unknown'))->map(function ($rows, $key) {
                return [
                    $key === '' ? 'unknown' : 'key' => $key,
                    'prompt_tokens' => (int) $rows->sum('prompt_tokens'),
                    'completion_tokens' => (int) $rows->sum('completion_tokens'),
                    'total_tokens' => (int) $rows->sum('total_tokens'),
                    'image_count' => (int) $rows->sum('image_count'),
                    'estimated_cost' => round((float) $rows->sum('estimated_cost'), 6),
                    'actual_cost' => round((float) $rows->sum('actual_cost'), 6),
                    'calls' => $rows->count(),
                    'cached_calls' => $rows->where('cached', true)->count(),
                ];
            })->values()->all();
        };

        $byProvider = $group('provider');
        $byModel = $group('model');
        $byOperation = $group('operation');

        $daily = $usageRows->groupBy(fn ($row) => $row->created_at?->toDateString() ?? '')
            ->map(fn ($rows, $date) => [
                'date' => $date,
                'total_tokens' => (int) $rows->sum('total_tokens'),
                'actual_cost' => round((float) $rows->sum('actual_cost'), 6),
                'calls' => $rows->count(),
            ])->filter(fn ($r) => $r['date'] !== '')->sortBy('date')->values()->all();

        $recent = (clone $usageQuery)->orderByDesc('id')->limit(20)->get()->map(fn (AiUsageLog $log) => [
            'id' => $log->id,
            'provider' => $log->provider,
            'model' => $log->model,
            'operation' => $log->operation,
            'prompt_tokens' => $log->prompt_tokens,
            'completion_tokens' => $log->completion_tokens,
            'total_tokens' => $log->total_tokens,
            'image_count' => $log->image_count,
            'page_count' => $log->page_count,
            'estimated_cost' => round((float) $log->estimated_cost, 6),
            'actual_cost' => round((float) $log->actual_cost, 6),
            'currency' => $log->currency,
            'cached' => $log->cached,
            'created_at' => $log->created_at?->toIso8601String(),
        ])->all();

        $recentJobs = (clone $jobQuery)->orderByDesc('id')->limit(10)->get()->map(fn (AiJob $job) => [
            'id' => $job->ulid,
            'type' => $job->type,
            'status' => $job->status,
            'document_id' => $job->document_id,
            'document_type' => $job->document_type,
            'strategy' => $job->strategy,
            'provider' => $job->provider,
            'model' => $job->model,
            'page_count' => $job->page_count,
            'cached' => $job->cached,
            'estimated_cost' => $job->estimated_cost,
            'actual_cost' => $job->actual_cost,
            'currency' => $job->currency,
            'error_code' => $job->error_code,
            'error_message' => $job->error_message,
            'attempt' => $job->attempt,
            'created_at' => $job->created_at?->toIso8601String(),
            'completed_at' => $job->completed_at?->toIso8601String(),
        ])->all();

        $errorsQuery = ProcessingError::query()->where('created_at', '>=', $since)->orderByDesc('id')->limit(10);
        if ($patient) {
            $errorsQuery->where('patient_id', $patient->id);
        } elseif ($patientIds !== null) {
            $errorsQuery->whereIn('patient_id', $patientIds);
        }
        if ($documentId) {
            $errorsQuery->where('medical_document_id', $documentId);
        }
        $recentErrors = $errorsQuery->get()->map(fn (ProcessingError $error) => [
            'id' => $error->id,
            'stage' => $error->stage,
            'error_code' => $error->error_code,
            'message' => $error->message,
            'attempt' => $error->attempt,
            'retryable' => $error->retryable,
            'resolved' => $error->resolved_at !== null,
            'created_at' => $error->created_at?->toIso8601String(),
        ])->all();

        return [
            'totals' => $totals,
            'by_provider' => $byProvider,
            'by_model' => $byModel,
            'by_operation' => $byOperation,
            'daily' => $daily,
            'recent_usage' => $recent,
            'recent_jobs' => $recentJobs,
            'recent_errors' => $recentErrors,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
