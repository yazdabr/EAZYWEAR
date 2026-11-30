<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosProductOrderingTest extends TestCase
{
    use DatabaseTransactions;

    private function createReadyProduct(string $name): Product
    {
        $product = Product::create([
            'product_code' => 'POS-ORDER-' . strtoupper(uniqid()),
            'category_id' => 6,
            'name' => $name,
            'slug' => Str::slug($name . '-' . uniqid()),
            'description' => null,
            'material' => null,
            'status' => 1,
            'availability' => 'ready',
        ]);

        $size = Size::firstOrCreate(['name' => 'M']);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'size_id' => $size->id,
            'color_id' => null,
            'sku' => 'POS-ORDER-SKU-' . strtoupper(uniqid()),
            'price' => 150000,
            'weight' => 500,
            'is_active' => true,
        ]);

        Inventory::create([
            'product_variant_id' => $variant->id,
            'stock' => 5,
        ]);

        return $product;
    }

    private function loginAsSuperAdmin(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => 'super_admin',
        ]));
    }

    private function expectedProductIds(): array
    {
        $token = 'ZZPOS' . strtoupper(uniqid());

        // Sengaja dibuat acak agar urutan default (nama/terbaru) tidak lolos.
        $stadiumThird = $this->createReadyProduct(
            $token . ' Stadium Version 2099/00 - Third'
        );
        $supporterHome = $this->createReadyProduct(
            $token . ' Supporter Version 2099/00 - Home'
        );
        $polo = $this->createReadyProduct(
            $token . ' 2026/27 - Polo Shirt Grey'
        );
        $stadiumHome = $this->createReadyProduct(
            $token . ' Stadium Version 2099/00 - Home'
        );
        $supporterAway = $this->createReadyProduct(
            $token . ' Supporter Version 2099/00 - Away'
        );
        $stadiumAway = $this->createReadyProduct(
            $token . ' Stadium Version 2099/00 - Away'
        );
        $supporterThird = $this->createReadyProduct(
            $token . ' Supporter Version 2099/00 - Third'
        );

        return [
            $stadiumHome->id,
            $stadiumAway->id,
            $stadiumThird->id,
            $supporterHome->id,
            $supporterAway->id,
            $supporterThird->id,
            $polo->id,
        ];
    }

    private function assertProductsFollowExpectedOrder($response, array $expectedIds): void
    {
        foreach (['products', 'stockProducts'] as $viewDataKey) {
            $actualIds = collect($response->viewData($viewDataKey))
                ->pluck('id')
                ->filter(fn ($id) => in_array($id, $expectedIds, true))
                ->values()
                ->all();

            $this->assertSame($expectedIds, $actualIds, "Urutan {$viewDataKey} tidak sesuai.");
        }
    }

    public function test_booth_pos_products_follow_stadium_supporter_polo_order(): void
    {
        $expectedIds = $this->expectedProductIds();
        $this->loginAsSuperAdmin();

        $response = $this->get(route('admin.kasir'));
        $response->assertOk();

        $this->assertProductsFollowExpectedOrder($response, $expectedIds);
    }

    public function test_stadium_pos_products_follow_stadium_supporter_polo_order(): void
    {
        $expectedIds = $this->expectedProductIds();
        $this->loginAsSuperAdmin();

        $response = $this->get(route('admin.kasir-stadion'));
        $response->assertOk();

        $this->assertProductsFollowExpectedOrder($response, $expectedIds);
    }
}
