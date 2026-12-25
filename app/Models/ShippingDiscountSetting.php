<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingDiscountSetting extends Model
{
    protected $fillable = [
        'is_enabled',
        'percentage',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'percentage' => 'decimal:2',
    ];
}
