<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MedicationCatalogRequest;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\MedicationCatalog;
use App\Models\Concerns\PublicId;
use App\Services\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MedicationCatalogController extends ApiController
{
    public function __construct(protected AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $familyIds = FamilyMember::where('user_id', $request->user()->id)->where('status', 'active')->pluck('family_id')->all();

        $query = MedicationCatalog::query()
            ->where('active', true)
            ->where(function ($q) use ($familyIds) {
                $q->whereNull('family_id')->orWhereIn('family_id', $familyIds);
            });

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('generic_name', 'like', '%'.$search.'%')
                    ->orWhere('brand_name', 'like', '%'.$search.'%');
            });
        }

        $query->orderBy('generic_name');

        return $this->paginated($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(MedicationCatalogRequest $request): JsonResponse
    {
        $user = $request->user();
        $familyId = null;

        if ($familyIdInput = $request->validated('family_id')) {
            $familyId = PublicId::toId(Family::class, $familyIdInput, 'family_id');

            $member = FamilyMember::where('family_id', $familyId)
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->first();

            if (! $member) {
                throw new AuthorizationException(__('api.messages.forbidden'));
            }
        } elseif (! $user->isPlatformAdmin()) {
            $familyId = FamilyMember::where('user_id', $user->id)->where('status', 'active')->value('family_id');
        }

        $item = MedicationCatalog::create(array_merge(
            $request->safe()->except(['family_id']),
            ['family_id' => $familyId, 'created_by' => $user->id]
        ));

        $this->audit->log('medication_catalog.created', $item, null, $familyId, null, $item->toArray(), null, $user);

        return $this->created($item);
    }
}
