<?php

namespace App\Services;

class PlatformTrialConfiguration
{
    /** @return array{plan_name: string, status: string, starts_on: string, ends_on: string, max_products: int, max_branches: int, max_domains: int} */
    public function subscriptionAttributes(): array
    {
        $startsOn = today();
        $trialDays = max(1, (int) config('services.platform.trial_days', 14));

        return [
            'plan_name' => 'Пробный период',
            'status' => 'trialing',
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $startsOn->copy()->addDays($trialDays - 1)->toDateString(),
            'max_products' => max(1, (int) config('services.platform.trial_limits.products', 50)),
            'max_branches' => max(1, (int) config('services.platform.trial_limits.branches', 1)),
            'max_domains' => max(1, (int) config('services.platform.trial_limits.domains', 1)),
        ];
    }
}
