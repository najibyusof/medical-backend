<?php

namespace App\Http\Controllers\Api;

use App\Models\DocumentCategory;
use Illuminate\Http\JsonResponse;

class DocumentCategoryController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok(DocumentCategory::orderBy('sort_order')->orderBy('name')->get());
    }
}
