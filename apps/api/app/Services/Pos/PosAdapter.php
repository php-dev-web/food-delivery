<?php

namespace App\Services\Pos;

use App\Models\Order;

interface PosAdapter
{
    /** @return array{accepted: bool, correlation_id: ?string, external_id: ?string} */
    public function submitOrder(Order $order): array;
}
