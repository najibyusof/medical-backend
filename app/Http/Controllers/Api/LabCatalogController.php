<?php

namespace App\Http\Controllers\Api;

use App\Models\LabCategory;
use App\Models\LabTestCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LabCatalogController extends ApiController
{
    public function categories(): JsonResponse
    {
        return $this->ok(LabCategory::withCount('tests')->orderBy('sort_order')->orderBy('name')->get());
    }

    public function tests(Request $request): JsonResponse
    {
        $query = LabTestCatalog::query()->where('active', true)->with('category')->orderBy('name');

        if ($categoryId = $request->query('category_id')) {
            $query->where('lab_category_id', (int) $categoryId);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('code', 'like', '%'.$search.'%');
            });
        }

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }
}
