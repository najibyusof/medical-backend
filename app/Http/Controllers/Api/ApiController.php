<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Support\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

abstract class ApiController extends Controller
{
    protected function authorizePatient(Patient $patient, string $ability): void
    {
        Gate::forUser(request()->user())->authorize($ability, $patient);
    }

    protected function ok(mixed $data = null, ?string $message = null, int $status = 200, array $meta = []): JsonResponse
    {
        return ApiResponse::success($data, $message, $status, $meta);
    }

    protected function created(mixed $data = null, ?string $message = null): JsonResponse
    {
        return ApiResponse::created($data, $message);
    }

    protected function message(?string $message = null, int $status = 200): JsonResponse
    {
        return ApiResponse::message($message, $status);
    }

    protected function paginated(LengthAwarePaginator $paginator, ?string $message = null, array $meta = []): JsonResponse
    {
        return ApiResponse::paginated($paginator, $message, $meta);
    }

    protected function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->integer('per_page', 20)));
    }

    protected function applySort(Builder $query, Request $request, array $allowed, string $default = 'created_at'): void
    {
        $sort = (string) $request->query('sort', $default);

        if (! in_array($sort, $allowed, true)) {
            $sort = $default;
        }

        $order = strtolower((string) $request->query('order', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy($sort, $order)->orderBy('id', $order);
    }

    protected function applyDateRange(Builder $query, Request $request, string $column): void
    {
        if ($from = $request->query('date_from')) {
            $query->whereDate($column, '>=', $from);
        }

        if ($to = $request->query('date_to')) {
            $query->whereDate($column, '<=', $to);
        }
    }
}
