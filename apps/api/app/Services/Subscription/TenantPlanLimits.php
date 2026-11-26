<?php

namespace App\Services\Subscription;

use App\Models\Tenant;
use Illuminate\Validation\ValidationException;

class TenantPlanLimits
{
    private const LIMITS = [
        'max_products' => 'блюд в каталоге',
        'max_branches' => 'филиалов',
        'max_domains' => 'доменов',
    ];

    public function ensureCanAdd(Tenant $tenant, string $limitName, int $currentCount, int $additional = 1): void
    {
        if (!array_key_exists($limitName, self::LIMITS)) {
            throw new \InvalidArgumentException('Unknown tenant plan limit.');
        }

        $subscription = $tenant->relationLoaded('subscription')
            ? $tenant->getRelation('subscription')
            : $tenant->subscription()->first();
        $maximum = $subscription?->{$limitName};

        if ($maximum !== null && $additional > 0 && $currentCount + $additional > (int) $maximum) {
            throw ValidationException::withMessages([
                'plan_limit' => 'Лимит тарифа: не более '.$maximum.' '.$this->limitLabel($limitName).'.',
            ]);
        }
    }

    private function limitLabel(string $limitName): string
    {
        return self::LIMITS[$limitName];
    }
}
