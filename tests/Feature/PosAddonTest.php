<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosAddonTest extends TestCase
{
    use DatabaseTransactions;

    public static function cashierRoutes(): array
    {
        return [
            'Kasir Booth' => [
                'admin.kasir.checkout',
                'admin.kasir-transactions.index',
                Transaction::SOURCE_POS,
                'admin.kasir',
            ],
            'Kasir Stadion' => [
                'admin.kasir-stadion.checkout',
                'admin.stadium-transactions.index',
                Transaction::SOURCE_STADIUM,
                'admin.kasir-stadion',
            ],
        ];
    }

    public static function disabledAddonPayloads(): array
    {
        $cases = [];

        foreach (self::cashierRoutes() as $label => $route) {
            $cases[$label . ' - Patch'] = [$route[0], ['is_patch' => true]];
            $cases[$label . ' - NNS'] = [$route[0], ['is_nns' => true]];
        }

        return $cases;
    }

    private function createAddonVariant(array $productOverrides = []): ProductVariant
    {
        $product = Product::create(array_merge([
            'product_code' => 'ADDON-TEST-' . strtoupper(uniqid()),
            'category_id' => 6,
            'name' => 'Produk Addon Test ' . strtoupper(uniqid()),
            'slug' => 'produk-addon-test-' . uniqid(),
            'description' => null,
            'material' => null,
            'status' => 1,
            'availability' => 'ready',
            'customization_enabled' => false,
            'customization_price' => 0,
            'patch_enabled' => false,
            'patch_price' => 0,
            'longsleeve_enabled' => false,
            'longsleeve_price' => 0,
        ], $productOverrides));

        $size = Size::firstOrCreate(['name' => 'M']);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'size_id' => $size->id,
            'color_id' => null,
            'sku' => 'ADDON-TEST-SKU-' . strtoupper(uniqid()),
            'price' => 100000,
            'weight' => 500,
            'is_active' => true,
        ]);

        Inventory::create([
            'product_variant_id' => $variant->id,
            'stock' => 20,
        ]);

        return $variant;
    }

    private function loginAsSuperAdmin(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => 'super_admin',
        ]));
    }

    private function checkout(string $routeName, array $items)
    {
        return $this->postJson(route($routeName), [
            'payment_method' => 'CASH',
            'discount' => 0,
            'items' => $items,
        ]);
    }

    #[DataProvider('cashierRoutes')]
    public function test_checkout_stores_patch_and_nns_prices_with_quantity(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => true,
            'patch_price' => 25000,
            'customization_enabled' => true,
            'customization_price' => 75000,
        ]);

        $this->loginAsSuperAdmin();

        $response = $this->checkout($checkoutRoute, [[
            'id' => $variant->id,
            'qty' => 2,
            'is_patch' => true,
            'is_nns' => true,
        ]]);

        $response->assertOk()
            ->assertJsonPath('payment_method', 'CASH')
            ->assertJsonPath('status', Transaction::ORDER_COMPLETED)
            ->assertJsonPath('redirect', route($redirectRoute));

        $transaction = Transaction::query()
            ->where('invoice_number', $response->json('invoice_number'))
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame($source, $transaction->source);
        $this->assertEquals(400000, (float) $transaction->subtotal);
        $this->assertEquals(400000, (float) $transaction->total);
        $this->assertSame(2, (int) $item->qty);
        $this->assertEquals(200000, (float) $item->price);
        $this->assertEquals(400000, (float) $item->subtotal);
        $this->assertTrue((bool) $item->is_patch);
        $this->assertSame(25000, (int) $item->patch_price);
        $this->assertSame('NNS', $item->custom_name);
        $this->assertNull($item->custom_number);
    }

    #[DataProvider('cashierRoutes')]
    public function test_checkout_does_not_charge_unselected_addons(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => true,
            'patch_price' => 25000,
            'customization_enabled' => true,
            'customization_price' => 75000,
        ]);

        $this->loginAsSuperAdmin();

        $response = $this->checkout($checkoutRoute, [[
            'id' => $variant->id,
            'qty' => 2,
        ]]);

        $response->assertOk()
            ->assertJsonPath('redirect', route($redirectRoute));

        $transaction = Transaction::query()
            ->where('invoice_number', $response->json('invoice_number'))
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertEquals(200000, (float) $transaction->total);
        $this->assertEquals(100000, (float) $item->price);
        $this->assertEquals(200000, (float) $item->subtotal);
        $this->assertFalse((bool) $item->is_patch);
        $this->assertSame(0, (int) $item->patch_price);
        $this->assertNull($item->custom_name);
    }

    #[DataProvider('cashierRoutes')]
    public function test_patch_and_nns_prices_can_be_selected_independently(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => true,
            'patch_price' => 25000,
            'customization_enabled' => true,
            'customization_price' => 75000,
        ]);

        $this->loginAsSuperAdmin();

        $patchOnly = $this->checkout($checkoutRoute, [[
            'id' => $variant->id,
            'qty' => 1,
            'is_patch' => true,
            'is_nns' => false,
        ]]);

        $patchOnly->assertOk()
            ->assertJsonPath('redirect', route($redirectRoute));

        $patchTransaction = Transaction::query()
            ->where('invoice_number', $patchOnly->json('invoice_number'))
            ->firstOrFail();
        $patchItem = $patchTransaction->items()->firstOrFail();

        $this->assertEquals(125000, (float) $patchItem->price);
        $this->assertTrue((bool) $patchItem->is_patch);
        $this->assertSame(25000, (int) $patchItem->patch_price);
        $this->assertNull($patchItem->custom_name);

        $nnsOnly = $this->checkout($checkoutRoute, [[
            'id' => $variant->id,
            'qty' => 1,
            'is_patch' => false,
            'is_nns' => true,
        ]]);

        $nnsOnly->assertOk()
            ->assertJsonPath('redirect', route($redirectRoute));

        $nnsTransaction = Transaction::query()
            ->where('invoice_number', $nnsOnly->json('invoice_number'))
            ->firstOrFail();
        $nnsItem = $nnsTransaction->items()->firstOrFail();

        $this->assertEquals(175000, (float) $nnsItem->price);
        $this->assertFalse((bool) $nnsItem->is_patch);
        $this->assertSame(0, (int) $nnsItem->patch_price);
        $this->assertSame('NNS', $nnsItem->custom_name);
    }

    #[DataProvider('disabledAddonPayloads')]
    public function test_checkout_rejects_addon_when_product_feature_is_disabled(
        string $checkoutRoute,
        array $addonPayload
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => false,
            'patch_price' => 25000,
            'customization_enabled' => false,
            'customization_price' => 75000,
        ]);

        $this->loginAsSuperAdmin();

        $transactionCount = Transaction::query()->count();

        $response = $this->checkout($checkoutRoute, [array_merge([
            'id' => $variant->id,
            'qty' => 1,
        ], $addonPayload)]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertSame($transactionCount, Transaction::query()->count());
    }

    #[DataProvider('cashierRoutes')]
    public function test_checkout_ignores_addon_prices_sent_from_browser(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => true,
            'patch_price' => 25000,
            'customization_enabled' => true,
            'customization_price' => 75000,
        ]);

        $this->loginAsSuperAdmin();

        $response = $this->checkout($checkoutRoute, [[
            'id' => $variant->id,
            'qty' => 1,
            'is_patch' => true,
            'is_nns' => true,
            'price' => 1,
            'patch_price' => 1,
            'nns_price' => 1,
            'customization_price' => 1,
        ]]);

        $response->assertOk()
            ->assertJsonPath('redirect', route($redirectRoute));

        $transaction = Transaction::query()
            ->where('invoice_number', $response->json('invoice_number'))
            ->firstOrFail();
        $item = $transaction->items()->firstOrFail();

        $this->assertEquals(200000, (float) $transaction->total);
        $this->assertEquals(200000, (float) $item->price);
        $this->assertSame(25000, (int) $item->patch_price);
        $this->assertSame('NNS', $item->custom_name);
    }

    #[DataProvider('cashierRoutes')]
    public function test_cashier_page_uses_latest_product_addon_prices(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'patch_enabled' => true,
            'patch_price' => 33331,
            'customization_enabled' => true,
            'customization_price' => 44441,
        ]);

        $product = $variant->product;
        $this->loginAsSuperAdmin();

        $this->get(route($pageRoute))
            ->assertOk()
            ->assertSee('33331')
            ->assertSee('44441')
            ->assertSee('Tambah Patch')
            ->assertSee('Tambah NNS')
            ->assertSee('data-patch-enabled="1"', false)
            ->assertSee('data-nns-enabled="1"', false);

        $product->update([
            'patch_price' => 55553,
            'customization_price' => 66661,
        ]);

        $this->get(route($pageRoute))
            ->assertOk()
            ->assertSee('55553')
            ->assertSee('66661')
            ->assertDontSee('33331')
            ->assertDontSee('44441');
    }

    #[DataProvider('cashierRoutes')]
    public function test_cashier_page_marks_polo_without_addon_options(
        string $checkoutRoute,
        string $redirectRoute,
        string $source,
        string $pageRoute
    ): void {
        $variant = $this->createAddonVariant([
            'name' => 'Polo Shirt Grey Test ' . strtoupper(uniqid()),
            'patch_enabled' => false,
            'patch_price' => 0,
            'customization_enabled' => false,
            'customization_price' => 0,
        ]);

        $this->loginAsSuperAdmin();

        $response = $this->get(route($pageRoute));
        $response->assertOk();

        $this->assertMatchesRegularExpression(
            '/data-product-id="' . $variant->product_id . '"\s+'
                . 'data-patch-enabled="0"\s+'
                . 'data-nns-enabled="0"/',
            $response->getContent()
        );
    }
}
