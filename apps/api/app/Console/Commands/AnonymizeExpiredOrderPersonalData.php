<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AnonymizeExpiredOrderPersonalData extends Command
{
    protected $signature = 'orders:anonymize-personal-data
        {--apply : Remove personal order data after reviewing the dry-run count}
        {--retention-days= : Preview a retention period without changing the configured policy}';

    protected $description = 'Preview or anonymize personal data on old, finalized orders';

    public function handle(): int
    {
        $configuredDays = config('services.orders.personal_data_retention_days');
        $apply = (bool) $this->option('apply');
        $override = $this->option('retention-days');

        if ($apply && !app()->isProduction()) {
            $this->error('Applying anonymization is allowed only when APP_ENV=production.');

            return self::FAILURE;
        }
        if ($apply && $override !== null) {
            $this->error('Use the configured retention period when applying anonymization; --retention-days is preview-only.');

            return self::FAILURE;
        }

        $retentionDays = $apply || $override === null
            ? $configuredDays
            : filter_var($override, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);

        if ($retentionDays === null && !$apply && $override === null) {
            $this->warn('Personal-data retention is not configured. No records were selected or changed.');
            $this->line('Set ORDER_PERSONAL_DATA_RETENTION_DAYS after approving the policy.');

            return self::SUCCESS;
        }
        if (!is_int($retentionDays) || $retentionDays < 1 || $retentionDays > 3650) {
            $this->error('Retention must be a whole number from 1 to 3650 days.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($retentionDays);
        $eligibleCount = $this->eligibleOrders($cutoff)->count();

        if (!$apply) {
            $this->info("Dry run: {$eligibleCount} finalized order(s) older than {$retentionDays} day(s) would be anonymized.");
            $this->line('No data was changed. Run with --apply in production only after reviewing the retention policy and backup window.');

            return self::SUCCESS;
        }

        $anonymizedCount = 0;
        $this->eligibleOrders($cutoff)->select('id')->chunkById(250, function ($orders) use ($cutoff, &$anonymizedCount): void {
            $ids = $orders->pluck('id');
            $anonymizedCount += $this->eligibleOrders($cutoff)->whereKey($ids)->update([
                // Keep the existing NOT NULL column contract so older API
                // instances safely fail phone verification during rollout.
                'customer_phone' => '',
                'address' => null,
                'delivery_latitude' => null,
                'delivery_longitude' => null,
                'request_fingerprint' => null,
                'iiko_sync_error' => null,
            ]);
        });

        $this->info("Anonymized personal data on {$anonymizedCount} finalized order(s).");

        return self::SUCCESS;
    }

    private function eligibleOrders(Carbon $cutoff): Builder
    {
        return Order::query()
            ->whereIn('status', ['completed', 'cancelled'])
            ->whereIn('sync_status', ['accepted', 'cancelled'])
            ->where('created_at', '<=', $cutoff)
            ->where(function (Builder $query): void {
                $query->whereNotNull('customer_phone')->where('customer_phone', '<>', '')
                    ->orWhereNotNull('address')
                    ->orWhereNotNull('delivery_latitude')
                    ->orWhereNotNull('delivery_longitude')
                    ->orWhereNotNull('request_fingerprint')
                    ->orWhereNotNull('iiko_sync_error');
            });
    }
}
