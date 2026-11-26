<?php

namespace App\Console\Commands;

use App\Jobs\SubmitOrderToPos;
use App\Models\Order;
use Illuminate\Console\Command;

class DispatchPendingPosOrders extends Command
{
    protected $signature = 'orders:dispatch-pending-pos';
    protected $description = 'Recover committed POS orders whose queue dispatch was interrupted';

    public function handle(): int
    {
        $orders = Order::query()
            ->where('sync_status', 'pending')
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(500)
            ->get(['id']);

        foreach ($orders as $order) {
            SubmitOrderToPos::dispatch($order->id)->afterCommit();
        }

        if ($orders->isNotEmpty()) {
            $this->info('Recovered '.$orders->count().' pending POS order dispatch(es).');
        }

        return self::SUCCESS;
    }
}
