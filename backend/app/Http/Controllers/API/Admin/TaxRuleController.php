<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\TaxRule;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TaxRuleController extends BaseController
{
    public function __construct(private AuditService $auditService) {}

    public function index(): JsonResponse
    {
        return $this->success(TaxRule::orderBy('service')->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->rules(true));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $taxRule = TaxRule::create($validator->validated());
        $this->auditService->created($taxRule, $taxRule->toArray());

        return $this->success($taxRule, 'Tax rule created', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $taxRule = TaxRule::find($id);

        if (! $taxRule) {
            return $this->error('Tax rule not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules(false));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $old = $taxRule->only(array_keys($data));
        $taxRule->update($data);
        $this->auditService->updated($taxRule, $old, $data);

        return $this->success($taxRule->fresh(), 'Tax rule updated');
    }

    public function destroy(int $id): JsonResponse
    {
        $taxRule = TaxRule::find($id);

        if (! $taxRule) {
            return $this->error('Tax rule not found', null, 404);
        }

        $this->auditService->deleted($taxRule);
        $taxRule->delete();

        return $this->success(null, 'Tax rule deleted');
    }

    /**
     * @return array<string, string>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$required}|string|max:120",
            'service' => "{$required}|in:food,grocery,ride,all",
            // Only percentage rules feed pricing (TaxRuleResolver); a fixed
            // rule would be stored but silently never applied, so it is refused.
            'type' => 'sometimes|in:percentage',
            'rate' => "{$required}|numeric|min:0|max:100000",
            'country_code' => 'sometimes|string|size:2',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
