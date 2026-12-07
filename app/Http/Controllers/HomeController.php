<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HomeController extends Controller
{
    /**
     * Filter query to finalized billed sales only (Direct Sales, Truck Direct Sales, and Posted Invoiced Sales Orders).
     */
    private function applyFinalizedSalesFilter($query, string $table = 'sales')
    {
        $p = $table !== '' ? $table . '.' : '';

        return $query->whereIn($p . 'sale_status', ['posted', 'returned'])
            ->where(function ($q) use ($p) {
                $q->whereNull($p . 'sale_type')
                    ->orWhere($p . 'sale_type', 'direct_sale')
                    ->orWhere(function ($so) use ($p) {
                        $so->where($p . 'sale_type', 'sales_order')
                            ->where(function ($inv) use ($p) {
                                $inv->whereNull($p . 'invoice_no')
                                    ->orWhere($p . 'invoice_no', 'not like', 'SO-%');
                            });
                    });
            })
            ->where(function ($q) use ($p) {
                $q->whereNull($p . 'invoice_no')
                    ->orWhere(function ($inv) use ($p) {
                        $inv->where($p . 'invoice_no', 'not like', 'SO-%')
                            ->where($p . 'invoice_no', 'not like', 'QUO-%');
                    });
            });
    }

    /**
     * Filter query to finalized purchase bills / truck purchases (exclude soft-deleted, drafts, cancelled, and POs).
     */
    private function applyFinalizedPurchasesFilter($query, string $table = 'purchases')
    {
        $p = $table !== '' ? $table . '.' : '';

        return $query->whereNull($p . 'deleted_at')
            ->where(function ($q) use ($p) {
                $q->whereNull($p . 'purchase_status')
                    ->orWhereNotIn($p . 'purchase_status', ['draft', 'Draft', 'cancelled', 'Cancelled']);
            })
            ->where(function ($q) use ($p) {
                $q->whereNull($p . 'purchase_type')
                    ->orWhere($p . 'purchase_type', '!=', 'purchase_order');
            });
    }

    /**
     * Exclude rejected, pending, or cancelled sale returns safely across schema variants.
     */
    private function applyApprovedSaleReturnsFilter($query, string $table = 'sale_returns')
    {
        $p = $table !== '' ? $table . '.' : '';
        if (Schema::hasColumn('sale_returns', 'status')) {
            $query->where(function ($q) use ($p) {
                $q->whereNull($p . 'status')
                    ->orWhereNotIn($p . 'status', ['rejected', 'pending', 'cancelled', 'draft']);
            });
        }
        if (Schema::hasColumn('sale_returns', 'return_status')) {
            $query->where(function ($q) use ($p) {
                $q->whereNull($p . 'return_status')
                    ->orWhereNotIn($p . 'return_status', ['rejected', 'pending', 'cancelled']);
            });
        }

        return $query;
    }

    /**
     * Build a weighted-average / latest purchase unit cost fallback map keyed by product_id.
     */
    private function buildFallbackPurchaseCostMap(): array
    {
        $costMap = [];

        $purchaseCosts = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereNull('purchases.deleted_at')
            ->where(function ($q) {
                $q->whereNull('purchases.purchase_status')
                    ->orWhereNotIn('purchases.purchase_status', ['draft', 'Draft', 'cancelled', 'Cancelled']);
            })
            ->where(function ($q) {
                $q->whereNull('purchases.purchase_type')
                    ->orWhere('purchases.purchase_type', '!=', 'purchase_order');
            })
            ->where('purchase_items.price', '>', 0)
            ->groupBy('purchase_items.product_id')
            ->select(
                'purchase_items.product_id',
                DB::raw('SUM(purchase_items.qty * purchase_items.price) / NULLIF(SUM(purchase_items.qty), 0) as avg_price')
            )
            ->pluck('avg_price', 'product_id');

        foreach ($purchaseCosts as $pid => $avg) {
            if ((float) $avg > 0) {
                $costMap[(int) $pid] = (float) $avg;
            }
        }

        if (Schema::hasTable('truck_consignment_items')) {
            $truckCosts = DB::table('truck_consignment_items')
                ->where('purchase_price', '>', 0)
                ->groupBy('product_id')
                ->select(
                    'product_id',
                    DB::raw('SUM(loaded_qty * purchase_price) / NULLIF(SUM(loaded_qty), 0) as avg_price')
                )
                ->pluck('avg_price', 'product_id');

            foreach ($truckCosts as $pid => $avg) {
                if (empty($costMap[(int) $pid]) && (float) $avg > 0) {
                    $costMap[(int) $pid] = (float) $avg;
                }
            }
        }

        return $costMap;
    }

    /**
     * Resolve per-base-unit purchase cost for a sale or return line item.
     */
    private function resolveItemUnitCost(object $row, array $fallbackCostMap, bool $hasTruckJoin = false): float
    {
        if (!empty($row->is_manual)) {
            return (float) ($row->item_purchase_price ?? 0);
        }

        if ((float) ($row->item_purchase_price ?? 0) > 0) {
            return (float) $row->item_purchase_price;
        }

        if ($hasTruckJoin && (float) ($row->truck_purchase_price ?? 0) > 0) {
            return (float) $row->truck_purchase_price;
        }

        if (!empty($row->color)) {
            $decoded = base64_decode($row->color, true);
            $json = $decoded ? json_decode($decoded, true) : json_decode($row->color, true);
            if (is_array($json)) {
                $variantPurch = (float) ($json['purch_price'] ?? 0);
                if ($variantPurch > 0) {
                    if (in_array($row->size_mode ?? '', ['by_kg', 'by_meter', 'by_feet'])) {
                        $conv = (float) ($json['conv_factor'] ?? 0);
                        if ($conv > 0) {
                            return $variantPurch / $conv;
                        }
                        $qtyPieces = (float) ($row->total_pieces ?? 0);
                        $qtyVariant = (float) ($row->qty ?? 0);
                        if ($qtyVariant > 0 && $qtyPieces > 0 && abs($qtyPieces - $qtyVariant) > 0.0001) {
                            return $variantPurch * ($qtyVariant / $qtyPieces);
                        }
                    }

                    return $variantPurch;
                }
            }
        }

        if (($row->size_mode ?? '') === 'by_size') {
            $m2PerPiece = (float) ($row->pieces_per_m2 ?? 0);
            $purchPerM2 = (float) ($row->purchase_price_per_m2 ?? 0);
            $bySizeCost = $m2PerPiece * $purchPerM2;
            if ($bySizeCost > 0) {
                return $bySizeCost;
            }
        }

        if ((float) ($row->purchase_price_per_piece ?? 0) > 0) {
            return (float) $row->purchase_price_per_piece;
        }

        $ppb = (float) ($row->pieces_per_box ?? 1);
        if ((float) ($row->purchase_price_per_box ?? 0) > 0 && $ppb > 0) {
            return (float) $row->purchase_price_per_box / $ppb;
        }

        $pid = (int) ($row->product_id ?? 0);
        if ($pid > 0 && !empty($fallbackCostMap[$pid])) {
            $fb = (float) $fallbackCostMap[$pid];
            return ($ppb > 1 && in_array($row->size_mode ?? '', ['by_cartons', 'by_box'])) ? ($fb / $ppb) : $fb;
        }

        return 0.0;
    }

    /**
     * Calculate realized Revenue, COGS, Gross Profit (and Truck subset) for a period.
     */
    private function computePeriodProfitMetrics(
        string $start,
        string $end,
        bool $hasTruckTables,
        bool $hasSaleTruckCol,
        array $fallbackCostMap
    ): array {
        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id');

        if ($hasTruckTables) {
            $query->leftJoin('truck_consignment_items', 'truck_consignment_items.id', '=', 'sale_items.truck_consignment_item_id');
        }

        $this->applyFinalizedSalesFilter($query, 'sales');
        $query->whereBetween('sales.created_at', [$start, $end]);

        $selects = [
            'sale_items.product_id',
            'sale_items.qty',
            'sale_items.price',
            'sale_items.color',
            'sale_items.total_pieces',
            'sale_items.total',
            'sale_items.is_manual',
            'sale_items.purchase_price as item_purchase_price',
            'sales.total_extradiscount',
            'sales.total_bill_amount',
            'products.size_mode',
            'products.pieces_per_box',
            'products.pieces_per_m2',
            'products.purchase_price_per_m2',
            'products.purchase_price_per_piece',
            'products.purchase_price_per_box',
        ];

        if ($hasTruckTables) {
            $selects[] = 'sale_items.truck_consignment_item_id';
            $selects[] = 'truck_consignment_items.purchase_price as truck_purchase_price';
        }
        if ($hasSaleTruckCol) {
            $selects[] = 'sales.truck_consignment_id';
        }

        $saleItems = $query->select($selects)->get();

        $totalRevenue = 0.0;
        $totalCost = 0.0;
        $truckRevenue = 0.0;
        $truckCost = 0.0;

        foreach ($saleItems as $si) {
            $qty = ($si->total_pieces ?? 0) > 0 ? (float) $si->total_pieces : (float) ($si->qty ?? 0);
            $purchPrice = $this->resolveItemUnitCost($si, $fallbackCostMap, $hasTruckTables);

            $itemNet = (float) ($si->total ?? 0);
            if ((float) ($si->total_bill_amount ?? 0) > 0 && (float) ($si->total_extradiscount ?? 0) > 0) {
                $proportion = $itemNet / (float) $si->total_bill_amount;
                $itemNet -= ((float) $si->total_extradiscount * $proportion);
            }

            $lineCost = $purchPrice * $qty;
            $totalRevenue += $itemNet;
            $totalCost += $lineCost;

            $isTruckItem = ($hasTruckTables && !empty($si->truck_consignment_item_id))
                || ($hasSaleTruckCol && !empty($si->truck_consignment_id));
            if ($isTruckItem) {
                $truckRevenue += $itemNet;
                $truckCost += $lineCost;
            }
        }

        $returnQuery = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->leftJoin('products', 'products.id', '=', 'sale_return_items.product_id')
            ->whereBetween('sale_returns.created_at', [$start, $end]);

        $this->applyApprovedSaleReturnsFilter($returnQuery, 'sale_returns');

        $saleReturns = $returnQuery->select(
            'sale_return_items.product_id',
            'sale_return_items.qty',
            'sale_return_items.line_total',
            'sale_return_items.color',
            'sale_return_items.is_manual',
            'sale_return_items.purchase_price as item_purchase_price',
            'products.size_mode',
            'products.pieces_per_box',
            'products.pieces_per_m2',
            'products.purchase_price_per_m2',
            'products.purchase_price_per_piece',
            'products.purchase_price_per_box'
        )->get();

        foreach ($saleReturns as $sr) {
            $qty = (float) ($sr->qty ?? 0);
            $purchPrice = $this->resolveItemUnitCost($sr, $fallbackCostMap, false);
            $totalRevenue -= (float) ($sr->line_total ?? 0);
            $totalCost -= $purchPrice * $qty;
        }

        return [
            'revenue'       => $totalRevenue,
            'cost'          => $totalCost,
            'profit'        => $totalRevenue - $totalCost,
            'truck_revenue' => $truckRevenue,
            'truck_cost'    => $truckCost,
            'truck_profit'  => $truckRevenue - $truckCost,
        ];
    }

    /**
     * Calculate percentage delta between current and comparison period. Returns null when no baseline exists.
     */
    private function calcTrendPct(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.01) {
            return null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    public function index()
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $usertype = Auth::user()->usertype;
        $userId = Auth::id();

        if ($usertype == 'user') {
            return view('user_panel.dashboard', compact('userId'));
        } elseif ($usertype == 'admin') {
            $hasTruckTables = Schema::hasTable('truck_consignments')
                && Schema::hasTable('truck_consignment_items')
                && Schema::hasColumn('sale_items', 'truck_consignment_item_id');
            $hasSaleTruckCol = $hasTruckTables && Schema::hasColumn('sales', 'truck_consignment_id');
            $hasGrnTable = Schema::hasTable('goods_receiving_notes');

            // Counts
            $categoryCount = Auth::user()->can('categories.view') ? DB::table('categories')->count() : 0;
            $subcategoryCount = Auth::user()->can('subcategories.view') ? DB::table('subcategories')->count() : 0;
            $productCount = Auth::user()->can('products.view') ? DB::table('products')->whereNull('deleted_at')->count() : 0;
            $customerscount = Auth::user()->can('customers.view') ? DB::table('customers')->count() : 0;

            // Core Totals (Billed Sales & Posted Purchases only)
            $totalPurchases = Auth::user()->can('purchases.view')
                ? (float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))->sum('net_amount')
                : 0.0;
            $totalPurchaseReturns = Auth::user()->can('purchase.returns.view')
                ? (float) DB::table('purchase_returns')->sum('net_amount')
                : 0.0;
            $totalSales = Auth::user()->can('sales.view')
                ? (float) $this->applyFinalizedSalesFilter(DB::table('sales'))->sum('total_net')
                : 0.0;
            $totalSalesReturns = Auth::user()->can('sales.returns.view')
                ? (float) $this->applyApprovedSaleReturnsFilter(DB::table('sale_returns'))->sum('net_amount')
                : 0.0;

            // Financial Summary (Accounting Based)
            $financialSummary = [];
            if (Auth::user()->can('purchases.view') || Auth::user()->can('sales.view')) {
                try {
                    $balanceService = app(\App\Services\BalanceService::class);
                    $fromDate = request('from_date', now()->startOfMonth()->format('Y-m-d'));
                    $toDate = request('to_date', now()->endOfMonth()->format('Y-m-d'));
                    $financialSummary = $balanceService->getFinancialSummary($fromDate, $toDate);
                } catch (\Exception $e) {
                    \Log::error("Dashboard Financial Summary Error: " . $e->getMessage());
                }
            }

            // ===== SALES REPORT CHARTS =====
            $salesChartStats = ['daily' => ['series' => [], 'categories' => []]];
            $dailyLabels = collect(range(6, 0))->map(fn ($i) => Carbon::today()->subDays($i)->format('Y-m-d'));
            $sparkSalesData = array_fill(0, 7, 0.0);

            if (Auth::user()->can('sales.view')) {
                $dailyData = $dailyLabels->map(function ($date) {
                    return round((float) $this->applyFinalizedSalesFilter(DB::table('sales'))
                        ->whereDate('created_at', $date)
                        ->sum('total_net'), 2);
                });
                $sparkSalesData = $dailyData->values()->all();

                $weeklyLabels = ['This Week', 'Last Week', '2 Weeks Ago'];
                $weeklyData = collect([0, 1, 2])->map(function ($i) {
                    $start = Carbon::now()->startOfWeek()->subWeeks($i);
                    $end = $start->copy()->endOfWeek();
                    return round((float) $this->applyFinalizedSalesFilter(DB::table('sales'))
                        ->whereBetween('created_at', [$start, $end])
                        ->sum('total_net'), 2);
                })->reverse()->values();

                $months = range(1, Carbon::now()->month);
                $monthLabels = collect($months)->map(fn ($m) => Carbon::create()->month($m)->format('F'));
                $monthlyData = collect($months)->map(function ($month) {
                    return round((float) $this->applyFinalizedSalesFilter(DB::table('sales'))
                        ->whereMonth('created_at', $month)
                        ->whereYear('created_at', Carbon::now()->year)
                        ->sum('total_net'), 2);
                });

                $salesChartStats = [
                    'daily' => [
                        'categories' => $dailyLabels,
                        'series' => [['name' => 'Sales', 'data' => $dailyData]]
                    ],
                    'weekly' => [
                        'categories' => $weeklyLabels,
                        'series' => [['name' => 'Sales', 'data' => $weeklyData]]
                    ],
                    'monthly' => [
                        'categories' => $monthLabels,
                        'series' => [['name' => 'Sales', 'data' => $monthlyData]]
                    ]
                ];
            }

            // ===== PURCHASE CHARTS =====
            $purchaseChartStats = ['daily' => ['series' => [], 'categories' => []]];
            $sparkPurchasesData = array_fill(0, 7, 0.0);

            if (Auth::user()->can('purchases.view')) {
                $purchaseDailyData = $dailyLabels->map(function ($date) {
                    return round((float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                        ->whereRaw('COALESCE(purchase_date, DATE(created_at)) = ?', [$date])
                        ->sum('net_amount'), 2);
                });
                $sparkPurchasesData = $purchaseDailyData->values()->all();

                $purchaseDailySeries = [[
                    'name' => 'Purchases',
                    'data' => $purchaseDailyData
                ]];

                $purchaseWeeklyLabels = ['This Week', 'Last Week', '2 Weeks Ago'];
                $purchaseWeeklySeries = [[
                    'name' => 'Purchases',
                    'data' => collect([0, 1, 2])->map(function ($i) {
                        $start = Carbon::now()->startOfWeek()->subWeeks($i)->format('Y-m-d');
                        $end = Carbon::now()->startOfWeek()->subWeeks($i)->endOfWeek()->format('Y-m-d');
                        return round((float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                            ->whereRaw('COALESCE(purchase_date, DATE(created_at)) BETWEEN ? AND ?', [$start, $end])
                            ->sum('net_amount'), 2);
                    })->reverse()->values()
                ]];

                $months = range(1, Carbon::now()->month);
                $purchaseMonthLabels = collect($months)->map(fn ($m) => Carbon::create()->month($m)->format('F'));
                $purchaseMonthlySeries = [[
                    'name' => 'Purchases',
                    'data' => collect($months)->map(function ($month) {
                        return round((float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                            ->whereRaw('MONTH(COALESCE(purchase_date, DATE(created_at))) = ?', [$month])
                            ->whereRaw('YEAR(COALESCE(purchase_date, DATE(created_at))) = ?', [Carbon::now()->year])
                            ->sum('net_amount'), 2);
                    })
                ]];

                $purchaseChartStats = [
                    'daily' => [
                        'categories' => $dailyLabels,
                        'series' => $purchaseDailySeries
                    ],
                    'weekly' => [
                        'categories' => $purchaseWeeklyLabels,
                        'series' => $purchaseWeeklySeries
                    ],
                    'monthly' => [
                        'categories' => $purchaseMonthLabels,
                        'series' => $purchaseMonthlySeries
                    ]
                ];
            }

            // ===== PAYMENT IN / OUT STATS =====
            $todayStart = Carbon::today()->startOfDay();
            $todayEnd = Carbon::today()->endOfDay();

            $v2ReceiptsMonth = DB::table('voucher_masters')
                ->where('voucher_type', 'receipt')
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->whereBetween('date', [$todayStart, $todayEnd])
                ->sum('total_amount');
            $v1ReceiptsMonth = DB::table('receipts_vouchers')->whereBetween('receipt_date', [$todayStart, $todayEnd])->sum('total_amount');
            $custPaymentsMonth = DB::table('customer_payments')->whereBetween('payment_date', [$todayStart, $todayEnd])->sum('amount');
            $paymentInMonth = $v2ReceiptsMonth + $v1ReceiptsMonth + $custPaymentsMonth;

            $v2ReceiptsAll = DB::table('voucher_masters')
                ->where('voucher_type', 'receipt')
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->sum('total_amount');
            $v1ReceiptsAll = DB::table('receipts_vouchers')->sum('total_amount');
            $custPaymentsAll = DB::table('customer_payments')->sum('amount');
            $paymentInOverall = $v2ReceiptsAll + $v1ReceiptsAll + $custPaymentsAll;

            $v2PaymentsMonth = DB::table('voucher_masters')
                ->whereIn('voucher_type', ['payment', 'expense'])
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->whereBetween('date', [$todayStart, $todayEnd])
                ->sum('total_amount');
            $v1PaymentsMonth = DB::table('payment_vouchers')->whereBetween('receipt_date', [$todayStart, $todayEnd])->sum('total_amount');
            $v1ExpensesMonth = DB::table('expense_vouchers')->whereBetween('entry_date', [$todayStart, $todayEnd])->sum('total_amount');
            $vendorPaymentsMonth = DB::table('vendor_payments')->whereBetween('payment_date', [$todayStart, $todayEnd])->sum('amount');
            $paymentOutMonth = $v2PaymentsMonth + $v1PaymentsMonth + $v1ExpensesMonth + $vendorPaymentsMonth;

            $v2PaymentsAll = DB::table('voucher_masters')
                ->whereIn('voucher_type', ['payment', 'expense'])
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->sum('total_amount');
            $v1PaymentsAll = DB::table('payment_vouchers')->sum('total_amount');
            $v1ExpensesAll = DB::table('expense_vouchers')->sum('total_amount');
            $vendorPaymentsAll = DB::table('vendor_payments')->sum('amount');
            $paymentOutOverall = $v2PaymentsAll + $v1PaymentsAll + $v1ExpensesAll + $vendorPaymentsAll;

            // ===== TOP 10 PRODUCTS & CUSTOMERS (Finalized Sales Only) =====
            $topProducts = collect();
            $topCustomers = collect();

            if (Auth::user()->can('sales.view')) {
                $topProductsQuery = DB::table('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id');
                $this->applyFinalizedSalesFilter($topProductsQuery, 'sales');
                $topProducts = $topProductsQuery
                    ->select('sale_items.product_name', DB::raw('SUM(sale_items.qty) as total_qty'), DB::raw('SUM(sale_items.total) as total_revenue'))
                    ->groupBy('sale_items.product_name')
                    ->orderByDesc('total_qty')
                    ->limit(10)
                    ->get();

                $topCustomersQuery = DB::table('sales')
                    ->join('customers', 'sales.customer_id', '=', 'customers.id');
                $this->applyFinalizedSalesFilter($topCustomersQuery, 'sales');
                $topCustomers = $topCustomersQuery
                    ->select('customers.customer_name', DB::raw('COUNT(sales.id) as total_orders'), DB::raw('SUM(sales.total_net) as total_sales'))
                    ->groupBy('customers.id', 'customers.customer_name')
                    ->orderByDesc('total_sales')
                    ->limit(10)
                    ->get();
            }

            $cashAndBankAccounts = \App\Models\Account::whereHas('head', function ($query) {
                $query->whereIn('name', ['Cash', 'Bank']);
            })->where('status', 1)->get();

            $totalCashAndBankBalance = $cashAndBankAccounts->sum('current_balance');

            // ===== LOW STOCK PRODUCTS =====
            $lowStockProducts = collect();
            if (Auth::user()->can('products.view')) {
                $lowStockProducts = \App\Models\Product::withSum('warehouseStocks', 'total_pieces')
                    ->whereNotNull('alert_carton_quantity')
                    ->where('is_active', 1)
                    ->get()
                    ->filter(function ($p) {
                        $stock = (float) ($p->warehouse_stocks_sum_total_pieces ?? 0);
                        $ppb = $p->pieces_per_box > 0 ? $p->pieces_per_box : 1;
                        $cartons = floor($stock / $ppb);
                        $p->current_cartons = $cartons;
                        return $cartons < $p->alert_carton_quantity;
                    })
                    ->sortBy(function ($p) {
                        return $p->current_cartons - $p->alert_carton_quantity;
                    })
                    ->take(15)
                    ->values();
            }

            // ===== MONTHLY & DAILY SALES / PURCHASES + TRUCK VS WAREHOUSE SPLIT =====
            $startOfMonthDate = Carbon::now()->startOfMonth()->format('Y-m-d');
            $endOfMonthDate = Carbon::now()->endOfMonth()->format('Y-m-d');
            $startOfMonth = $startOfMonthDate . ' 00:00:00';
            $endOfMonth = $endOfMonthDate . ' 23:59:59';
            $todayDate = Carbon::today()->format('Y-m-d');

            // Same window last month for realistic Month-to-Date trend comparisons
            $prevMonthStartDate = Carbon::now()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d');
            $prevMonthCutoffDate = Carbon::now()->subMonthNoOverflow()->format('Y-m-d');
            $prevMonthStart = $prevMonthStartDate . ' 00:00:00';
            $prevMonthCutoff = $prevMonthCutoffDate . ' 23:59:59';

            $salesThisMonthBase = $this->applyFinalizedSalesFilter(DB::table('sales'))
                ->whereBetween('created_at', [$startOfMonth, $endOfMonth]);
            $salesThisMonth = (float) (clone $salesThisMonthBase)->sum('total_net');
            $salesThisMonthCount = (int) (clone $salesThisMonthBase)->count();

            $salesPrevMonthSamePeriod = (float) $this->applyFinalizedSalesFilter(DB::table('sales'))
                ->whereBetween('created_at', [$prevMonthStart, $prevMonthCutoff])
                ->sum('total_net');

            $purchasesThisMonth = (float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                ->whereRaw('COALESCE(purchase_date, DATE(created_at)) BETWEEN ? AND ?', [$startOfMonthDate, $endOfMonthDate])
                ->sum('net_amount');

            $purchasesPrevMonthSamePeriod = (float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                ->whereRaw('COALESCE(purchase_date, DATE(created_at)) BETWEEN ? AND ?', [$prevMonthStartDate, $prevMonthCutoffDate])
                ->sum('net_amount');

            $salesTodayBase = $this->applyFinalizedSalesFilter(DB::table('sales'))
                ->whereDate('created_at', Carbon::today());
            $salesToday = (float) (clone $salesTodayBase)->sum('total_net');
            $salesTodayCount = (int) (clone $salesTodayBase)->count();
            $salesTodayCash = (float) (clone $salesTodayBase)->sum('cash');

            $purchasesToday = (float) $this->applyFinalizedPurchasesFilter(DB::table('purchases'))
                ->whereRaw('COALESCE(purchase_date, DATE(created_at)) = ?', [$todayDate])
                ->sum('net_amount');

            $truckSalesToday = 0.0;
            $truckSalesThisMonth = 0.0;
            if ($hasSaleTruckCol) {
                $truckSalesToday = (float) (clone $salesTodayBase)->whereNotNull('truck_consignment_id')->sum('total_net');
                $truckSalesThisMonth = (float) (clone $salesThisMonthBase)->whereNotNull('truck_consignment_id')->sum('total_net');
            }
            $warehouseSalesToday = max(0, $salesToday - $truckSalesToday);
            $warehouseSalesThisMonth = max(0, $salesThisMonth - $truckSalesThisMonth);

            // ===== PROFIT & COGS (Current Month, Previous Month & 7-Day Sparkline) =====
            $fallbackCostMap = $this->buildFallbackPurchaseCostMap();
            $thisMonthMetrics = $this->computePeriodProfitMetrics($startOfMonth, $endOfMonth, $hasTruckTables, $hasSaleTruckCol, $fallbackCostMap);
            $prevMonthMetrics = $this->computePeriodProfitMetrics($prevMonthStart, $prevMonthCutoff, $hasTruckTables, $hasSaleTruckCol, $fallbackCostMap);

            $totalRevenueThisMonth = $thisMonthMetrics['revenue'];
            $totalCostThisMonth = $thisMonthMetrics['cost'];
            $profitThisMonth = $thisMonthMetrics['profit'];
            $truckProfitThisMonth = $thisMonthMetrics['truck_profit'];

            // Expenses (v1 + v2 posted)
            $expensesTodayV1 = (float) DB::table('expense_vouchers')->whereDate('entry_date', Carbon::today())->sum('total_amount');
            $expensesTodayV2 = (float) DB::table('voucher_masters')
                ->where('voucher_type', 'expense')
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->whereDate('date', Carbon::today())
                ->sum('total_amount');
            $expensesToday = $expensesTodayV1 + $expensesTodayV2;

            $expensesThisMonthV1 = (float) DB::table('expense_vouchers')->whereBetween('entry_date', [$startOfMonthDate, $endOfMonthDate])->sum('total_amount');
            $expensesThisMonthV2 = (float) DB::table('voucher_masters')
                ->where('voucher_type', 'expense')
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->whereBetween('date', [$startOfMonth, $endOfMonth])
                ->sum('total_amount');
            $expensesThisMonth = $expensesThisMonthV1 + $expensesThisMonthV2;

            $expensesPrevMonthV1 = (float) DB::table('expense_vouchers')->whereBetween('entry_date', [$prevMonthStartDate, $prevMonthCutoffDate])->sum('total_amount');
            $expensesPrevMonthV2 = (float) DB::table('voucher_masters')
                ->where('voucher_type', 'expense')
                ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                ->whereBetween('date', [$prevMonthStart, $prevMonthCutoff])
                ->sum('total_amount');
            $expensesPrevMonthSamePeriod = $expensesPrevMonthV1 + $expensesPrevMonthV2;

            $grossProfitThisMonth = $profitThisMonth;
            $netProfitThisMonth = $grossProfitThisMonth - $expensesThisMonth;
            $prevGrossProfit = $prevMonthMetrics['profit'];
            $prevNetProfit = $prevGrossProfit - $expensesPrevMonthSamePeriod;

            // Real Trend Percentages (Month-to-Date vs Last Month same point)
            $salesTrendPct = $this->calcTrendPct($salesThisMonth, $salesPrevMonthSamePeriod);
            $purchasesTrendPct = $this->calcTrendPct($purchasesThisMonth, $purchasesPrevMonthSamePeriod);
            $grossProfitTrendPct = $this->calcTrendPct($grossProfitThisMonth, $prevGrossProfit);
            $netProfitTrendPct = $this->calcTrendPct($netProfitThisMonth, $prevNetProfit);
            $expensesTrendPct = $this->calcTrendPct($expensesThisMonth, $expensesPrevMonthSamePeriod);

            // Real 7-Day Gross & Net Profit Sparkline Arrays
            $sparkGrossData = [];
            $sparkNetData = [];
            foreach ($dailyLabels as $dDate) {
                $dMetrics = $this->computePeriodProfitMetrics($dDate . ' 00:00:00', $dDate . ' 23:59:59', $hasTruckTables, $hasSaleTruckCol, $fallbackCostMap);
                $dExpV1 = (float) DB::table('expense_vouchers')->whereDate('entry_date', $dDate)->sum('total_amount');
                $dExpV2 = (float) DB::table('voucher_masters')
                    ->where('voucher_type', 'expense')
                    ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                    ->whereDate('date', $dDate)
                    ->sum('total_amount');
                $sparkGrossData[] = round($dMetrics['profit'], 2);
                $sparkNetData[] = round($dMetrics['profit'] - ($dExpV1 + $dExpV2), 2);
            }

            // Accurate Accounting Receivables & Payables
            $totalReceivables = DB::table('journal_entries')
                ->where('party_type', \App\Models\Customer::class)
                ->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as total')
                ->value('total') ?? 0;

            $apId = app(\App\Services\BalanceService::class)->getAccountsPayableId();
            $totalPayables = DB::table('journal_entries')
                ->where('party_type', \App\Models\Vendor::class)
                ->where('account_id', $apId)
                ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as total')
                ->value('total') ?? 0;

            // Total Stock Valuation: Warehouse Stock + Live In-Transit Truck Stock
            $warehouseStockValue = (float) (DB::table('warehouse_stocks')
                ->join('products', 'products.id', '=', 'warehouse_stocks.product_id')
                ->whereNull('products.deleted_at')
                ->selectRaw('COALESCE(SUM(warehouse_stocks.total_pieces * (CASE WHEN products.size_mode = "by_size" THEN COALESCE(products.pieces_per_m2, 0) * COALESCE(products.purchase_price_per_m2, 0) ELSE COALESCE(products.purchase_price_per_piece, 0) END)), 0) as total')
                ->value('total') ?? 0);

            $inTransitTrucksCount = 0;
            $inTransitTruckUnits = 0.0;
            $inTransitTruckStockValue = 0.0;
            if ($hasTruckTables) {
                $inTransitTrucksCount = (int) DB::table('truck_consignments')
                    ->whereIn('status', ['in_transit', 'partially_unloaded'])
                    ->count();

                $truckStockRow = DB::table('truck_consignment_items')
                    ->join('truck_consignments', 'truck_consignments.id', '=', 'truck_consignment_items.truck_consignment_id')
                    ->whereIn('truck_consignments.status', ['in_transit', 'partially_unloaded'])
                    ->selectRaw('COALESCE(SUM(GREATEST(truck_consignment_items.remaining_qty, 0)), 0) as units, COALESCE(SUM(GREATEST(truck_consignment_items.remaining_qty, 0) * COALESCE(truck_consignment_items.purchase_price, 0)), 0) as val')
                    ->first();

                if ($truckStockRow) {
                    $inTransitTruckUnits = (float) ($truckStockRow->units ?? 0);
                    $inTransitTruckStockValue = (float) ($truckStockRow->val ?? 0);
                }
            }

            $totalStockValue = $warehouseStockValue + $inTransitTruckStockValue;

            $pendingGrnsCount = $hasGrnTable
                ? (int) DB::table('goods_receiving_notes')->where('is_invoiced', 0)->where('status', 'received')->count()
                : 0;

            $vendorCount = DB::table('vendors')->count();
            $employeeCount = Schema::hasTable('hr_employees') ? DB::table('hr_employees')->count() : DB::table('users')->count();

            // Sales by Category (Current Month - Finalized Sales Only)
            $salesByCategoryQuery = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('products', 'products.id', '=', 'sale_items.product_id')
                ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->whereBetween('sales.created_at', [$startOfMonth, $endOfMonth]);
            $this->applyFinalizedSalesFilter($salesByCategoryQuery, 'sales');
            $salesByCategory = $salesByCategoryQuery
                ->select(DB::raw('COALESCE(categories.name, "General") as category_name'), DB::raw('SUM(sale_items.total) as total_amount'))
                ->groupBy('category_name')
                ->orderByDesc('total_amount')
                ->limit(5)
                ->get();

            // Merged Expense Breakdown (v1 expense_vouchers + v2 voucher_masters)
            $expenseV1Rows = DB::table('expense_vouchers')
                ->select(DB::raw('COALESCE(NULLIF(type, ""), "General Expense") as name'), DB::raw('SUM(total_amount) as total'))
                ->groupBy('name')
                ->get();

            $expenseTotalsByName = [];
            foreach ($expenseV1Rows as $row) {
                $k = trim($row->name ?: 'General Expense');
                $expenseTotalsByName[$k] = ($expenseTotalsByName[$k] ?? 0.0) + (float) $row->total;
            }

            if (Schema::hasTable('voucher_details')) {
                $expenseV2Rows = DB::table('voucher_details')
                    ->join('voucher_masters', 'voucher_masters.id', '=', 'voucher_details.voucher_master_id')
                    ->leftJoin('accounts', 'accounts.id', '=', 'voucher_details.account_id')
                    ->where('voucher_masters.voucher_type', 'expense')
                    ->where(function ($q) { $q->whereNull('voucher_masters.status')->orWhere('voucher_masters.status', 'posted'); })
                    ->where('voucher_details.debit', '>', 0)
                    ->select(DB::raw('COALESCE(NULLIF(accounts.title, ""), "Voucher Expense") as name'), DB::raw('SUM(voucher_details.debit) as total'))
                    ->groupBy('name')
                    ->get();

                foreach ($expenseV2Rows as $row) {
                    $k = trim($row->name ?: 'Voucher Expense');
                    $expenseTotalsByName[$k] = ($expenseTotalsByName[$k] ?? 0.0) + (float) $row->total;
                }
            } else {
                $v2ExpTotal = (float) DB::table('voucher_masters')
                    ->where('voucher_type', 'expense')
                    ->where(function ($q) { $q->whereNull('status')->orWhere('status', 'posted'); })
                    ->sum('total_amount');
                if ($v2ExpTotal > 0) {
                    $expenseTotalsByName['Voucher Expense'] = ($expenseTotalsByName['Voucher Expense'] ?? 0.0) + $v2ExpTotal;
                }
            }

            arsort($expenseTotalsByName);
            $expenseBreakdown = collect($expenseTotalsByName)
                ->take(5)
                ->map(fn ($total, $name) => (object) ['name' => $name, 'total' => round($total, 2)])
                ->values();

            // Recent Activities Feed (Finalized Sales & Finalized Purchases Only)
            $recentSalesQuery = $this->applyFinalizedSalesFilter(DB::table('sales'));
            $recentSales = $recentSalesQuery->orderByDesc('created_at')->limit(3)->get()->map(function ($s) use ($hasSaleTruckCol) {
                $isTruck = $hasSaleTruckCol && !empty($s->truck_consignment_id);
                return [
                    'icon' => $isTruck ? 'fa-truck-fast text-info' : 'fa-receipt text-success',
                    'bg' => $isTruck ? '#e0f2fe' : '#ecfdf5',
                    'title' => ($isTruck ? 'Truck Sale #' : 'Sale Invoice #') . $s->invoice_no,
                    'subtitle' => $isTruck ? 'Direct Truck Route Sale' : 'Warehouse / Counter Sale',
                    'amount' => 'Rs ' . number_format((float) $s->total_net, 0),
                    'time' => Carbon::parse($s->created_at)->diffForHumans()
                ];
            });

            $recentPurchasesQuery = $this->applyFinalizedPurchasesFilter(DB::table('purchases'));
            $recentPurchases = $recentPurchasesQuery->orderByDesc('created_at')->limit(2)->get()->map(function ($p) use ($hasSaleTruckCol) {
                $isTruck = $hasSaleTruckCol && !empty($p->truck_consignment_id);
                return [
                    'icon' => $isTruck ? 'fa-truck text-primary' : 'fa-cart-shopping text-primary',
                    'bg' => '#eef2ff',
                    'title' => ($isTruck ? 'Truck Load Bill #' : 'Purchase Bill #') . $p->invoice_no,
                    'subtitle' => $isTruck ? 'Truck Procurement' : 'Warehouse Procurement',
                    'amount' => 'Rs ' . number_format((float) $p->net_amount, 0),
                    'time' => Carbon::parse($p->created_at)->diffForHumans()
                ];
            });

            $recentActivities = $recentSales->concat($recentPurchases)->values();

            return view('admin_panel.dashboard', compact(
                'categoryCount',
                'subcategoryCount',
                'productCount',
                'customerscount',
                'vendorCount',
                'employeeCount',
                'totalPurchases',
                'totalPurchaseReturns',
                'totalSales',
                'totalSalesReturns',
                'salesChartStats',
                'purchaseChartStats',
                'financialSummary',
                'paymentInMonth',
                'paymentInOverall',
                'paymentOutMonth',
                'paymentOutOverall',
                'topProducts',
                'topCustomers',
                'cashAndBankAccounts',
                'totalCashAndBankBalance',
                'lowStockProducts',
                'salesToday',
                'salesTodayCount',
                'salesTodayCash',
                'salesThisMonth',
                'salesThisMonthCount',
                'purchasesToday',
                'purchasesThisMonth',
                'profitThisMonth',
                'totalRevenueThisMonth',
                'totalCostThisMonth',
                'totalReceivables',
                'totalPayables',
                'expensesToday',
                'expensesThisMonth',
                'grossProfitThisMonth',
                'netProfitThisMonth',
                'totalStockValue',
                'warehouseStockValue',
                'inTransitTruckStockValue',
                'inTransitTrucksCount',
                'inTransitTruckUnits',
                'truckSalesToday',
                'truckSalesThisMonth',
                'truckProfitThisMonth',
                'warehouseSalesToday',
                'warehouseSalesThisMonth',
                'pendingGrnsCount',
                'salesTrendPct',
                'purchasesTrendPct',
                'grossProfitTrendPct',
                'netProfitTrendPct',
                'expensesTrendPct',
                'sparkSalesData',
                'sparkPurchasesData',
                'sparkGrossData',
                'sparkNetData',
                'salesByCategory',
                'expenseBreakdown',
                'recentActivities'
            ));
        } else {
            return redirect()->back()->with('error', 'Unauthorized access');
        }
    }
}
