<?php

namespace App\Services\Pos;

use App\Models\Order;
use Illuminate\Support\Str;

class FakePosAdapter implements PosAdapter
{
    public function submitOrder(Order $order): array
    {
        // Replace this deterministic stand-in with iikoCloudAdapter after credentials
        // and a real organization/terminal mapping are configured for the tenant.
        return [
            'accepted' => true,
            'correlation_id' => (string) Str::uuid(),
            'external_id' => 'DEMO-'.$order->public_id,
        ];
    }
}
