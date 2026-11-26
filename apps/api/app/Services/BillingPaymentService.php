<?php

namespace App\Services;

use App\Models\BillingPayment;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class BillingPaymentService
{
    public const AUTO_RENEW_TERMS_VERSION = '2026-11-14-v1';

    public function recurringEnabled(): bool
    {
        return (bool) config('services.billing.recurring.enabled', false);
    }

    public function providerConfigured(): bool
    {
        $config = config('services.billing.yookassa');

        return filled($config['shop_id'] ?? null) && filled($config['secret_key'] ?? null);
    }

    public function createProviderPayment(BillingPayment $payment, array $payload): Response
    {
        $config = config('services.billing.yookassa');
        if (!$this->providerConfigured()) {
            throw new \RuntimeException('YooKassa merchant credentials are missing.');
        }

        return Http::baseUrl(rtrim((string) ($config['api_url'] ?? 'https://api.yookassa.ru'), '/'))
            ->acceptJson()
            ->asJson()
            ->withBasicAuth((string) $config['shop_id'], (string) $config['secret_key'])
            ->withHeaders(['Idempotence-Key' => $payment->idempotence_key])
            ->connectTimeout(5)
            ->timeout(20)
            ->post('/v3/payments', $payload);
    }

    public function fetchProviderPayment(string $providerId): array
    {
        $config = config('services.billing.yookassa');
        if (!$this->providerConfigured()) {
            throw new \RuntimeException('YooKassa merchant credentials are missing.');
        }

        $response = Http::baseUrl(rtrim((string) ($config['api_url'] ?? 'https://api.yookassa.ru'), '/'))
            ->acceptJson()
            ->withBasicAuth((string) $config['shop_id'], (string) $config['secret_key'])
            ->connectTimeout(5)
            ->timeout(15)
            ->get('/v3/payments/'.rawurlencode($providerId));

        if (!$response->successful()) {
            throw new \RuntimeException('Could not verify payment with YooKassa.');
        }

        return $response->json() ?? [];
    }

    public function matchesProviderIdentity(BillingPayment $payment, array $providerPayment): bool
    {
        $snapshot = $payment->plan_snapshot ?? [];

        return ($providerPayment['id'] ?? null) === $payment->provider_payment_id
            && (string) data_get($providerPayment, 'amount.value') === number_format((float) $payment->amount, 2, '.', '')
            && (string) data_get($providerPayment, 'amount.currency') === $payment->currency
            && (string) data_get($providerPayment, 'metadata.billing_payment_id') === (string) $payment->id
            && (string) data_get($providerPayment, 'metadata.tenant_id') === (string) $payment->tenant_id
            && (string) data_get($providerPayment, 'metadata.plan_id') === (string) ($snapshot['id'] ?? $payment->subscription_plan_id);
    }

    public function syncProviderPayment(BillingPayment $payment, array $providerPayment): bool
    {
        if (!$this->matchesProviderIdentity($payment, $providerPayment)) {
            return false;
        }

        if (($providerPayment['status'] ?? null) === 'succeeded' && ($providerPayment['paid'] ?? false) === true) {
            $this->activateSubscription($payment, $providerPayment);
        } elseif (($providerPayment['status'] ?? null) === 'canceled') {
            $this->finishRenewalAttempt($payment, 'canceled');
        }

        return true;
    }

    public function activateSubscription(BillingPayment $payment, array $providerPayment): void
    {
        if (!$this->matchesProviderIdentity($payment, $providerPayment)
            || ($providerPayment['status'] ?? null) !== 'succeeded'
            || ($providerPayment['paid'] ?? false) !== true) {
            throw new \RuntimeException('Subscription activation requires a verified successful payment.');
        }

        DB::transaction(function () use ($payment, $providerPayment): void {
            $lockedTenant = Tenant::query()->whereKey($payment->tenant_id)->lockForUpdate()->firstOrFail();
            $subscription = TenantSubscription::query()->where('tenant_id', $lockedTenant->id)->lockForUpdate()->first();
            $lockedPayment = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->status === 'succeeded') {
                return;
            }

            $this->applySubscriptionPeriod($lockedPayment, $providerPayment, $lockedTenant, $subscription);
        });
    }

    public function activateFreePlan(BillingPayment $payment): void
    {
        if ((float) $payment->amount !== 0.0 || $payment->provider_payment_id !== null) {
            throw new \RuntimeException('Only an unpaid zero-cost plan can be activated without a provider payment.');
        }

        DB::transaction(function () use ($payment): void {
            $lockedTenant = Tenant::query()->whereKey($payment->tenant_id)->lockForUpdate()->firstOrFail();
            $subscription = TenantSubscription::query()->where('tenant_id', $lockedTenant->id)->lockForUpdate()->first();
            $lockedPayment = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->status === 'succeeded') {
                return;
            }

            $this->applySubscriptionPeriod($lockedPayment, null, $lockedTenant, $subscription);
        });
    }

    private function applySubscriptionPeriod(
        BillingPayment $lockedPayment,
        ?array $providerPayment,
        Tenant $lockedTenant,
        ?TenantSubscription $subscription,
    ): void
    {
        $snapshot = $lockedPayment->plan_snapshot ?? [];
        $currentEnd = $subscription?->ends_on
            ? CarbonImmutable::parse($subscription->ends_on->toDateString())
            : today()->toImmutable()->subDay();
        $baseEnd = $currentEnd->lessThan(today()) ? today()->toImmutable()->subDay() : $currentEnd;
        $duration = max(1, (int) ($snapshot['duration_days'] ?? 30));
        $endsOn = $baseEnd->addDays($duration);

        $renewalEnabled = (bool) ($subscription?->auto_renew_enabled ?? false);
        $renewalMethodId = $subscription?->auto_renew_payment_method_id;
        $consentAt = $subscription?->auto_renew_consent_at;
        $consentedBy = $subscription?->auto_renew_consented_by;
        $consentSnapshot = $subscription?->auto_renew_consent_snapshot;
        $kind = (string) ($snapshot['kind'] ?? 'checkout');

        if ($kind !== 'automatic_renewal') {
            $savedMethodId = data_get($providerPayment, 'payment_method.id');
            $hasFreshConsent = ($snapshot['auto_renew_consent'] ?? false) === true
                && $providerPayment !== null
                && $this->recurringEnabled()
                && data_get($providerPayment, 'payment_method.saved') === true
                && is_string($savedMethodId)
                && $savedMethodId !== '';

            if ($hasFreshConsent) {
                $renewalEnabled = true;
                $renewalMethodId = $savedMethodId;
                $consentAt = $snapshot['auto_renew_consent_at'] ?? now();
                $consentedBy = $snapshot['auto_renew_consented_by'] ?? $lockedPayment->requested_by;
                $consentSnapshot = [
                    'plan_id' => (int) ($snapshot['id'] ?? $lockedPayment->subscription_plan_id),
                    'name' => (string) ($snapshot['name'] ?? 'Тариф'),
                    'amount' => (string) ($snapshot['amount'] ?? $lockedPayment->amount),
                    'currency' => (string) ($snapshot['currency'] ?? $lockedPayment->currency),
                    'duration_days' => (int) ($snapshot['duration_days'] ?? 30),
                    'terms_version' => (string) ($snapshot['auto_renew_terms_version'] ?? self::AUTO_RENEW_TERMS_VERSION),
                    'consented_at' => $consentAt,
                ];
            } elseif ($renewalEnabled && !$this->consentMatchesPlan($consentSnapshot, $snapshot)) {
                $renewalEnabled = false;
                $renewalMethodId = null;
            }
        }

        $lockedTenant->subscription()->updateOrCreate([], [
            'subscription_plan_id' => $lockedPayment->subscription_plan_id,
            'plan_name' => (string) ($snapshot['name'] ?? 'Платный тариф'),
            'status' => 'active',
            'starts_on' => $subscription?->ends_on && $subscription->ends_on->gte(today())
                ? ($subscription->starts_on?->toDateString() ?? today()->toDateString())
                : today()->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'max_products' => $snapshot['max_products'] ?? null,
            'max_branches' => $snapshot['max_branches'] ?? null,
            'max_domains' => $snapshot['max_domains'] ?? null,
            'auto_renew_enabled' => $renewalEnabled,
            'auto_renew_payment_method_id' => $renewalMethodId,
            'auto_renew_consent_at' => $consentAt,
            'auto_renew_consented_by' => $consentedBy,
            'auto_renew_consent_snapshot' => $consentSnapshot,
        ]);

        $lockedPayment->update(['status' => 'succeeded', 'paid_at' => now()]);
    }

    public function cancelAutoRenew(Tenant $tenant): ?TenantSubscription
    {
        return DB::transaction(function () use ($tenant): ?TenantSubscription {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();
            if (!$subscription) {
                return null;
            }

            $subscription->update([
                'auto_renew_enabled' => false,
                'auto_renew_payment_method_id' => null,
            ]);

            return $subscription->fresh();
        });
    }

    public function finishRenewalAttempt(BillingPayment $payment, string $status): void
    {
        DB::transaction(function () use ($payment, $status): void {
            Tenant::query()->whereKey($payment->tenant_id)->lockForUpdate()->firstOrFail();
            $subscription = TenantSubscription::query()->where('tenant_id', $payment->tenant_id)->lockForUpdate()->first();
            $lockedPayment = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->status === 'succeeded') {
                return;
            }

            $lockedPayment->update(['status' => $status]);
            if (($lockedPayment->plan_snapshot['kind'] ?? null) !== 'automatic_renewal') {
                return;
            }

            $renewalEnd = $lockedPayment->plan_snapshot['renewal_for_ends_on'] ?? null;
            if ($subscription?->auto_renew_enabled && $renewalEnd === $subscription->ends_on?->toDateString()) {
                $subscription->update([
                    'auto_renew_enabled' => false,
                    'auto_renew_payment_method_id' => null,
                ]);
            }
        });
    }

    public function consentMatchesPlan(?array $consent, array $plan): bool
    {
        if ($consent === null
            || (isset($plan['terms_version']) && (string) ($consent['terms_version'] ?? '') !== (string) $plan['terms_version'])) {
            return false;
        }

        return (int) ($consent['plan_id'] ?? 0) === (int) ($plan['id'] ?? 0)
            && (string) ($consent['amount'] ?? '') === (string) ($plan['amount'] ?? '')
            && (string) ($consent['currency'] ?? '') === (string) ($plan['currency'] ?? '')
            && (int) ($consent['duration_days'] ?? 0) === (int) ($plan['duration_days'] ?? 0);
    }
}
