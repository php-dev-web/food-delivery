<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSubscription extends Model
{
    protected $hidden = ['auto_renew_payment_method_id'];

    protected $fillable = [
        'tenant_id', 'subscription_plan_id', 'plan_name', 'status', 'starts_on', 'ends_on',
        'max_products', 'max_branches', 'max_domains', 'auto_renew_enabled',
        'auto_renew_payment_method_id', 'auto_renew_consent_at', 'auto_renew_consented_by',
        'auto_renew_consent_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'max_products' => 'integer',
            'max_branches' => 'integer',
            'max_domains' => 'integer',
            'auto_renew_enabled' => 'boolean',
            'auto_renew_payment_method_id' => 'encrypted',
            'auto_renew_consent_at' => 'datetime',
            'auto_renew_consent_snapshot' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
