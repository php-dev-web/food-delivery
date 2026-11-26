<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\Tenant;
use App\Services\Pos\IikoAdminMessage;
use App\Services\Pos\IikoRequestRejected;
use App\Services\Pos\PosAdapter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SubmitOrderToPos implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 5;
    public int $uniqueFor = 900;
    public array $backoff = [5, 15, 60, 180];

    public function __construct(public readonly int $orderId) {}

    public function uniqueId(): string
    {
        return 'order:'.$this->orderId;
    }

    public function handle(PosAdapter $pos): void
    {
        $shouldSubmit = DB::transaction(function (): bool {
            $tenantId = Order::query()->whereKey($this->orderId)->value('tenant_id');
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($this->orderId)->lockForUpdate()->firstOrFail();
            if ($order->status === 'cancelled' && in_array($order->sync_status, ['pending', 'sending'], true)) {
                $order->update(['sync_status' => 'cancelled', 'iiko_sync_error' => null]);

                return false;
            }
            if ($order->sync_status === 'accepted'
                || ($order->sync_status === 'sending' && filled($order->iiko_correlation_id))
                || !in_array($order->sync_status, ['pending', 'sending'], true)) {
                return false;
            }

            $order->update(['sync_status' => 'sending', 'iiko_sync_error' => null]);

            return true;
        });
        if (!$shouldSubmit) {
            return;
        }

        $order = Order::query()->with('items')->findOrFail($this->orderId);
        $submissionKey = (string) $order->iiko_submission_key;
        try {
            $result = $pos->submitOrder($order);
        } catch (IikoRequestRejected $exception) {
            DB::transaction(function () use ($exception, $submissionKey): void {
                $order = Order::query()->whereKey($this->orderId)->lockForUpdate()->firstOrFail();
                if ($order->sync_status !== 'sending' || (string) $order->iiko_submission_key !== $submissionKey) {
                    return;
                }

                $updates = [
                    'sync_status' => 'failed',
                    'iiko_sync_error' => $exception->adminMessage(),
                    'iiko_retry_requires_new_key' => true,
                ];
                if ($exception->correlationId) {
                    $updates['iiko_correlation_id'] = $exception->correlationId;
                }
                $order->update($updates);
            });
            return;
        }
        DB::transaction(function () use ($result, $submissionKey): void {
            $order = Order::query()->whereKey($this->orderId)->lockForUpdate()->firstOrFail();
            if ($order->sync_status !== 'sending' || (string) $order->iiko_submission_key !== $submissionKey) {
                return;
            }
            if ($order->status === 'cancelled') {
                $order->update(['sync_status' => 'cancelled', 'iiko_sync_error' => null]);

                return;
            }

            $order->update([
                'sync_status' => !empty($result['processing']) ? 'sending' : ($result['accepted'] ? 'accepted' : 'failed'),
                'iiko_correlation_id' => $result['correlation_id'],
                'iiko_order_id' => $result['external_id'],
            ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $tenantId = Order::query()->whereKey($this->orderId)->value('tenant_id');
            if (!$tenantId) {
                return;
            }
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
            if (!$tenant) {
                return;
            }
            $order = Order::query()->whereKey($this->orderId)->lockForUpdate()->first();
            if (!$order || $order->sync_status !== 'sending') {
                return;
            }

            if ($order->status === 'cancelled') {
                $order->update(['sync_status' => 'cancelled', 'iiko_sync_error' => null]);

                return;
            }

            $adapter = $order->resolvedPosAdapter($tenant->pos_adapter);
            $errorMessage = $adapter === 'iiko'
                ? ($exception instanceof IikoAdminMessage ? $exception->adminMessage() : 'Не удалось передать заказ в iikoCloud. Проверьте настройки интеграции и повторите отправку.')
                : $exception->getMessage();
            $order->update([
                'sync_status' => 'failed',
                'iiko_sync_error' => mb_substr($errorMessage, 0, 500),
                'iiko_retry_requires_new_key' => $adapter === 'iiko',
            ]);
        });
        if (!$exception instanceof IikoAdminMessage) {
            report($exception);
        }
    }
}

