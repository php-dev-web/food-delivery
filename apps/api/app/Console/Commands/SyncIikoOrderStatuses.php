<?php

namespace App\Console\Commands;

use App\Models\IikoWebhookSubscription;
use App\Models\Tenant;
use App\Services\Pos\IikoCloudAdapter;
use App\Services\Pos\IikoOrderStatusMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncIikoOrderStatuses extends Command
{
    protected $signature = 'iiko:sync-order-statuses';
    protected $description = 'Synchronize asynchronous iikoCloud order commands and delivery statuses';
    private bool $hadFailures = false;

    public function handle(IikoCloudAdapter $iiko, IikoOrderStatusMapper $statusMapper): int
    {
        Tenant::query()->where('pos_adapter', 'iiko')->whereNotNull('iiko_api_key')->whereNotNull('iiko_organization_id')
            ->chunkById(50, function ($tenants) use ($iiko): void {
                foreach ($tenants as $tenant) {
                    $this->syncPendingCommands($tenant, $iiko);

                    // The iiko webhook carries each delivery status change and
                    // is the preferred path. Avoid repeatedly polling every
                    // accepted order through the heavier deliveries/by_id API
                    // once this organization has a successfully configured
                    // webhook. Keep polling as a fallback for other tenants.
                    if (IikoWebhookSubscription::query()
                        ->where('organization_id', $tenant->iiko_organization_id)
                        ->exists()) {
                        continue;
                    }

                    $orders = $tenant->orders()->where('sync_status', 'accepted')->whereNotNull('iiko_order_id')
                        ->whereNotIn('status', ['completed', 'cancelled'])
                        ->get(['id', 'iiko_order_id', 'status', 'iiko_delivery_status']);
                    foreach ($orders->chunk(100) as $orderBatch) {
                        try {
                            $statuses = $iiko->deliveryStatuses($tenant, $orderBatch->pluck('iiko_order_id')->all());
                            foreach ($orderBatch as $order) {
                                $externalStatus = $statuses[$order->iiko_order_id] ?? null;
                                if (!$externalStatus) continue;
                                $nextStatus = $statusMapper->toLocal($externalStatus);
                                DB::transaction(function () use ($tenant, $order, $externalStatus, $nextStatus, $statusMapper): void {
                                    $lockedOrder = $tenant->orders()->whereKey($order->id)
                                        ->where('sync_status', 'accepted')
                                        ->where('iiko_order_id', $order->iiko_order_id)
                                        ->lockForUpdate()
                                        ->first();
                                    if (!$lockedOrder) {
                                        return;
                                    }

                                    $canApplyExternalStatus = !$nextStatus
                                        || $nextStatus === $lockedOrder->status
                                        || $statusMapper->canAdvance((string) $lockedOrder->status, $nextStatus);
                                    if (!$canApplyExternalStatus) {
                                        return;
                                    }
                                    $updates = ['iiko_delivery_status' => $externalStatus];
                                    if ($nextStatus && $statusMapper->canAdvance((string) $lockedOrder->status, $nextStatus)) $updates['status'] = $nextStatus;
                                    $lockedOrder->update($updates);
                                });
                            }
                        } catch (\Throwable $exception) {
                            $this->logFailure($tenant->id, $orderBatch->count(), $exception);
                        }
                    }
                }
            });

        return $this->hadFailures ? self::FAILURE : self::SUCCESS;
    }

    private function syncPendingCommands(Tenant $tenant, IikoCloudAdapter $iiko): void
    {
        $tenant->orders()->where('sync_status', 'sending')->whereNotNull('iiko_correlation_id')
            ->chunkById(100, function ($orders) use ($tenant, $iiko): void {
                foreach ($orders as $order) {
                    try {
                        $result = $iiko->commandStatus($tenant, $order->iiko_correlation_id);
                        DB::transaction(function () use ($tenant, $order, $result): void {
                            $lockedOrder = $tenant->orders()->whereKey($order->id)
                                ->where('sync_status', 'sending')
                                ->where('iiko_correlation_id', $order->iiko_correlation_id)
                                ->lockForUpdate()
                                ->first();
                            if (!$lockedOrder) {
                                return;
                            }

                            if (strcasecmp($result['state'], 'Success') === 0) {
                                $lockedOrder->update(['sync_status' => 'accepted', 'iiko_sync_error' => null]);
                            } elseif (strcasecmp($result['state'], 'Error') === 0) {
                                $lockedOrder->update([
                                    'sync_status' => 'failed',
                                    'iiko_sync_error' => mb_substr((string) ($result['error'] ?: 'iikoCloud не принял заказ.'), 0, 500),
                                ]);
                            }
                        });
                    } catch (\Throwable $exception) {
                        $this->logFailure($tenant->id, 1, $exception);
                    }
                }
            });
    }

    private function logFailure(int $tenantId, int $orderCount, \Throwable $exception): void
    {
        $this->hadFailures = true;
        Log::warning('iiko order synchronization failed', [
            'tenant_id' => $tenantId,
            'order_count' => $orderCount,
            'exception' => $exception::class,
            'http_status' => $exception instanceof \App\Services\Pos\IikoAdminMessage && property_exists($exception, 'httpStatus')
                ? $exception->httpStatus
                : null,
        ]);
        $this->warn('Tenant '.$tenantId.': ошибка синхронизации iiko ('.get_class($exception).'). Подробности сохранены без данных клиента.');
    }

}
