<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IikoWebhookSubscription;
use App\Models\Tenant;
use App\Services\Pos\IikoErrorMessage;
use App\Services\Pos\IikoAdminMessage;
use App\Services\Pos\IikoCloudAdapter;
use App\Services\Pos\IikoOrderStatusMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class IikoWebhookController extends Controller
{
    public function configure(Request $request, IikoCloudAdapter $iiko): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $url = trim((string) config('services.iiko.webhook_url'));
        $urlParts = parse_url($url);
        if (!$urlParts || ($urlParts['scheme'] ?? null) !== 'https' || empty($urlParts['host'])) {
            return response()->json(['message' => 'Задайте IIKO_WEBHOOK_URL с публичным HTTPS-адресом webhook на сервере.'], 503);
        }
        if (!$tenant->iiko_organization_id || !$tenant->iiko_api_key) {
            throw ValidationException::withMessages(['iiko' => 'Сначала укажите API-ключ и организацию iikoCloud в настройках компании.']);
        }

        $authToken = Str::random(64);
        try {
            DB::transaction(function () use ($tenant, $url, $authToken, $iiko): void {
                $placeholderHash = hash('sha256', Str::random(64));
                IikoWebhookSubscription::query()->firstOrCreate(
                    ['organization_id' => $tenant->iiko_organization_id],
                    ['auth_token_hash' => $placeholderHash],
                );
                $subscription = IikoWebhookSubscription::query()
                    ->where('organization_id', $tenant->iiko_organization_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $iiko->configureWebhooks($tenant, $url, $authToken);
                $subscription->update(['auth_token_hash' => hash('sha256', $authToken)]);
            });
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['iiko' => $exception instanceof IikoAdminMessage ? $exception->adminMessage() : $exception->getMessage()]);
        }

        return response()->json(['configured' => true, 'webhook_url' => $url]);
    }

    public function receive(Request $request, IikoOrderStatusMapper $statusMapper): Response
    {
        $authorization = trim((string) $request->header('Authorization'));
        $authorization = preg_replace('/^Bearer\s+/i', '', $authorization) ?? $authorization;
        if ($authorization === '') {
            return response('', 401);
        }

        $tokenHash = hash('sha256', $authorization);
        $subscription = IikoWebhookSubscription::query()
            ->where('auth_token_hash', $tokenHash)
            ->first();

        if (!$subscription || !hash_equals($subscription->auth_token_hash, $tokenHash)) {
            return response('', 401);
        }

        $events = $request->json()->all();
        if (!is_array($events)) {
            return response('', 200);
        }

        foreach ($events as $event) {
            if (!is_array($event) || !str_starts_with((string) ($event['eventType'] ?? ''), 'DeliveryOrder')) {
                continue;
            }
            $organizationId = (string) ($event['organizationId'] ?? data_get($event, 'eventInfo.organizationId', ''));
            if ($organizationId !== $subscription->organization_id) {
                continue;
            }

            $info = is_array($event['eventInfo'] ?? null) ? $event['eventInfo'] : [];
            $correlationId = (string) ($event['correlationId'] ?? '');
            $externalId = (string) ($info['id'] ?? '');
            if ($correlationId === '' && $externalId === '') {
                continue;
            }

            Tenant::query()
                ->where('pos_adapter', 'iiko')
                ->where('iiko_organization_id', $subscription->organization_id)
                ->each(function (Tenant $tenant) use ($correlationId, $externalId, $event, $info, $statusMapper): void {
                    DB::transaction(function () use ($tenant, $correlationId, $externalId, $event, $info, $statusMapper): void {
                        $order = $tenant->orders()
                            ->where(function ($query) use ($correlationId, $externalId): void {
                                if ($correlationId !== '') {
                                    $query->where('iiko_correlation_id', $correlationId);
                                    if ($externalId !== '') {
                                        $query->orWhere('iiko_order_id', $externalId);
                                    }
                                } else {
                                    $query->where('iiko_order_id', $externalId);
                                }
                            })
                            ->lockForUpdate()
                            ->first();
                        if (!$order) {
                            return;
                        }

                        $updates = [];
                        $creationStatus = strtolower((string) ($info['creationStatus'] ?? ''));
                        $eventType = strtolower((string) ($event['eventType'] ?? ''));
                        if (($creationStatus === 'error' || str_ends_with($eventType, 'error')) && $order->sync_status === 'sending') {
                            $error = IikoErrorMessage::from($info)
                                ?? IikoErrorMessage::from($event)
                                ?? 'iikoCloud сообщил об ошибке создания заказа.';
                            $updates['sync_status'] = 'failed';
                            $updates['iiko_sync_error'] = mb_substr((string) $error, 0, 500);
                        } elseif ($creationStatus === 'success' && $order->sync_status === 'sending') {
                            $updates['sync_status'] = 'accepted';
                            $updates['iiko_sync_error'] = null;
                        }

                        if (!empty($info['id'])) {
                            $updates['iiko_order_id'] = (string) $info['id'];
                        }
                        $externalStatus = data_get($info, 'order.status');
                        if (is_string($externalStatus) && $externalStatus !== '') {
                            $nextStatus = $statusMapper->toLocal($externalStatus);
                            if (!$nextStatus || $nextStatus === $order->status || $statusMapper->canAdvance((string) $order->status, $nextStatus)) {
                                $updates['iiko_delivery_status'] = $externalStatus;
                                if ($nextStatus && $statusMapper->canAdvance((string) $order->status, $nextStatus)) {
                                    $updates['status'] = $nextStatus;
                                }
                            }
                        }

                        if ($updates) {
                            $order->update($updates);
                        }
                    });
                });
        }

        return response('', 200);
    }
}
