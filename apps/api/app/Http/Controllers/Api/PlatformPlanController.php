<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformPlanController extends Controller
{
    public function publicIndex(): JsonResponse
    {
        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('amount')
            ->orderBy('duration_days')
            ->get(['id', 'name', 'amount', 'currency', 'duration_days', 'max_products', 'max_branches', 'max_domains']);

        return response()->json(['plans' => $plans]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['plans' => SubscriptionPlan::query()->orderBy('amount')->orderBy('duration_days')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $plan = SubscriptionPlan::query()->create($this->validated($request));
        return response()->json(['plan' => $plan], 201);
    }

    public function update(Request $request, string $planId): JsonResponse
    {
        $plan = SubscriptionPlan::query()->findOrFail($planId);
        $plan->update($this->validated($request, $plan));

        return response()->json(['plan' => $plan->refresh()]);
    }

    private function validated(Request $request, ?SubscriptionPlan $plan = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'alpha_dash', 'max:80', Rule::unique('subscription_plans', 'slug')->ignore($plan?->id)],
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'currency' => ['required', 'string', Rule::in(['RUB'])],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3660'],
            'max_products' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'max_branches' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'max_domains' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
