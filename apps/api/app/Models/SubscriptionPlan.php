<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'name', 'slug', 'amount', 'currency', 'duration_days',
        'max_products', 'max_branches', 'max_domains', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'duration_days' => 'integer',
            'max_products' => 'integer',
            'max_branches' => 'integer',
            'max_domains' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
