<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tenant extends Model
{
    protected $hidden = ['iiko_api_key'];
    protected $fillable = ['name', 'slug', 'is_active', 'mobile_app_id', 'mobile_app_name', 'storefront_name', 'tagline', 'hero_title', 'hero_description', 'phone', 'address', 'primary_color', 'accent_color', 'accepts_delivery', 'accepts_pickup', 'delivery_min_minutes', 'delivery_max_minutes', 'free_delivery_minimum', 'minimum_delivery_order_amount', 'delivery_zones', 'opening_hours', 'about_title', 'about_text', 'pos_adapter', 'iiko_api_key', 'iiko_organization_id', 'iiko_terminal_group_id', 'iiko_external_menu_id', 'iiko_price_category_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'accepts_delivery' => 'boolean', 'accepts_pickup' => 'boolean', 'delivery_zones' => 'array', 'iiko_api_key' => 'encrypted'];
    }

    public function branches(): HasMany { return $this->hasMany(Branch::class); }
    public function products(): HasMany { return $this->hasMany(Product::class); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }
    public function domains(): HasMany { return $this->hasMany(TenantDomain::class); }
    public function mobileAppBuilds(): HasMany { return $this->hasMany(MobileAppBuild::class); }
    public function subscription(): HasOne { return $this->hasOne(TenantSubscription::class); }
    public function billingPayments(): HasMany { return $this->hasMany(BillingPayment::class); }
    public function invitations(): HasMany { return $this->hasMany(TenantInvitation::class); }
    public function users(): BelongsToMany { return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps(); }

    public function hasPlatformAccess(): bool
    {
        $subscription = $this->relationLoaded('subscription')
            ? $this->getRelation('subscription')
            : $this->subscription()->first();

        return $this->is_active
            && $subscription !== null
            && in_array($subscription->status, ['active', 'trialing'], true)
            && (!$subscription->starts_on || $subscription->starts_on->lte(today()))
            && (!$subscription->ends_on || $subscription->ends_on->gte(today()));
    }
}
