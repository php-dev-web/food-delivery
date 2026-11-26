<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Services\BillingPaymentService;
use App\Support\DomainName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class BillingController extends Controller
{
    public function index(Request $request, BillingPaymentService $billing): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $subscription = $tenant->subscription()->with('plan')->first();
        $autoRenewNeedsConsent = false;
        if ($subscription?->auto_renew_enabled) {
            $plan = $subscription->plan;
            $autoRenewNeedsConsent = !$plan || !$plan->is_active || !$billing->consentMatchesPlan(
                $subscription->auto_renew_consent_snapshot,
                [
                    'id' => $plan->id,
                    'amount' => (string) $plan->amount,
                    'currency' => (string) $plan->currency,
                    'duration_days' => (int) $plan->duration_days,
                    'terms_version' => BillingPaymentService::AUTO_RENEW_TERMS_VERSION,
                ],
            );
        }

        return response()->json([
            'plans' => SubscriptionPlan::query()->where('is_active', true)->orderBy('amount')->orderBy('duration_days')->get(),
            'subscription' => $subscription,
            'auto_renew_available' => $billing->recurringEnabled() && $billing->providerConfigured(),
            'auto_renew_needs_consent' => $autoRenewNeedsConsent,
            'payments' => $tenant->billingPayments()->latest()->limit(10)->get([
                'id', 'subscription_plan_id', 'status', 'amount', 'currency', 'confirmation_url', 'paid_at', 'created_at',
            ]),
        ]);
    }

    public function checkout(Request $request, string $tenantSlug, string $planId, BillingPaymentService $billing): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $plan = SubscriptionPlan::query()->whereKey($planId)->where('is_active', true)->firstOrFail();
        $data = $request->validate(['auto_renew' => ['sometimes', 'boolean']]);
        $autoRenew = (bool) ($data['auto_renew'] ?? false);
        if ($autoRenew && (!$billing->recurringEnabled() || !$billing->providerConfigured() || (float) $plan->amount <= 0)) {
            abort(422, 'Автопродление недоступно для этого тарифа.');
        }

        $snapshot = [
            'kind' => 'checkout',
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
            'auto_renew_consent' => $autoRenew,
            'terms_version' => BillingPaymentService::AUTO_RENEW_TERMS_VERSION,
            'auto_renew_consent_at' => $autoRenew ? now()->toIso8601String() : null,
            'auto_renew_consented_by' => $autoRenew ? $request->user()->id : null,
            'auto_renew_terms_version' => $autoRenew ? BillingPaymentService::AUTO_RENEW_TERMS_VERSION : null,
        ];

        $payment = DB::transaction(function () use ($tenant, $plan, $snapshot, $request, $billing): BillingPayment {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            TenantSubscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();
            $pending = $tenant->billingPayments()->whereIn('status', ['creating', 'pending', 'waiting_for_capture'])->latest()->lockForUpdate()->first();
            if ((float) $plan->amount === 0.0 && $tenant->billingPayments()->where('subscription_plan_id', $plan->id)->where('status', 'succeeded')->exists()) {
                abort(409, 'Бесплатный тариф уже был использован этой компанией.');
            }

            if ($pending) {
                if ((int) $pending->subscription_plan_id !== (int) $plan->id) {
                    abort(409, 'Сначала завершите или отмените текущий платёж.');
                }
                if ((bool) ($pending->plan_snapshot['auto_renew_consent'] ?? false) !== (bool) $snapshot['auto_renew_consent']) {
                    abort(409, 'Текущий платёж создан с другими условиями автопродления. Завершите его или дождитесь отмены.');
                }
                return $pending;
            }

            // Do not create a `creating` payment that can never be submitted.
            // Existing rows are handled above so retries keep their idempotence key.
            if ((float) $plan->amount > 0) {
                if (!$billing->providerConfigured()) {
                    abort(503, 'Оплата пока не настроена. Обратитесь к администратору платформы.');
                }

                $returnBase = $this->returnUrlBase($request, $tenant);
                $returnParts = parse_url($returnBase);
                if (!$returnParts || ($returnParts['scheme'] ?? null) !== 'https' || empty($returnParts['host'])) {
                    abort(503, 'Для оплаты задайте публичный HTTPS BILLING_RETURN_URL.');
                }
            }

            return $tenant->billingPayments()->create([
                'subscription_plan_id' => $plan->id,
                'requested_by' => $request->user()->id,
                'idempotence_key' => (string) Str::uuid(),
                'status' => 'creating',
                'amount' => $snapshot['amount'],
                'currency' => $snapshot['currency'],
                'plan_snapshot' => $snapshot,
            ]);
        });

        if (in_array($payment->status, ['pending', 'waiting_for_capture'], true) && filled($payment->confirmation_url)) {
            return response()->json($this->paymentPayload($payment), 200);
        }

        if ((float) $payment->amount === 0.0) {
            $billing->activateFreePlan($payment);
            return response()->json($this->paymentPayload($payment->fresh()), 200);
        }

        // A retry after a network timeout must send the exact same request with
        // the same idempotence key, even if the plan or request host changed.
        $snapshot = $payment->plan_snapshot ?? [];
        $returnUrl = (string) ($snapshot['return_url'] ?? '');
        if ($returnUrl === '') {
            $returnBase = $this->returnUrlBase($request, $tenant);
            $returnParts = parse_url($returnBase);
            if (!$returnParts || ($returnParts['scheme'] ?? null) !== 'https' || empty($returnParts['host'])) {
                return response()->json(['message' => 'Для оплаты задайте публичный HTTPS BILLING_RETURN_URL.'], 503);
            }
            $returnUrl = $returnBase.'/admin/company/'.rawurlencode($tenant->slug).'?billing_payment='.$payment->id;
            $snapshot['return_url'] = $returnUrl;
            $payment->update(['plan_snapshot' => $snapshot]);
        }

        if (!$billing->providerConfigured()) {
            return response()->json(['message' => 'Оплата пока не настроена. Обратитесь к администратору платформы.'], 503);
        }

        $payload = [
            'amount' => ['value' => number_format((float) $payment->amount, 2, '.', ''), 'currency' => $payment->currency],
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $returnUrl],
            'save_payment_method' => (bool) ($snapshot['auto_renew_consent'] ?? false),
            'description' => mb_substr('Тариф '.($snapshot['name'] ?? 'Платный тариф').' для '.($snapshot['tenant_name'] ?? $tenant->name), 0, 128),
            'metadata' => [
                'billing_payment_id' => (string) $payment->id,
                'tenant_id' => (string) $tenant->id,
                'plan_id' => (string) ($snapshot['id'] ?? $payment->subscription_plan_id),
            ],
        ];

        try {
            $response = $billing->createProviderPayment($payment, $payload);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['message' => 'Не удалось связаться с платёжным сервисом. Повторите попытку.'], 503);
        }

        if (!$response->successful()) {
            if ($response->status() < 500 && $response->status() !== 429) {
                $this->failPendingPayment($payment);
                $payment->refresh();
                if ($payment->status === 'succeeded') {
                    return response()->json($this->paymentPayload($payment), 200);
                }
            }
            return response()->json(['message' => 'Платёжный сервис не подтвердил создание платежа. Повторите попытку.'], 502);
        }

        $providerId = (string) $response->json('id', '');
        $providerStatus = (string) $response->json('status', 'pending');
        $confirmationUrl = $response->json('confirmation.confirmation_url');
        if ($providerId === '') {
            $this->failPendingPayment($payment);
            $payment->refresh();
            if ($payment->status === 'succeeded') {
                return response()->json($this->paymentPayload($payment), 200);
            }
            return response()->json(['message' => 'Платёжный сервис вернул некорректный ответ.'], 502);
        }

        BillingPayment::query()
            ->whereKey($payment->id)
            ->whereIn('status', ['creating', 'pending', 'waiting_for_capture'])
            ->update([
                'provider_payment_id' => $providerId,
                'confirmation_url' => is_string($confirmationUrl) ? $confirmationUrl : null,
                // Do not mark it successful until the provider's GET response is verified
                // and activateSubscription has applied the purchased period.
                'status' => $providerStatus === 'succeeded' ? 'pending' : $providerStatus,
            ]);
        $payment->refresh();

        if ($payment->status === 'succeeded') {
            return response()->json($this->paymentPayload($payment), 200);
        }

        if ($providerStatus === 'succeeded') {
            $verified = $billing->fetchProviderPayment($providerId);
            if ($billing->syncProviderPayment($payment, $verified)) {
                return response()->json($this->paymentPayload($payment->fresh()), 200);
            }
        }

        if (!is_string($confirmationUrl) || $confirmationUrl === '') {
            return response()->json(['message' => 'Платёж создан, но сервис не вернул ссылку подтверждения. Обновите статус платежа.'], 202);
        }

        return response()->json($this->paymentPayload($payment->fresh()), 201);
    }

    public function payment(Request $request, string $tenantSlug, string $paymentId, BillingPaymentService $billing): JsonResponse
    {
        $payment = $request->attributes->get('currentTenant')->billingPayments()->whereKey($paymentId)->firstOrFail();
        if (in_array($payment->status, ['creating', 'pending', 'waiting_for_capture'], true) && $payment->provider_payment_id) {
            try {
                $providerPayment = $billing->fetchProviderPayment($payment->provider_payment_id);
                $billing->syncProviderPayment($payment, $providerPayment);
            } catch (Throwable $exception) {
                report($exception);
            }
            $payment->refresh();
        }

        return response()->json($this->paymentPayload($payment));
    }

    public function webhook(Request $request, BillingPaymentService $billing): Response
    {
        $event = (string) $request->input('event');
        $providerId = (string) data_get($request->all(), 'object.id', '');
        if (!str_starts_with($event, 'payment.') || $providerId === '') {
            return response('', 200);
        }

        $payment = BillingPayment::query()->where('provider_payment_id', $providerId)->first();
        if (!$payment || $payment->status === 'succeeded') {
            return response('', 200);
        }

        try {
            $providerPayment = $billing->fetchProviderPayment($providerId);
        } catch (Throwable $exception) {
            report($exception);
            return response('', 500);
        }

        $billing->syncProviderPayment($payment, $providerPayment);

        return response('', 200);
    }

    public function cancelAutoRenew(Request $request, BillingPaymentService $billing): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $subscription = $billing->cancelAutoRenew($tenant);

        return response()->json([
            'auto_renew_enabled' => false,
            'ends_on' => $subscription?->ends_on?->toDateString(),
            'message' => 'Автопродление отключено. Платёж по продлению, который уже обрабатывается, может завершиться; оплаченный срок сохраняется.',
        ]);
    }

    private function returnUrlBase(Request $request, Tenant $tenant): string
    {
        $host = DomainName::toAscii($request->getHost()) ?? '';
        $platform = parse_url((string) config('app.url'));
        $platformHost = DomainName::toAscii((string) ($platform['host'] ?? '')) ?? '';
        $isPlatformOrigin = $host !== '' && $host === $platformHost && ($platform['scheme'] ?? null) === 'https';
        $isVerifiedTenantDomain = $tenant->domains()
            ->where('domain', $host)
            ->where('status', 'active')
            ->exists();

        if ($isPlatformOrigin || $isVerifiedTenantDomain) {
            return 'https://'.$host;
        }

        return rtrim((string) config('services.billing.return_url'), '/');
    }

    private function paymentPayload(BillingPayment $payment): array
    {
        return [
            'payment' => [
                'id' => $payment->id,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'confirmation_url' => $payment->confirmation_url,
                'paid_at' => $payment->paid_at,
                'kind' => $payment->plan_snapshot['kind'] ?? 'checkout',
                'auto_renew_requested' => (bool) ($payment->plan_snapshot['auto_renew_consent'] ?? false),
            ],
        ];
    }

    private function failPendingPayment(BillingPayment $payment): void
    {
        BillingPayment::query()
            ->whereKey($payment->id)
            ->whereIn('status', ['creating', 'pending', 'waiting_for_capture'])
            ->update(['status' => 'failed']);
    }
}
