<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = ['order_id', 'product_id', 'name_snapshot', 'unit_price', 'quantity', 'line_total', 'iiko_product_id', 'iiko_size_id', 'modifiers_snapshot'];
    protected function casts(): array { return ['unit_price' => 'decimal:2', 'line_total' => 'decimal:2', 'modifiers_snapshot' => 'array']; }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
