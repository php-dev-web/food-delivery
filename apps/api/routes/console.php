<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use App\Services\SubscriptionRenewalService;

Artisan::command('platform:about', function (): void {
    $this->info('Food delivery platform API is ready for local setup.');
});

Artisan::command('billing:process-renewals', function (SubscriptionRenewalService $renewals): void {
    $this->info('Processed '.$renewals->processDue().' due subscription renewal(s).');
})->purpose('Process consented YooKassa subscription renewals');

Artisan::command('auth:prune-expired-tokens', function (): void {
    $deleted = DB::table('api_tokens')
        ->whereNotNull('expires_at')
        ->where('expires_at', '<=', now())
        ->delete();

    $this->info("Pruned {$deleted} expired API token(s).");
})->purpose('Delete expired API tokens');

Schedule::command('orders:dispatch-pending-pos')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('billing:process-renewals')
    ->hourly()
    ->withoutOverlapping(90);

Schedule::command('auth:prune-expired-tokens')
    ->daily()
    ->withoutOverlapping();

Schedule::command('orders:anonymize-personal-data --apply')
    ->daily()
    ->withoutOverlapping()
    ->environments(['production'])
    ->when(static function (): bool {
        $days = config('services.orders.personal_data_retention_days');

        return is_int($days) && $days >= 1 && $days <= 3650;
    });

Schedule::command('mobile:prune-build-artifacts --apply --limit=500')
    ->daily()
    ->withoutOverlapping(180)
    ->environments(['production'])
    ->when(static function (): bool {
        $days = config('services.mobile.artifact_retention_days');

        return is_int($days) && $days >= 1 && $days <= 3650;
    });

// Polling can take longer than a normal scheduler tick when many orders need
// reconciliation. Run it after dispatch recovery and billing so a slow POS
// provider cannot delay those time-sensitive tasks.
Schedule::command('iiko:sync-order-statuses')
    ->everyMinute()
    ->withoutOverlapping(120);

