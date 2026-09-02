<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Products extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'product_name',
        'size',
        'color',
        'sale_price',
        'quantity',
        'tray_color',
        'status',
        'purchase_price',
        'eggprice',
        'totaleggs'
    ];

    protected static function booted(): void
    {
        static::saving(function (self $product) {
            // P1+P8: normalize tray_color
            if ($product->tray_color) {
                $product->tray_color = strtolower(trim($product->tray_color));
            }
            // P2: ensure totaleggs == quantity*30 on save (product definition, not loose sale)
            // Allow sale-driven desync only via controllers that directly decrement both columns
            if ($product->isDirty('quantity') || $product->isDirty('totaleggs')) {
                // If totaleggs not explicitly set, compute
                if (!$product->isDirty('totaleggs') || $product->totaleggs === null) {
                    $product->totaleggs = $product->quantity * 30;
                }
            }
            if ($product->sale_price !== null && $product->purchase_price !== null) {
                if ($product->sale_price < 0 || $product->purchase_price < 0) {
                    throw new \InvalidArgumentException('Price cannot be negative');
                }
            }
            if ($product->quantity < 0 || ($product->totaleggs !== null && $product->totaleggs < 0)) {
                throw new \InvalidArgumentException('Stock cannot be negative');
            }
        });
    }

    public function tray()
    {
        return $this->belongsTo(Tray::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status','active');
    }

}