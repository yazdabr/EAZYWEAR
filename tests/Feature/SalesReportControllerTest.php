<?php

namespace Tests\Feature;

use App\Models\ProductVariant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SalesReportControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function createSalesReportUser(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
        ]);
    }

    private function createLifecycleTransactions(): void
    {
        foreach ([
            'PAID',
            'ORDER_PROCESSING',
            'ORDER_SHIPPED',
            'ORDER_COMPLETED',
        ] as $status) {
            Transaction::factory()->create([
                'status' => $status,
                'total' => 100000,
            ]);
        }

        foreach ([
            'PENDING',
            'EXPIRED',
            'CANCELLED',
        ] as $status) {
            Transaction::factory()->create([
                'status' => $status,
                'total' => 100000,
            ]);
        }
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

    public function test_sales_report_total_products_sold_matches_web_transaction_page(): void
    {
        $user = $this->createSalesReportUser();
        $month = (int) now()->month;
        $year = (int) now()->year;

        $baseline = (int) TransactionItem::query()
            ->whereHas('transaction', function ($query) use ($month, $year) {
                $query->websiteSource()
                    ->completed()
                    ->whereMonth('transaction_date', $month)
                    ->whereYear('transaction_date', $year);
            })
            ->sum('qty');

        $completed = Transaction::factory()->create([
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($completed, 3);
        $this->addTransactionItem($completed, 2);

        $legacyCompleted = Transaction::factory()->create([
            'status' => Transaction::ORDER_COMPLETED,
            'source' => null,
        ]);
        $this->addTransactionItem($legacyCompleted, 1);

        $shipped = Transaction::factory()->create([
            'status' => Transaction::ORDER_SHIPPED,
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($shipped, 7);

        $processing = Transaction::factory()->create([
            'status' => Transaction::ORDER_PROCESSING,
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($processing, 4);

        $pending = Transaction::factory()->create([
            'status' => 'PENDING',
            'source' => Transaction::SOURCE_WEBSITE,
        ]);
        $this->addTransactionItem($pending, 10);

        $filters = [
            'month' => $month,
            'year' => $year,
        ];

        $reportResponse = $this->actingAs($user)
            ->get(route('admin.sales-reports', $filters));

        $reportResponse->assertOk();

        $webResponse = $this->actingAs($user)
            ->get(route('admin.transactions', $filters));

        $webResponse->assertOk();

        $expected = $baseline + 6;
        $reportTotal = (int) $reportResponse->viewData('totalProductsSold');
        $webTotal = (int) $webResponse->viewData('totalItemsSold');

        $this->assertSame($expected, $reportTotal);
        $this->assertSame($webTotal, $reportTotal);

        $this->actingAs($user)
            ->get(route('admin.sales-reports.print', $filters))
            ->assertOk()
            ->assertViewHas('totalProductsSold', $expected);
    }

    public function test_total_transactions_match_between_sales_report_and_web_transactions_for_same_date_range(): void
    {
        $user = $this->createSalesReportUser();
        $filters = [
            'month' => 5,
            'year' => 2040,
        ];
        $transactionDate = '2040-05-10 10:00:00';

        $completed = Transaction::factory()->create([
            'invoice_number' => 'INV-METRIC-COMPLETED-A',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_WEBSITE,
            'transaction_date' => $transactionDate,
        ]);
        $this->addTransactionItem($completed, 2);
        $this->addTransactionItem($completed, 3);

        $legacyCompleted = Transaction::factory()->create([
            'invoice_number' => 'INV-METRIC-COMPLETED-LEGACY',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => null,
            'transaction_date' => $transactionDate,
        ]);
        $this->addTransactionItem($legacyCompleted, 4);

        $secondCompleted = Transaction::factory()->create([
            'invoice_number' => 'INV-METRIC-COMPLETED-B',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_WEBSITE,
            'transaction_date' => $transactionDate,
        ]);
        $this->addTransactionItem($secondCompleted, 1);

        $notCompletedStatuses = [
            'INV-METRIC-SHIPPED' => Transaction::ORDER_SHIPPED,
            'INV-METRIC-PAID' => 'PAID',
            'INV-METRIC-PENDING' => 'PENDING',
            'INV-METRIC-CANCELLED' => 'CANCELLED',
        ];

        foreach ($notCompletedStatuses as $invoice => $status) {
            $transaction = Transaction::factory()->create([
                'invoice_number' => $invoice,
                'status' => $status,
                'source' => Transaction::SOURCE_WEBSITE,
                'transaction_date' => $transactionDate,
            ]);
            $this->addTransactionItem($transaction, 7);
        }

        $posCompleted = Transaction::factory()->create([
            'invoice_number' => 'INV-METRIC-POS-COMPLETED',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_POS,
            'transaction_date' => $transactionDate,
        ]);
        $this->addTransactionItem($posCompleted, 11);

        $stadiumCompleted = Transaction::factory()->create([
            'invoice_number' => 'INV-METRIC-STADIUM-COMPLETED',
            'status' => Transaction::ORDER_COMPLETED,
            'source' => Transaction::SOURCE_STADIUM,
            'transaction_date' => $transactionDate,
        ]);
        $this->addTransactionItem($stadiumCompleted, 12);

        $reportResponse = $this->actingAs($user)
            ->get(route('admin.sales-reports', $filters));

        $reportResponse->assertOk();

        $webResponse = $this->actingAs($user)
            ->get(route('admin.transactions', $filters));

        $webResponse->assertOk();

        $reportTotalTransactions = (int) $reportResponse->viewData('totalTransactions');
        $webTotalTransactions = (int) $webResponse->viewData('totalTransactions');

        $this->assertSame(3, $reportTotalTransactions);
        $this->assertSame($reportTotalTransactions, $webTotalTransactions);

        $reportTotalProducts = (int) $reportResponse->viewData('totalProductsSold');
        $webTotalProducts = (int) $webResponse->viewData('totalItemsSold');

        $this->assertSame(10, $reportTotalProducts);
        $this->assertSame($reportTotalProducts, $webTotalProducts);

        $this->actingAs($user)
            ->get(route('admin.sales-reports.print', $filters))
            ->assertOk()
            ->assertViewHas('totalTransactions', 3)
            ->assertViewHas('totalProductsSold', 10);
    }

    public function test_sales_report_index_includes_all_paid_order_lifecycle_statuses(): void
    {
        $user = $this->createSalesReportUser();

        $this->createLifecycleTransactions();

        $response = $this
            ->actingAs($user)
            ->get(route('admin.sales-reports'));

        $response->assertOk();

        $response->assertViewHas('transactions', function ($transactions) {
            $statuses = $transactions
                ->pluck('status')
                ->unique()
                ->values()
                ->all();

            sort($statuses);

            $expected = [
                'PAID',
                'ORDER_COMPLETED',
                'ORDER_PROCESSING',
                'ORDER_SHIPPED',
            ];

            sort($expected);

            return $statuses === $expected;
        });
    }

    public function test_sales_report_print_includes_all_paid_order_lifecycle_statuses(): void
    {
        $user = $this->createSalesReportUser();

        $this->createLifecycleTransactions();

        $response = $this
            ->actingAs($user)
            ->get(route('admin.sales-reports.print'));

        $response->assertOk();

        $response->assertViewHas('transactions', function ($transactions) {
            $statuses = $transactions
                ->pluck('status')
                ->unique()
                ->values()
                ->all();

            sort($statuses);

            $expected = [
                'PAID',
                'ORDER_COMPLETED',
                'ORDER_PROCESSING',
                'ORDER_SHIPPED',
            ];

            sort($expected);

            return $statuses === $expected;
        });
    }

    public function test_sales_report_export_includes_all_paid_order_lifecycle_statuses(): void
    {
        $user = $this->createSalesReportUser();

        $this->createLifecycleTransactions();

        $response = $this
            ->actingAs($user)
            ->get(route('admin.sales-reports.export'));

        $response->assertOk();

        $this->assertNotNull(
            $response->headers->get('Content-Disposition')
        );
    }
}
