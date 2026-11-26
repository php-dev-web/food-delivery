<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingPayment extends Model
{
    protected $hidden = ['provider_payment_method_id'];

    protected $fillable = [
        'tenant_id', 'subscription_plan_id', 'requested_by', 'provider_payment_id',
        'idempotence_key', 'status', 'amount', 'currency', 'plan_snapshot',
        'confirmation_url', 'paid_at', 'provider_payment_method_id', 'renewal_key',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'plan_snapshot' => 'array',
            'paid_at' => 'datetime',
            'provider_payment_method_id' => 'encrypted',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function plan(): BelongsTo { return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id'); }
}
