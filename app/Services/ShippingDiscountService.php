<?php

namespace App\Services;

use App\Models\ShippingDiscountSetting;

class ShippingDiscountService
{
    public function setting(): ShippingDiscountSetting
    {
        return ShippingDiscountSetting::query()->first()
            ?? new ShippingDiscountSetting([
                'is_enabled' => false,
                'percentage' => 0,
            ]);
    }

    public function update(bool $enabled, float $percentage): ShippingDiscountSetting
    {
        $setting = ShippingDiscountSetting::query()->first()
            ?? new ShippingDiscountSetting();

        $setting->is_enabled = $enabled;
        $setting->percentage = round(max(0, min(100, $percentage)), 2);
        $setting->save();

        return $setting->fresh();
    }

    public function isEnabled(): bool
    {
        $setting = $this->setting();

        return (bool) $setting->is_enabled;
    }

    public function discountPercentage(): float
    {
        $setting = $this->setting();

        if (! $setting->is_enabled) {
            return 0.0;
        }

        return max(0.0, min(100.0, (float) $setting->percentage));
    }

    /**
     * Calculate shipping discount for an original Biteship rate.
     *
     * @return array{original:int, subsidy:int, customer:int, percentage:float}
     */
    public function calculate(int $originalShippingCost): array
    {
        $original = max(0, $originalShippingCost);
        $percentage = $this->discountPercentage();
        $subsidy = $percentage > 0
            ? (int) round($original * $percentage / 100)
            : 0;

        $subsidy = max(0, min($original, $subsidy));

        return [
            'original' => $original,
            'subsidy' => $subsidy,
            'customer' => $original - $subsidy,
            'percentage' => $percentage,
        ];
    }

    /**
     * Apply the global shipping discount to a Biteship rate while keeping
     * the original price available for display.
     */
    public function applyToRate(array $rate): array
    {
        $original = max(0, (int) round((float) ($rate['price'] ?? 0)));
        $calculation = $this->calculate($original);

        $rate['original_price'] = $calculation['original'];
        $rate['price'] = $calculation['customer'];
        $rate['shipping_subsidy'] = $calculation['subsidy'];
        $rate['discount_percentage'] = $calculation['percentage'];

        return $rate;
    }
}
