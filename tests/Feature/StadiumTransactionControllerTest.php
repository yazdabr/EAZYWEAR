<?php

namespace Tests\Feature;

use App\Models\ProductVariant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class StadiumTransactionControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function loginAsSuperAdmin(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => 'super_admin',
        ]));
    }

    private function createTransaction(
        string $invoice,
        string $status,
        ?string $source = Transaction::SOURCE_STADIUM
    ): Transaction {
        return Transaction::create([
            'invoice_number' => $invoice,
            'transaction_date' => now(),
            'payment_method' => 'CASH',
            'subtotal' => 100000,
            'discount' => 0,
            'shipping' => 0,
            'total' => 100000,
            'status' => $status,
            'source' => $source,
        ]);
    }

    private function addItem(Transaction $transaction, int $qty): TransactionItem
    {
        return TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'product_variant_id' => ProductVariant::query()->firstOrFail()->id,
            'qty' => $qty,
            'price' => 100000,
            'subtotal' => 100000 * $qty,
        ]);
    }

    public function test_index_total_items_sold_only_counts_completed_stadium_transactions(): void
    {
        $this->loginAsSuperAdmin();

        $month = (int) now()->month;
        $year = (int) now()->year;
        $completedStatuses = ['PAID', Transaction::ORDER_COMPLETED];

        $baseline = (int) TransactionItem::query()
            ->whereHas('transaction', function ($query) use ($completedStatuses, $month, $year) {
                $query->where('source', Transaction::SOURCE_STADIUM)
                    ->whereIn('status', $completedStatuses)
                    ->whereMonth('transaction_date', $month)
                    ->whereYear('transaction_date', $year);
            })
            ->sum('qty');

        $completed = $this->createTransaction(
            'STADIUM-ITEMS-COMPLETED',
            Transaction::ORDER_COMPLETED
        );
        $this->addItem($completed, 3);
        $this->addItem($completed, 2);

        $paid = $this->createTransaction('STADIUM-ITEMS-PAID', 'PAID');
        $this->addItem($paid, 4);

        $pending = $this->createTransaction('STADIUM-ITEMS-PENDING', 'PENDING');
        $this->addItem($pending, 10);

        $website = $this->createTransaction(
            'WEB-ITEMS-COMPLETED',
            Transaction::ORDER_COMPLETED,
            Transaction::SOURCE_WEBSITE
        );
        $this->addItem($website, 8);

        $this->get(route('admin.stadium-transactions.index', [
            'month' => $month,
            'year' => $year,
        ]))
            ->assertOk()
            ->assertViewHas('summary', function (array $summary) use ($baseline) {
                return (int) $summary['total_items_sold'] === $baseline + 9;
            });

        $this->get(route('admin.stadium-transactions.index', [
            'search' => 'STADIUM-ITEMS-COMPLETED',
        ]))
            ->assertOk()
            ->assertViewHas('summary', function (array $summary) {
                return (int) $summary['total_items_sold'] === 5;
            });

        $this->get(route('admin.stadium-transactions.index', [
            'search' => 'STADIUM-ITEMS-COMPLETED',
            'status' => 'PENDING',
        ]))
            ->assertOk()
            ->assertViewHas('summary', function (array $summary) {
                return (int) $summary['total_items_sold'] === 0;
            });
    }
}
