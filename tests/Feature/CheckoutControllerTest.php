<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\ProductVariant;
use App\Services\DokuService;
use App\Services\BiteshipService;
use App\Models\Transaction;
use App\Services\DokuQrisService;
use App\Services\DokuMinimarketService;
use App\Models\FulfillmentSlot;
use App\Models\FulfillmentHold;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Models\OrderEmailOutbox;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;
use Mockery;
use App\Jobs\SendOrderCreatedEmail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;

class CheckoutControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function mockDokuSuccess(): void
    {
        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->andReturn(true);

            $mock->shouldReceive('createVirtualAccount')
                ->once()
                ->andReturn([
                    'responseCode' => '2002500',
                    'responseMessage' => 'Success',
                    'virtualAccountNo' => '190089123456789012',
                    'paymentRequestId' => 'PAY-TEST-001',
                    '_external_id' => 'EXT-TEST-001',
                ]);
        });
    }

    private function mockQrisSuccess(): void
    {
        $this->mock(DokuQrisService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->andReturn(true);

            $mock->shouldReceive('generateQr')
                ->once()
                ->andReturnUsing(function (
                    string $partnerReferenceNo,
                    $amount,
                    ?string $validityPeriod = null
                ) {
                    return [
                        'responseCode' => '2004700',
                        'responseMessage' => 'Successful',
                        'referenceNo' => 'DOKU-QRIS-REF-001',
                        'partnerReferenceNo' => $partnerReferenceNo,
                        'qrContent' => '000201010212...',
                        'terminalId' => 'TEST-TERMINAL-ID',
                        '_external_id' => 'EXT-QRIS-001',
                    ];
                });
        });
    }

    private function mockAlfamartSuccess(): void
    {
        $this->mock(DokuMinimarketService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->once()
                ->andReturn(true);

            $mock->shouldReceive('createAlfamartPaymentCode')
                ->once()
                ->andReturnUsing(function (
                    string $invoiceNumber,
                    int|float|string $amount,
                    string $customerName,
                    string $requestId,
                    ?string $customerEmail = null,
                    ?string $info = null
                ) {
                    return [
                        'order' => [
                            'invoice_number' => $invoiceNumber,
                            'amount' => (int) $amount,
                        ],
                        'online_to_offline_info' => [
                            'payment_code' => '1900600000000046',
                        ],
                        '_request_id' => $requestId,
                    ];
                });
        });
    }

    public function test_checkout_pickup_does_not_call_biteship_and_saves_pickup_details(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->update([
            'weight' => 250,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        $databasePrice = (float) $variant->price;

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $databasePrice,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);

        $biteship->shouldReceive('getCourierRates')
            ->never();

        $this->mockDokuSuccess();

        $pickupDate = now()->addDay()->format('Y-m-d');

        $response = $this->post(route('checkout.store'), [
            'name' => 'Pickup Customer',
            'email' => 'pickup-test@test.com',
            'phone' => '08123456780',
            'shipping_address' => 'Alamat Pickup',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            ...($variant->product->availability === 'ready'
                ? [
                    'ready_shipping_method' => 'Ambil di Tempat',
                    'ready_pickup_date' => $pickupDate,
                    'ready_pickup_time_start' => '09:00',
                    'ready_pickup_time_end' => '11:00',
                ]
                : [
                    'pre_order_shipping_method' => 'Ambil di Tempat',
                    'pre_order_pickup_date' => $pickupDate,
                    'pre_order_pickup_time_start' => '09:00',
                    'pre_order_pickup_time_end' => '11:00',
                ]),

            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'pickup-test@test.com')
            ->firstOrFail();

        $this->assertSame(
            $databasePrice,
            (float) $transaction->subtotal
        );

        $this->assertSame(
            0.0,
            (float) $transaction->shipping
        );

        $this->assertSame(
            $databasePrice - (float) $transaction->discount,
            (float) $transaction->total
        );

        $this->assertSame(
            'Ambil di Tempat',
            $transaction->shipping_method
        );

        $this->assertSame(
            $pickupDate,
            $transaction->pickup_date->toDateString()
        );

        $this->assertSame(
            '09:00:00',
            $transaction->pickup_time_start
        );

        $this->assertSame(
            '11:00:00',
            $transaction->pickup_time_end
        );

        $this->assertNull($transaction->courier_code);
        $this->assertNull($transaction->courier_service_code);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transaction->id,
            'price' => $databasePrice,
        ]);
        $this->assertSame(
            $pickupDate,
            $transaction->fulfillment_date->toDateString()
        );
        $this->assertSame(
            $pickupDate,
            $transaction->pickup_date->toDateString()
        );
    }

    public function test_checkout_creates_pending_transaction_with_alfamart(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->update([
            'weight' => 250,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        $databasePrice = (float) $variant->price;

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $databasePrice,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);

        $biteship->shouldReceive('getCourierRates')
            ->never();

        $this->mockAlfamartSuccess();

        $pickupDate = now()->addDay()->format('Y-m-d');

        $response = $this->post(route('checkout.store'), [
            'name' => 'Alfamart Customer',
            'email' => 'alfamart-test@test.com',
            'phone' => '08123456780',
            'shipping_address' => 'Alamat Pickup',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            ...($variant->product->availability === 'ready'
                ? [
                    'ready_shipping_method' => 'Ambil di Tempat',
                    'ready_pickup_date' => $pickupDate,
                    'ready_pickup_time_start' => '09:00',
                    'ready_pickup_time_end' => '11:00',
                ]
                : [
                    'pre_order_shipping_method' => 'Ambil di Tempat',
                    'pre_order_pickup_date' => $pickupDate,
                    'pre_order_pickup_time_start' => '09:00',
                    'pre_order_pickup_time_end' => '11:00',
                ]),

            'payment_method' => 'ALFAMART',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'alfamart-test@test.com')
            ->firstOrFail();

        $this->assertSame('PENDING', $transaction->status);
        $this->assertSame('ALFAMART', $transaction->payment_method);
        $this->assertSame('ALFAMART', $transaction->minimarket_store);
        $this->assertSame(
            '1900600000000046',
            $transaction->minimarket_payment_code
        );

        $this->assertNotEmpty($transaction->minimarket_request_id);
        $this->assertNotNull($transaction->minimarket_expired_at);
        $this->assertIsArray($transaction->minimarket_response);

        $this->assertSame(
            $databasePrice,
            (float) $transaction->subtotal
        );
    }

    public function test_checkout_keeps_pending_transaction_when_alfamart_api_fails(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->update([
            'weight' => 250,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);

        $biteship->shouldReceive('getCourierRates')
            ->never();

        $this->mock(DokuMinimarketService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->once()
                ->andReturn(true);

            $mock->shouldReceive('createAlfamartPaymentCode')
                ->once()
                ->andThrow(new \RuntimeException('DOKU API unavailable'));
        });

        $pickupDate = now()->addDay()->format('Y-m-d');

        $response = $this->post(route('checkout.store'), [
            'name' => 'Alfamart Failure Customer',
            'email' => 'alfamart-failure@test.com',
            'phone' => '08123456780',
            'shipping_address' => 'Alamat Pickup',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            ...($variant->product->availability === 'ready'
                ? [
                    'ready_shipping_method' => 'Ambil di Tempat',
                    'ready_pickup_date' => $pickupDate,
                    'ready_pickup_time_start' => '09:00',
                    'ready_pickup_time_end' => '11:00',
                ]
                : [
                    'pre_order_shipping_method' => 'Ambil di Tempat',
                    'pre_order_pickup_date' => $pickupDate,
                    'pre_order_pickup_time_start' => '09:00',
                    'pre_order_pickup_time_end' => '11:00',
                ]),

            'payment_method' => 'ALFAMART',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'alfamart-failure@test.com')
            ->firstOrFail();

        $this->assertSame('PENDING', $transaction->status);
        $this->assertSame('ALFAMART', $transaction->payment_method);
        $this->assertSame('ALFAMART', $transaction->minimarket_store);
        $this->assertNull($transaction->minimarket_payment_code);
        $this->assertNotEmpty($transaction->minimarket_request_id);
        $this->assertNotNull($transaction->minimarket_expired_at);
    }

    public function test_checkout_creates_pending_transaction_with_va(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [
                        [
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ],
                    ],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'customer@test.com',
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

        $response
            ->assertRedirect(route('checkout.success'));

        $this->assertDatabaseHas('transactions', [
            'status' => 'PENDING',
            'va_number' => '190089123456789012',
            'payment_method' => 'VA',
            'courier_code' => 'jnt',
            'courier_service_code' => 'ez',
            'shipping' => 8000,
        ]);

        $transaction = \App\Models\Transaction::query()
            ->where('va_number', '190089123456789012')
            ->firstOrFail();

        $this->assertSame(
            (float) $transaction->subtotal + 8000 - (float) $transaction->discount,
            (float) $transaction->total
        );
    }

    public function test_checkout_uses_database_variant_price_not_session_cart_price(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        $databasePrice = (float) $variant->price;

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [
                        [
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ],
                    ],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'price-test@test.com',
            'phone' => '08123456780',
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

        $transaction = \App\Models\Transaction::query()
            ->where('shipping_email', 'price-test@test.com')
            ->firstOrFail();

        $this->assertSame($databasePrice, (float) $transaction->subtotal);

        $this->assertSame(
            $databasePrice + 8000 - (float) $transaction->discount,
            (float) $transaction->total
        );

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transaction->id,
            'price' => $databasePrice,
        ]);
    }

    public function test_checkout_keeps_quantity_and_subtotal_consistent(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        $databasePrice = (float) $variant->price;
        $quantity = 3;
        $expectedSubtotal = $databasePrice * $quantity;

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => $quantity,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'quantity-test@test.com',
            'phone' => '08123456782',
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

        $transaction = \App\Models\Transaction::query()
            ->where('shipping_email', 'quantity-test@test.com')
            ->firstOrFail();

        $transactionItem = $transaction->items()->firstOrFail();

        $this->assertSame($quantity, (int) $transactionItem->qty);

        $this->assertSame(
            $expectedSubtotal,
            (float) $transactionItem->subtotal
        );

        $this->assertSame(
            $expectedSubtotal,
            (float) $transaction->subtotal
        );

        $this->assertSame(
            $expectedSubtotal + 8000 - (float) $transaction->discount,
            (float) $transaction->total
        );
    }

    public function test_checkout_keeps_multiple_items_consistent(): void
    {
        $variants = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->orderBy('id')
            ->take(2)
            ->get();

        $this->assertCount(2, $variants);

        $quantityA = 2;
        $quantityB = 3;

        foreach ($variants as $variant) {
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
        }

        $priceA = (float) $variants[0]->price;
        $priceB = (float) $variants[1]->price;

        $subtotalA = $priceA * $quantityA;
        $subtotalB = $priceB * $quantityB;
        $expectedSubtotal = $subtotalA + $subtotalB;

        Session::put('cart', [
            [
                'variant_id' => $variants[0]->id,
                'price' => $variants[0]->price,
                'qty' => $quantityA,
                'custom_name' => '',
                'custom_number' => '',
            ],
            [
                'variant_id' => $variants[1]->id,
                'price' => $variants[1]->price,
                'qty' => $quantityB,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'multi-item@test.com',
            'phone' => '08123456783',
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
            ->where('shipping_email', 'multi-item@test.com')
            ->firstOrFail();

        $transactionItems = $transaction->items()
            ->orderBy('product_variant_id')
            ->get();

        $this->assertCount(2, $transactionItems);

        $itemA = $transactionItems->firstWhere(
            'product_variant_id',
            $variants[0]->id
        );

        $itemB = $transactionItems->firstWhere(
            'product_variant_id',
            $variants[1]->id
        );

        $this->assertNotNull($itemA);
        $this->assertNotNull($itemB);

        $this->assertSame($quantityA, (int) $itemA->qty);
        $this->assertSame($priceA, (float) $itemA->price);
        $this->assertSame($subtotalA, (float) $itemA->subtotal);

        $this->assertSame($quantityB, (int) $itemB->qty);
        $this->assertSame($priceB, (float) $itemB->price);
        $this->assertSame($subtotalB, (float) $itemB->subtotal);

        $this->assertSame(
            $expectedSubtotal,
            (float) $transaction->subtotal
        );

        $this->assertSame(
            $expectedSubtotal + 8000 - (float) $transaction->discount,
            (float) $transaction->total
        );
    }

    public function test_checkout_fails_when_cart_quantity_exceeds_stock(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->update([
            'weight' => 250,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 11,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'stock-test@test.com',
            'phone' => '08123456781',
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

        $response->assertSessionHasErrors('cart');

        $this->assertDatabaseMissing('transactions', [
            'shipping_email' => 'stock-test@test.com',
        ]);
    }

    public function test_checkout_fails_when_doku_create_va_failed(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => false,
        ]);

        $variant->update([
            'weight' => 250,
        ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->andReturn(true);

            $mock->shouldReceive('createVirtualAccount')
                ->andReturn([
                    'responseCode' => '4000000',
                    'responseMessage' => 'Failed',
                ]);
        });

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'customer@test.com',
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

        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('transactions', [
            'payment_method' => 'VA',
            'shipping_email' => 'customer@test.com',
        ]);
    }

    public function test_checkout_accepts_all_supported_va_banks(): void
    {
        $supportedBanks = ['MANDIRI', 'BNI', 'BRI', 'BSI'];

        foreach ($supportedBanks as $bank) {
            $variant = ProductVariant::query()
                ->whereHas('product', function ($query) {
                    $query->where('status', true);
                })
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

            Session::put('cart', [
                [
                    'variant_id' => $variant->id,
                    'price' => $variant->price,
                    'qty' => 1,
                    'custom_name' => '',
                    'custom_number' => '',
                ],
            ]);

            $this->mock(BiteshipService::class, function ($mock) {
                $mock->shouldReceive('getCourierRates')
                    ->once()
                    ->andReturn([
                        'success' => true,
                        'rates' => [
                            [
                                'courier_code' => 'jnt',
                                'courier_name' => 'J&T',
                                'service_code' => 'ez',
                                'service_name' => 'EZ',
                                'price' => 8000,
                                'duration' => '2-3 days',
                                'service_type' => 'standard',
                                'shipping_type' => 'parcel',
                            ],
                        ],
                        'raw' => [],
                    ]);
            });

            $this->mockDokuSuccess();

            $response = $this->post(route('checkout.store'), [
                'name' => 'Bank Test',
                'email' => "bank-test-{$bank}@test.com",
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
                'va_bank' => $bank,
            ]);

            $this->assertSame(
                302,
                $response->status(),
                "Bank {$bank} seharusnya diterima oleh checkout."
            );

            $this->assertDatabaseHas('transactions', [
                'payment_method' => 'VA',
                'va_bank' => $bank,
                'status' => 'PENDING',
            ]);
        }
    }

    public function test_checkout_rejects_bca_and_empty_va_bank(): void
    {
        foreach (['BCA', null] as $bank) {
            $variant = ProductVariant::query()
                ->whereHas('product', function ($query) {
                    $query->where('status', true);
                })
                ->firstOrFail();

            $variant->update([
                'weight' => 250,
            ]);

            Inventory::query()
                ->where('product_variant_id', $variant->id)
                ->update([
                    'stock' => 10,
                ]);

            Session::put('cart', [
                [
                    'variant_id' => $variant->id,
                    'price' => (float) $variant->price,
                    'qty' => 1,
                    'custom_name' => '',
                    'custom_number' => '',
                ],
            ]);

            $response = $this->post(route('checkout.store'), [
                'name' => 'Bank Test',
                'email' => 'bank-test@test.com',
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
                'va_bank' => $bank,
            ]);

            $response->assertSessionHasErrors('va_bank');

            $this->assertDatabaseMissing('transactions', [
                'payment_method' => 'VA',
                'shipping_email' => 'bank-test@test.com',
            ]);
        }
    }

    public function test_checkout_creates_pending_transaction_with_qris(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        $databasePrice = (float) $variant->price;

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $databasePrice,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [
                        [
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ],
                    ],
                    'raw' => [],
                ]);
        });

        $this->mockQrisSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'QRIS Customer',
            'email' => 'qris-test@test.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat QRIS',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'pre_order_shipping_method' => 'Kurir',
            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',

            'payment_method' => 'QRIS',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'qris-test@test.com')
            ->firstOrFail();

        $this->assertSame('QRIS', $transaction->payment_method);
        $this->assertSame('PENDING', $transaction->status);

        $this->assertSame(
            'DOKU-QRIS-REF-001',
            $transaction->qris_reference_no
        );

        $this->assertSame(
            '000201010212...',
            $transaction->qris_content
        );

        $this->assertNotNull($transaction->qris_expired_at);
        $this->assertNotNull($transaction->qris_response);

        $this->assertNull($transaction->va_number);
        $this->assertNull($transaction->va_bank);

        $this->assertSame(
            $databasePrice + 8000 - (float) $transaction->discount,
            (float) $transaction->total
        );
    }

    public function test_checkout_fails_when_qris_generate_failed(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [
                        [
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ],
                    ],
                    'raw' => [],
                ]);
        });

        $this->mock(DokuQrisService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')
                ->andReturn(true);

            $mock->shouldReceive('generateQr')
                ->once()
                ->andReturn([
                    'responseCode' => '4000000',
                    'responseMessage' => 'Failed',
                ]);
        });

        $response = $this->post(route('checkout.store'), [
            'name' => 'QRIS Failed Customer',
            'email' => 'qris-failed@test.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Test',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'pre_order_shipping_method' => 'Kurir',
            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',

            'payment_method' => 'QRIS',
        ]);

        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('transactions', [
            'payment_method' => 'QRIS',
            'shipping_email' => 'qris-failed@test.com',
        ]);
    }

    public function test_checkout_qris_does_not_call_doku_virtual_account(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [
                        [
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ],
                    ],
                    'raw' => [],
                ]);
        });

        $doku = $this->mock(DokuService::class);

        $doku->shouldReceive('createVirtualAccount')
            ->never();

        $this->mockQrisSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'QRIS Customer',
            'email' => 'qris-no-va@test.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Test',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'pre_order_shipping_method' => 'Kurir',
            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',

            'payment_method' => 'QRIS',
        ]);

        $response->assertRedirect(route('checkout.success'));
    }

    private function customizationVariant(
        bool $enabled,
        int $price
    ): ProductVariant {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => false,
            'ready_stock_closed' => false,
            'customization_enabled' => $enabled,
            'customization_price' => $price,
        ]);

        $variant->update([
            'weight' => 250,
        ]);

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

    private function readyPickupCheckout(
        ProductVariant $variant,
        string $email,
        string $pickupDate,
        string $customName = '',
        string $customNumber = '',
        bool $expectPayment = true,
        ?string $pickupTimeStart = null,
        ?string $pickupTimeEnd = null
    ) {
        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => $customName,
            'custom_number' => $customNumber,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')->never();
        });

        if ($expectPayment) {
            $this->mockDokuSuccess();
        }

        return $this->post(route('checkout.store'), [
            'name' => 'Ready Pickup Test',
            'email' => $email,
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Test',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'ready_shipping_method' => 'Ambil di Tempat',
            'ready_pickup_date' => $pickupDate,
            'ready_pickup_time_start' => $pickupTimeStart ?? '10:00',
            'ready_pickup_time_end' => $pickupTimeEnd ?? '11:00',

            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);
    }

    private function createPreOrderVariantForCustomPickupTest(): ProductVariant
    {
        $preOrderProduct = \App\Models\Product::create([
            'product_code' => 'TEST-PREORDER-CUSTOM-24H-' . uniqid(),
            'category_id' => 6,
            'name' => 'Test Pre-order Custom 24H',
            'slug' => 'test-preorder-custom-24h-' . uniqid(),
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
            'sku' => 'TEST-PREORDER-CUSTOM-24H-' . uniqid(),
            'price' => 200000,
            'weight' => 250,
        ]);

        Inventory::create([
            'product_variant_id' => $preOrderVariant->id,
            'stock' => 10,
        ]);

        return $preOrderVariant;
    }

    private function customizationCheckout(
        ProductVariant $variant,
        string $email,
        string $customName = '',
        string $customNumber = ''
    ) {
        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => $customName,
                'custom_number' => $customNumber,
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        return $this->post(route('checkout.store'), [
            'name' => 'Customization Test',
            'email' => $email,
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
    }

    private function longsleeveCheckout(
        ProductVariant $variant,
        string $email,
        bool $isLongsleeve = true,
        bool $expectCourierRates = true,
        bool $expectPayment = true
    ) {
        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
                'is_longsleeve' => $isLongsleeve,
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) use ($expectCourierRates) {
            $expectation = $mock->shouldReceive('getCourierRates');

            if ($expectCourierRates) {
                $expectation->once();
            } else {
                $expectation->never();
            }

            $expectation->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        if ($expectPayment) {
            $this->mockDokuSuccess();
        }

        return $this->post(route('checkout.store'), [
            'name' => 'Longsleeve Test',
            'email' => $email,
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
    }

    public function test_checkout_longsleeve_on_uses_database_fee_once(): void
    {
        $variant = $this->customizationVariant(false, 0);

        $variant->product->update([
            'longsleeve_enabled' => true,
            'longsleeve_price' => 150000,
        ]);

        $variant = $variant->fresh(['product']);

        $response = $this->longsleeveCheckout(
            $variant,
            'longsleeve-on@test.com'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'longsleeve-on@test.com')
            ->latest('id')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();
        $expectedPrice = (float) $variant->price + 150000;

        $this->assertSame($expectedPrice, (float) $item->price);
        $this->assertSame($expectedPrice, (float) $item->subtotal);
        $this->assertSame($expectedPrice, (float) $transaction->subtotal);
        $this->assertTrue((bool) $item->is_longsleeve);
        $this->assertSame(150000, (int) $item->longsleeve_price);
    }

    public function test_checkout_rejects_longsleeve_for_disabled_product(): void
    {
        $variant = $this->customizationVariant(false, 0);

        $variant->product->update([
            'longsleeve_enabled' => false,
            'longsleeve_price' => 150000,
        ]);

        $response = $this->longsleeveCheckout(
            $variant->fresh(['product']),
            'longsleeve-disabled@test.com',
            true,
            false,
            false
        );

        $response->assertRedirect();

        $this->assertDatabaseMissing('transactions', [
            'shipping_email' => 'longsleeve-disabled@test.com',
        ]);
    }

    public function test_checkout_patch_on_uses_database_fee_once(): void
    {
        Queue::fake();

        $variant = $this->customizationVariant(false, 0);

        $variant->product->update([
            'patch_enabled' => true,
            'patch_price' => 25000,
        ]);

        $variant = $variant->fresh(['product']);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
                'is_longsleeve' => false,
                'is_patch' => true,
                'patch_price' => 25000,
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Patch Test',
            'email' => 'patch-checkout@test.com',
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
            ->where('shipping_email', 'patch-checkout@test.com')
            ->latest('id')
            ->firstOrFail();

            $outbox = OrderEmailOutbox::query()
                ->where('transaction_id', $transaction->id)
                ->firstOrFail();

            Queue::assertPushedOn(
                'emails',
                SendOrderCreatedEmail::class,
                fn (SendOrderCreatedEmail $job) =>
                    $job->outboxId === (int) $outbox->id
            );

        $item = $transaction->items()->firstOrFail();
        $expectedPrice = (float) $variant->price + 25000;

        $this->assertSame($expectedPrice, (float) $item->price);
        $this->assertSame($expectedPrice, (float) $item->subtotal);
        $this->assertSame($expectedPrice, (float) $transaction->subtotal);
        $this->assertTrue((bool) $item->is_patch);
        $this->assertSame(25000, (int) $item->patch_price);
    }

    public function test_checkout_saves_barito_player_name_and_number(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        $response = $this->customizationCheckout(
            $variant,
            'annur-has-test@test.com',
            'ANNUR HAS',
            '21'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'annur-has-test@test.com')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame('ANNUR HAS', $item->custom_name);
        $this->assertSame('21', (string) $item->custom_number);

        $expectedPrice = (float) $variant->price + 125000;

        $this->assertSame($expectedPrice, (float) $item->price);
        $this->assertSame($expectedPrice, (float) $transaction->subtotal);
    }

    public function test_checkout_saves_barito_player_korneles_howay_name_and_number(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => false,
        ]);
        $variant = $variant->fresh(['product']);

        $response = $this->customizationCheckout(
            $variant,
            'korneles-howay-test@test.com',
            'KORNELES HOWAY',
            '8'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'korneles-howay-test@test.com')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame('KORNELES HOWAY', $item->custom_name);
        $this->assertSame('8', (string) $item->custom_number);

        $expectedPrice = (float) $variant->price + 125000;

        $this->assertSame($expectedPrice, (float) $item->price);
        $this->assertSame($expectedPrice, (float) $transaction->subtotal);
    }

    public function test_checkout_after_barito_player_reset_has_no_customization_fee(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        // Simulasi data keranjang setelah tombol Reset digunakan.
        $response = $this->customizationCheckout(
            $variant,
            'barito-reset-test@test.com',
            '',
            ''
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'barito-reset-test@test.com')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame('', (string) $item->custom_name);
        $this->assertSame('', (string) $item->custom_number);
        $this->assertSame((float) $variant->price, (float) $item->price);
        $this->assertSame((float) $variant->price, (float) $transaction->subtotal);
    }

    public function test_checkout_rejects_patch_for_disabled_product(): void
    {
        $variant = $this->customizationVariant(false, 0);

        $variant->product->update([
            'patch_enabled' => false,
            'patch_price' => 25000,
        ]);

        $variant = $variant->fresh(['product']);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
                'is_longsleeve' => false,
                'is_patch' => true,
                'patch_price' => 25000,
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')->never();
        });

        $response = $this->post(route('checkout.store'), [
            'name' => 'Patch Disabled Test',
            'email' => 'patch-disabled@test.com',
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

        $response->assertSessionHasErrors('cart');

        $this->assertDatabaseMissing('transactions', [
            'shipping_email' => 'patch-disabled@test.com',
        ]);
    }

    public function test_checkout_custom_off_without_input_has_no_fee(): void
    {
        $variant = $this->customizationVariant(false, 125000);

        $response = $this->customizationCheckout(
            $variant,
            'custom-off-empty@test.com'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->latest('id')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame(
            (float) $variant->price,
            (float) $item->price
        );

        $this->assertSame(
            (float) $variant->price,
            (float) $transaction->subtotal
        );
    }

    public function test_checkout_custom_on_without_input_has_no_fee(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        $response = $this->customizationCheckout(
            $variant,
            'custom-on-empty@test.com'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->latest('id')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $this->assertSame(
            (float) $variant->price,
            (float) $item->price
        );

        $this->assertSame(
            (float) $variant->price,
            (float) $transaction->subtotal
        );
    }

    public function test_checkout_custom_on_with_name_uses_database_fee_once(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        $response = $this->customizationCheckout(
            $variant,
            'custom-on-name@test.com',
            'MESSI'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->latest('id')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $expectedPrice = (float) $variant->price + 125000;

        $this->assertSame(
            $expectedPrice,
            (float) $item->price
        );

        $this->assertSame(
            $expectedPrice,
            (float) $transaction->subtotal
        );
    }

    public function test_checkout_custom_on_with_name_and_number_uses_database_fee_only_once(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        $response = $this->customizationCheckout(
            $variant,
            'custom-on-both@test.com',
            'MESSI',
            '10'
        );

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->latest('id')
            ->firstOrFail();

        $item = $transaction->items()->firstOrFail();

        $expectedPrice = (float) $variant->price + 125000;

        $this->assertSame(
            $expectedPrice,
            (float) $item->price
        );

        $this->assertSame(
            $expectedPrice,
            (float) $transaction->subtotal
        );
    }

    public function test_checkout_custom_off_with_input_is_rejected(): void
    {
        $variant = $this->customizationVariant(false, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => 'MESSI',
                'custom_number' => '10',
            ],
        ]);

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customization Test',
            'email' => 'custom-off-input@test.com',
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

        $response
            ->assertRedirect()
            ->assertSessionHasErrors(['cart' => 'Produk ini tidak menyediakan custom nama atau nomor.']);

    }


    public function test_shipping_rates_custom_off_without_input_uses_database_variant_price(): void
    {
        $variant = $this->customizationVariant(false, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    return $payload['items'][0]['value'] === (int) round((float) $variant->price);
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_custom_on_without_input_has_no_fee(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    return $payload['items'][0]['value'] === (int) round((float) $variant->price);
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_custom_on_with_name_uses_database_fee_once(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => 'MESSI',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    $expectedValue = (int) round((float) $variant->price + 125000);

                    return $payload['items'][0]['value'] === $expectedValue;
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_custom_on_with_name_and_number_uses_database_fee_only_once(): void
    {
        $variant = $this->customizationVariant(true, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => 'MESSI',
                'custom_number' => '10',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    $expectedValue = (int) round((float) $variant->price + 125000);

                    return $payload['items'][0]['value'] === $expectedValue;
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_custom_off_with_input_is_rejected(): void
    {
        $variant = $this->customizationVariant(false, 125000);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => 1,
                'qty' => 1,
                'custom_name' => 'MESSI',
                'custom_number' => '10',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);
        $biteship->shouldNotReceive('getCourierRates');

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Produk ini tidak menyediakan custom nama atau nomor.',
            ]);
    }

    public function test_shipping_rates_excludes_gojek_when_custom_number_is_used(): void
    {
        config([
            'biteship.couriers' => 'jnt,lion',
            'biteship.origin.latitude' => -3.3,
            'biteship.origin.longitude' => 114.6,
        ]);

        $variant = $this->customizationVariant(true, 125000);

        $variant->product->update([
            'availability' => 'ready',
            'patch_enabled' => true,
        ]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '10',
            'is_patch' => false,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    return $payload['couriers'] === 'jnt,lion'
                        && $payload['items'][0]['value'] === (int) round((float) $variant->price + 125000);
                })
                ->andReturn(['success' => true, 'rates' => []]);
        });

        $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'shipping_latitude' => -3.3,
            'shipping_longitude' => 114.6,
            'group_type' => 'ready',
        ])->assertOk()->assertJson(['success' => true]);
    }


    public function test_shipping_rates_includes_gojek_when_patch_is_selected(): void
    {
        config([
            'biteship.couriers' => 'jnt,lion',
            'biteship.origin.latitude' => -3.3,
            'biteship.origin.longitude' => 114.6,
        ]);

        $variant = $this->customizationVariant(false, 125000);

        $variant->product->update([
            'availability' => 'ready',
            'patch_enabled' => true,
            'patch_price' => 25000,
        ]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
            'is_patch' => true,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) {
                    return $payload['couriers'] === 'jnt,lion,gojek';
                })
                ->andReturn(['success' => true, 'rates' => []]);
        });

        $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'shipping_latitude' => -3.3,
            'shipping_longitude' => 114.6,
            'group_type' => 'ready',
        ])->assertOk()->assertJson(['success' => true]);
    }


    public function test_shipping_rates_excludes_gojek_when_destination_coordinates_are_missing(): void
    {
        config([
            'biteship.couriers' => 'jnt,lion',
            'biteship.origin.latitude' => -3.3,
            'biteship.origin.longitude' => 114.6,
        ]);

        $variant = $this->customizationVariant(false, 125000);

        $variant->product->update([
            'availability' => 'ready',
        ]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
            'is_patch' => false,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) {
                    return $payload['couriers'] === 'jnt,lion';
                })
                ->andReturn(['success' => true, 'rates' => []]);
        });

        $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'group_type' => 'ready',
        ])->assertOk()->assertJson(['success' => true]);
    }

    public function test_shipping_rates_includes_gojek_for_eligible_ready_stock(): void
    {
        config([
            'biteship.couriers' => 'jnt,lion',
            'biteship.origin.latitude' => -3.3,
            'biteship.origin.longitude' => 114.6,
        ]);

        $variant = $this->customizationVariant(false, 125000);

        $variant->product->update([
            'availability' => 'ready',
            'patch_enabled' => true,
        ]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
            'is_patch' => false,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    return $payload['couriers'] === 'jnt,lion,gojek'
                        && $payload['items'][0]['value'] === (int) round((float) $variant->price);
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'shipping_latitude' => -3.3,
            'shipping_longitude' => 114.6,
            'group_type' => 'ready',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_excludes_gojek_when_custom_name_is_used(): void
    {
        config([
            'biteship.couriers' => 'jnt,lion',
            'biteship.origin.latitude' => -3.3,
            'biteship.origin.longitude' => 114.6,
        ]);

        $variant = $this->customizationVariant(true, 125000);

        $variant->product->update([
            'availability' => 'ready',
            'patch_enabled' => true,
        ]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => 'MESSI',
            'custom_number' => '',
            'is_patch' => false,
        ]]);

        $this->mock(BiteshipService::class, function ($mock) use ($variant) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->withArgs(function (array $payload) use ($variant) {
                    $expectedValue = (int) round((float) $variant->price + 125000);

                    return $payload['couriers'] === 'jnt,lion'
                        && $payload['items'][0]['value'] === $expectedValue;
                })
                ->andReturn([
                    'success' => true,
                    'rates' => [],
                ]);
        });

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
            'shipping_latitude' => -3.3,
            'shipping_longitude' => 114.6,
            'group_type' => 'ready',
        ]);

        $response
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_shipping_rates_rejects_closed_pre_order_product(): void
    {
        $variant = $this->createPreOrderVariantForCustomPickupTest();

        $variant->product->update([
            'pre_order_closed' => true,
        ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);
        $biteship->shouldNotReceive('getCourierRates');

        $response = $this->postJson(route('checkout.shipping-rates'), [
            'shipping_postal_code' => '70111',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ])
            ->assertJsonFragment([
                'message' => "Periode pre-order untuk {$variant->product->name} telah ditutup. Hapus produk ini dari keranjang untuk melanjutkan.",
            ]);
    }

    public function test_checkout_rejects_closed_pre_order_product(): void
    {
        $variant = $this->createPreOrderVariantForCustomPickupTest();

        $variant->product->update([
            'pre_order_closed' => true,
        ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $response = $this->post(route('checkout.store'), [
            'name' => 'Closed PO Test',
            'email' => 'closed-po-test@example.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Test',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',
            'pre_order_shipping_method' => 'Ambil di Tempat',
            'pre_order_pickup_date' => now()->addDay()->format('Y-m-d'),
            'pre_order_pickup_time_start' => '09:00',
            'pre_order_pickup_time_end' => '11:00',
            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertRedirect()
            ->assertSessionHasErrors('cart');

        $this->assertDatabaseMissing('transactions', [
            'shipping_email' => 'closed-po-test@example.com',
        ]);
    }
    public function test_checkout_rejects_empty_cart(): void
    {
        Session::put('cart', []);

        $response = $this->post(route('checkout.store'), [
            'name' => 'Customer Test',
            'email' => 'customer@test.com',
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

        $response
            ->assertRedirect(route('cart.index'));
    }
    public function test_checkout_pickup_special_batch_saves_selected_fulfillment_date(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => (float) $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class)
            ->shouldReceive('getCourierRates')
            ->never();

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Special Pickup Customer',
            'email' => 'special-pickup@test.com',
            'phone' => '08123456783',
            'shipping_address' => 'Alamat Pickup',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'pre_order_shipping_method' => 'Ambil di Tempat',

            'pre_order_pickup_date' => '2026-10-31',
            'pre_order_pickup_time_start' => '09:00',
            'pre_order_pickup_time_end' => '11:00',

            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',

            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'special-pickup@test.com')
            ->firstOrFail();

        $this->assertSame(
            '2026-10-31',
            $transaction->fulfillment_date->toDateString()
        );

        $this->assertSame(
            '2026-10-31',
            $transaction->pickup_date->toDateString()
        );

        $this->assertSame(
            0,
            (int) FulfillmentSlot::query()
                ->whereDate('date', '2026-10-31')
                ->value('used_count')
        );

        $slotId = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-31')
            ->value('id');

        $this->assertDatabaseHas('fulfillment_holds', [
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slotId,
            'status' => FulfillmentHold::HELD,
        ]);
    }
    public function test_checkout_pickup_rejects_when_selected_fulfillment_date_is_full(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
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

        FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->update([
                'capacity' => 100,
                'used_count' => 100,
            ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => (float) $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class)
            ->shouldReceive('getCourierRates')
            ->never();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Full Slot Customer',
            'email' => 'full-slot@test.com',
            'phone' => '08123456784',
            'shipping_address' => 'Alamat Pickup',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',

            'pre_order_shipping_method' => 'Ambil di Tempat',

            'pre_order_pickup_date' => '2026-10-30',
            'pre_order_pickup_time_start' => '09:00',
            'pre_order_pickup_time_end' => '11:00',

            'pre_order_courier_code' => 'jnt',
            'pre_order_courier_service_code' => 'ez',

            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertSessionHasErrors('pickup_date');

        $this->assertDatabaseMissing('transactions', [
            'shipping_email' => 'full-slot@test.com',
        ]);

        $this->assertSame(
            100,
            (int) FulfillmentSlot::query()
                ->whereDate('date', '2026-10-30')
                ->value('used_count')
        );
    }
    public function test_checkout_courier_before_special_batch_saves_earliest_fulfillment_date(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->firstOrFail();

        $variant->product->update([
            'availability' => 'pre_order',
            'pre_order_closed' => false,
        ]);

        $variant->update([
            'weight' => 250,
        ]);

        Carbon::setTestNow(
            Carbon::parse('2026-10-20 10:00:00')
        );

        FulfillmentSlot::query()
            ->whereBetween('date', [
                '2026-10-30',
                '2026-11-03',
            ])
            ->update([
                'capacity' => 100,
                'used_count' => 0,
            ]);

        FulfillmentHold::query()->delete();

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update([
                'stock' => 10,
            ]);

        Session::put('cart', [
            [
                'variant_id' => $variant->id,
                'price' => (float) $variant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->once()
                ->andReturn([
                    'success' => true,
                    'rates' => [[
                        'courier_code' => 'jnt',
                        'courier_name' => 'J&T',
                        'service_code' => 'ez',
                        'service_name' => 'EZ',
                        'price' => 8000,
                        'duration' => '2-3 days',
                        'service_type' => 'standard',
                        'shipping_type' => 'parcel',
                    ]],
                    'raw' => [],
                ]);
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Special Courier Customer',
            'email' => 'special-courier@test.com',
            'phone' => '08123456784',
            'shipping_address' => 'Alamat Kurir',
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
            ->where('shipping_email', 'special-courier@test.com')
            ->firstOrFail();

        $this->assertSame(
            '2026-10-30',
            $transaction->fulfillment_date->toDateString()
        );

        $this->assertNull($transaction->pickup_date);

        $this->assertSame(
            0,
            (int) FulfillmentSlot::query()
                ->whereDate('date', '2026-10-30')
                ->value('used_count')
        );

        $slotId = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->value('id');

        $this->assertDatabaseHas('fulfillment_holds', [
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slotId,
            'status' => FulfillmentHold::HELD,
        ]);

        Carbon::setTestNow();
    }

    public function test_fulfillment_availability_returns_available_for_open_special_batch_date(): void
    {
        FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->update([
                'capacity' => 100,
                'used_count' => 0,
            ]);

        $response = $this->getJson(
            route('checkout.fulfillment-availability', [
                'date' => '2026-10-30',
            ])
        );

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'available' => true,
                'date' => '2026-10-30',
            ]);
    }
    public function test_fulfillment_availability_returns_unavailable_when_special_batch_date_is_full(): void
    {
        FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->update([
                'capacity' => 100,
                'used_count' => 100,
            ]);

        $response = $this->getJson(
            route('checkout.fulfillment-availability', [
                'date' => '2026-10-30',
            ])
        );

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'available' => false,
                'date' => '2026-10-30',
            ])
            ->assertJsonPath(
                'message',
                'Tanggal pickup tersebut sudah penuh. Silakan pilih tanggal lain.'
            );
    }

    public function test_checkout_ready_stock_creates_fulfillment_without_event_hold(): void
    {
        $variant = ProductVariant::query()
            ->whereHas('product', function ($query) {
                $query->where('status', true);
            })
            ->with('product')
            ->firstOrFail();

        $variant->product->update([
            'availability' => 'ready',
            'ready_stock_closed' => false,
        ]);

        Inventory::query()
            ->where('product_variant_id', $variant->id)
            ->update(['stock' => 10]);

        Session::put('cart', [[
            'variant_id' => $variant->id,
            'price' => (float) $variant->price,
            'qty' => 1,
            'custom_name' => '',
            'custom_number' => '',
        ]]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')->never();
        });

        $this->mockDokuSuccess();

        $response = $this->post(route('checkout.store'), [
            'name' => 'Ready Stock Test',
            'email' => 'ready-stock-test@test.com',
            'phone' => '08123456789',
            'shipping_address' => 'Alamat Ready Stock',
            'shipping_district' => 'District',
            'shipping_city' => 'Banjarmasin',
            'shipping_province' => 'Kalimantan Selatan',
            'shipping_postal_code' => '70111',
            'ready_shipping_method' => 'Ambil di Tempat',
            'ready_pickup_date' => now()->addDay()->toDateString(),
            'ready_pickup_time_start' => '09:00',
            'ready_pickup_time_end' => '11:00',
            'payment_method' => 'VA',
            'va_bank' => 'MANDIRI',
        ]);

        $response->assertRedirect(route('checkout.success'));

        $transaction = Transaction::query()
            ->where('shipping_email', 'ready-stock-test@test.com')
            ->firstOrFail();

        $this->assertDatabaseHas('transaction_fulfillments', [
            'transaction_id' => $transaction->id,
            'group_type' => 'ready',
            'shipping_method' => 'Ambil di Tempat',
            'shipping_cost' => 0,
        ]);

        $fulfillmentId = \App\Models\TransactionFulfillment::query()
            ->where('transaction_id', $transaction->id)
            ->where('group_type', 'ready')
            ->value('id');

        $this->assertNotNull($fulfillmentId);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transaction->id,
            'transaction_fulfillment_id' => $fulfillmentId,
            'product_variant_id' => $variant->id,
        ]);

        $this->assertDatabaseMissing('fulfillment_holds', [
            'transaction_id' => $transaction->id,
        ]);
    }

    public function test_checkout_mixed_ready_and_pre_order_uses_one_transaction_and_separate_fulfillments(): void
    {
        $preOrderVariant = $this->createPreOrderVariantForCustomPickupTest();

        $readyProduct = \App\Models\Product::create([
            'product_code' => 'TEST-READY-MIXED',
            'category_id' => 6,
            'name' => 'Test Ready Mixed',
            'slug' => 'test-ready-mixed-' . uniqid(),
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
            'sku' => 'TEST-READY-MIXED-' . uniqid(),
            'price' => 200000,
            'weight' => 250,
        ]);

        Inventory::create([
            'product_variant_id' => $readyVariant->id,
            'stock' => 10,
        ]);

        Inventory::query()
            ->where('product_variant_id', $preOrderVariant->id)
            ->update(['stock' => 10]);

        FulfillmentHold::query()->delete();

        FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->update([
                'capacity' => 100,
                'used_count' => 0,
            ]);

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
                'price' => (float) $preOrderVariant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $this->mock(BiteshipService::class, function ($mock) {
            $mock->shouldReceive('getCourierRates')
                ->twice()
                ->andReturn(
                    [
                        'success' => true,
                        'rates' => [[
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 8000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ]],
                        'raw' => [],
                    ],
                    [
                        'success' => true,
                        'rates' => [[
                            'courier_code' => 'jnt',
                            'courier_name' => 'J&T',
                            'service_code' => 'ez',
                            'service_name' => 'EZ',
                            'price' => 12000,
                            'duration' => '2-3 days',
                            'service_type' => 'standard',
                            'shipping_type' => 'parcel',
                        ]],
                        'raw' => [],
                    ]
                );
        });

        $this->mockDokuSuccess();

        try {
            $response = $this->post(route('checkout.store'), [
                'name' => 'Mixed Checkout Test',
                'email' => 'mixed-checkout-test@test.com',
                'phone' => '08123456789',
                'shipping_address' => 'Alamat Mixed',
                'shipping_district' => 'District',
                'shipping_city' => 'Banjarmasin',
                'shipping_province' => 'Kalimantan Selatan',
                'shipping_postal_code' => '70111',

                'ready_shipping_method' => 'Kurir',
                'ready_courier_code' => 'jnt',
                'ready_courier_service_code' => 'ez',

                'pre_order_shipping_method' => 'Kurir',
                'pre_order_courier_code' => 'jnt',
                'pre_order_courier_service_code' => 'ez',

                'payment_method' => 'VA',
                'va_bank' => 'MANDIRI',
            ]);

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'mixed-checkout-test@test.com')
                ->firstOrFail();

            $this->assertSame(20000, (int) $transaction->shipping);
            $this->assertSame(
                (float) $transaction->subtotal + 20000 - (float) $transaction->discount,
                (float) $transaction->total
            );

            $this->assertSame(
                2,
                \App\Models\TransactionFulfillment::query()
                    ->where('transaction_id', $transaction->id)
                    ->count()
            );

            $readyFulfillment = \App\Models\TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'ready')
                ->firstOrFail();

            $preOrderFulfillment = \App\Models\TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'pre_order')
                ->firstOrFail();

            $this->assertSame(8000, (int) $readyFulfillment->shipping_cost);
            $this->assertSame(12000, (int) $preOrderFulfillment->shipping_cost);

            $this->assertDatabaseHas('transaction_items', [
                'transaction_id' => $transaction->id,
                'transaction_fulfillment_id' => $readyFulfillment->id,
                'product_variant_id' => $readyVariant->id,
            ]);

            $this->assertDatabaseHas('transaction_items', [
                'transaction_id' => $transaction->id,
                'transaction_fulfillment_id' => $preOrderFulfillment->id,
                'product_variant_id' => $preOrderVariant->id,
            ]);

            $this->assertDatabaseHas('fulfillment_holds', [
                'transaction_id' => $transaction->id,
                'status' => FulfillmentHold::HELD,
            ]);

            $this->assertSame(
                1,
                Transaction::query()
                    ->where('shipping_email', 'mixed-checkout-test@test.com')
                    ->count()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_checkout_mixed_ready_and_pre_order_combined_uses_one_shipment_and_one_shipping_cost(): void
    {
        $preOrderVariant = $this->createPreOrderVariantForCustomPickupTest();

        $readyProduct = \App\Models\Product::create([
            'product_code' => 'TEST-READY-COMBINED',
            'category_id' => 6,
            'name' => 'Test Ready Combined',
            'slug' => 'test-ready-combined-' . uniqid(),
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
            'sku' => 'TEST-READY-COMBINED-' . uniqid(),
            'price' => 200000,
            'weight' => 250,
        ]);

        Inventory::create([
            'product_variant_id' => $readyVariant->id,
            'stock' => 10,
        ]);

        Inventory::query()
            ->where('product_variant_id', $preOrderVariant->id)
            ->update(['stock' => 10]);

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
                'price' => (float) $preOrderVariant->price,
                'qty' => 1,
                'custom_name' => '',
                'custom_number' => '',
            ],
        ]);

        $biteship = $this->mock(BiteshipService::class);
        $biteship->shouldReceive('getCourierRates')
            ->twice()
            ->with(\Mockery::on(fn (array $payload): bool =>
                count($payload['items'] ?? []) === 2
                && ($payload['destination_postal_code'] ?? null) === '70111'
            ))
            ->andReturn([
                'success' => true,
                'rates' => [[
                    'courier_code' => 'jnt',
                    'courier_name' => 'J&T',
                    'service_code' => 'ez',
                    'service_name' => 'EZ',
                    'price' => 15000,
                    'duration' => '2-3 days',
                    'service_type' => 'standard',
                    'shipping_type' => 'parcel',
                ]],
                'raw' => [],
            ]);

        $this->mockDokuSuccess();

        try {
            $this->post(route('checkout.store'), [
                'name' => 'Combined Checkout Test',
                'email' => 'combined-checkout-test@test.com',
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
                ->where('shipping_email', 'combined-checkout-test@test.com')
                ->firstOrFail();

            $this->assertSame('combined', $transaction->fulfillment_mode);
            $this->assertSame(15000, (int) $transaction->shipping);
            $this->assertSame(
                (float) $transaction->subtotal + 15000 - (float) $transaction->discount,
                (float) $transaction->total
            );

            $this->assertSame(
                1,
                \App\Models\TransactionShipment::query()
                    ->where('transaction_id', $transaction->id)
                    ->count()
            );

            $shipment = \App\Models\TransactionShipment::query()
                ->where('transaction_id', $transaction->id)
                ->firstOrFail();

            $this->assertSame('combined', $shipment->shipment_type);
            $this->assertSame(15000, (int) $shipment->shipping_cost);
            $this->assertCount(2, $shipment->fulfillments);

            $ready = \App\Models\TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'ready')
                ->firstOrFail();

            $preOrder = \App\Models\TransactionFulfillment::query()
                ->where('transaction_id', $transaction->id)
                ->where('group_type', 'pre_order')
                ->firstOrFail();

            $this->assertSame(0, (int) $ready->shipping_cost);
            $this->assertSame(0, (int) $preOrder->shipping_cost);

            $this->assertDatabaseHas('fulfillment_holds', [
                'transaction_id' => $transaction->id,
                'status' => FulfillmentHold::HELD,
            ]);

            $this->assertSame(
                1,
                FulfillmentHold::query()
                    ->where('transaction_id', $transaction->id)
                    ->where('status', FulfillmentHold::HELD)
                    ->count(),
                'Event Hold hanya boleh dibuat untuk jadwal pre-order dalam transaksi gabungan.'
            );
        } finally {
            Carbon::setTestNow();
        }
    }
    
    public function test_ready_stock_custom_rejects_same_day_pickup(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 10:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-same-day@test.com',
                '2026-11-03',
                'ANGGA',
                '10',
                false
            );

            $response->assertSessionHasErrors('ready_pickup_date');

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => 'custom-same-day@test.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_accepts_next_day_pickup(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 10:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-next-day@test.com',
                '2026-11-04',
                'ANGGA',
                '10'
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'custom-next-day@test.com')
                ->firstOrFail();

            $this->assertSame(
                '2026-11-04',
                $transaction->pickup_date->toDateString()
            );

            $this->assertDatabaseHas('transaction_fulfillments', [
                'transaction_id' => $transaction->id,
                'group_type' => 'ready',
                'pickup_date' => '2026-11-04',
                'shipping_method' => 'Ambil di Tempat',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_rejects_pickup_before_24_hours_after_morning_checkout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 08:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-before-24h-morning@test.com',
                '2026-11-04',
                'ANGGA',
                '10',
                false,
                '07:59',
                '08:59'
            );

            $response->assertSessionHasErrors('ready_pickup_date');

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => 'custom-before-24h-morning@test.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_accepts_pickup_exactly_24_hours_after_morning_checkout(): void
    {
        // Jendela pickup diperlebar khusus test ini agar batas 24 jam dapat
        // diuji tanpa terpotong jam operasional default 09:00-17:00.
        config([
            'fulfillment.pickup.start_time' => '07:00',
            'fulfillment.pickup.end_time' => '21:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-03 08:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-exact-24h-morning@test.com',
                '2026-11-04',
                'ANGGA',
                '10',
                true,
                '08:00',
                '09:00'
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'custom-exact-24h-morning@test.com')
                ->firstOrFail();

            $this->assertSame(
                '2026-11-04',
                $transaction->pickup_date->toDateString()
            );

            $this->assertSame(
                '08:00:00',
                $transaction->pickup_time_start
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_rejects_next_day_morning_when_checkout_is_in_the_evening(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 20:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-evening-reject-morning@test.com',
                '2026-11-04',
                'ANGGA',
                '10',
                false,
                '09:00',
                '10:00'
            );

            $response->assertSessionHasErrors('ready_pickup_date');

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => 'custom-evening-reject-morning@test.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_accepts_pickup_exactly_24_hours_after_evening_checkout(): void
    {
        // Jendela pickup diperlebar khusus test ini agar batas 24 jam dapat
        // diuji tanpa terpotong jam operasional default 09:00-17:00.
        config([
            'fulfillment.pickup.start_time' => '09:00',
            'fulfillment.pickup.end_time' => '21:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-03 20:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-exact-24h-evening@test.com',
                '2026-11-04',
                'ANGGA',
                '10',
                true,
                '20:00',
                '21:00'
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'custom-exact-24h-evening@test.com')
                ->firstOrFail();

            $this->assertSame(
                '2026-11-04',
                $transaction->pickup_date->toDateString()
            );

            $this->assertSame(
                '20:00:00',
                $transaction->pickup_time_start
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_custom_accepts_pickup_more_than_24_hours_after_checkout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 08:00:00'));

        try {
            $variant = $this->customizationVariant(true, 15000);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'custom-more-than-24h@test.com',
                '2026-11-04',
                'ANGGA',
                '10',
                true,
                '09:00',
                '10:00'
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'custom-more-than-24h@test.com')
                ->firstOrFail();

            $this->assertSame(
                '2026-11-04',
                $transaction->pickup_date->toDateString()
            );

            $this->assertSame(
                '09:00:00',
                $transaction->pickup_time_start
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ready_stock_without_custom_still_allows_same_day_pickup_before_cutoff(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 10:00:00'));

        try {
            $variant = $this->customizationVariant(false, 0);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                'ready-same-day@test.com',
                '2026-11-03'
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'ready-same-day@test.com')
                ->firstOrFail();

            $this->assertSame(
                '2026-11-03',
                $transaction->pickup_date->toDateString()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_combined_checkout_rejects_same_day_when_ready_item_has_customization(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-03 10:00:00'));

        try {
            $readyVariant = $this->customizationVariant(true, 15000);
            $readyVariant->product->update(['availability' => 'ready']);

            $preOrderProduct = \App\Models\Product::create([
                'product_code' => 'TEST-PREORDER-CUSTOM-' . uniqid(),
                'category_id' => 6,
                'name' => 'Test Pre-order Custom Combined',
                'slug' => 'test-preorder-custom-' . uniqid(),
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
                'sku' => 'TEST-PREORDER-CUSTOM-' . uniqid(),
                'price' => 200000,
                'weight' => 250,
            ]);

            Inventory::create([
                'product_variant_id' => $preOrderVariant->id,
                'stock' => 10,
            ]);

            Session::put('cart', [
                [
                    'variant_id' => $readyVariant->id,
                    'price' => (float) $readyVariant->price,
                    'qty' => 1,
                    'custom_name' => 'ANGGA',
                    'custom_number' => '10',
                ],
                [
                    'variant_id' => $preOrderVariant->id,
                    'price' => (float) $preOrderVariant->price,
                    'qty' => 1,
                    'custom_name' => '',
                    'custom_number' => '',
                ],
            ]);

            $this->mock(BiteshipService::class, function ($mock) {
                $mock->shouldReceive('getCourierRates')->never();
            });

            $response = $this->post(route('checkout.store'), [
                'name' => 'Combined Custom Test',
                'email' => 'combined-custom@test.com',
                'phone' => '08123456789',
                'shipping_address' => 'Alamat Combined',
                'shipping_district' => 'District',
                'shipping_city' => 'Banjarmasin',
                'shipping_province' => 'Kalimantan Selatan',
                'shipping_postal_code' => '70111',

                'fulfillment_mode' => 'combined',

                'ready_shipping_method' => 'Ambil di Tempat',
                'pre_order_shipping_method' => 'Ambil di Tempat',

                'pre_order_pickup_date' => '2026-11-03',
                'pre_order_pickup_time_start' => '10:00',
                'pre_order_pickup_time_end' => '11:00',

                'payment_method' => 'VA',
                'va_bank' => 'MANDIRI',
            ]);

            $response->assertSessionHasErrors('pre_order_pickup_date');

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => 'combined-custom@test.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
    public function test_combined_checkout_with_custom_rejects_pickup_before_24_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00'));

        try {
            $readyVariant = $this->customizationVariant(true, 15000);
            $readyVariant->product->update(['availability' => 'ready']);
            $preOrderVariant = $this->createPreOrderVariantForCustomPickupTest();

            Session::put('cart', [
                [
                    'variant_id' => $readyVariant->id,
                    'price' => (float) $readyVariant->price,
                    'qty' => 1,
                    'custom_name' => 'ANGGA',
                    'custom_number' => '10',
                ],
                [
                    'variant_id' => $preOrderVariant->id,
                    'price' => (float) $preOrderVariant->price,
                    'qty' => 1,
                    'custom_name' => '',
                    'custom_number' => '',
                ],
            ]);

            $this->mock(BiteshipService::class, function ($mock) {
                $mock->shouldReceive('getCourierRates')->never();
            });

            $response = $this->post(route('checkout.store'), [
                'name' => 'Combined Custom 24H Test',
                'email' => 'combined-custom-before-24h@test.com',
                'phone' => '08123456789',
                'shipping_address' => 'Alamat Combined',
                'shipping_district' => 'District',
                'shipping_city' => 'Banjarmasin',
                'shipping_province' => 'Kalimantan Selatan',
                'shipping_postal_code' => '70111',

                'fulfillment_mode' => 'combined',

                'ready_shipping_method' => 'Ambil di Tempat',
                'pre_order_shipping_method' => 'Ambil di Tempat',

                'pre_order_pickup_date' => '2026-11-05',
                'pre_order_pickup_time_start' => '09:00',
                'pre_order_pickup_time_end' => '10:00',

                'payment_method' => 'VA',
                'va_bank' => 'MANDIRI',
            ]);

            $response->assertSessionHasErrors('pre_order_pickup_date');

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => 'combined-custom-before-24h@test.com',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_combined_checkout_with_custom_accepts_pickup_at_24_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00'));

        try {
            $readyVariant = $this->customizationVariant(true, 15000);
            $readyVariant->product->update(['availability' => 'ready']);
            $preOrderVariant = $this->createPreOrderVariantForCustomPickupTest();

            Session::put('cart', [
                [
                    'variant_id' => $readyVariant->id,
                    'price' => (float) $readyVariant->price,
                    'qty' => 1,
                    'custom_name' => 'ANGGA',
                    'custom_number' => '10',
                ],
                [
                    'variant_id' => $preOrderVariant->id,
                    'price' => (float) $preOrderVariant->price,
                    'qty' => 1,
                    'custom_name' => '',
                    'custom_number' => '',
                ],
            ]);

            $this->mock(BiteshipService::class, function ($mock) {
                $mock->shouldReceive('getCourierRates')->never();
            });

            $this->mockDokuSuccess();

            $response = $this->post(route('checkout.store'), [
                'name' => 'Combined Custom 24H Test',
                'email' => 'combined-custom-exact-24h@test.com',
                'phone' => '08123456789',
                'shipping_address' => 'Alamat Combined',
                'shipping_district' => 'District',
                'shipping_city' => 'Banjarmasin',
                'shipping_province' => 'Kalimantan Selatan',
                'shipping_postal_code' => '70111',

                'fulfillment_mode' => 'combined',

                'ready_shipping_method' => 'Ambil di Tempat',
                'pre_order_shipping_method' => 'Ambil di Tempat',

                'pre_order_pickup_date' => '2026-11-05',
                'pre_order_pickup_time_start' => '10:00',
                'pre_order_pickup_time_end' => '11:00',

                'payment_method' => 'VA',
                'va_bank' => 'MANDIRI',
            ]);

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', 'combined-custom-exact-24h@test.com')
                ->firstOrFail();

            $this->assertSame('combined', $transaction->fulfillment_mode);

            $this->assertSame(
                '2026-11-05',
                $transaction->pickup_date->toDateString()
            );

            $this->assertSame(
                '10:00:00',
                $transaction->pickup_time_start
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_checkout_succeeds_when_email_job_dispatch_fails(): void
    {
        $variant = $this->customizationVariant(false, 0);

        Log::spy();

        $this->mock(Dispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')
                ->once()
                ->with(Mockery::type(SendOrderCreatedEmail::class))
                ->andThrow(new \RuntimeException('Queue connection unavailable.'));
        });

        $response = $this->customizationCheckout(
            $variant,
            'queue-failure@test.com'
        );

        $response->assertRedirect(route('checkout.success'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('transactions', [
            'shipping_email' => 'queue-failure@test.com',
        ]);

        $this->assertDatabaseHas('order_email_outboxes', [
            'transaction_id' => Transaction::query()
                ->where('shipping_email', 'queue-failure@test.com')
                ->value('id'),
            'status' => OrderEmailOutbox::STATUS_PENDING,
            'recovery_attempts' => 0,
        ]);

        $this->assertFalse(Session::has('cart'));

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function ($message, $context) {
                return $message === 'Failed to dispatch order created email job.'
                    && isset($context['transaction_id'])
                    && $context['error'] === 'Queue connection unavailable.';
            });
    }

    public function test_checkout_adjusts_pickup_end_at_break_end_to_break_start(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-adjust@test.com',
            '12:00',
            '14:00',
            '12:00:00',
            '13:00:00'
        );
    }

    public function test_checkout_accepts_pickup_range_crossing_break(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-crossing@test.com',
            '12:00',
            '15:00',
            '12:00:00',
            '15:00:00'
        );
    }

    public function test_checkout_accepts_pickup_range_starting_at_break_start(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-start-boundary@test.com',
            '13:00',
            '15:00',
            '13:00:00',
            '15:00:00'
        );
    }

    public function test_checkout_accepts_pickup_range_ending_at_break_start(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-end-boundary@test.com',
            '12:00',
            '13:00',
            '12:00:00',
            '13:00:00'
        );
    }

    public function test_checkout_accepts_pickup_range_ending_inside_break_with_advisory(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-inside-end@test.com',
            '12:00',
            '13:30',
            '12:00:00',
            '13:30:00'
        );
    }

    public function test_checkout_rejects_pickup_range_ending_at_break_end_when_adjustment_is_invalid(): void
    {
        $this->assertReadyPickupRangeRejected(
            'pickup-break-invalid-adjust@test.com',
            '13:00',
            '14:00',
            'ready_pickup_time_end'
        );
    }

    public function test_checkout_rejects_pickup_start_time_inside_break(): void
    {
        $this->assertReadyPickupRangeRejected(
            'pickup-break-start-inside@test.com',
            '13:30',
            '14:30',
            'ready_pickup_time_start'
        );
    }

    public function test_checkout_accepts_pickup_time_at_break_end(): void
    {
        $this->assertReadyPickupRangeSaved(
            'pickup-break-end-allowed@test.com',
            '14:00',
            '15:00',
            '14:00:00',
            '15:00:00'
        );
    }

    public function test_gojek_is_excluded_from_shipping_rates_on_sunday(): void
    {
        Carbon::setTestNow(
            Carbon::parse('2026-11-22 10:00:00', 'Asia/Makassar')
        );

        try {
            $variant = ProductVariant::query()
                ->with('product')
                ->whereNotNull('weight')
                ->where('weight', '>', 0)
                ->whereHas('product', function ($query) {
                    $query->where('status', true)
                        ->where('availability', 'ready')
                        ->where('customization_enabled', false)
                        ->where('patch_enabled', false);
                })
                ->firstOrFail();

            config([
                'biteship.couriers' => 'jnt,lion,gojek',
                'biteship.origin.latitude' => -3.3194,
                'biteship.origin.longitude' => 114.5908,
            ]);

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
                    ->with(Mockery::on(function (array $payload) {
                        $couriers = explode(',', $payload['couriers']);

                        return in_array('jnt', $couriers, true)
                            && in_array('lion', $couriers, true)
                            && ! in_array('gojek', $couriers, true);
                    }))
                    ->andReturn([
                        'success' => true,
                        'rates' => [],
                        'raw' => [],
                    ]);
            });

            $response = $this->postJson(route('checkout.shipping-rates'), [
                'shipping_postal_code' => '70111',
                'shipping_latitude' => -3.3194,
                'shipping_longitude' => 114.5908,
                'group_type' => 'ready',
            ]);

            $response->assertOk()
                ->assertJson(['success' => true]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_gojek_remains_available_from_monday_to_saturday(): void
    {
        Carbon::setTestNow(
            Carbon::parse('2026-11-23 10:00:00', 'Asia/Makassar')
        );

        try {
            $variant = ProductVariant::query()
                ->with('product')
                ->whereNotNull('weight')
                ->where('weight', '>', 0)
                ->whereHas('product', function ($query) {
                    $query->where('status', true)
                        ->where('availability', 'ready')
                        ->where('customization_enabled', false)
                        ->where('patch_enabled', false);
                })
                ->firstOrFail();

            config([
                'biteship.couriers' => 'jnt,lion,gojek',
                'biteship.origin.latitude' => -3.3194,
                'biteship.origin.longitude' => 114.5908,
            ]);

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
                    ->with(Mockery::on(function (array $payload) {
                        $couriers = explode(',', $payload['couriers']);

                        return in_array('jnt', $couriers, true)
                            && in_array('lion', $couriers, true)
                            && in_array('gojek', $couriers, true);
                    }))
                    ->andReturn([
                        'success' => true,
                        'rates' => [],
                        'raw' => [],
                    ]);
            });

            $response = $this->postJson(route('checkout.shipping-rates'), [
                'shipping_postal_code' => '70111',
                'shipping_latitude' => -3.3194,
                'shipping_longitude' => 114.5908,
                'group_type' => 'ready',
            ]);

            $response->assertOk()
                ->assertJson(['success' => true]);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function assertReadyPickupRangeSaved(
        string $email,
        string $pickupTimeStart,
        string $pickupTimeEnd,
        string $expectedStart,
        string $expectedEnd
    ): void {
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:00:00'));

        try {
            $variant = $this->customizationVariant(false, 0);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                $email,
                '2026-11-05',
                '',
                '',
                true,
                $pickupTimeStart,
                $pickupTimeEnd
            );

            $response->assertRedirect(route('checkout.success'));

            $transaction = Transaction::query()
                ->where('shipping_email', $email)
                ->firstOrFail();

            $this->assertSame($expectedStart, $transaction->pickup_time_start);
            $this->assertSame($expectedEnd, $transaction->pickup_time_end);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function assertReadyPickupRangeRejected(
        string $email,
        string $pickupTimeStart,
        string $pickupTimeEnd,
        string $field
    ): void {
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:00:00'));

        try {
            $variant = $this->customizationVariant(false, 0);
            $variant->product->update(['availability' => 'ready']);

            $response = $this->readyPickupCheckout(
                $variant,
                $email,
                '2026-11-05',
                '',
                '',
                false,
                $pickupTimeStart,
                $pickupTimeEnd
            );

            $response->assertSessionHasErrors($field);

            $this->assertStringContainsString(
                'jam istirahat',
                session('errors')->first($field)
            );

            $this->assertDatabaseMissing('transactions', [
                'shipping_email' => $email,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
