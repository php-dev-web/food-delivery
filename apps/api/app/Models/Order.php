<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $hidden = ['iiko_submission_key', 'request_key', 'request_fingerprint', 'iiko_retry_requires_new_key'];
    protected $fillable = ['tenant_id', 'branch_id', 'branch_name_snapshot', 'branch_address_snapshot', 'pos_adapter', 'public_id', 'iiko_submission_key', 'request_key', 'request_fingerprint', 'iiko_retry_requires_new_key', 'customer_phone', 'fulfillment_type', 'address', 'delivery_latitude', 'delivery_longitude', 'delivery_estimate', 'status', 'sync_status', 'subtotal', 'total', 'iiko_correlation_id', 'iiko_order_id', 'iiko_sync_error', 'iiko_delivery_status'];
    protected function casts(): array { return ['subtotal' => 'decimal:2', 'total' => 'decimal:2', 'delivery_latitude' => 'decimal:7', 'delivery_longitude' => 'decimal:7', 'delivery_estimate' => 'array', 'iiko_retry_requires_new_key' => 'boolean']; }
    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function items(): HasMany { return $this->hasMany(OrderItem::class); }

    public function resolvedPosAdapter(?string $tenantAdapter = null): string
    {
        if (in_array($this->pos_adapter, ['fake', 'iiko'], true)) {
            return $this->pos_adapter;
        }
        if (str_starts_with((string) $this->iiko_order_id, 'DEMO-')) {
            return 'fake';
        }
        if (filled($this->iiko_order_id)) {
            return 'iiko';
        }

        return $tenantAdapter ?: 'fake';
    }
}
