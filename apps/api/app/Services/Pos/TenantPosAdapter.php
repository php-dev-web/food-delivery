<?php

namespace App\Services\Pos;

use App\Models\Order;
use RuntimeException;

class TenantPosAdapter implements PosAdapter
{
    public function __construct(
        private readonly FakePosAdapter $fake,
        private readonly IikoCloudAdapter $iiko,
    ) {}

    public function submitOrder(Order $order): array
    {
        $order->loadMissing('tenant');

        return match ($order->resolvedPosAdapter($order->tenant?->pos_adapter)) {
            'iiko' => $this->iiko->submitOrder($order),
            'fake' => $this->fake->submitOrder($order),
            default => throw new RuntimeException('Неизвестный адаптер приёма заказов компании.'),
        };
    }
}
