<?php

namespace Tests\Feature;

use App\Models\FulfillmentHold;
use App\Models\FulfillmentSlot;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingDiscountSetting;
use App\Models\Transaction;
use App\Models\TransactionFulfillment;
use App\Models\TransactionShipment;
use App\Models\User;
use App\Services\BiteshipService;
use App\Services\DokuService;
use App\Services\ShippingDiscountService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class ShippingDiscountTest extends TestCase
{
    use DatabaseTransactions;

    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
        ]);
    }

    private function checkoutVariant(): ProductVariant
    {
        $variant = ProductVariant::query()
            ->with('product')
            ->whereHas('product', fn ($query) => $query->where('status', true))
            ->firstOrFail();

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => false,
        ]);

        $variant->update([
            'weight' => 250,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        return $variant;
    }

    private function ratePayload(int $price = 10000): array
    {
        return [
            'success' => true,
            'rates' => [[
                'courier_code' => 'jnt',
                'courier_name' => 'J&T',
                'service_code' => 'ez',
                'service_name' => 'EZ',
                'price' => $price,
                'duration' => '2-3 days',
                'service_type' => 'standard',
                'shipping_type' => 'parcel',
            ]],
            'raw' => [],
        ];
    }

    public function test_admin_can_update_shipping_discount_setting_and_it_persists_globally(): void
    {
        ShippingDiscountSetting::query()->delete();
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)
            ->put(route('admin.transactions.shipping-discount.update'), [
                'enabled' => '1',
                'percentage' => '10',
            ]);

        $response
            ->assertRedirect(route('admin.transactions'))
            ->assertSessionHas('success', 'Pengaturan diskon ongkir berhasil disimpan.');

        $this->assertDatabaseHas('shipping_discount_settings', [
            'is_enabled' => 1,
            'percentage' => 10.00,
        ]);

        $service = app(ShippingDiscountService::class);
        $this->assertTrue($service->isEnabled());
        $this->assertSame(10.0, $service->discountPercentage());

        $this->actingAs($admin)
            ->get(route('admin.transactions'))
            ->assertOk()
            ->assertSee('Diskon Ongkir')
            ->assertSee('open-shipping-discount-modal', false);
    }

    public function test_admin_shipping_discount_validation_rejects_invalid_percentage(): void
    {
        ShippingDiscountSetting::query()->delete();
        $admin = $this->superAdmin();

        foreach (['101', '-1'] as $percentage) {
            $this->actingAs($admin)
                ->from(route('admin.transactions'))
                ->put(route('admin.transactions.shipping-discount.update'), [
                    'enabled' => '1',
                    'percentage' => $percentage,
                ])
                ->assertRedirect(route('admin.transactions'))
                ->assertSessionHasErrors('percentage');
        }

        $this->assertDatabaseCount('shipping_discount_settings', 0);
    }

    public function test_shipping_rates_apply_enabled_shipping_discount(): void
    {
        ShippingDiscountSetting::query()->delete();
        app(ShippingDiscountService::class)->update(true, 10);

        $variant = $this->checkoutVariant();

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
        ]]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn($this->ratePayload(10000));
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'group_type' => 'pre_order',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.price', 9000)
            ->assertJsonPath('data.0.original_price', 10000)
            ->assertJsonPath('data.0.shipping_subsidy', 1000)
            ->assertJsonPath('data.0.discount_percentage', 10)
            ->assertJsonPath('shipping_discount.enabled', true)
            ->assertJsonPath('shipping_discount.percentage', 10);

        $rate = $response->json('data.0');
        $this->assertSame(9000, (int) $rate['price']);
        $this->assertSame(10000, (int) $rate['original_price']);
        $this->assertSame(1000, (int) $rate['shipping_subsidy']);
        $this->assertEquals(10, (float) $rate['discount_percentage']);
    }

    public function test_checkout_persists_shipping_breakdown_and_uses_discounted_total_for_doku(): void
    {
        ShippingDiscountSetting::query()->delete();
        app(ShippingDiscountService::class)->update(true, 10);

        $variant = $this->checkoutVariant();
        $databasePrice = (float) $variant->price;
        $expectedTotal = $databasePrice + 9000;

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => $databasePrice,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
        ]]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn($this->ratePayload(10000));
        });

        $this->mock(DokuService::class, function ($mock) use ($expectedTotal) {
            $mock->shouldReceive('isConfigured')->andReturn(true);

            $mock->shouldReceive('createVirtualAccount')
                ->once()
                ->withArgs(function (array $payload) use ($expectedTotal) {
                    return (float) $payload['amount'] === (float) number_format($expectedTotal, 2, '.', '');
                })
                ->andReturn([
                    'responseCode' => '2002500',
                    'responseMessage' => 'Success',
                    'virtualAccountNo' => '190089123456789012',
                    'paymentRequestId' => 'PAY-SHIPPING-DISCOUNT-001',
                    '_external_id' => 'EXT-SHIPPING-DISCOUNT-001',
                ]);
        });

        $response = $this->post(route('checkout.store'), [
            'name' => 'Shipping Discount Customer',
            'email' => 'shipping-discount-test@test.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Test',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',
            'pre_order_shipping_method' => 'Kurir',
            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',
            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'shipping-discount-test@test.com')
            ->firstOrFail();

        $this->assertSame(10000, (int) $transaction->original_shipping_cost);
        $this->assertSame(1000, (int) $transaction->shipping_subsidy);
        $this->assertSame(9000, (int) $transaction->shipping);
        $this->assertEquals(10.0, (float) $transaction->shipping_discount_percentage);
        $this->assertSame($databasePrice, (float) $transaction->subtotal);
        $this->assertSame(
            $databasePrice + 9000,
            (float) $transaction->total
        );

        $this->assertDatabaseHas('transaction_shipments', [
            'transaction_id' => $transaction->id,
            'shipping_cost' => 9000,
            'original_shipping_cost' => 10000,
            'shipping_subsidy' => 1000,
        ]);

        $this->assertDatabaseHas('transaction_fulfillments', [
            'transaction_id' => $transaction->id,
            'group_type' => 'pre_order',
            'shipping_cost' => 9000,
            'original_shipping_cost' => 10000,
            'shipping_subsidy' => 1000,
        ]);
    }

    public function test_admin_transaction_detail_and_invoice_show_shipping_subsidy_breakdown(): void
    {
        $admin = $this->superAdmin();
        $transaction = Transaction::factory()->create([
            'invoice_number' => 'INV-SHIPPING-DISCOUNT-TEST',
            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
            'va_number' => '1234567890123456',
            'va_expired_at' => now()->addMinutes(10),
            'subtotal' => 100000,
            'discount' => 0,
            'shipping' => 9000,
            'original_shipping_cost' => 10000,
            'shipping_subsidy' => 1000,
            'shipping_discount_percentage' => 10,
            'total' => 109000,
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.transactions.show', $transaction))
            ->assertOk()
            ->assertSee('Ongkos Kirim Biteship')
            ->assertSee('Subsidi Ongkir')
            ->assertSee('10%')
            ->assertSee('Rp 10.000')
            ->assertSee('Rp 1.000')
            ->assertSee('Rp 9.000');

        $this->actingAs($admin)
            ->get(route('admin.transactions.print', $transaction->invoice_number))
            ->assertOk()
            ->assertSee('Ongkir Biteship')
            ->assertSee('Diskon Ongkir')
            ->assertSee('Rp 10.000')
            ->assertSee('Rp 1.000')
            ->assertSee('Rp 9.000');

        $this->withSession([
            'checkout_success_invoice' => $transaction->invoice_number,
        ])
            ->get(route('checkout.success'))
            ->assertOk()
            ->assertSee('Diskon Ongkir')
            ->assertSee('Rp 10.000')
            ->assertSee('Rp 1.000')
            ->assertSee('Rp 9.000');
    }

    public function test_shipping_discount_service_rounds_and_clamps_subsidy(): void
    {
        $service = app(ShippingDiscountService::class);

        $service->update(false, 50);
        $this->assertSame([
            'original' => 10000,
            'subsidy' => 0,
            'customer' => 10000,
            'percentage' => 0.0,
        ], $service->calculate(10000));

        $service->update(true, 10);
        $this->assertSame([
            'original' => 10005,
            'subsidy' => 1001,
            'customer' => 9004,
            'percentage' => 10.0,
        ], $service->calculate(10005));

        $service->update(true, 100);
        $this->assertSame([
            'original' => 10000,
            'subsidy' => 10000,
            'customer' => 0,
            'percentage' => 100.0,
        ], $service->calculate(10000));

        $this->assertSame([
            'original' => 0,
            'subsidy' => 0,
            'customer' => 0,
            'percentage' => 100.0,
        ], $service->calculate(-500));
    }

    public function test_combined_checkout_applies_shipping_discount_once_on_combined_rate(): void
    {
        ShippingDiscountSetting::query()->delete();
        app(ShippingDiscountService::class)->update(true, 10);

        $readyProduct = Product::create([
            'product_code' => 'TEST-DISCOUNT-READY-' . uniqid(),
            'category_id' => 6,
            'name' => 'Test Discount Ready',
            'slug' => 'test-discount-ready-' . uniqid(),
            'description' => 'Temporary product for automated test',
            'material' => 'Mesh',
            'availability' => 'ready',
            'status' => true,
            'customization_enabled' => false,
            'customization_price' => 0,
            'longsleeve_enabled' => false,
            'longsleeve_price' => 0,
            'patch_enabled' => false,
            'patch_price' => 0,
        ]);

        $readyVariant = ProductVariant::create([
            'product_id' => $readyProduct->id,
            'size_id' => 1,
            'color_id' => 1,
            'sku' => 'TEST-DISCOUNT-READY-' . uniqid(),
            'price' => 200000,
            'weight' => 250,
        ]);

        Inventory::create([
            'product_variant_id' => $readyVariant->id,
            'stock' => 10,
        ]);

        $preOrderProduct = Product::create([
            'product_code' => 'TEST-DISCOUNT-PO-' . uniqid(),
            'category_id' => 6,
            'name' => 'Test Discount Preorder',
            'slug' => 'test-discount-po-' . uniqid(),
            'description' => 'Temporary product for automated test',
            'material' => 'Mesh',
            'availability' => 'pre_order',
            'status' => true,
            'customization_enabled' => false,
            'customization_price' => 0,
            'longsleeve_enabled' => false,
            'longsleeve_price' => 0,
            'patch_enabled' => false,
            'patch_price' => 0,
        ]);

        $preOrderVariant = ProductVariant::create([
            'product_id' => $preOrderProduct->id,
            'size_id' => 1,
            'color_id' => 1,
            'sku' => 'TEST-DISCOUNT-PO-' . uniqid(),
            'price' => 200000,
            'weight' => 250,
        ]);

        Inventory::create([
            'product_variant_id' => $preOrderVariant->id,
            'stock' => 10,
        ]);

        FulfillmentHold::query()->delete();
        FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->update(['capacity' => 100, 'used_count' => 0]);

        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00:00'));

        Session::put('cart', [
            [
                'variant_id' => $readyVariant->id,
                'price' => 200000,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
            [
                'variant_id' => $preOrderVariant->id,
                'price' => 200000,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->twice()
                ->andReturn($this->ratePayload(15000));
        });

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createVirtualAccount')
                ->once()
                ->withArgs(fn (array $payload) => (float) $payload['amount'] === 413500.0)
                ->andReturn([
                    'responseCode' => '2002500',
                    'responseMessage' => 'Success',
                    'virtualAccountNo' => '190089123456789012',
                    'paymentRequestId' => 'PAY-COMBINED-DISCOUNT-001',
                    '_external_id' => 'EXT-COMBINED-DISCOUNT-001',
                ]);
        });

        try {
            $this->post(route('checkout.store'), [
                'name' => 'Combined Discount Customer',
                'email' => 'combined-shipping-discount@test.com',
                'phone' => '08123456789',
                'shipping_address' => 'Alamat Combined',
                'shipping_district' => 'District',
                'shipping_city' => 'Banjarmasin',
                'shipping_province' => 'Kalimantan Selatan',
                'shipping_postal_code' => '70111',
                'fulfillment_mode' => 'combined',
                'ready_shipping_method' => 'Kurir',
                'ready_courier_code' => 'jnt',
                'ready_courier_service_code' => 'ez',
                'pre_order_shipping_method' => 'Kurir',
                'pre_order_courier_code' => 'jnt',
                'pre_order_courier_service_code' => 'ez',
                'payment_method' => 'VA',
                'va_bank' => 'MANDIRI',
            ])->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'combined-shipping-discount@test.com')
                ->firstOrFail();

            $this->assertSame(15000, (int) $transaction->original_shipping_cost);
            $this->assertSame(1500, (int) $transaction->shipping_subsidy);
            $this->assertSame(13500, (int) $transaction->shipping);
            $this->assertEquals(10.0, (float) $transaction->shipping_discount_percentage);
            $this->assertSame(413500.0, (float) $transaction->total);

            $readyFulfillment = TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'ready')
                ->firstOrFail();
            $preOrderFulfillment = TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'pre_order')
                ->firstOrFail();

            $this->assertSame(0, (int) $readyFulfillment->shipping_cost);
            $this->assertSame(0, (int) $readyFulfillment->original_shipping_cost);
            $this->assertSame(0, (int) $readyFulfillment->shipping_subsidy);
            $this->assertSame(0, (int) $preOrderFulfillment->shipping_cost);
            $this->assertSame(0, (int) $preOrderFulfillment->original_shipping_cost);
            $this->assertSame(0, (int) $preOrderFulfillment->shipping_subsidy);

            $shipments = TransactionShipment::query()
                ->where('transaction_id', $transaction->id)
                ->get();

            $this->assertCount(1, $shipments);
            $this->assertSame(13500, (int) $shipments->first()->shipping_cost);
            $this->assertSame(15000, (int) $shipments->first()->original_shipping_cost);
            $this->assertSame(1500, (int) $shipments->first()->shipping_subsidy);
        } finally {
            Carbon::setTestNow();
        }
    }
}
