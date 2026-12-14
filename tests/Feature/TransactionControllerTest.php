<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\DokuService;
use App\Models\FulfillmentHold;
use App\Models\FulfillmentSlot;
use App\Http\Controllers\Admin\TransactionController;
use App\Mail\OrderShippedMail;
use App\Mail\OrderProcessingMail;
use App\Models\TransactionNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TransactionControllerTest extends TestCase
{

    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        FulfillmentHold::query()->delete();

        FulfillmentSlot::query()
            ->whereBetween('date', [
                '2026-10-30',
                '2026-11-03',
            ])
            ->update([
                'used_count' => 0,
                'capacity' => 100,
            ]);
    }
    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
        ]);
    }

    private function createTestTransaction(int $quantity = 2): Transaction
    {
        $inventory = Inventory::query()
            ->where('stock', '>=', 1)
            ->whereHas(
                'productVariant.product',
                fn ($query) => $query->where('status', true)
            )
            ->firstOrFail();

        $variant = ProductVariant::query()
            ->findOrFail($inventory->product_variant_id);

        $transaction = Transaction::factory()->create([
            'subtotal' => (float) $variant->price * $quantity,
            'total' => (float) $variant->price * $quantity,
            'status' => 'PENDING',
        ]);

        TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'product_variant_id' => $variant->id,
            'custom_name' => null,
            'custom_number' => null,
            'qty' => $quantity,
            'price' => $variant->price,
            'subtotal' => (float) $variant->price * $quantity,
        ]);

        return $transaction->load('items');
    }

    private function addTransactionItem(Transaction $transaction, int $qty): TransactionItem
    {
        return TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'product_variant_id' => ProductVariant::query()->firstOrFail()->id,
            'qty' => $qty,
            'price' => 100000,
            'subtotal' => 100000 * $qty,
        ]);
    }

    public function test_index_total_items_sold_only_counts_completed_website_transactions(): void
    {
        $user = $this->superAdmin();
        $month = (int) now()->month;
        $year = (int) now()->year;

        $baseline = (int) TransactionItem::query()
            ->whereHas('transaction', function ($query) use ($month, $year) {
                $query->where(function ($source) {
                    $source->whereNull('source')->orWhere('source', Transaction::SOURCE_WEBSITE);
                })
                    ->where('status', Transaction::ORDER_COMPLETED)
                    ->whereMonth('transaction_date', $month)
                    ->whereYear('transaction_date', $year);
            })
            ->sum('qty');

        $completed = Transaction::factory()->create([
            'invoice_number' => 'INV-ITEMS-WEB-COMPLETED',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($completed, 3);
        $this->addTransactionItem($completed, 2);

        $legacyCompleted = Transaction::factory()->create([
            'invoice_number' => 'INV-ITEMS-LEGACY-COMPLETED',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => null,
        ]);
        $this->addTransactionItem($legacyCompleted, 4);

        $pending = Transaction::factory()->create([
            'invoice_number' => 'INV-ITEMS-WEB-PENDING',
            'status' => 'PENDING',
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($pending, 10);

        $pos = Transaction::factory()->create([
            'invoice_number' => 'INV-ITEMS-POS-COMPLETED',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_POS,
        ]);
        $this->addTransactionItem($pos, 20);

        $this->actingAs($user)
            ->get(route('admin.transactions', [
                'month' => $month,
                'year' => $year,
            ]))
            ->assertOk()
            ->assertViewHas('totalItemsSold', $baseline + 9);

        $this->actingAs($user)
            ->get(route('admin.transactions', [
                'search' => 'INV-ITEMS-WEB-COMPLETED',
                'search_by' => 'invoice',
            ]))
            ->assertOk()
            ->assertViewHas('totalItemsSold', 5);

        $this->actingAs($user)
            ->get(route('admin.transactions', [
                'search' => 'INV-ITEMS-WEB-COMPLETED',
                'search_by' => 'invoice',
                'status' => 'PENDING',
            ]))
            ->assertOk()
            ->assertViewHas('totalItemsSold', 0);
    }

    public function test_admin_transaction_list_can_be_filtered_by_pickup_or_courier(): void
    {
        $user = $this->superAdmin();

        Transaction::factory()->create([
            'invoice_number' => 'INV-TEST-PICKUP-FILTER',
            'shipping_method' => 'Ambil di Tempat',
        ]);
        Transaction::factory()->create([
            'invoice_number' => 'INV-TEST-COURIER-FILTER',
            'shipping_method' => 'Kurir',
        ]);

        $this->actingAs($user)
            ->get(route('admin.transactions', ['shipping_type' => 'pickup']))
            ->assertOk()
            ->assertSee('INV-TEST-PICKUP-FILTER')
            ->assertDontSee('INV-TEST-COURIER-FILTER');

        $this->actingAs($user)
            ->get(route('admin.transactions', ['shipping_type' => 'courier']))
            ->assertOk()
            ->assertSee('INV-TEST-COURIER-FILTER')
            ->assertDontSee('INV-TEST-PICKUP-FILTER');
    }

    public function test_admin_transaction_list_can_be_filtered_by_product_availability(): void
    {
        $user = $this->superAdmin();

        $variants = ProductVariant::query()
            ->with('product')
            ->get()
            ->filter(fn ($variant) => $variant->product !== null)
            ->unique('product_id')
            ->take(2)
            ->values();

        $this->assertCount(
            2,
            $variants,
            'Pengujian membutuhkan varian dari dua produk berbeda.'
        );

        $readyVariant = $variants[0];
        $poVariant = $variants[1];

        $readyVariant->product->update(['availability' => 'ready']);
        $poVariant->product->update(['availability' => 'pre_order']);

        $createTransaction = function (
            string $invoice,
            array $variantIds
        ): Transaction {
            $transaction = Transaction::factory()->create([
                'invoice_number' => $invoice,
            ]);

            foreach ($variantIds as $variantId) {
                $variant = ProductVariant::with('product')->findOrFail($variantId);

                TransactionItem::query()->create([
                    'transaction_id' => $transaction->id,
                    'product_variant_id' => $variantId,
                    'availability' => $variant->product->availability,
                    'qty' => 1,
                    'price' => 100000,
                    'subtotal' => 100000,
                ]);
            }

            return $transaction;
        };

        $createTransaction('INV-TEST-AVAILABILITY-READY', [$readyVariant->id]);
        $createTransaction('INV-TEST-AVAILABILITY-PO', [$poVariant->id]);
        $createTransaction('INV-TEST-AVAILABILITY-MIXED', [$readyVariant->id, $poVariant->id]);

        $this->actingAs($user)
            ->get(route('admin.transactions', ['availability' => 'ready']))
            ->assertOk()
            ->assertSee('INV-TEST-AVAILABILITY-READY')
            ->assertSee('INV-TEST-AVAILABILITY-MIXED')
            ->assertDontSee('INV-TEST-AVAILABILITY-PO');

        $this->actingAs($user)
            ->get(route('admin.transactions', ['availability' => 'pre_order']))
            ->assertOk()
            ->assertSee('INV-TEST-AVAILABILITY-PO')
            ->assertSee('INV-TEST-AVAILABILITY-MIXED')
            ->assertDontSee('INV-TEST-AVAILABILITY-READY');

        $this->actingAs($user)
            ->get(route('admin.transactions', ['availability' => 'mixed']))
            ->assertOk()
            ->assertSee('INV-TEST-AVAILABILITY-MIXED')
            ->assertSee('READY + PO')
            ->assertDontSee('INV-TEST-AVAILABILITY-READY')
            ->assertDontSee('INV-TEST-AVAILABILITY-PO');

        $this->actingAs($user)
            ->get(route('admin.transactions', [
                'availability' => 'ready',
                'search' => 'INV-TEST-AVAILABILITY-READY',
            ]))
            ->assertOk()
            ->assertSee('INV-TEST-AVAILABILITY-READY')
            ->assertDontSee('INV-TEST-AVAILABILITY-MIXED');
    }
    public function test_hidden_transaction_statuses_are_persisted_per_admin_account(): void
    {
        $admin = $this->superAdmin();
        $otherAdmin = $this->superAdmin();

        Transaction::factory()->create([
            'invoice_number' => 'INV-TEST-HIDE-EXPIRED',
            'status' => 'EXPIRED',
        ]);
        Transaction::factory()->create([
            'invoice_number' => 'INV-TEST-HIDE-PENDING',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.transactions.hidden-statuses.update'), [
                'hidden_statuses' => ['EXPIRED'],
            ])
            ->assertRedirect(route('admin.transactions'));

        $this->actingAs($admin)
            ->get(route('admin.transactions'))
            ->assertOk()
            ->assertDontSee('INV-TEST-HIDE-EXPIRED')
            ->assertSee('INV-TEST-HIDE-PENDING');

        // Preferensi tersimpan pada akun, bukan hanya session/browser.
        $admin->refresh();
        $this->assertSame(['EXPIRED'], $admin->hidden_transaction_statuses);

        // Admin lain tetap melihat status EXPIRED.
        $this->actingAs($otherAdmin)
            ->get(route('admin.transactions'))
            ->assertOk()
            ->assertSee('INV-TEST-HIDE-EXPIRED');

        // Menyimpan tanpa pilihan menghapus seluruh status tersembunyi.
        $this->actingAs($admin)
            ->put(route('admin.transactions.hidden-statuses.update'), [])
            ->assertRedirect(route('admin.transactions'));

        $this->actingAs($admin)
            ->get(route('admin.transactions'))
            ->assertOk()
            ->assertSee('INV-TEST-HIDE-EXPIRED');
    }

    public function test_admin_transaction_snapshots_product_variant_weight(): void
    {
        $user = $this->superAdmin();

        $inventory = Inventory::query()
            ->where('stock', '>=', 1)
            ->whereHas(
                'productVariant.product',
                fn ($query) => $query->where('status', true)
            )
            ->firstOrFail();

        $variant = ProductVariant::query()
            ->findOrFail($inventory->product_variant_id);

        $variant->update([
            'weight' => 750,
        ]);

        $this->actingAs($user);

        $this->assertAuthenticatedAs($user);

        $this->assertSame(
            'super_admin',
            $user->role
        );

        $this->withoutExceptionHandling();

        $response = $this->postJson(
            route('admin.transactions.store'),
            [
                'customer' => [
                    'name' => 'Test Customer',
                    'phone' => '081234567890',
                    'email' => 'test-weight@example.com',
                ],

                'shipping_data' => [
                    'address' => 'Jl. Test No. 1',
                    'district' => 'Kertak Hanyar',
                    'city' => 'Banjar',
                    'province' => 'Kalimantan Selatan',
                    'postal_code' => '70654',
                    'method' => 'Kurir',
                ],

                'transaction_date' => now('Asia/Makassar')
                    ->format('Y-m-d\TH:i'),

                'payment_method' => 'Transfer Bank',

                'discount' => 0,
                'shipping' => 0,

                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'qty' => 1,
                        'custom_name' => 'TEST',
                        'custom_number' => '10',
                    ],
                ],
            ]);

        $this->assertSame(
            201,
            $response->status(),
            sprintf(
                'Unexpected response: class=%s status=%s location=%s content=%s',
                get_class($response),
                $response->status(),
                $response->headers->get('Location') ?? 'null',
                $response->getContent()
            )
        );

        $this->assertTrue(
            $response->json('success') === true,
            'Response JSON: ' . $response->getContent()
        );

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_variant_id' => $variant->id,
            'weight' => 750,
        ]);
    }

    public function test_pending_transaction_cannot_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'PENDING',
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'PENDING',
        ]);
    }

    public function test_paid_transaction_cannot_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'PAID',
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'PAID',
        ]);
    }

    public function test_completed_transaction_cannot_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'COMPLETED',
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'COMPLETED',
        ]);
    }

    public function test_paid_transaction_cannot_be_checked_against_doku(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'PAID',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-PAID',
        ]);

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldNotReceive('checkVirtualAccountStatus');
        });

        $response = $this
            ->actingAs($user)
            ->postJson(route('admin.transactions.check-payment', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'PAID',
            ]);
    }

    public function test_cancelled_transaction_without_stock_movement_can_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseMissing('transactions', [
            'id' => $transaction->id,
        ]);
    }

    public function test_cancelled_transaction_with_released_fulfillment_hold_can_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
            'fulfillment_date' => '2026-10-30',
        ]);

        $slot = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->firstOrFail();

        $hold = FulfillmentHold::query()->create([
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slot->id,
            'status' => FulfillmentHold::RELEASED,
            'released_at' => now(),
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseMissing('fulfillment_holds', [
            'id' => $hold->id,
        ]);

        $this->assertDatabaseMissing('transactions', [
            'id' => $transaction->id,
        ]);
    }

    public function test_cancelled_transaction_with_active_fulfillment_hold_cannot_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
            'fulfillment_date' => '2026-10-30',
        ]);

        $slot = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->firstOrFail();

        $hold = FulfillmentHold::query()->create([
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slot->id,
            'status' => FulfillmentHold::HELD,
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Fulfillment hold transaksi belum dilepas dan transaksi tidak dapat dihapus.',
            ]);

        $this->assertDatabaseHas('fulfillment_holds', [
            'id' => $hold->id,
            'transaction_id' => $transaction->id,
            'status' => FulfillmentHold::HELD,
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'CANCELLED',
        ]);
    }

    public function test_transaction_with_stock_movement_cannot_be_deleted(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
        ]);

        StockMovement::factory()->create([
            'transaction_id' => $transaction->id,
            'type' => 'IN',
            'qty' => 1,
        ]);

        $response = $this
            ->actingAs($user)
            ->deleteJson(route('admin.transactions.destroy', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Transaksi yang memiliki riwayat stok tidak dapat dihapus.',
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'CANCELLED',
        ]);
    }

    public function test_pending_transaction_can_be_cancelled(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'CANCELLED',
                ],
            ]);

        $transaction->refresh();

        $this->assertSame('CANCELLED', $transaction->status);

        $this->assertDatabaseMissing('stock_movements', [
            'transaction_id' => $transaction->id,
        ]);
    }

    public function test_paid_transaction_can_be_cancelled_and_stock_is_restored(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $inventory = Inventory::query()
            ->where(
                'product_variant_id',
                $transaction->items->first()->product_variant_id
            )
            ->firstOrFail();

        $stockBefore = (int) $inventory->stock;
        $quantity = (int) $transaction->items->sum('qty');

        $service = app(\App\Services\InventoryStockService::class);

        $service->decreaseForTransaction(
            $transaction,
            'Controller cancellation test - deduction'
        );

        $this->assertSame(
            $stockBefore - $quantity,
            (int) $inventory->refresh()->stock
        );

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'CANCELLED',
                ],
            ]);

        $transaction->refresh();
        $inventory->refresh();

        $this->assertSame('CANCELLED', $transaction->status);
        $this->assertSame($stockBefore, (int) $inventory->stock);

        $this->assertDatabaseHas('stock_movements', [
            'transaction_id' => $transaction->id,
            'type' => 'IN',
            'qty' => $quantity,
        ]);
    }

    public function test_cancelled_transaction_cannot_be_cancelled_again(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
        ]);

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Transaksi sudah dibatalkan sebelumnya.',
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'CANCELLED',
        ]);
    }

    public function test_expired_transaction_cannot_be_cancelled(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'EXPIRED',
            'va_expired_at' => now('UTC')->subMinute(),
        ]);

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'EXPIRED',
        ]);
    }

    public function test_cancelled_transaction_cannot_be_checked_against_doku(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'CANCELLED',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-CANCELLED',
        ]);

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldNotReceive('checkVirtualAccountStatus');
        });

        $response = $this
            ->actingAs($user)
            ->postJson(route('admin.transactions.check-payment', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Hanya transaksi PENDING yang dapat diperiksa melalui Virtual Account.',
            ]);
    }

    public function test_expired_transaction_remains_expired_when_doku_payment_is_not_successful(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'EXPIRED',
            'payment_method' => 'VA BCA',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-EXPIRED',
        ]);

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldReceive('checkVirtualAccountStatus')
                ->once()
                ->andReturn([
                    'response' => [
                        'responseCode' => '4002600',
                        'responseMessage' => 'Failed',
                    ],
                ]);
        });

        $response = $this
            ->actingAs($user)
            ->postJson(
                route('admin.transactions.check-payment', $transaction)
            );

        $response
            ->assertOk()
            ->assertJson([
                'success' => false,
                'message' => 'Pembayaran belum diterima DOKU.',
            ]);

        $transaction->refresh();

        $this->assertSame('EXPIRED', $transaction->status);

        $this->assertDatabaseMissing('stock_movements', [
            'transaction_id' => $transaction->id,
            'type' => 'OUT',
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'EXPIRED',
        ]);
    }

    public function test_expired_va_transaction_with_successful_payment_becomes_paid_and_deducts_stock(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'EXPIRED',
            'payment_method' => 'VA BCA',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-VA-RECOVERY',
        ]);

        $inventory = Inventory::query()
            ->where(
                'product_variant_id',
                $transaction->items->first()->product_variant_id
            )
            ->firstOrFail();

        $stockBefore = (int) $inventory->stock;
        $quantity = (int) $transaction->items->first()->qty;
        $paidAmount = number_format(
            (float) $transaction->total,
            2,
            '.',
            ''
        );

        $this->mock(DokuService::class, function ($mock) use ($paidAmount) {
            $mock->shouldReceive('checkVirtualAccountStatus')
                ->once()
                ->andReturn([
                    'response' => [
                        'responseCode' => '2002600',
                        'responseMessage' => 'Successful',
                        'virtualAccountData' => [
                            'paymentFlagReason' => [
                                'english' => 'Success',
                            ],
                            'paidAmount' => [
                                'value' => $paidAmount,
                                'currency' => 'IDR',
                            ],
                        ],
                    ],
                ]);
        });

        $response = $this
            ->actingAs($user)
            ->postJson(
                route('admin.transactions.check-payment', $transaction)
            );

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'PAID',
            ]);

        $this->assertSame(
            'PAID',
            $transaction->refresh()->status
        );

        $this->assertSame(
            $stockBefore - $quantity,
            (int) $inventory->refresh()->stock
        );

        $this->assertSame(
            1,
            StockMovement::query()
                ->where('transaction_id', $transaction->id)
                ->where('type', 'OUT')
                ->count()
        );
    }

    public function test_expired_va_transaction_with_wrong_paid_amount_remains_expired(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'EXPIRED',
            'payment_method' => 'VA BCA',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-VA-WRONG-AMOUNT',
        ]);

        $inventory = Inventory::query()
            ->where(
                'product_variant_id',
                $transaction->items->first()->product_variant_id
            )
            ->firstOrFail();

        $stockBefore = (int) $inventory->stock;

        $wrongAmount = number_format(
            (float) $transaction->total + 1,
            2,
            '.',
            ''
        );

        $this->mock(DokuService::class, function ($mock) use ($wrongAmount) {
            $mock->shouldReceive('checkVirtualAccountStatus')
                ->once()
                ->andReturn([
                    'response' => [
                        'responseCode' => '2002600',
                        'responseMessage' => 'Successful',
                        'virtualAccountData' => [
                            'paymentFlagReason' => [
                                'english' => 'Success',
                            ],
                            'paidAmount' => [
                                'value' => $wrongAmount,
                                'currency' => 'IDR',
                            ],
                        ],
                    ],
                ]);
        });

        $response = $this
            ->actingAs($user)
            ->postJson(
                route('admin.transactions.check-payment', $transaction)
            );

        $response
            ->assertOk()
            ->assertJson([
                'success' => false,
                'message' => 'Pembayaran belum diterima DOKU.',
            ]);

        $this->assertSame(
            'EXPIRED',
            $transaction->refresh()->status
        );

        $this->assertSame(
            $stockBefore,
            (int) $inventory->refresh()->stock
        );

        $this->assertDatabaseMissing('stock_movements', [
            'transaction_id' => $transaction->id,
            'type' => 'OUT',
        ]);
    }

    public function test_rechecking_recovered_va_transaction_does_not_deduct_stock_twice(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'EXPIRED',
            'payment_method' => 'VA BCA',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-VA-IDEMPOTENT',
        ]);

        $inventory = Inventory::query()
            ->where(
                'product_variant_id',
                $transaction->items->first()->product_variant_id
            )
            ->firstOrFail();

        $stockBefore = (int) $inventory->stock;
        $quantity = (int) $transaction->items->first()->qty;

        $paidAmount = number_format(
            (float) $transaction->total,
            2,
            '.',
            ''
        );

        $this->mock(DokuService::class, function ($mock) use ($paidAmount) {
            $mock->shouldReceive('checkVirtualAccountStatus')
                ->once()
                ->andReturn([
                    'response' => [
                        'responseCode' => '2002600',
                        'responseMessage' => 'Successful',
                        'virtualAccountData' => [
                            'paymentFlagReason' => [
                                'english' => 'Success',
                            ],
                            'paidAmount' => [
                                'value' => $paidAmount,
                                'currency' => 'IDR',
                            ],
                        ],
                    ],
                ]);
        });

        $firstResponse = $this
            ->actingAs($user)
            ->postJson(
                route('admin.transactions.check-payment', $transaction)
            );

        $firstResponse
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'PAID',
            ]);

        $stockAfterFirstCheck = (int) $inventory->refresh()->stock;

        $this->assertSame(
            $stockBefore - $quantity,
            $stockAfterFirstCheck
        );

        // Pemeriksaan kedua ditolak karena transaksi sudah PAID.
        $secondResponse = $this
            ->actingAs($user)
            ->postJson(
                route('admin.transactions.check-payment', $transaction)
            );

        $secondResponse
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Transaksi sudah tercatat lunas.',
                'status' => 'PAID',
            ]);

        $this->assertSame(
            'PAID',
            $transaction->refresh()->status
        );

        $this->assertSame(
            $stockAfterFirstCheck,
            (int) $inventory->refresh()->stock
        );

        $this->assertSame(
            1,
            StockMovement::query()
                ->where('transaction_id', $transaction->id)
                ->where('type', 'OUT')
                ->count()
        );
    }

    public function test_completed_transaction_cannot_be_checked_against_doku(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'COMPLETED',
            'va_number' => '190089123456789012',
            'invoice_number' => 'INV-TEST-COMPLETED',
        ]);

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldNotReceive('checkVirtualAccountStatus');
        });

        $response = $this
            ->actingAs($user)
            ->postJson(route('admin.transactions.check-payment', $transaction));

        $response
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Hanya transaksi PENDING yang dapat diperiksa melalui Virtual Account.',
            ]);
    }

    public function test_cancelled_transaction_creates_order_cancelled_history(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $response = $this
            ->actingAs($user)
            ->patchJson(
                route('admin.transactions.cancel', $transaction)
            );

        $response->assertOk();

        $this->assertDatabaseHas('order_status_histories', [
            'transaction_id' => $transaction->id,
            'status' => Transaction::ORDER_CANCELLED,
        ]);
    }

    public function test_admin_can_complete_pickup_order(): void
    {
        $transaction = Transaction::factory()->create([
            'status' => 'ORDER_PROCESSING',
            'shipping_method' => 'Ambil di Tempat',
        ]);

        $response = app(TransactionController::class)
            ->complete($transaction);

        $this->assertSame(200, $response->status());

        $this->assertSame([
            'success' => true,
            'message' => 'Pesanan berhasil diselesaikan.',
            'data' => [
                'id' => $transaction->id,
                'status' => 'ORDER_COMPLETED',
            ],
        ], $response->getData(true));

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'ORDER_COMPLETED',
        ]);

        $this->assertDatabaseHas('order_status_histories', [
            'transaction_id' => $transaction->id,
            'status' => Transaction::ORDER_COMPLETED,
        ]);
    }

    public function test_admin_can_complete_courier_order(): void
    {
        $transaction = Transaction::factory()->create([
            'status' => 'ORDER_SHIPPED',
            'shipping_method' => 'Kurir',
        ]);

        $response = app(TransactionController::class)
            ->complete($transaction);

        $this->assertSame(200, $response->status());

        $this->assertSame([
            'success' => true,
            'message' => 'Pesanan berhasil diselesaikan.',
            'data' => [
                'id' => $transaction->id,
                'status' => 'ORDER_COMPLETED',
            ],
        ], $response->getData(true));

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'ORDER_COMPLETED',
        ]);

        $this->assertDatabaseHas('order_status_histories', [
            'transaction_id' => $transaction->id,
            'status' => Transaction::ORDER_COMPLETED,
        ]);
    }

    public function test_admin_can_view_transaction_detail(): void
    {
        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'PAID',
        ]);

        $response = $this
            ->actingAs($user)
            ->get(route('admin.transactions.show', $transaction));

        $response
            ->assertOk()
            ->assertViewIs('admin.transactions.show')
            ->assertViewHas('transaction');
    }

    public function test_admin_can_print_transaction_invoice()
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $transaction = Transaction::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('admin.transactions.print', $transaction->invoice_number));

        $response
            ->assertOk()
            ->assertViewIs('admin.transactions.print')
            ->assertViewHas('transaction');
    }

    public function test_admin_shipping_sends_only_one_shipping_email(): void
    {
        Mail::fake();

        $user = $this->superAdmin();

        $transaction = Transaction::factory()->create([
            'status' => 'ORDER_PROCESSING',
            'shipping_method' => 'Kurir',
            'shipping_email' => 'customer@example.com',
            'courier_code' => null,
            'courier_service_code' => null,
            'biteship_order_id' => null,
            'biteship_tracking_id' => null,
            'biteship_waybill_id' => null,
            'biteship_status' => null,
            'courier' => null,
            'tracking_number' => null,
        ]);

        $requestData = [
            'courier' => 'JNE',
            'tracking_number' => 'JNE123456789',
        ];

        // Pastikan fixture dan payload test memang sesuai dengan
        // branch manual shipping yang sedang diaudit.
        $this->assertNull($transaction->courier_code);
        $this->assertNull($transaction->courier_service_code);
        $this->assertSame('JNE', $requestData['courier']);
        $this->assertSame('JNE123456789', $requestData['tracking_number']);

        $response = $this
            ->actingAs($user)
            ->patchJson(
                route('admin.transactions.ship', $transaction),
                $requestData
            );

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $transaction->id,
                    'status' => 'ORDER_SHIPPED',
                    'courier' => 'JNE',
                    'tracking_number' => 'JNE123456789',
                ],
            ]);

        Mail::assertSent(
            OrderShippedMail::class,
            1
        );

        Mail::assertSent(
            OrderShippedMail::class,
            function (OrderShippedMail $mail) use ($transaction) {
                return $mail->transaction->id === $transaction->id;
            }
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'ORDER_SHIPPED',
            'courier' => 'JNE',
            'tracking_number' => 'JNE123456789',
        ]);

        $this->assertDatabaseHas('transaction_notifications', [
            'transaction_id' => $transaction->id,
            'type' => 'ORDER_SHIPPED_EMAIL',
        ]);

        $this->assertSame(
            1,
            TransactionNotification::query()
                ->where('transaction_id', $transaction->id)
                ->where('type', 'ORDER_SHIPPED_EMAIL')
                ->count()
        );

        $this->assertNotNull(
            TransactionNotification::query()
                ->where('transaction_id', $transaction->id)
                ->where('type', 'ORDER_SHIPPED_EMAIL')
                ->value('sent_at')
        );

        /*
        * Second request:
        * transaksi sudah ORDER_SHIPPED, sehingga tidak boleh
        * mengirim email kedua atau membuat notification kedua.
        */
        $transaction->refresh();

        $secondResponse = $this
            ->actingAs($user)
            ->patchJson(
                route('admin.transactions.ship', $transaction),
                $requestData
            );

        $secondResponse
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
        ]);

        Mail::assertSent(
            OrderShippedMail::class,
            1
        );

        $this->assertSame(
            1,
            TransactionNotification::query()
                ->where('transaction_id', $transaction->id)
                ->where('type', 'ORDER_SHIPPED_EMAIL')
                ->count()
        );

        $this->assertDatabaseHas('transaction_notifications', [
            'transaction_id' => $transaction->id,
            'type' => 'ORDER_SHIPPED_EMAIL',
        ]);
    }
    public function test_pending_special_batch_transaction_cancellation_releases_fulfillment_hold(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'PENDING',
            'fulfillment_date' => '2026-10-30',
        ]);

        $slot = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->firstOrFail();

        $hold = FulfillmentHold::query()->create([
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slot->id,
            'status' => FulfillmentHold::HELD,
        ]);

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'CANCELLED',
                ],
            ]);

        $transaction->refresh();
        $hold->refresh();
        $slot->refresh();

        $this->assertSame('CANCELLED', $transaction->status);
        $this->assertSame(
            FulfillmentHold::RELEASED,
            $hold->status
        );
        $this->assertNotNull($hold->released_at);
        $this->assertSame(0, (int) $slot->used_count);
    }
    public function test_paid_special_batch_transaction_cancellation_releases_allocation_and_capacity(): void
    {
        $user = $this->superAdmin();

        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'PAID',
            'fulfillment_date' => '2026-10-30',
        ]);

        $slot = FulfillmentSlot::query()
            ->whereDate('date', '2026-10-30')
            ->firstOrFail();

        $hold = FulfillmentHold::query()->create([
            'transaction_id' => $transaction->id,
            'fulfillment_slot_id' => $slot->id,
            'status' => FulfillmentHold::CONVERTED,
        ]);

        $slot->update([
            'used_count' => 1,
        ]);

        $inventory = Inventory::query()
            ->where(
                'product_variant_id',
                $transaction->items->first()->product_variant_id
            )
            ->firstOrFail();

        $stockBeforeCancellation = (int) $inventory->stock;

        $service = app(\App\Services\InventoryStockService::class);

        $service->decreaseForTransaction(
            $transaction,
            'Controller cancellation test - fulfillment allocation'
        );

        $stockAfterPayment = (int) $inventory->refresh()->stock;

        $this->assertSame(
            $stockBeforeCancellation - $transaction->items->sum('qty'),
            $stockAfterPayment
        );

        $response = $this
            ->actingAs($user)
            ->patchJson(route('admin.transactions.cancel', $transaction));

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'CANCELLED',
                ],
            ]);

        $transaction->refresh();
        $hold->refresh();
        $slot->refresh();
        $inventory->refresh();

        $this->assertSame('CANCELLED', $transaction->status);
        $this->assertSame(
            FulfillmentHold::RELEASED,
            $hold->status
        );
        $this->assertNotNull($hold->released_at);
        $this->assertSame(0, (int) $slot->used_count);
        $this->assertSame($stockBeforeCancellation, (int) $inventory->stock);
    }

    public function test_processing_paid_order_sends_order_processing_email_once(): void
    {
        Mail::fake();

        $admin = $this->superAdmin();
        $transaction = $this->createTestTransaction();

        $transaction->update([
            'status' => 'PAID',
            'shipping_email' => 'pelanggan@example.com',
        ]);

        $this->actingAs($admin)
            ->patchJson(route('admin.transactions.process', $transaction))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $transaction->id,
                    'status' => 'ORDER_PROCESSING',
                ],
            ]);

        Mail::assertSent(
            OrderProcessingMail::class,
            function (OrderProcessingMail $mail) use ($transaction) {
                return $mail->hasTo('pelanggan@example.com')
                    && $mail->transaction->id === $transaction->id;
            }
        );

        $this->assertDatabaseHas('transaction_notifications', [
            'transaction_id' => $transaction->id,
            'type' => 'ORDER_PROCESSING_EMAIL',
        ]);

        $notification = TransactionNotification::query()
            ->where('transaction_id', $transaction->id)
            ->where('type', 'ORDER_PROCESSING_EMAIL')
            ->firstOrFail();

        $this->assertNotNull($notification->sent_at);

        // Permintaan kedua tidak boleh mengirim email lagi.
        $this->actingAs($admin)
            ->patchJson(route('admin.transactions.process', $transaction))
            ->assertStatus(422);

        Mail::assertSent(OrderProcessingMail::class, 1);
    }
}
