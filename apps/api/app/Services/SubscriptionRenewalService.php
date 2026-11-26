<?php

namespace App\Services;

use App\Models\BillingPayment;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SubscriptionRenewalService
{
    public function __construct(private readonly BillingPaymentService $payments) {}

    public function processDue(): int
    {
        if (!$this->payments->recurringEnabled() || !$this->payments->providerConfigured()) {
            return 0;
        }

        $processed = 0;
        TenantSubscription::query()
            ->where('auto_renew_enabled', true)
            ->whereNotNull('auto_renew_payment_method_id')
            ->whereDate('ends_on', '<=', today()->addDay())
            ->orderBy('id')
            ->chunkById(50, function ($subscriptions) use (&$processed): void {
                foreach ($subscriptions as $subscription) {
                    try {
                        $payment = $this->reserveRenewalPayment((int) $subscription->id);
                        if (!$payment) {
                            continue;
                        }

                        $processed++;
                        $this->submitOrRefresh($payment);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $processed;
    }

    private function reserveRenewalPayment(int $subscriptionId): ?BillingPayment
    {
        $tenantId = TenantSubscription::query()->whereKey($subscriptionId)->value('tenant_id');
        if (!$tenantId) {
            return null;
        }

        return DB::transaction(function () use ($subscriptionId, $tenantId): ?BillingPayment {
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
            if (!$tenant) {
                return null;
            }

            $subscription = TenantSubscription::query()->with('plan')
                ->whereKey($subscriptionId)->lockForUpdate()->first();
            if (!$subscription || !$subscription->auto_renew_enabled || !$subscription->auto_renew_payment_method_id
                || !$subscription->ends_on || $subscription->ends_on->gt(today()->addDay())) {
                return null;
            }

            $plan = $subscription->plan;
            $consent = $subscription->auto_renew_consent_snapshot;
            $planTerms = $plan ? [
                'id' => $plan->id,
                'amount' => (string) $plan->amount,
                'currency' => (string) $plan->currency,
                'duration_days' => (int) $plan->duration_days,
                'terms_version' => BillingPaymentService::AUTO_RENEW_TERMS_VERSION,
            ] : [];

            if (!$plan || !$plan->is_active || (float) $plan->amount <= 0
                || !$this->payments->consentMatchesPlan($consent, $planTerms)) {
                $subscription->update([
                    'auto_renew_enabled' => false,
                    'auto_renew_payment_method_id' => null,
                ]);
                Log::notice('Automatic renewal stopped because the plan no longer matches recorded consent.', [
                    'tenant_id' => $subscription->tenant_id,
                    'subscription_id' => $subscription->id,
                ]);
                return null;
            }

            $renewalEnd = $subscription->ends_on->toDateString();
            $renewalKey = 'tenant:'.$subscription->tenant_id.':ends:'.$renewalEnd;
            $existing = BillingPayment::query()->where('renewal_key', $renewalKey)->lockForUpdate()->first();
            if ($existing) {
                return in_array($existing->status, ['creating', 'pending', 'waiting_for_capture'], true) ? $existing : null;
            }

            $snapshot = [
                'kind' => 'automatic_renewal',
                'id' => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'amount' => (string) $plan->amount,
                'currency' => $plan->currency,
                'duration_days' => $plan->duration_days,
                'max_products' => $plan->max_products,
                'max_branches' => $plan->max_branches,
                'max_domains' => $plan->max_domains,
                'tenant_name' => $tenant->name,
                'renewal_for_ends_on' => $renewalEnd,
                'auto_renew_terms_version' => $consent['terms_version'] ?? null,
            ];

            return BillingPayment::query()->create([
                'tenant_id' => $subscription->tenant_id,
                'subscription_plan_id' => $plan->id,
                'requested_by' => $subscription->auto_renew_consented_by,
                'idempotence_key' => (string) Str::uuid(),
                'status' => 'creating',
                'amount' => $snapshot['amount'],
                'currency' => $snapshot['currency'],
                'plan_snapshot' => $snapshot,
                'provider_payment_method_id' => $subscription->auto_renew_payment_method_id,
                'renewal_key' => $renewalKey,
            ]);
        });
    }

    private function submitOrRefresh(BillingPayment $payment): void
    {
        $payment->refresh();
        if (!in_array($payment->status, ['creating', 'pending', 'waiting_for_capture'], true)) {
            return;
        }

        if ($payment->provider_payment_id) {
            try {
                $providerPayment = $this->payments->fetchProviderPayment($payment->provider_payment_id);
                if (!$this->payments->syncProviderPayment($payment, $providerPayment)) {
                    return;
                }

                if (in_array(($providerPayment['status'] ?? null), ['pending', 'waiting_for_capture'], true)
                    && filled(data_get($providerPayment, 'confirmation.confirmation_url'))) {
                    $this->payments->finishRenewalAttempt($payment, 'failed');
                }
            } catch (Throwable $exception) {
                report($exception);
            }

            return;
        }

        $subscription = TenantSubscription::query()->where('tenant_id', $payment->tenant_id)->first();
        if (!$subscription?->auto_renew_enabled
            || $subscription->auto_renew_payment_method_id !== $payment->provider_payment_method_id
            || ($subscription->ends_on?->toDateString() ?? null) !== ($payment->plan_snapshot['renewal_for_ends_on'] ?? null)) {
            $this->payments->finishRenewalAttempt($payment, 'canceled');
            return;
        }

        $snapshot = $payment->plan_snapshot;
        $payload = [
            'amount' => ['value' => number_format((float) $payment->amount, 2, '.', ''), 'currency' => $payment->currency],
            'capture' => true,
            'payment_method_id' => $payment->provider_payment_method_id,
            'description' => mb_substr('Автопродление тарифа '.$snapshot['name'].' для '.$snapshot['tenant_name'], 0, 128),
            'metadata' => [
                'billing_payment_id' => (string) $payment->id,
                'tenant_id' => (string) $payment->tenant_id,
                'plan_id' => (string) $payment->subscription_plan_id,
            ],
        ];

        try {
            $response = $this->payments->createProviderPayment($payment, $payload);
        } catch (Throwable $exception) {
            report($exception);
            return;
        }

        if (!$response->successful()) {
            if ($response->status() < 500 && $response->status() !== 429) {
                $this->payments->finishRenewalAttempt($payment, 'failed');
            }
            return;
        }

        $providerId = (string) $response->json('id', '');
        $providerStatus = (string) $response->json('status', 'pending');
        if ($providerId === '') {
            $this->payments->finishRenewalAttempt($payment, 'failed');
            return;
        }

        BillingPayment::query()
            ->whereKey($payment->id)
            ->whereIn('status', ['creating', 'pending', 'waiting_for_capture'])
            ->update([
                'provider_payment_id' => $providerId,
                'confirmation_url' => data_get($response->json(), 'confirmation.confirmation_url'),
                // Activation owns the succeeded transition after the payment is verified.
                'status' => $providerStatus === 'succeeded' ? 'pending' : $providerStatus,
            ]);
        $payment->refresh();
        if ($payment->status === 'succeeded') {
            return;
        }

        if ($providerStatus === 'succeeded') {
            try {
                $providerPayment = $this->payments->fetchProviderPayment($providerId);
                $this->payments->syncProviderPayment($payment, $providerPayment);
            } catch (Throwable $exception) {
                report($exception);
            }
        } elseif ($payment->status === 'canceled') {
            $this->payments->finishRenewalAttempt($payment, 'canceled');
        } elseif (!in_array($payment->status, ['pending', 'waiting_for_capture', 'creating'], true)) {
            $this->payments->finishRenewalAttempt($payment, 'failed');
        } elseif (filled($payment->confirmation_url)) {
            $this->payments->finishRenewalAttempt($payment, 'failed');
        }
    }
}
