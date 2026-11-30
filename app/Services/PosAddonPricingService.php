<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

class PosAddonPricingService
{
    /**
     * Validasi dan hitung add-on POS berdasarkan data produk terbaru.
     *
     * Harga tidak pernah diambil dari request. Patch memakai patch_price,
     * sedangkan NNS memakai customization_price dan ditandai melalui
     * custom_name agar kompatibel dengan struktur transaction_items.
     *
     * @return array{patch: bool, patch_price: int, nns: bool, nns_price: int, custom_name: ?string}
     */
    public function resolve(Product $product, array $item): array
    {
        $isPatch = (bool) ($item['is_patch'] ?? false);

        if ($isPatch && ! $product->patch_enabled) {
            throw ValidationException::withMessages([
                'items' => 'Produk ini tidak menyediakan pilihan Patch.',
            ]);
        }

        $isNns = (bool) ($item['is_nns'] ?? false);

        if ($isNns && ! $product->customization_enabled) {
            throw ValidationException::withMessages([
                'items' => 'Produk ini tidak menyediakan pilihan NNS.',
            ]);
        }

        return [
            'patch' => $isPatch,
            'patch_price' => $isPatch ? (int) $product->patch_price : 0,
            'nns' => $isNns,
            'nns_price' => $isNns ? (int) $product->customization_price : 0,
            'custom_name' => $isNns ? 'NNS' : null,
        ];
    }
}
