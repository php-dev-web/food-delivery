<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    protected $fillable = ['tenant_id', 'name', 'description', 'badge', 'category', 'price', 'original_price', 'emoji', 'weight_grams', 'sort_order', 'is_available', 'iiko_product_id', 'iiko_size_id', 'image_url', 'modifier_groups'];
    protected function casts(): array { return ['price' => 'decimal:2', 'original_price' => 'decimal:2', 'is_available' => 'boolean', 'modifier_groups' => 'array']; }
    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
