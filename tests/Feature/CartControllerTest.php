<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CartControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function activeVariant(): ProductVariant
    {
        $variant = ProductVariant::query()
            ->with('product')
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        Inventory::query()->updateOrCreate(
            [
                'product_variant_id' => $variant->id,
            ],
            [
                'stock' => 10,
            ]
        );

        return $variant->fresh(['product']);
    }

    private function addPayload(ProductVariant $variant, array $overrides = []): array
    {
        return array_merge([
            'variant_id' => $variant->id,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
        ], $overrides);
    }

    public function test_cart_page_shows_checkout_confirmation_popup(): void
    {
        $response = $this->withSession([
            'cart' => [[
                'image' => 'https://example.com/jersey.jpg',
                'product_name' => 'Jersey Test',
                'size_name' => 'L',
                'qty' => 1,
                'stock' => 5,
                'price' => 100000,
            ]],
        ])->get(route('cart.index'));

        $response->assertOk();
        $response->assertSee('data-checkout-url="'.route('checkout.index').'"', false);
        $response->assertSee('role="dialog"', false);
        $response->assertSee('aria-modal="true"', false);
        $response->assertSee('Pesanan Sudah Sesuai?', false);
        $response->assertSee('Periksa kembali produk dan ukuran pilihan Anda.', false);
        $response->assertSee('Ukuran yang sudah dibeli tidak dapat ditukar.', false);
        $response->assertSee('Periksa Kembali', false);
        $response->assertSee('Ya, Lanjutkan Checkout', false);
        $response->assertDontSee('Pastikan Pesanan Anda Sudah Benar!', false);
        $response->assertDontSee('cart-confirm-check', false);
        $response->assertDontSee('cart-confirm-check-draw', false);
    }

    public function test_cart_rejects_closed_pre_order_product(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => true,
        ]);

        $response = $this->from('/shop')->post(
            route('cart.add'),
            $this->addPayload($variant)
        );

        $response->assertRedirect('/shop');
        $response->assertSessionHas('error');

        $this->assertEmpty(session('cart', []));
    }
    public function test_custom_off_without_custom_input_has_no_fee(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => false,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant)
        );

        $response->assertRedirect();

        $cart = session('cart');

        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $this->assertSame(
            (float) $variant->price,
            (float) $item['price']
        );

        $this->assertSame('', $item['custom_name']);
        $this->assertSame('', $item['custom_number']);
    }

    public function test_custom_on_without_custom_input_has_no_fee(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => true,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant)
        );

        $response->assertRedirect();

        $cart = session('cart');

        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $this->assertSame(
            (float) $variant->price,
            (float) $item['price']
        );
    }

    public function test_custom_on_with_name_applies_database_fee_once(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => true,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'custom_name' => 'MESSI',
            ])
        );

        $response->assertRedirect();

        $cart = session('cart');

        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $expectedPrice = (float) $variant->price + 150000;

        $this->assertSame(
            $expectedPrice,
            (float) $item['price']
        );

        $this->assertSame('MESSI', $item['custom_name']);
        $this->assertSame('', $item['custom_number']);
    }

    public function test_custom_on_with_name_and_number_applies_database_fee_only_once(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => true,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'custom_name' => 'MESSI',
                'custom_number' => '10',
            ])
        );

        $response->assertRedirect();

        $cart = session('cart');

        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $expectedPrice = (float) $variant->price + 150000;

        $this->assertSame(
            $expectedPrice,
            (float) $item['price']
        );

        $this->assertSame('MESSI', $item['custom_name']);
        $this->assertSame('10', $item['custom_number']);
    }

    public function test_custom_off_with_custom_input_is_rejected(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => false,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'custom_name' => 'MESSI',
                'custom_number' => '10',
            ])
        );

        $response->assertRedirect();

        $response->assertSessionHas(
            'error',
            'Produk ini tidak menyediakan custom nama atau nomor.'
        );

        $this->assertEmpty(session('cart', []));
    }

    public function test_custom_name_accepts_barito_player_korneles_howay(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => true,
            'customization_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'custom_name' => 'KORNELES HOWAY',
                'custom_number' => '8',
            ])
        );

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $cart = session('cart');
        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $this->assertSame('KORNELES HOWAY', $item['custom_name']);
        $this->assertSame('8', $item['custom_number']);
        $this->assertSame(
            (float) $variant->price + 150000,
            (float) $item['price']
        );
    }

    public function test_custom_name_longer_than_15_characters_is_rejected(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'customization_enabled' => true,
            'customization_price' => 150000,
        ]);

        $response = $this->from('/product')
            ->post(
                route('cart.add'),
                $this->addPayload($variant, [
                    'custom_name' => 'KORNELES HOWAYYY',
                ])
            );

        $response->assertRedirect('/product');
        $response->assertSessionHasErrors('custom_name');
        $this->assertEmpty(session('cart', []));
    }

    public function test_longsleeve_on_applies_database_fee(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'longsleeve_enabled' => true,
            'longsleeve_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 1,
            ])
        );

        $response->assertRedirect();

        $cart = session('cart');
        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $this->assertSame(
            (float) $variant->price + 150000,
            (float) $item['price']
        );

        $this->assertTrue((bool) $item['is_longsleeve']);
        $this->assertSame(150000, (int) $item['longsleeve_price']);
    }

    public function test_longsleeve_on_for_disabled_product_is_rejected(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'longsleeve_enabled' => false,
            'longsleeve_price' => 150000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 1,
            ])
        );

        $response->assertRedirect();
        $this->assertEmpty(session('cart', []));
    }

    public function test_regular_and_longsleeve_choices_create_separate_cart_items(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'longsleeve_enabled' => true,
            'longsleeve_price' => 150000,
        ]);

        $regularResponse = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 0,
            ])
        );

        $regularResponse->assertRedirect();

        $longsleeveResponse = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 1,
            ])
        );

        $longsleeveResponse->assertRedirect();

        $cart = session('cart');

        $this->assertCount(2, $cart);

        $items = array_values($cart);

        $regularItem = collect($items)->first(
            fn ($item) => !(bool) ($item['is_longsleeve'] ?? false)
        );

        $longsleeveItem = collect($items)->first(
            fn ($item) => (bool) ($item['is_longsleeve'] ?? false)
        );

        $this->assertNotNull($regularItem);
        $this->assertNotNull($longsleeveItem);

        $this->assertSame(
            (float) $variant->price,
            (float) $regularItem['price']
        );

        $this->assertSame(
            (float) $variant->price + 150000,
            (float) $longsleeveItem['price']
        );
    }

    public function test_patch_on_applies_database_fee(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'patch_enabled' => true,
            'patch_price' => 25000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_patch' => 1,
            ])
        );

        $response->assertRedirect();

        $cart = session('cart');
        $this->assertCount(1, $cart);

        $item = array_values($cart)[0];

        $this->assertSame(
            (float) $variant->price + 25000,
            (float) $item['price']
        );

        $this->assertTrue((bool) $item['is_patch']);
        $this->assertSame(25000, (int) $item['patch_price']);
    }

    public function test_patch_on_for_disabled_product_is_rejected(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'patch_enabled' => false,
            'patch_price' => 25000,
        ]);

        $response = $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_patch' => 1,
            ])
        );

        $response->assertRedirect();

        $response->assertSessionHas(
            'error',
            'Produk ini tidak menyediakan pilihan Patch.'
        );

        $this->assertEmpty(session('cart', []));
    }

    public function test_cart_keeps_patch_choices_separate_and_supports_both_options(): void
    {
        $variant = $this->activeVariant();

        $variant->product->update([
            'longsleeve_enabled' => true,
            'longsleeve_price' => 150000,
            'patch_enabled' => true,
            'patch_price' => 25000,
        ]);

        // Produk biasa
        $this->post(
            route('cart.add'),
            $this->addPayload($variant)
        )->assertRedirect();

        // Patch saja
        $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_patch' => 1,
            ])
        )->assertRedirect();

        // Longsleeve saja
        $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 1,
            ])
        )->assertRedirect();

        // Longsleeve dan Patch
        $this->post(
            route('cart.add'),
            $this->addPayload($variant, [
                'is_longsleeve' => 1,
                'is_patch' => 1,
            ])
        )->assertRedirect();

        $items = array_values(session('cart', []));

        $this->assertCount(4, $items);

        $expected = [
            [false, false, (float) $variant->price],
            [false, true, (float) $variant->price + 25000],
            [true, false, (float) $variant->price + 150000],
            [true, true, (float) $variant->price + 150000 + 25000],
        ];

        foreach ($expected as [$longsleeve, $patch, $price]) {
            $item = collect($items)->first(
                fn ($item) =>
                    (bool) ($item['is_longsleeve'] ?? false) === $longsleeve
                    && (bool) ($item['is_patch'] ?? false) === $patch
            );

            $this->assertNotNull(
                $item,
                'Kombinasi Longsleeve dan Patch tidak ditemukan.'
            );

            $this->assertEquals($price, (float) $item['price']);
        }
    }
}
