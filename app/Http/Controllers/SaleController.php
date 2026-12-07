<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Product;
use App\Models\ProductBooking;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanItem;
use App\Models\Stock;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SaleController extends Controller
{
    private function applySalesFilters($query, Request $request, $ignoreStatus = false)
    {
        // Apply Status Filter
        if (!$ignoreStatus && $request->has('status') && $request->status != 'all') {
            if ($request->status === 'returned') {
                $query->where(function($q) {
                    $q->whereIn('sale_status', ['returned', '1', 1])
                      ->orWhereHas('returns', function($rq) {
                          $rq->whereIn('status', ['posted', 'approved', 'completed', 'returned'])
                             ->orWhereNull('status');
                      });
                });
            } else {
                $query->where('sale_status', $request->status);
            }
        }

        // Helper for flexible date parsing
        $parseDate = function ($dateStr) {
            if (empty($dateStr)) return null;
            $dateStr = trim($dateStr);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
                return $dateStr;
            }
            if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $dateStr, $m)) {
                return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
            try {
                return \Carbon\Carbon::parse($dateStr)->format('Y-m-d');
            } catch (\Exception $e) {
                return $dateStr;
            }
        };

        // Apply Date Filters
        if ($request->filled('from_date')) {
            $fromDate = $parseDate($request->from_date);
            if ($fromDate) {
                $query->whereDate('created_at', '>=', $fromDate);
            }
        }
        if ($request->filled('to_date')) {
            $toDate = $parseDate($request->to_date);
            if ($toDate) {
                $query->whereDate('created_at', '<=', $toDate);
            }
        }

        // Apply Mobile Number Filter
        if ($request->filled('mobile_no')) {
            $query->whereHas('customer_relation', function ($q) use ($request) {
                $q->where('mobile', 'like', "%{$request->mobile_no}%");
            });
        }

        // Apply Bill No / Invoice No Filter
        $billNo = $request->input('bill_no') ?? $request->input('invoice_no');
        if (!empty($billNo)) {
            $billNo = trim($billNo);
            $query->where(function ($q) use ($billNo) {
                $q->where('invoice_no', 'like', "%{$billNo}%")
                  ->orWhere('reference', 'like', "%{$billNo}%")
                  ->orWhere('id', 'like', "%{$billNo}%")
                  ->orWhereHas('deliveryChallans', function($dq) use ($billNo) {
                      $dq->where('reference_no', 'like', "%{$billNo}%");
                  });
            });
        }

        // Apply Ref No / M.Bill # (Reference) Filter
        if ($request->filled('reference')) {
            $ref = trim($request->reference);
            $query->where(function($q) use ($ref) {
                $q->where('reference', 'like', "%{$ref}%")
                  ->orWhereHas('deliveryChallans', function($dq) use ($ref) {
                      $dq->where('reference_no', 'like', "%{$ref}%");
                  })
                  ->orWhereHas('quotation', function($qq) use ($ref) {
                      $qq->where('reference', 'like', "%{$ref}%");
                  })
                  ->orWhereIn('id', function($sub) use ($ref) {
                      $sub->select('invoice_id')
                          ->from('delivery_challans')
                          ->whereNotNull('invoice_id')
                          ->where('reference_no', 'like', "%{$ref}%");
                  });
            });
        }

        // Apply Customer Filter
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        // Order By
        $orderBy = $request->input('order_by', 'id');
        if ($orderBy === 'invoice_no') {
            $query->orderBy('invoice_no', 'desc')->orderBy('id', 'desc');
        } else {
            $query->orderBy('id', 'desc');
        }
    }

    private function getSalesDataAndRespond($baseQuery, Request $request, $pageType)
    {
        // 1. Calculate status pill counts from the base query (ignoring status filter so all tab badges show correct numbers)
        $statsQuery = clone $baseQuery;
        $this->applySalesFilters($statsQuery, $request, true);
        $allStatsSales = $statsQuery->get();

        $stats = [
            'total_count' => $allStatsSales->count(),
            'total_net' => (float) $allStatsSales->sum('total_net'),
            'total_paid' => 0,
            'total_due' => 0,
            'total_discount' => (float) $allStatsSales->sum('total_extradiscount'),
            'posted_count' => $allStatsSales->where('sale_status', 'posted')->count(),
            'draft_count' => $allStatsSales->where('sale_status', 'draft')->count(),
            'booked_count' => $allStatsSales->where('sale_status', 'booked')->count(),
            'returned_count' => $allStatsSales->filter(function($s) {
                return in_array($s->sale_status, ['returned', 1, '1']) || ($s->returns && $s->returns->count() > 0);
            })->count(),
        ];

        // 2. Main query with status filter applied
        $query = clone $baseQuery;
        $this->applySalesFilters($query, $request, false);
        $sales = $query->get();

        $totalPaid = 0;
        $totalDue = 0;
        foreach ($sales as $s) {
            if ($s->sale_type !== 'quotation') {
                $sNet = (float) $s->total_net;
                $sPaid = max(0, (float) ($s->cash ?? 0) + (float) ($s->card ?? 0));
                if ((float) ($s->change ?? 0) > 0) {
                    $sPaid = max(0, $sPaid - (float) $s->change);
                }
                $sPaid = min($sNet, $sPaid);
                $totalPaid += $sPaid;
                $totalDue += max(0, $sNet - $sPaid);
            }
        }
        $stats['total_paid'] = (float) $totalPaid;
        $stats['total_due'] = (float) $totalDue;

        if ($request->has('status') && $request->status != 'all') {
            $stats['total_net'] = (float) $sales->sum('total_net');
            $stats['total_discount'] = (float) $sales->sum('total_extradiscount');
        }

        if ($request->ajax()) {
            return response()->json([
                'html' => view('admin_panel.sale.partials.sales_table_body', compact('sales'))->render(),
                'stats' => $stats
            ]);
        }

        $customers = Customer::orderBy('customer_name')->get();

        return view('admin_panel.sale.index', compact('sales', 'customers', 'stats'))->with('page_type', $pageType);
    }

    public function index(Request $request)
    {
        $query = Sale::with(['customer_relation', 'items.product', 'returns', 'deliveryChallans'])
            ->whereIn('sale_status', ['draft', 'booked', 'posted', 'returned'])
            ->where(function($q) {
                $q->where('sale_type', 'direct_sale')
                  ->orWhereNull('sale_type');
            });
        
        return $this->getSalesDataAndRespond($query, $request, 'direct_sale');
    }

    public function quotations(Request $request)
    {
        $query = Sale::with(['customer_relation', 'items.product', 'returns', 'deliveryChallans'])
            ->whereIn('sale_status', ['draft', 'booked', 'posted', 'returned'])
            ->where('sale_type', 'quotation');
        
        return $this->getSalesDataAndRespond($query, $request, 'quotation');
    }

    public function salesOrders(Request $request)
    {
        $query = Sale::with(['customer_relation', 'items.product', 'returns', 'deliveryChallans'])
            ->whereIn('sale_status', ['draft', 'booked', 'posted', 'returned'])
            ->where('sale_type', 'sales_order');
        
        return $this->getSalesDataAndRespond($query, $request, 'sales_order');
    }
    public function addsale(Request $request = null)
    {
        $customer = Customer::all();
        $warehouse = Warehouse::all();
        
        // Ensure standard series exist (INV, TAX, CO, SO, QUO)
        $standardSeries = [
            ['prefix' => 'INV', 'padding' => 4, 'is_default' => 1],
            ['prefix' => 'TAX', 'padding' => 3, 'is_default' => 0],
            ['prefix' => 'CO', 'padding' => 3, 'is_default' => 0],
            ['prefix' => 'SO', 'padding' => 4, 'is_default' => 0],
            ['prefix' => 'QUO', 'padding' => 4, 'is_default' => 0],
        ];
        foreach ($standardSeries as $ss) {
            \App\Models\InvoiceSeries::firstOrCreate(
                ['prefix' => $ss['prefix']],
                ['padding' => $ss['padding'], 'next_number' => 1, 'is_default' => $ss['is_default']]
            );
        }

        $type = request('type');
        $exclude = ['PO', 'PINV', 'DC', 'DDC', 'DGRN', 'GRN', 'SR', 'PRET', 'SQ', 'INVSLE'];
        if ($type !== 'quotation') $exclude[] = 'QUO';
        if ($type !== 'sales_order' && $type !== 'quotation') $exclude[] = 'SO';
        
        $allSeries = \App\Models\InvoiceSeries::whereNotIn('prefix', $exclude)->orderByRaw("is_default DESC, id ASC")->get();
        
        if ($type === 'quotation') {
            $quoSeries = $allSeries->where('prefix', 'QUO')->first();
            $activePrefix = $quoSeries ? $quoSeries->prefix : 'QUO';
        } elseif ($type === 'sales_order') {
            $soSeries = $allSeries->where('prefix', 'SO')->first();
            $activePrefix = $soSeries ? $soSeries->prefix : 'SO';
        } else {
            $defaultSeries = $allSeries->where('is_default', 1)->first() ?: $allSeries->first();
            $activePrefix = $defaultSeries ? $defaultSeries->prefix : 'INV';
        }

        $nextInvoiceNumber = \App\Models\InvoiceSeries::generateNextNo($activePrefix);

        $recentProducts = Product::where('is_active', true)->orderBy('item_code', 'asc')->take(24)->get();

        // Filter accounts (Cash/Bank) for Payment Voucher
        $accounts = \App\Models\Account::where(function($query) {
            $query->whereHas('head', function($q) {
                $q->whereIn('name', ['Cash', 'Bank', 'cash', 'bank']);
            })->orWhere('title', 'like', '%cash%');
        })->where('status', 1)
            ->orderBy('title')
            ->get();

        return view('admin_panel.sale.add_sale222', compact(
            'warehouse', 'customer', 'nextInvoiceNumber', 'accounts', 
            'recentProducts', 'allSeries', 'activePrefix'
        ));
    }

    public function searchpname(Request $request)
    {
        $q = trim($request->get('q', ''));
        $warehouseId = $request->get('warehouse_id', 1);
        $words = array_values(array_filter(explode(' ', $q)));

        $productsQuery = Product::with(['brand'])
            ->leftJoin('warehouse_stocks', function ($join) use ($warehouseId) {
                $join->on('products.id', '=', 'warehouse_stocks.product_id')
                    ->where('warehouse_stocks.warehouse_id', $warehouseId);
            })
            ->where('products.is_active', true); /* Only active products */

        if (!empty($words)) {
            $cleanTerm = addslashes($q);
            $cleanAlphaNum = addslashes(preg_replace('/[^a-zA-Z0-9]/', '', $q));
            $paddedCode = is_numeric($cleanAlphaNum) ? str_pad($cleanAlphaNum, 4, '0', STR_PAD_LEFT) : $cleanAlphaNum;

            $productsQuery->where(function ($query) use ($words) {
                foreach ($words as $w) {
                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w);
                    $query->where(function ($subQ) use ($w, $escaped) {
                        $subQ->where('products.item_name', 'like', "%{$w}%")
                            ->orWhere('products.item_code', 'like', "%{$w}%")
                            ->orWhere('products.barcode_path', 'like', "%{$w}%");

                        if (strlen($w) >= 3) {
                            $subQ->orWhere('products.color', 'like', "%\"name\":\"%{$escaped}%\"%")
                                ->orWhere('products.color', 'like', "%\"barcode\":\"%{$escaped}%\"%");
                        }
                    });
                }
            });

            $allWordsCondition = count($words) > 1 
                ? implode(' AND ', array_map(fn($w) => "products.item_name LIKE '%" . addslashes($w) . "%'", $words)) 
                : "products.item_name LIKE '%{$cleanTerm}%'";

            $productsQuery->orderByRaw("
                CASE
                    WHEN products.item_code = '{$cleanTerm}' THEN 1
                    WHEN products.item_code = 'ITEM-{$cleanTerm}' THEN 2
                    WHEN products.item_code = 'ITEM-{$paddedCode}' THEN 3
                    WHEN products.barcode_path = '{$cleanTerm}' THEN 4
                    WHEN products.item_code LIKE '%-{$cleanTerm}' THEN 5
                    WHEN products.item_code LIKE '%-{$paddedCode}' THEN 6
                    WHEN products.item_name = '{$cleanTerm}' THEN 7
                    WHEN products.item_name LIKE '{$cleanTerm}%' THEN 8
                    WHEN ({$allWordsCondition}) THEN 9
                    WHEN products.item_code LIKE '%{$cleanTerm}%' THEN 10
                    WHEN products.barcode_path LIKE '{$cleanTerm}%' THEN 11
                    ELSE 12
                END ASC, products.item_code ASC, products.item_name ASC
            ");
        } else {
            $productsQuery->orderBy('products.item_code', 'asc');
        }

        $products = $productsQuery->select(
                'products.*',
                'warehouse_stocks.total_pieces as wh_stock',
                'warehouse_stocks.quantity as wh_box_qty'
            )
            ->limit(50)
            ->get();

        return response()->json($products);
    }

    public function store(Request $request)
    {
        if ($request->filled('booking_id') || $request->filled('edit_id')) {
            $saleId = $request->input('booking_id') ?: $request->input('edit_id');
            $sale = Sale::find($saleId);
            if ($sale) {
                return $this->processSale($request, $sale);
            }
        }
        return $this->processSale($request, new Sale);
    }

    public function edit(Sale $sale)
    {
        //
    }

    public function convertFromBooking($id)
    {
        $booking = ProductBooking::findOrFail($id);
        $customers = Customer::all();
        $products = explode(',', $booking->product);
        $codes = explode(',', $booking->product_code);
        $brands = explode(',', $booking->brand);
        $units = explode(',', $booking->unit);
        $prices = explode(',', $booking->per_price);
        $discounts = explode(',', $booking->per_discount);
        $qtys = explode(',', $booking->qty);
        $totals = explode(',', $booking->per_total);
        $colors_json = json_decode($booking->color, true);

        $items = [];
        foreach ($products as $index => $p) {
            $product = Product::where('item_name', trim($p))
                ->orWhere('item_code', trim($codes[$index] ?? ''))
                ->first();

            $items[] = [
                'product_id' => $product->id ?? '',
                'item_name' => $product->item_name ?? $p,
                'item_code' => $product->item_code ?? ($codes[$index] ?? ''),
                'uom' => $product->brand->name ?? ($brands[$index] ?? ''),
                'unit' => $product->unit_id ?? ($units[$index] ?? ''),
                'price' => floatval($prices[$index] ?? 0),
                'discount' => floatval($discounts[$index] ?? 0),
                'qty' => intval($qtys[$index] ?? 1),
                'total' => floatval($totals[$index] ?? 0),
                'color' => isset($colors_json[$index]) ? json_decode($colors_json[$index], true) : [],
            ];
        }

        return view('admin_panel.sale.booking_edit', [
            'Customer' => $customers,
            'booking' => $booking,
            'bookingItems' => $items,
        ]);
    }

    public function saleretun($id)
    {
        $sale = Sale::with(['items.product.unit', 'items.product.brand', 'customer_relation'])->findOrFail($id);
        $customers = Customer::all();
        $items = $this->_getSaleItems($sale);

        // Get Cash/Bank accounts for payment voucher
        $accounts = \App\Models\Account::whereHas('head', function($q) {
            $q->whereIn('name', ['Cash', 'Bank']);
        })->where('status', 1)
            ->orderBy('title')
            ->get();

        // Calculate return deadline from database settings
        $returnDeadlineDays = \App\Models\SystemSetting::get('return_deadline_days', 30);
        $returnDeadline = $sale->created_at->copy()->addDays($returnDeadlineDays);
        $isWithinDeadline = now()->lte($returnDeadline);

        // Get already returned quantities for this sale
        $alreadyReturned = \App\Models\SaleReturn::where('sale_id', $sale->id)
            ->whereIn('return_status', ['approved', 'completed'])
            ->get();

        // Calculate max returnable for each item
        foreach ($items as &$item) {
            $returned = 0;
            foreach ($alreadyReturned as $return) {
                $returnProductIds = explode(',', $return->product_code);
                $returnQtys = explode(',', $return->qty);

                foreach ($returnProductIds as $idx => $code) {
                    if (trim($code) === $item['item_code']) {
                        $returned += (float) ($returnQtys[$idx] ?? 0);
                    }
                }
            }

            $item['already_returned'] = $returned;
            $item['max_returnable'] = max(0, $item['qty'] - $returned);
        }

        return view('admin_panel.sale.return.create', [
            'sale' => $sale,
            'Customer' => $customers,
            'saleItems' => $items,
            'accounts' => $accounts,
            'returnDeadline' => $returnDeadline,
            'isWithinDeadline' => $isWithinDeadline,
            'returnDeadlineDays' => $returnDeadlineDays,
        ]);
    }

    public function storeSaleReturn(Request $request)
    {
        // Validation
        $request->validate([
            'sale_id' => 'required|exists:sales,id',
            'customer' => 'required|exists:customers,id',
            'product_id' => 'required|array|min:1',
            'qty' => 'required|array',
            'payment_account_id' => 'required|array|min:1',
            'payment_amount' => 'required|array|min:1',
            'quality_status' => 'nullable|in:good,damaged,defective,pending_inspection',
        ]);

        // Load the sale
        $sale = Sale::findOrFail($request->sale_id);

        // --- VALIDATION 1: Return Deadline Policy ---
        $returnDeadlineDays = \App\Models\SystemSetting::get('return_deadline_days', 30);

        // Check if returns are disabled (0 days = no returns allowed)
        if ($returnDeadlineDays == 0) {
            return back()->with('error', 'Returns are currently disabled by store policy.');
        }

        $returnDeadline = $sale->created_at->copy()->addDays($returnDeadlineDays);
        $isWithinDeadline = now()->lte($returnDeadline);

        // Check if return is past deadline
        if (! $isWithinDeadline) {
            $user = auth()->user();
            $isSuperAdmin = $user->hasRole('Super Admin');
            $canApprovePastDeadline = $user->can_approve_past_deadline_returns ?? false;

            // Only Super Admin or users with special permission can approve past deadline returns
            if (! $isSuperAdmin && ! $canApprovePastDeadline) {
                $daysLate = now()->diffInDays($returnDeadline);

                return back()->with('error', "Return period expired! This sale is {$daysLate} days past the {$returnDeadlineDays}-day return deadline (Sale Date: {$sale->created_at->format('d/m/Y')}). Only Super Admin can approve past deadline returns.");
            }

            // Log that this is a past-deadline return approved by authorized user
            \Log::info("Past deadline return approved by {$user->name} (ID: {$user->id}) for Sale #{$sale->id}");
        }

        // --- VALIDATION 2: Partial Return - Prevent returning more than sold ---
        $product_ids = $request->product_id ?? [];
        $quantities = $request->qty ?? [];

        // Get already returned quantities
        $alreadyReturned = \App\Models\SaleReturn::where('sale_id', $sale->id)
            ->whereIn('return_status', ['approved', 'completed', 'pending']) // Include pending to prevent duplicate submissions
            ->get();

        foreach ($product_ids as $index => $product_id) {
            $returnQty = (float) ($quantities[$index] ?? 0);

            if ($returnQty <= 0) {
                continue;
            }

            // Find original sale item
            $saleItem = $sale->items->where('product_id', $product_id)->first();

            if (! $saleItem) {
                return back()->with('error', "Product ID {$product_id} was not found in the original sale.");
            }

            // Calculate already returned quantity for this product
            $previouslyReturned = 0;
            foreach ($alreadyReturned as $return) {
                $returnProductIds = $request->product_id;
                $returnQtys = explode(',', $return->qty);

                // Match by product_id in the combined string
                $productCodes = explode(',', $return->product_code);
                foreach ($productCodes as $idx => $code) {
                    $product = \App\Models\Product::where('item_code', trim($code))->first();
                    if ($product && $product->id == $product_id) {
                        $previouslyReturned += (float) ($returnQtys[$idx] ?? 0);
                    }
                }
            }

            $maxReturnable = $saleItem->total_pieces - $previouslyReturned;

            if ($returnQty > $maxReturnable) {
                $productName = $saleItem->product_name ?? "Product #{$product_id}";

                return back()->with('error', "Cannot return {$returnQty} pieces of '{$productName}'. Maximum returnable: {$maxReturnable} pieces (Sold: {$saleItem->total_pieces}, Already Returned: {$previouslyReturned}).");
            }
        }

        DB::beginTransaction();

        try {
            $warehouseId = (int) ($request->input('warehouse_id', 1));

            $product_names = $request->product ?? [];
            $product_codes = $request->item_code ?? [];
            $brands = $request->uom ?? [];
            $units = $request->unit ?? [];
            $prices = $request->price ?? [];
            $discounts = $request->item_disc ?? [];
            $totals = $request->total ?? [];
            $colors = $request->color ?? [];

            $combined_products = $combined_codes = $combined_brands = $combined_units = [];
            $combined_prices = $combined_discounts = $combined_qtys = $combined_totals = $combined_colors = [];

            $jsonItems = [];
            $total_items = 0;

            // Process each returned item logic
            foreach ($product_ids as $index => $product_id) {
                $qty = max(0.0, (float) ($quantities[$index] ?? 0));
                $price = max(0.0, (float) ($prices[$index] ?? 0));

                if (! $product_id || $qty <= 0) {
                    continue;
                }

                // Add to JSON structure for later processing
                $jsonItems[] = [
                    'product_id' => $product_id,
                    'qty' => $qty,
                    'price' => $price,
                ];

                $combined_products[] = $product_names[$index] ?? '';
                $combined_codes[] = $product_codes[$index] ?? '';
                $combined_brands[] = $brands[$index] ?? '';
                $combined_units[] = $units[$index] ?? '';
                $combined_prices[] = $price;
                $combined_discounts[] = $discounts[$index] ?? 0;
                $combined_qtys[] = $qty;
                $combined_totals[] = $totals[$index] ?? 0;

                $decodedColor = $colors[$index] ?? [];
                $combined_colors[] = is_array($decodedColor) ? json_encode($decodedColor) : json_encode((array) json_decode($decodedColor, true));

                // NOTE: Stock updates are now deferred to the approval step
                $total_items += $qty;
            }

            // Prepare Payment Details
            $paymentAccountIds = $request->payment_account_id ?? [];
            $paymentAmounts = $request->payment_amount ?? [];
            $jsonPayments = [];

            foreach ($paymentAccountIds as $idx => $id) {
                if (($paymentAmounts[$idx] ?? 0) > 0) {
                    $jsonPayments[] = ['account_id' => $id, 'amount' => $paymentAmounts[$idx]];
                }
            }

            // Create Sale Return Record
            $saleReturn = new SaleReturn;
            $saleReturn->sale_id = $request->sale_id;
            $saleReturn->customer = $request->customer;
            $saleReturn->reference = $request->reference;
            $saleReturn->product = implode(',', $combined_products);
            $saleReturn->product_code = implode(',', $combined_codes);
            $saleReturn->brand = implode(',', $combined_brands);
            $saleReturn->unit = implode(',', $combined_units);
            $saleReturn->per_price = implode(',', $combined_prices);
            $saleReturn->per_discount = implode(',', $combined_discounts);
            $saleReturn->qty = implode(',', $combined_qtys);
            $saleReturn->per_total = implode(',', $combined_totals);
            $saleReturn->color = json_encode($combined_colors);
            $saleReturn->total_amount_Words = $request->total_amount_Words;
            $saleReturn->total_bill_amount = $request->total_subtotal;
            $saleReturn->total_extradiscount = $request->total_extra_cost;
            $saleReturn->total_net = $request->total_net;
            $saleReturn->cash = $request->cash;
            $saleReturn->card = $request->card;
            $saleReturn->change = $request->change;
            $saleReturn->total_items = $total_items;
            $saleReturn->return_note = $request->return_note;

            // Store comprehensive data for later processing
            $saleReturn->refund_details = json_encode([
                'items' => $jsonItems,
                'payments' => $jsonPayments,
                'warehouse_id' => $warehouseId,
                'customer_id' => $request->customer,
                'total_net' => $request->total_net,
            ]);

            // --- WORKFLOW STATUS FIELDS ---
            $autoApproveThreshold = \App\Models\SystemSetting::get('return_auto_approve_threshold', 0);
            $returnAmount = (float) $request->total_net;
            $requireApproval = \App\Models\SystemSetting::get('return_require_approval', true);

            if (($autoApproveThreshold > 0 && $returnAmount <= $autoApproveThreshold) || ! $requireApproval) {
                $saleReturn->return_status = 'approved';
                // Dates set in _processApproval
            } else {
                $saleReturn->return_status = 'pending';
            }

            // Quality Status
            $saleReturn->quality_status = $request->quality_status ?? 'pending_inspection';
            if ($request->quality_status && in_array($request->quality_status, ['good', 'damaged', 'defective'])) {
                $saleReturn->inspected_by = auth()->id();
            }

            // Return Deadline
            $saleReturn->return_deadline = $returnDeadline;
            $saleReturn->is_within_deadline = $isWithinDeadline;

            $saleReturn->save();

            // If Approved, process transactions immediately
            if ($saleReturn->return_status === 'approved') {
                $this->_processApproval($saleReturn);
            }

            DB::commit();

            // Create notification for super admins
            try {
                \App\Models\SystemNotification::createSaleReturnNotification($saleReturn, $sale);
            } catch (\Exception $e) {
                \Log::error('Notification creation failed: '.$e->getMessage());
                // Don't fail the return process if notification fails
            }

            return redirect()->route('sale.index')->with('success', 'Sale return processed successfully with journal entries and payment voucher.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Sale Return Error: '.$e->getMessage());

            return back()->with('error', 'Sale return failed: '.$e->getMessage());
        }
    }

    public function salereturnview()
    {
        $SaleReturns = SaleReturn::with(['sale.customer_relation', 'customer_relation'])->orderBy('id', 'desc')->get();

        // Calculate stats
        $stats = [
            'total' => $SaleReturns->count(),
            'pending' => $SaleReturns->where('return_status', 'pending')->count(),
            'approved' => $SaleReturns->where('return_status', 'approved')->count(),
            'rejected' => $SaleReturns->where('return_status', 'rejected')->count(),
            'completed' => $SaleReturns->where('return_status', 'completed')->count(),
        ];

        return view('admin_panel.sale.return.index', compact('SaleReturns', 'stats'));
    }

    /**
     * Approve a sale return
     */
    public function approveReturn($id)
    {
        try {
            $return = SaleReturn::findOrFail($id);

            // Check if already processed
            if ($return->return_status !== 'pending') {
                return back()->with('error', 'This return has already been processed.');
            }

            DB::beginTransaction();

            // If we have refund_details, it means we used the new workflow where
            // actions were deferred until approval.
            if (! empty($return->refund_details)) {
                $this->_processApproval($return);
            } else {
                // Legacy support: If no refund_details, it means stock/accounting
                // were likely done at creation time (old behavior), so just update status.
                $return->return_status = 'approved';
                $return->approved_by = auth()->id();
                $return->approved_at = now();
                $return->save();
            }

            DB::commit();

            return back()->with('success', 'Return approved successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Return approval failed: '.$e->getMessage());

            return back()->with('error', 'Failed to approve return: '.$e->getMessage());
        }
    }

    /**
     * Process the physical and financial transactions for a return
     */
    private function _processApproval($saleReturn)
    {
        $data = is_string($saleReturn->refund_details) ? json_decode($saleReturn->refund_details, true) : $saleReturn->refund_details;

        if (! $data) {
            throw new \Exception('Invalid return data for processing');
        }

        $warehouseId = $data['warehouse_id'] ?? 1; // Default to 1 if missing
        $items = $data['items'] ?? [];
        $payments = $data['payments'] ?? [];
        $srMovements = [];

        // 1. Update Stock & Original Sale Items
        $sale = Sale::find($saleReturn->sale_id);

        foreach ($items as $item) {
            $productId = $item['product_id'];
            $qty = (float) $item['qty'];

            if ($qty <= 0) {
                continue;
            }

            // Update Warehouse Stock
            $stock = \App\Models\WarehouseStock::where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->first();

            // Find variant color from SaleItem
            $saleColor = null;
            if ($sale && $sale->items) {
                $sItem = $sale->items->where('product_id', $productId)->first();
                if ($sItem) $saleColor = $sItem->color;
            }

            $stockQty = $qty;
            if (!empty($saleColor)) {
                try {
                    $b64Decoded = base64_decode($saleColor, true);
                    $variantData = $b64Decoded !== false ? json_decode($b64Decoded, true) : null;
                    if (!is_array($variantData)) {
                        $variantData = is_string($saleColor) ? json_decode($saleColor, true) : $saleColor;
                    }
                    if (is_array($variantData) && isset($variantData['conv_factor'])) {
                        $sizeMode = $item['size_mode'] ?? ($sItem->size_mode ?? '');
                        // Only carton/size products convert boxes->pieces via conv_factor.
                        // For kg/gm products total_pieces/qty are already in KG — use as-is.
                        if (in_array($sizeMode, ['by_kg', 'by_gm', 'by_feet', 'by_meter', 'by_pieces'])) {
                            $stockQty = $qty;
                        } else {
                            $factor = (float)$variantData['conv_factor'];
                            if ($factor > 0) {
                                $stockQty = $qty * $factor;
                            }
                        }
                    }
                } catch (\Exception $e) {}
            }

            if ($stock) {
                $stock->total_pieces += $stockQty;
                $prod = Product::find($productId);
                $ppb = $prod->pieces_per_box > 0 ? $prod->pieces_per_box : 1;
                $stock->quantity += ($stockQty / $ppb);
                $stock->save();
            }

            // Prepare Stock Movement
            $srMovements[] = [
                'product_id' => $productId,
                'type' => 'in',
                'qty' => $stockQty,
                'ref_type' => 'SR',
                'ref_id' => $saleReturn->id,
                'note' => 'Sale return approved',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // Update Sales Item (Decrement sold quantity and revenue)
            if ($sale && $sale->items) {
                $saleItem = $sale->items->where('product_id', $productId)->first();
                if ($saleItem) {
                    $returnPrice = (float) ($saleItem->price ?? 0);
                    // Calculate discount per piece to ensure net total is correctly reduced
                    $discountPerPiece = $saleItem->total_pieces > 0 ? ($saleItem->discount_amount / $saleItem->total_pieces) : 0;
                    
                    $saleItem->total_pieces = max(0, $saleItem->total_pieces - $qty);
                    $prod = Product::find($productId);
                    $ppb = $prod->pieces_per_box > 0 ? $prod->pieces_per_box : 1;
                    if (in_array($saleItem->size_mode, ['by_cartons', 'by_box', 'by_size'])) {
                        $saleItem->qty = $saleItem->total_pieces / $ppb;
                        $saleItem->loose_pieces = fmod((float)$saleItem->total_pieces, (float)$ppb);
                    } else {
                        $saleItem->qty = $saleItem->total_pieces;
                        $saleItem->loose_pieces = 0;
                    }
                    
                    // Recalculate item total after return
                    $newGross = $saleItem->total_pieces * $saleItem->price;
                    $newDiscount = $saleItem->total_pieces * $discountPerPiece;
                    $saleItem->discount_amount = $newDiscount;
                    $saleItem->total = max(0, $newGross - $newDiscount);
                    
                    $saleItem->save();
                }
            }
        }

        // 2. Update Sale Header Totals
        if ($sale) {
            $allSaleItems = \App\Models\SaleItem::where('sale_id', $sale->id)->get();
            $sale->total_bill_amount = $allSaleItems->sum('total');
            // Recalculate Net (Accounting for extra discount if any)
            $sale->total_net = max(0, ($sale->total_bill_amount - ($sale->total_extradiscount ?? 0)) + ($sale->shipping_charges ?? 0) + ($sale->cutting_charges ?? 0));
            $sale->total_items = $allSaleItems->sum('total_pieces');
            $sale->save();
        }

        // Inert Stock Movements
        if (! empty($srMovements)) {
            DB::table('stock_movements')->insert($srMovements);
        }

        // 2. Journal Entries
        $customer = Customer::find($data['customer_id'] ?? $saleReturn->customer);
        $returnAmount = (float) $saleReturn->total_net;
        $date = now()->format('Y-m-d');
        $journalService = app(\App\Services\JournalEntryService::class);
        $balanceService = app(\App\Services\BalanceService::class);

        // Accounts
        $arAccountId = $balanceService->getAccountsReceivableId();
        $salesAccountId = $balanceService->getSalesRevenueId();

        if ($returnAmount > 0) {
            // Debit Sales Return (or Sales Revenue)
            $journalService->recordEntry(
                $saleReturn,
                $salesAccountId,
                $returnAmount,
                0,
                "Sale Return #{$saleReturn->id} - Invoice #{$sale->invoice_no}",
                $date
            );

            // Credit Customer (AR)
            $journalService->recordEntry(
                $saleReturn,
                $arAccountId,
                0,
                $returnAmount,
                "Sale Return #{$saleReturn->id} - Invoice #{$sale->invoice_no}",
                $date,
                $customer
            );
        }

        // 3. Process Payments (Refunds)
        $totalPaid = 0;
        foreach ($payments as $payment) {
            $amount = (float) ($payment['amount'] ?? 0);
            $accountId = $payment['account_id'];

            if ($amount <= 0 || ! $accountId) {
                continue;
            }

            $totalPaid += $amount;

            // Credit Cash/Bank (Money Out)
            $journalService->recordEntry(
                $saleReturn,
                $accountId,
                0,
                $amount,
                "Refund Payment for Sale Return #{$saleReturn->id}",
                $date
            );
        }

        // Debit Customer (AR) for the refund amount (since we paid them back)
        // Logic: Return credited AR (balance down). Refund debits AR (balance up/neutralized).
        // Net result: Sales reversed, Cash paid out. Customer balance neutral.
        if ($totalPaid > 0) {
            $journalService->recordEntry(
                $saleReturn,
                $arAccountId,
                $totalPaid,
                0,
                "Refund Payment for Sale Return #{$saleReturn->id}",
                $date,
                $customer
            );

            // Create Payment Voucher Record
            \App\Models\CustomerPayment::create([
                'customer_id' => $customer->id,
                'admin_or_user_id' => auth()->id(),
                'voucher_no' => 'SR-'.$saleReturn->id,
                'payment_date' => $date,
                'payment_method' => 'Cash',
                'amount' => $totalPaid,
                'note' => "Refund for Sale Return #{$saleReturn->id}",
                'type' => 'refund',
            ]);

            // Auto-Generate Payment Voucher (PV) for Refund
            try {
                $pvid = \App\Models\PaymentVoucher::generateInvoiceNo();
                // Extract accounts and amounts
                $pvAccounts = [];
                $pvAmounts = [];
                foreach ($payments as $p) {
                    if (($p['amount'] ?? 0) > 0) {
                        $pvAccounts[] = $p['account_id'];
                        $pvAmounts[] = $p['amount'];
                    }
                }

                \App\Models\PaymentVoucher::create([
                    'pvid' => $pvid,
                    'party_id' => $customer->id,
                    'type' => 'customer',
                    'total_amount' => $totalPaid,
                    'payment_date' => $date,
                    'row_account_id' => json_encode($pvAccounts),
                    'row_account_head' => json_encode([]),
                    'row_amount' => json_encode($pvAmounts),
                    'remarks' => "Refund for Sale Return #{$saleReturn->id}",
                ]);
            } catch (\Exception $e) {
                \Log::error('Refund PV Creation Failed: '.$e->getMessage());
            }
        }

        // 4. Update Status
        $saleReturn->return_status = 'approved';
        $saleReturn->approved_by = auth()->id();
        $saleReturn->approved_at = now();
        $saleReturn->save();
    }

    /**
     * Reject a sale return
     */
    public function rejectReturn(Request $request, $id)
    {
        $request->validate([
            'rejection_reason' => 'required|string|min:10',
        ]);

        try {
            $return = SaleReturn::findOrFail($id);

            // Check if already processed
            if ($return->return_status !== 'pending') {
                return back()->with('error', 'This return has already been processed.');
            }

            // Update return status
            $return->return_status = 'rejected';
            $return->approved_by = auth()->id();
            $return->approved_at = now();
            $return->rejection_reason = $request->rejection_reason;
            $return->save();

            return back()->with('success', 'Return rejected successfully!');

        } catch (\Exception $e) {
            \Log::error('Return rejection failed: '.$e->getMessage());

            return back()->with('error', 'Failed to reject return: '.$e->getMessage());
        }
    }

    /**
     * Show detailed sale return information
     */
    public function saleReturnDetail($id)
    {
        $saleReturn = SaleReturn::with('customer_relation')->findOrFail($id);
        $sale = Sale::with(['customer_relation', 'items.product'])->findOrFail($saleReturn->sale_id);

        // Parse return items
        $returnItems = [];
        $productNames = explode(',', $saleReturn->product);
        $productCodes = explode(',', $saleReturn->product_code);
        $brands = explode(',', $saleReturn->brand);
        $units = explode(',', $saleReturn->unit);
        $prices = explode(',', $saleReturn->per_price);
        $discounts = explode(',', $saleReturn->per_discount);
        $quantities = explode(',', $saleReturn->qty);
        $totals = explode(',', $saleReturn->per_total);

        for ($i = 0; $i < count($productNames); $i++) {
            $returnItems[] = [
                'product_name' => $productNames[$i] ?? '',
                'product_code' => $productCodes[$i] ?? '',
                'brand' => $brands[$i] ?? '',
                'unit' => $units[$i] ?? '',
                'price' => $prices[$i] ?? 0,
                'discount' => $discounts[$i] ?? 0,
                'quantity' => $quantities[$i] ?? 0,
                'total' => $totals[$i] ?? 0,
            ];
        }

        // Get payment details
        $payments = \App\Models\CustomerPayment::where('note', 'like', "%Sale Return #{$saleReturn->id}%")->get();

        // Get journal entries
        $journalEntries = \App\Models\JournalEntry::where('source_type', 'App\Models\SaleReturn')
            ->where('source_id', $saleReturn->id)
            ->with('account')
            ->get();

        // Get approver and inspector info
        $approver = $saleReturn->approved_by ? \App\Models\User::find($saleReturn->approved_by) : null;
        $inspector = $saleReturn->inspected_by ? \App\Models\User::find($saleReturn->inspected_by) : null;

        return view('admin_panel.sale.return.detail', compact(
            'saleReturn',
            'sale',
            'returnItems',
            'payments',
            'journalEntries',
            'approver',
            'inspector'
        ));
    }

    public function saleinvoice($id)
    {
        $sale = Sale::with(['customer_relation.salesOfficer', 'returns.items'])->findOrFail($id);
        $user = auth()->user();
        $isEstimate = request()->query('type') === 'estimate' || $sale->sale_type === 'quotation';

        if ($user) {
            $canPrint = ($user->is_admin ?? false)
                || (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('Admin')))
                || $user->can('sales.print')
                || $user->can('sales.view')
                || $user->can('sales.create')
                || $user->can('truck_purchases.view')
                || $user->can('truck_purchases.create');

            if ($isEstimate) {
                if (!$canPrint && !$user->can('quotations.print')) {
                    abort(403, 'Unauthorized action. You do not have permission to print quotations.');
                }
            } elseif ($sale->sale_type === 'sales_order') {
                if (!$canPrint && !$user->can('sales_orders.print')) {
                    abort(403, 'Unauthorized action. You do not have permission to print sales orders.');
                }
            } else {
                if (!$canPrint) {
                    abort(403, 'Unauthorized action. You do not have permission to print sale invoices.');
                }
            }
        }

        $items = $this->_getSaleItems($sale);
        $isEstimate = request()->query('type') === 'estimate';

        // Calculate returned quantities
        $totalOriginalPieces = 0;
        $totalReturnedPieces = 0;
        $returnedItemsMap = [];
        
        if ($sale->returns) {
            foreach ($sale->returns as $ret) {
                if (in_array($ret->status, ['posted', 'approved', 'completed', 'returned']) || in_array($ret->return_status, ['approved', 'completed']) || empty($ret->status)) {
                    foreach ($ret->items as $rItem) {
                        $key = $rItem->product_id;
                        if (!isset($returnedItemsMap[$key])) {
                            $returnedItemsMap[$key] = 0;
                        }
                        $returnedItemsMap[$key] += $rItem->qty;
                    }
                }
            }
        }

        $netSaleTotal = 0;
        $items = $items->map(function ($item) use (&$returnedItemsMap, &$totalOriginalPieces, &$totalReturnedPieces, &$netSaleTotal) {
            $totalOriginalPieces += $item['total_pieces'];
            $key = $item['product_id'];
            
            if (isset($returnedItemsMap[$key]) && $returnedItemsMap[$key] > 0) {
                $deductQty = min($item['total_pieces'], $returnedItemsMap[$key]);
                $item['returned_qty'] = $deductQty;
                
                $netPieces = $item['total_pieces'] - $deductQty;
                $netTotal = $netPieces * $item['price_per_piece'];
                
                // Adjust for view calculations
                if ($item['total_pieces'] > 0) {
                    $ratio = $netPieces / $item['total_pieces'];
                    $item['qty_box'] = (isset($item['qty_box']) ? $item['qty_box'] : 0) * $ratio;
                }
                $item['qty'] = $netPieces;
                $item['total_pieces'] = $netPieces;
                $item['total'] = $netTotal;
                
                $returnedItemsMap[$key] -= $deductQty;
                $totalReturnedPieces += $deductQty;
                $netSaleTotal += $netTotal;
            } else {
                $item['returned_qty'] = 0;
                $netSaleTotal += $item['total'];
            }
            return $item;
        });

        // Compute true net sale total accounting for discounts, shipping, and returns
        if ($totalReturnedPieces > 0) {
            $netSaleTotal = max(0, round(($netSaleTotal - (float)($sale->total_extradiscount ?? 0)) + (float)($sale->shipping_charges ?? 0) + (float)($sale->cutting_charges ?? 0), 2));
        } else {
            $netSaleTotal = (float)$sale->total_net;
        }

        // Exclude items that have been fully returned if you don't want to show them?
        // Wait, showing them as 0 qty is probably fine or we can filter them.
        // Let's filter them out if net pieces is 0 so the invoice only shows remaining items
        $items = $items->filter(function($item) {
            return $item['total_pieces'] > 0 || $item['returned_qty'] > 0;
        })->values();

        $isFullReturn = ($totalOriginalPieces > 0 && $totalReturnedPieces >= $totalOriginalPieces);

        // Calculate Balances for Invoice
        $previousBalance = 0;
        $currentBalance = 0;

        // Find the Journal Entry for this Sale (Debit side)
        // We look for the entry by its description which matches the invoice number
        $journalEntry = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
            ->where('party_id', $sale->customer_id)
            ->where('description', "Sale Invoice #{$sale->invoice_no}")
            ->first();

        if ($journalEntry && $sale->customer_id) {
            // Calculate Previous Balance: Sum of (Dr - Cr) for all entries BEFORE this one
            $previousBalance = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
                ->where('party_id', $sale->customer_id)
                ->where('id', '<', $journalEntry->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('debit - credit'));
        } else {
            // Fallback if no journal entry (not posted yet)
            // The customer's current balance is effectively the previous balance before this sale is posted
            if ($sale->customer_id) {
                $balanceService = app(\App\Services\BalanceService::class);
                $previousBalance = $balanceService->getCustomerBalance($sale->customer_id);
            } else {
                $previousBalance = 0;
            }
        }
        $currentBalance = $previousBalance + $netSaleTotal;

        if ($sale->sale_status === 'booked' && !$sale->is_booking) {
            return view('admin_panel.sale.salequotation', [
                'sale' => $sale,
                'saleItems' => $items,
            ]);
        }

        return view('admin_panel.sale.saleinvoice', [
            'sale' => $sale,
            'saleItems' => $items,
            'previousBalance' => $previousBalance,
            'currentBalance' => $currentBalance,
            'isEstimate' => $isEstimate,
            'isFullReturn' => $isFullReturn,
            'netSaleTotal' => $netSaleTotal,
            'totalReturnedPieces' => $totalReturnedPieces,
            'totalOriginalPieces' => $totalOriginalPieces,
        ]);
    }

    public function saleedit($id)
    {
        // 1. Fetch Sale with relations (including nested items.product for pre-fill)
        // Eager load warehouseStocks to display stock in edit view
        $sale = Sale::with(['items.product.warehouseStocks', 'customer_relation'])->findOrFail($id);

        $currentUser = auth()->user();
        if ($currentUser) {
            if ($sale->sale_type === 'quotation' && !$currentUser->can('quotations.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Quotations.');
            } elseif ($sale->sale_type === 'sales_order' && !$currentUser->can('sales_orders.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Sales Orders.');
            } elseif (($sale->sale_type === 'direct_sale' || empty($sale->sale_type)) && !$currentUser->can('sales.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Sales.');
            }
        }

        if (in_array($sale->sale_status, ['cancelled', 'returned'])) {
            $targetRoute = 'sale.index';
            if ($sale->sale_type === 'quotation') {
                $targetRoute = 'quotations.index';
            } elseif ($sale->sale_type === 'sales_order') {
                $targetRoute = 'sales_orders.index';
            }
            return redirect()->route($targetRoute)->with('error', 'Cannot edit a '.$sale->sale_status.' sale.');
        }

        // 2. Data for Dropdowns (Same as addsale)
        $customer = Customer::all();
        $warehouse = Warehouse::all();
        $exclude = ['PO', 'PINV', 'DC', 'DDC', 'DGRN', 'GRN', 'SR', 'PRET', 'SQ', 'INVSLE'];
        if ($sale->sale_type !== 'quotation') $exclude[] = 'QUO';
        if ($sale->sale_type !== 'sales_order' && $sale->sale_type !== 'quotation') $exclude[] = 'SO';
        
        $allSeries = \App\Models\InvoiceSeries::whereNotIn('prefix', $exclude)->orderByRaw("is_default DESC, id ASC")->get();
        $defaultSeries = $allSeries->where('is_default', 1)->first() ?: $allSeries->first();
        $activePrefix = $defaultSeries ? $defaultSeries->prefix : 'INV';
        $recentProducts = Product::where('is_active', true)->orderBy('item_code', 'asc')->take(24)->get();

        // Filter accounts (Cash/Bank) for Receipt Voucher
        $accounts = \App\Models\Account::where(function($query) {
            $query->whereHas('head', function($q) {
                $q->whereIn('name', ['Cash', 'Bank', 'cash', 'bank']);
            })->orWhere('title', 'like', '%cash%');
        })->where('status', 1)
            ->orderBy('title')
            ->get();

        // 3. Reuse nextInvoiceNumber var for current invoice no (view expects this variable name)
        $nextInvoiceNumber = $sale->invoice_no;

        // Try to find the existing payment account(s) used for this sale
        $existingReceiptVoucher = \App\Models\VoucherMaster::where('voucher_type', \App\Models\VoucherMaster::TYPE_RECEIPT)
            ->where('remarks', 'like', "%{$sale->invoice_no}%")
            ->with(['details' => function($q) {
                $q->where('debit', '>', 0);
            }])
            ->latest('id')
            ->first();

        $savedReceiptAccountId = null;
        if ($existingReceiptVoucher && $existingReceiptVoucher->details->isNotEmpty()) {
            $savedReceiptAccountId = $existingReceiptVoucher->details->first()->account_id;
        }

        if (!$savedReceiptAccountId) {
            $legacyRV = \App\Models\ReceiptsVoucher::where('remarks', 'like', "%{$sale->invoice_no}%")->latest('id')->first();
            if ($legacyRV && !empty($legacyRV->row_account_id)) {
                $dec = json_decode($legacyRV->row_account_id, true);
                if (is_array($dec) && !empty($dec)) {
                    $savedReceiptAccountId = (int) reset($dec);
                }
            }
        }

        // 4. Return the Edit Sale View
        return view('admin_panel.sale.edit_sale', compact('warehouse', 'customer', 'nextInvoiceNumber', 'accounts', 'sale', 'recentProducts', 'allSeries', 'activePrefix', 'savedReceiptAccountId'));
    }

    public function updatesale(Request $request, $id)
    {
        $sale = Sale::findOrFail($id);

        $currentUser = auth()->user();
        if ($currentUser) {
            if ($sale->sale_type === 'quotation' && !$currentUser->can('quotations.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Quotations.');
            } elseif ($sale->sale_type === 'sales_order' && !$currentUser->can('sales_orders.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Sales Orders.');
            } elseif (($sale->sale_type === 'direct_sale' || empty($sale->sale_type)) && !$currentUser->can('sales.edit')) {
                abort(403, 'Unauthorized: You do not have permission to edit Sales.');
            }
        }

        if (in_array($sale->sale_status, ['cancelled', 'returned'])) {
            return redirect()->back()->with('error', 'Cannot edit a '.$sale->sale_status.' sale.');
        }

        return $this->processSale($request, $sale);
    }

    public function saledc($id)
    {
        if (auth()->check() && !auth()->user()->can('delivery_challans.print') && !auth()->user()->can('direct_dc.print')) {
            abort(403, 'Unauthorized: You do not have permission to print delivery challans.');
        }

        $sale = Sale::with('customer_relation')->findOrFail($id);
        $items = $this->_getSaleItems($sale);

        return view('admin_panel.sale.saledc', ['sale' => $sale, 'saleItems' => $items]);
    }

    public function saledcThermal($id)
    {
        if (auth()->check() && !auth()->user()->can('delivery_challans.print') && !auth()->user()->can('direct_dc.print')) {
            abort(403, 'Unauthorized: You do not have permission to print delivery challans.');
        }

        $sale = Sale::with('customer_relation')->findOrFail($id);
        $items = $this->_getSaleItems($sale);

        return view('admin_panel.sale.saledc_thermal', ['sale' => $sale, 'saleItems' => $items]);
    }

    public function salereceipt($id)
    {
        if (auth()->check() && !auth()->user()->can('sales.print')) {
            abort(403, 'Unauthorized: You do not have permission to print sale receipts.');
        }

        $sale = Sale::with('customer_relation')->findOrFail($id);
        $items = $this->_getSaleItems($sale);

        // Logic for Previous Balance (copied from saleinvoice)
        $journalEntry = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
            ->where('party_id', $sale->customer_id)
            ->where('description', "Sale Invoice #{$sale->invoice_no}")
            ->first();

        $previousBalance = 0;
        $currentBalance = 0;

        if ($journalEntry && $sale->customer_id) {
            // Calculate Previous Balance: Sum of (Dr - Cr) for all entries BEFORE this one
            $previousBalance = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
                ->where('party_id', $sale->customer_id)
                ->where('id', '<', $journalEntry->id)
                ->sum(\Illuminate\Support\Facades\DB::raw('debit - credit'));
        } else {
            // Fallback if no journal entry (legacy or draft)
            if ($sale->customer_id) {
                $balanceService = app(\App\Services\BalanceService::class);
                $previousBalance = $balanceService->getCustomerBalance($sale->customer_id);
            }
        }
        $currentBalance = $previousBalance + $sale->total_net;

        return view('admin_panel.sale.salereceipt', [
            'sale' => $sale,
            'saleItems' => $items,
            'previousBalance' => $previousBalance,
            'currentBalance' => $currentBalance,
        ]);
    }

    public function postFinal(Request $request)
    {
        // If the request contains full form data, we process it as an update + post
        // If it only contains an ID, we just transition state?
        // Based on previous code, it receives form data.
        $request->merge(['action' => 'post']);

        if ($request->booking_id) {
            $sale = Sale::findOrFail($request->booking_id);
            return $this->processSale($request, $sale);
        }

        return $this->processSale($request, new Sale);
    }

    private function processSale(Request $request, Sale $sale)
    {
        $isWalkin = $request->input('is_walkin') == '1';

        $rules = [
            'product_id' => 'required|array|min:1',
            'qty' => 'required|array|min:1',
            'warehouse_id' => 'nullable|array',
            'shipping_charges' => 'nullable|numeric|min:0',
            'cutting_charges' => 'nullable|numeric|min:0',
        ];

        if ($isWalkin) {
            $rules['walkin_name'] = 'required|string|max:255';
            $request->merge(['customer' => null]);
        } else {
            $rules['customer'] = 'required|exists:customers,id';
        }

        $request->validate($rules);

        // Prevent duplicate products (removed to allow multiple variants of the same product)
        // if (count($request->product_id) !== count(array_unique($request->product_id))) {
        //     throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Duplicate products are not allowed in a single sale. Please merge quantities.']);
        // }

        if ($request->action === 'draft') {
            $status = 'draft';
        } else {
            $status = in_array($request->action, ['post', 'sale', 'posted']) ? 'posted' : 'booked';
        }

        $saleType = $request->input('sale_type');
        if (empty($saleType) && $sale->exists) {
            $saleType = $sale->sale_type;
        } elseif (empty($saleType)) {
            $saleType = 'direct_sale';
        }

        if ($request->action === 'quotation') {
            $saleType = 'quotation';
        }
        
        if ($request->action === 'draft') {
            $status = 'draft';
        } elseif (in_array($saleType, ['quotation', 'sales_order'])) {
            $status = 'booked'; // Force booked so it doesn't affect stock/ledger
        }

        // Concurrency Safe Transaction
        try {
            return DB::transaction(function () use ($request, $sale, $status, $isWalkin, $saleType) {

                // If this is an update to a previously posted sale, rollback its impact first
                if ($sale->exists && $sale->sale_status === 'posted') {
                    $this->rollbackPostedSale($sale);
                }

            // 2. Prepare Header Data
            $isNew = ! $sale->exists;
            $sale->customer_id = $request->customer;
            $sale->walkin_name = $isWalkin ? $request->walkin_name : null;
            $sale->reference = $request->reference;
            $rawWh = $request->input('warehouse_id');
            $headerWhId = $request->input('header_warehouse_id') ?: (is_array($rawWh) ? ($rawWh[0] ?? 1) : ($rawWh ?: 1));
            $sale->warehouse_id = $headerWhId;
            $sale->total_amount_Words = $request->total_amount_Words; // Consider auto-generating this too?
            $sale->sale_status = $status;
            $sale->sale_type = $saleType;
            if ($isNew && $request->filled('parent_quotation_id')) {
                $sale->parent_quotation_id = $request->parent_quotation_id;
            }
            if ($saleType === 'sales_order' && empty($sale->delivery_status)) {
                $sale->delivery_status = 'pending';
            }

            // Credit Days & Due Date (Optional)
            if ($request->filled('credit_days') && $request->credit_days > 0) {
                $creditDays = (int) $request->credit_days;
                $sale->credit_days = $creditDays;

                // Use existing created_at for edits, or now() for new sales
                $baseDate = $sale->created_at ? $sale->created_at->copy() : now();
                $sale->due_date = $baseDate->addDays($creditDays);
            } else {
                // No credit days = no notification
                $sale->credit_days = null;
                $sale->due_date = null;
            }

            $invInput = $request->input('Invoice_no') ?: $request->input('invoice_no');
            $tType = $request->sale_type ?? ($sale->sale_type ?? 'direct_sale');
            $defaultPref = ($tType === 'quotation') ? 'QUO' : (($tType === 'sales_order') ? 'SO' : 'INV');

            if ($isNew) {
                $targetNo = \App\Models\InvoiceSeries::normalizeNumber($invInput, $defaultPref);

                // Check for duplicates
                $exists = Sale::where('invoice_no', $targetNo)->exists();
                if ($exists) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'invoice_no' => "Number '{$targetNo}' already exists. Please choose a different number or click refresh.",
                    ]);
                }

                $sale->invoice_no = $targetNo;
            } else {
                if ($invInput && $invInput !== $sale->invoice_no) {
                    $targetNo = \App\Models\InvoiceSeries::normalizeNumber($invInput, $defaultPref);
                    $exists = Sale::where('invoice_no', $targetNo)->where('id', '!=', $sale->id)->exists();
                    if ($exists) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'invoice_no' => "Number '{$targetNo}' already exists on another record. Please choose a different number.",
                        ]);
                    }
                    $sale->invoice_no = $targetNo;
                }
            }

            // We will calculate totals from verified items
            $total_bill = 0;
            $total_items = 0;

            // Determine if this is a booking transaction
            if ($request->action === 'booking' || ($status === 'booked' && $sale->is_booking)) {
                $sale->is_booking = 1;
            } else {
                $sale->is_booking = 0;
            }

            if ($request->filled('sale_date')) {
                $sale->created_at = \Carbon\Carbon::parse($request->sale_date)->format('Y-m-d H:i:s');
            }

            $sale->save(); // Save first to get ID

            // Increment Invoice Series counter if matching series prefix
            \App\Models\InvoiceSeries::incrementCounterForInvoice($sale->invoice_no);

            // 3. Process Items
            // Delete old items if updating
            if (! $isNew) {
                // Restore stock if we were somehow editing a posted sale (should be blocked, but safety first)
                // For now, we blocked editing posted sales, so strictly 'booked'.
                SaleItem::where('sale_id', $sale->id)->delete();
            }

            $productIds = $request->product_id;
            $quantities = $request->qty; // Assumed pieces based on previous context, or Box?
            // User: "qty > 0". Previous code used qty as boxes and total_pieces as real qty.
            // Let's stick to: Frontend sends 'qty' (Boxes) and we calculate total_pieces?
            // Or Frontend sends 'total_pieces'?
            // Looking at invoice blade: $item['qty'] is boxes.
            // Let's assume input 'qty' is BOXES.

            $defaultWhId = $sale->warehouse_id ?: (auth()->user()->warehouse_id ?? 1);
            $warehouses = $request->warehouse_id ?? [];
            $discounts = $request->item_disc ?? [];

            $manualItemsForLedger = [];

            foreach ($productIds as $index => $pid) {
                $isManual = (isset($request->is_manual[$index]) && $request->is_manual[$index] == '1');
                $isSet = (!empty($request->is_set[$index]) && $request->is_set[$index] == '1')
                    || (is_string($pid) && str_starts_with($pid, 'set_'))
                    || !empty($request->product_set_id[$index]);

                if (! $isManual && ! $isSet && ! $pid) {
                    continue;
                }

                $qtyInput = (float) ($quantities[$index] ?? 0);
                if ($qtyInput <= 0) {
                    continue;
                }

                $actualProductSetId = null;
                $productSet = null;

                if ($isSet) {
                    $setId = !empty($request->product_set_id[$index]) 
                        ? $request->product_set_id[$index] 
                        : (is_string($pid) ? str_replace('set_', '', $pid) : null);

                    $productSet = \App\Models\ProductSet::find($setId);
                    $actualProductSetId = $productSet ? $productSet->id : (int)$setId;
                    $productName = $productSet ? $productSet->name : 'Product Set';

                    $inputPrice = (float) ($request->price_per_piece[$index] ?? 0);
                    $dbPrice = $inputPrice > 0 ? $inputPrice : (float)($productSet->set_price ?? 0);
                    $ppb = 1;
                    $brandId = null;
                    $unitId = null;
                    $sizeMode = 'by_pieces';
                    
                    $totalPieces = (float) ($request->total_pieces[$index] ?? 0);
                    if ($totalPieces <= 0) $totalPieces = $qtyInput;
                    $loose = 0;
                    $storedQtyBox = $totalPieces;
                } elseif ($isManual) {
                    $inputPrice = (float) ($request->price_per_piece[$index] ?? 0);
                    $dbPrice = $inputPrice;
                    $ppb = 1;
                    $productName = $request->manual_product_name[$index] ?? 'Manual Product';
                    $brandId = null;
                    $unitId = null;
                    $sizeMode = 'pieces';
                    
                    $totalPieces = (float) ($request->total_pieces[$index] ?? 0);
                    if ($totalPieces <= 0) $totalPieces = $qtyInput;
                    $loose = 0;
                    $storedQtyBox = $totalPieces;
                    
                    $manualVendorId = $request->manual_vendor_id[$index] ?? null;
                    $manualPurchasePrice = (float) ($request->manual_purchase_price[$index] ?? 0);
                    $manualPaymentAmount = (float) ($request->manual_vendor_payment_amount[$index] ?? 0);
                    $manualAccountId = $request->manual_vendor_account_id[$index] ?? null;
                } else {
                    $product = Product::findOrFail($pid);

                    // USE INPUT PRICE (User might have changed it manually)
                    $inputPrice = (float) ($request->price_per_piece[$index] ?? 0);
                    $dbPrice = $inputPrice > 0 ? $inputPrice : ($product->sale_price_per_piece > 0 ? $product->sale_price_per_piece : 0);

                    \Log::info("SaleItem #{$index}: Product {$product->item_name}, InputPrice: {$inputPrice}, FinalPrice: {$dbPrice}");

                    $vData = [];
                    if (!empty($request->color[$index])) {
                        $b64 = base64_decode($request->color[$index], true);
                        $vData = ($b64 !== false) ? json_decode($b64, true) : json_decode($request->color[$index], true);
                        if (!is_array($vData)) $vData = [];
                    }

                    $liveVariant = null;
                    if ($product && !empty($product->color)) {
                        $prodVariants = json_decode($product->color, true);
                        if (is_array($prodVariants)) {
                            if (!empty($vData['barcode'])) {
                                $liveVariant = collect($prodVariants)->firstWhere('barcode', $vData['barcode']);
                            }
                            if (!$liveVariant && !empty($vData['name'])) {
                                $liveVariant = collect($prodVariants)->first(function($v) use ($vData) {
                                    $n1 = strtolower(trim($v['name'] ?? ''));
                                    $n2 = strtolower(trim($vData['name'] ?? ''));
                                    return $n1 === $n2 || ($n1 && $n2 && (str_contains($n1, $n2) || str_contains($n2, $n1)));
                                });
                            }
                            if (!$liveVariant && !empty($vData['size']) && $vData['size'] !== '-') {
                                $liveVariant = collect($prodVariants)->first(function($v) use ($vData) {
                                    $s1 = strtolower(trim($v['size'] ?? ''));
                                    $s2 = strtolower(trim($vData['size'] ?? ''));
                                    return $s1 === $s2 || ($s1 && $s2 && (str_starts_with($s1, $s2) || str_starts_with($s2, $s1)));
                                });
                            }
                            if (!$liveVariant && count($prodVariants) === 1) {
                                $liveVariant = $prodVariants[0];
                            }
                        }
                    }

                    $ppb = 1;
                    if ($liveVariant && !empty($liveVariant['conv_factor']) && (float)$liveVariant['conv_factor'] > 0) {
                        $ppb = (float)$liveVariant['conv_factor'];
                    } elseif ($liveVariant && !empty($liveVariant['pieces_per_box']) && (float)$liveVariant['pieces_per_box'] > 0) {
                        $ppb = (float)$liveVariant['pieces_per_box'];
                    } elseif ($product->pieces_per_box > 0) {
                        $ppb = (float)$product->pieces_per_box;
                    } elseif (!empty($vData['conv_factor']) && (float)$vData['conv_factor'] > 0) {
                        $ppb = (float)$vData['conv_factor'];
                    } elseif (!empty($vData['pieces_per_box']) && (float)$vData['pieces_per_box'] > 0) {
                        $ppb = (float)$vData['pieces_per_box'];
                    }

                    if ($ppb <= 0) $ppb = 1;

                    $totalPieces = 0;
                    $loose = (float) ($request->loose_pieces[$index] ?? 0); // Legacy/Fallback

                    // Quantity Logic based on Size Mode
                    if (in_array($product->size_mode, ['by_cartons', 'by_box', 'by_exr', 'by_set', 'by_pack', 'by_dozen', 'by_bundle', 'by_roll', 'by_size'])) {
                        // For Carton/Size modes, Frontend sends 'total_pieces' (Calculated Pieces)
                        // and 'qty' contains "Box.Loose" string.
                        $reqTotal = (float) ($request->total_pieces[$index] ?? 0);

                        if ($reqTotal > 0) {
                            $totalPieces = $reqTotal;
                        } else {
                            // Fallback: Parse "Box.Loose" manually if Frontend failed/missing
                            $qStr = (string) ($quantities[$index] ?? '');
                            $parts = explode('.', $qStr);
                            $boxes = (int) ($parts[0] ?? 0);
                            $l = isset($parts[1]) ? (int) $parts[1] : 0;
                            $totalPieces = ($boxes * $ppb) + $l;
                        }
                    } else {
                        // Start of By Piece
                        $reqTotal = (float) ($request->total_pieces[$index] ?? 0);
                        if ($reqTotal > 0) {
                            $totalPieces = $reqTotal;
                        } else {
                            $qStr = (string) ($quantities[$index] ?? '');
                            $parts = explode('.', $qStr);
                            $boxes = (int) ($parts[0] ?? 0);
                            $l = isset($parts[1]) ? (int) $parts[1] : 0;
                            // For by_pieces, both fields act as plain piece counts in frontend
                            $totalPieces = $boxes + $l;
                        }
                    }

                    // Calculate boxes / sold qty for storage
                    // For cartons/size modes, qty is a box count (totalPieces / ppb).
                    // For measurement/unit modes (kg/meter/feet/pieces), qty stores the exact sold quantity
                    // in that variant's unit (e.g. 1.5 Mtr, 20 Ft, 50 Pcs), while total_pieces holds
                    // converted base units for warehouse stock deduction.
                    if (in_array($product->size_mode, ['by_cartons', 'by_box', 'by_exr', 'by_set', 'by_pack', 'by_dozen', 'by_bundle', 'by_roll', 'by_size'])) {
                        $storedQtyBox = $ppb > 0 ? ($totalPieces / $ppb) : $totalPieces;
                    } else {
                        $rawSold = (float) ($quantities[$index] ?? 0);
                        $storedQtyBox = $rawSold > 0 ? $rawSold : $totalPieces;
                    }
                    
                    $productName = $product->item_name;
                    $brandId = $product->brand_id;
                    $unitId = $product->unit_id;
                    $sizeMode = $product->size_mode;
                }

                $discount = (float) ($discounts[$index] ?? 0);
                // 'pkr' means fixed PKR amount;  anything else ('percent' or missing) = percentage
                $discType = $request->discount_type[$index] ?? 'percent';

                // Calculate Line Gross (before discount)
                $frontendGross = (float) ($request->gross_amount[$index] ?? 0);
                $frontendNet   = (float) ($request->total[$index] ?? 0);

                if ($frontendGross > 0) {
                    $lineGross = $frontendGross;
                } elseif ($frontendNet > 0) {
                    // frontendNet was already after discount in frontend
                    if ($discType === 'pkr') {
                        $lineGross = $frontendNet + $discount;
                    } else {
                        $lineGross = $discount < 100 ? round($frontendNet / (1 - ($discount / 100)), 2) : $frontendNet;
                    }
                } else {
                    if ($sizeMode === 'by_cartons' || $sizeMode === 'by_box') {
                        $subUnit = $request->sub_unit_mode[$index] ?? 'main';
                        if ($subUnit === 'pcs') {
                            $lineGross = $totalPieces * $dbPrice;
                        } else {
                            $lineGross = $storedQtyBox * $dbPrice;
                        }
                    } else {
                        $lineGross = $storedQtyBox * $dbPrice;
                    }
                }

                // Apply Discount correctly
                if ($discType === 'pkr') {
                    // User entered a fixed PKR amount
                    $calcDiscountAmount  = min($lineGross, $discount);
                    // Back-calculate the equivalent percent for storage/reporting (avoid division by zero)
                    $calcDiscountPercent = $lineGross > 0 ? round(($calcDiscountAmount / $lineGross) * 100, 4) : 0;
                } else {
                    // User entered a percentage
                    $calcDiscountPercent = $discount;
                    $calcDiscountAmount  = round(($lineGross * $discount) / 100, 2);
                }

                $lineTotal = max(0, round($lineGross - $calcDiscountAmount, 2));

                $colorVal = $request->color[$index] ?? null;
                $sizeVal = $request->size_display[$index] ?? ($request->size[$index] ?? null);

                if ($sizeVal !== null && $sizeVal !== '' && $sizeVal !== '-') {
                    $vData = [];
                    if (!empty($colorVal)) {
                        $b64 = base64_decode($colorVal, true);
                        $vData = ($b64 !== false) ? json_decode($b64, true) : json_decode($colorVal, true);
                    }
                    if (!is_array($vData)) {
                        $vData = [];
                    }
                    $vData['size'] = $sizeVal;
                    $colorVal = base64_encode(json_encode($vData));
                }

                $saleItem = new SaleItem;
                $saleItem->sale_id = $sale->id;
                $saleItem->product_id = ($isManual || $isSet) ? null : $pid;
                $saleItem->product_set_id = $isSet ? $actualProductSetId : null;
                $saleItem->color = $colorVal;
                $itemWh = is_array($warehouses) ? ($warehouses[$index] ?? null) : $warehouses;
                $saleItem->warehouse_id = $itemWh ?: $defaultWhId;
                $rawWb = $request->warehouse_breakdown[$index] ?? null;
                $saleItem->warehouse_breakdown = (!empty($rawWb) && $rawWb !== 'null' && $rawWb !== '[]') 
                    ? (is_string($rawWb) ? $rawWb : json_encode($rawWb)) 
                    : null;
                $saleItem->product_name = $productName; // Store name snapshot
                $saleItem->description = $request->description[$index] ?? ($isSet && $productSet && $productSet->code ? "[{$productSet->code}]" : null);

                $saleItem->qty = $storedQtyBox; // Store as Box equivalent for consistency
                $saleItem->total_pieces = $totalPieces;
                $saleItem->loose_pieces = $loose;

                $saleItem->price = $dbPrice;
                $saleItem->discount_percent = $calcDiscountPercent;
                $saleItem->discount_amount = $calcDiscountAmount;
                $saleItem->discount_type = $discType; // 'pkr' or 'percent'
                $saleItem->total = $lineTotal;

                // Meta
                $saleItem->brand_id = is_numeric($brandId) ? (int)$brandId : null;
                $saleItem->unit_id = is_numeric($unitId) ? (int)$unitId : null;
                $saleItem->size_mode = $sizeMode;

                if ($isManual) {
                    $saleItem->is_manual = 1;
                    $saleItem->vendor_id = $manualVendorId;
                    $saleItem->purchase_price = $manualPurchasePrice;

                    $manualItemsForLedger[] = [
                        'vendor_id' => $manualVendorId,
                        'product_name' => $productName,
                        'qty' => $totalPieces,
                        'purchase_price' => $manualPurchasePrice,
                        'payment_amount' => $manualPaymentAmount,
                        'account_id' => $manualAccountId,
                    ];
                } elseif (!$isSet && isset($product)) {
                    $variantPurch = (float) ($liveVariant['purch_price'] ?? ($vData['purch_price'] ?? 0));
                    $itemPurchPrice = 0.0;

                    if ($variantPurch > 0) {
                        if (in_array($product->size_mode, ['by_kg', 'by_meter', 'by_feet'])) {
                            $varConv = (float) ($liveVariant['conv_factor'] ?? ($vData['conv_factor'] ?? 1));
                            $itemPurchPrice = ($varConv > 0) ? ($variantPurch / $varConv) : $variantPurch;
                        } else {
                            $itemPurchPrice = $variantPurch;
                        }
                    } elseif ($product->size_mode === 'by_size') {
                        $itemPurchPrice = (float) ($product->pieces_per_m2 ?? 0) * (float) ($product->purchase_price_per_m2 ?? 0);
                        if ($itemPurchPrice <= 0) {
                            $itemPurchPrice = (float) ($product->purchase_price_per_piece ?? 0);
                        }
                    } else {
                        $itemPurchPrice = (float) ($product->purchase_price_per_piece ?? 0);
                    }

                    if ($itemPurchPrice <= 0 && (float) ($product->purchase_price_per_box ?? 0) > 0 && $ppb > 0) {
                        $itemPurchPrice = (float) $product->purchase_price_per_box / $ppb;
                    }

                    if ($itemPurchPrice <= 0 && Schema::hasTable('truck_consignment_items')) {
                        $lastTruckItem = \App\Models\TruckConsignmentItem::where('product_id', $product->id)
                            ->where('purchase_price', '>', 0)
                            ->orderByDesc('id')
                            ->first();
                        if ($lastTruckItem) {
                            $tu = strtolower(trim($lastTruckItem->unit ?? ''));
                            $isTruckCarton = in_array($tu, ['carton', 'ctn', 'box', 'pack', 'dozen', 'dzn', 'bundle', 'roll']);
                            $itemPurchPrice = $isTruckCarton && $ppb > 1
                                ? ((float) $lastTruckItem->purchase_price / $ppb)
                                : (float) $lastTruckItem->purchase_price;
                        }
                    }

                    if ($itemPurchPrice <= 0) {
                        $lastPurchItem = \App\Models\PurchaseItem::where('product_id', $product->id)
                            ->where('price', '>', 0)
                            ->orderByDesc('id')
                            ->first();
                        if ($lastPurchItem) {
                            $pu = strtolower(trim($lastPurchItem->unit ?? ''));
                            $isPurchCarton = in_array($pu, ['carton', 'ctn', 'box', 'pack', 'dozen', 'dzn', 'bundle', 'roll'])
                                || (in_array($product->size_mode, ['by_cartons', 'by_box']) && !in_array($pu, ['pcs', 'pc', 'piece', 'pieces']));
                            $itemPurchPrice = $isPurchCarton && $ppb > 1
                                ? ((float) $lastPurchItem->price / $ppb)
                                : (float) $lastPurchItem->price;
                        }
                    }

                    $saleItem->purchase_price = round(max(0, $itemPurchPrice), 4);
                }

                $saleItem->save();

                $total_bill += $lineTotal;
                $total_items += $totalPieces;
            }

            // Update Sale Totals
            $sale->total_bill_amount = $total_bill;

            $overallType = $request->input('overall_discount_type') ?: 'pkr';
            $overallVal = (float) ($request->input('overall_discount_value') ?? $request->input('walkin_discount') ?? $request->input('walkinDiscountRs') ?? 0);

            if ($overallVal == 0 && $request->filled('total_extra_cost')) {
                $overallVal = (float) $request->input('total_extra_cost');
            }

            if ($overallType === 'percent') {
                $calculatedExtraDiscount = $total_bill > 0 ? round(($total_bill * $overallVal) / 100, 2) : 0;
            } else {
                $calculatedExtraDiscount = $overallVal;
            }
            $calculatedExtraDiscount = min($total_bill, max(0, $calculatedExtraDiscount));

            $shippingCharges = max(0, (float)($request->input('shipping_charges', 0)));
            $cuttingCharges = max(0, (float)($request->input('cutting_charges', 0)));
            $sale->overall_discount_type = $overallType;
            $sale->overall_discount_value = $overallVal;
            $sale->total_extradiscount = $calculatedExtraDiscount;
            $sale->shipping_charges = $shippingCharges;
            $sale->cutting_charges = $cuttingCharges;
            $sale->total_net = max(0, round(($total_bill - $sale->total_extradiscount) + $shippingCharges + $cuttingCharges, 2));
            $sale->total_items = $total_items;

            $receiptAmounts = $request->input('receipt_amount', []);
            $totalCashPaid = 0;
            if (is_array($receiptAmounts)) {
                foreach ($receiptAmounts as $rAmt) {
                    $totalCashPaid += (float) $rAmt;
                }
            }
            $sale->cash = $totalCashPaid > 0 ? $totalCashPaid : (float)($request->cash ?? 0);
            // Handle Settle from Customer Advance (Option 1)
            if ($request->filled('settle_from_advance') && in_array($request->input('settle_from_advance'), ['1', 1, 'true', true]) && $sale->customer_id) {
                $lastLedger = \App\Models\CustomerLedger::where('customer_id', $sale->customer_id)
                    ->orderBy('id', 'desc')
                    ->first();
                $custClosing = $lastLedger ? (float) $lastLedger->closing_balance : 0;
                $availAdvance = $custClosing < 0 ? abs($custClosing) : 0;

                $unpaidDue = max(0, (float) $sale->total_net - (float) $sale->cash);
                $reqAdv = $request->filled('advance_adjusted_amount') ? (float) $request->input('advance_adjusted_amount') : null;
                $settleAmt = $reqAdv !== null ? min($reqAdv, $availAdvance, $unpaidDue) : min($availAdvance, $unpaidDue);
                $settleAmt = max(0, round($settleAmt, 2));

                if ($settleAmt > 0) {
                    $sale->advance_adjusted = $settleAmt;
                    $sale->advance_settlement_note = 'Settled Rs. ' . number_format($settleAmt, 2) . ' from Customer Advance upon Invoice Creation';
                }
            }

            $effectivePaid = (float) $sale->cash + (float) ($sale->advance_adjusted ?? 0);
            $sale->change = round($effectivePaid - $sale->total_net, 2);
            $sale->change_account_id = $request->input('change_account_id') ?: null;

            $isConvertToSale = $request->has('convert_to_sale') && $request->convert_to_sale == '1';
            $isQuoOrSo = in_array($saleType, ['quotation', 'sales_order']) && !$isConvertToSale;

            if ($isWalkin && !$isQuoOrSo && $status !== 'draft' && $sale->change < -0.05) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'cash' => 'Walk-in customers must pay 100% upfront. Balance cannot be unpaid.'
                ]);
            }

            $sale->save();

            // Process returned/exchange items (if any)
            $returnProductIds = $request->input('return_product_id');
            $totalReturnAmountForNet = 0;
            if (is_array($returnProductIds) && count($returnProductIds) > 0) {
                $originalSaleIds = array_filter(array_unique($request->input('original_sale_id') ?? []));
                
                foreach ($originalSaleIds as $origSaleId) {
                    $origSale = Sale::with('items')->find($origSaleId);
                    if (!$origSale) continue;

                    $lastReturnId = \App\Models\SaleReturn::max('id') ?? 0;
                    do {
                        $lastReturnId++;
                        $nextInvoice = 'SR-' . str_pad($lastReturnId, 4, '0', STR_PAD_LEFT);
                    } while (\App\Models\SaleReturn::where('return_invoice', $nextInvoice)->exists());

                    $returnHeader = \App\Models\SaleReturn::create([
                        'sale_id' => $origSaleId,
                        'return_invoice' => $nextInvoice,
                        'customer_id' => $sale->customer_id ?: null,
                        'warehouse_id' => 1,
                        'return_date' => now()->format('Y-m-d'),
                        'remarks' => 'POS Exchange Return (Sales Invoice #' . $sale->invoice_no . ')',
                        'status' => 'posted',
                    ]);

                    $movements = [];
                    $saleReturnTotalAmount = 0;

                    $manualVendorReturnsForLedger = [];

                    foreach ($returnProductIds as $idx => $rPid) {
                        if ($request->original_sale_id[$idx] == $origSaleId) {
                            $rQty = (float)$request->return_qty[$idx];
                            if ($rQty <= 0) continue;

                            $rPrice = (float)$request->return_price[$idx];
                            $rColor = $request->return_color[$idx];
                            
                            $rIsManual = isset($request->return_is_manual[$idx]) && $request->return_is_manual[$idx] == '1';
                            $rSaleItemId = $request->return_sale_item_id[$idx] ?? null;

                            if ($rIsManual) {
                                $origSaleItem = $origSale->items->where('id', $rSaleItemId)->first();
                            } else {
                                $origSaleItem = $origSale->items->where('product_id', $rPid)->first();
                            }

                            if (!$origSaleItem || $rQty > $origSaleItem->total_pieces) {
                                $productName = $origSaleItem->product_name ?? "Product #" . ($rIsManual ? $rSaleItemId : $rPid);
                                $maxReturnable = $origSaleItem ? $origSaleItem->total_pieces : 0;
                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    'return_qty' => "Cannot return {$rQty} pieces of '{$productName}'. Maximum returnable: {$maxReturnable} pieces.",
                                ]);
                            }

                            if ($rIsManual) {
                                $ppb = 1;
                            } else {
                                $rProduct = \App\Models\Product::find($rPid);
                                $ppb = $rProduct && $rProduct->pieces_per_box > 0 ? $rProduct->pieces_per_box : 1;
                            }
                            
                            $lineTotal = $rQty * $rPrice;
                            $saleReturnTotalAmount += $lineTotal;
                            $totalReturnAmountForNet += $lineTotal;

                            \App\Models\SaleReturnItem::create([
                                'sale_return_id' => $returnHeader->id,
                                'product_id' => $rIsManual ? null : $rPid,
                                'is_manual' => $rIsManual ? 1 : 0,
                                'product_name' => $rIsManual ? $origSaleItem->product_name : null,
                                'vendor_id' => $rIsManual ? $origSaleItem->vendor_id : null,
                                'purchase_price' => $rIsManual ? $origSaleItem->purchase_price : null,
                                'color' => $rColor,
                                'warehouse_id' => 1,
                                'qty' => $rQty,
                                'boxes' => $rQty / $ppb,
                                'loose_pieces' => $rQty % $ppb,
                                'price' => $rPrice,
                                'item_discount' => 0,
                                'unit' => 'pc',
                                'line_total' => $lineTotal,
                            ]);

                            if ($rIsManual) {
                                $manualVendorReturnsForLedger[] = [
                                    'vendor_id' => $origSaleItem->vendor_id,
                                    'product_name' => $origSaleItem->product_name,
                                    'qty' => $rQty,
                            // Normalize qty for stock based on variant conv_factor
                                    'purchase_price' => $origSaleItem->purchase_price,
                                ];
                            } else {
                                // Restore stock — preserve original conversion for carton/size (pieces × conv_factor).
                                // For kg/gm products return_qty is already KG (max returnable = total_pieces = KG) — use as-is.
                                $stockQty = $rQty;
                                if (!empty($rColor)) {
                                    try {
                                        $b64Decoded = base64_decode($rColor, true);
                                        $variantData = $b64Decoded !== false ? json_decode($b64Decoded, true) : null;
                                        if (!is_array($variantData)) {
                                            $variantData = is_string($rColor) ? json_decode($rColor, true) : $rColor;
                                        }
                                        if (is_array($variantData) && isset($variantData['conv_factor'])) {
                                            $origSizeMode = $origSaleItem->size_mode ?? '';
                                            if (in_array($origSizeMode, ['by_kg', 'by_gm', 'by_meter', 'by_feet'])) {
                                                $stockQty = $rQty;
                                            } else {
                                                $factor = (float)$variantData['conv_factor'];
                                                if ($factor > 0) {
                                                    $stockQty = $rQty * $factor;
                                                }
                                            }
                                        }
                                    } catch (\Exception $e) {}
                                }
                                // Restore stock
                                $stock = \App\Models\WarehouseStock::where('warehouse_id', 1)
                                    ->where('product_id', $rPid)
                                    ->lockForUpdate()
                                    ->first();

                                if ($stock) {
                                    $newTotalPieces = $stock->total_pieces + $stockQty;
                                    $stock->total_pieces = $newTotalPieces;
                                    $stock->quantity = $newTotalPieces / $ppb;
                                    $stock->save();
                                } else {
                                    \App\Models\WarehouseStock::create([
                                        'warehouse_id' => 1,
                                        'product_id' => $rPid,
                                        'total_pieces' => $stockQty,
                                        'quantity' => $stockQty / $ppb,
                                        'price' => 0
                                    ]);
                                }

                                // Movement
                                $movements[] = [
                                    'product_id' => $rPid,
                                    'type' => 'in',
                                    'qty' => $stockQty,
                                    'ref_type' => 'SALE_RETURN',
                                    'ref_id' => $returnHeader->id,
                                    'note' => "Exchange Return #{$nextInvoice} on Sale #{$sale->invoice_no}",
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ];
                            }
                            
                            // Note: We DO NOT decrement from the original Sale Item.
                            // A Sale Return is a separate transaction and does not alter the historical Sale Invoice.
                        }
                    }

                    if (!empty($movements)) {
                        DB::table('stock_movements')->insert($movements);
                    }

                    // Recalculate true change based on net payable
                    $sale->change = $sale->cash - max(0, $sale->total_net - $totalReturnAmountForNet);
                    $sale->reference = "Exchange for " . $origSale->invoice_no;
                    $sale->save();

                    // Update Original Sale Header Totals
                    $allSaleItems = \App\Models\SaleItem::where('sale_id', $origSale->id)->get();
                    $origSale->total_bill_amount = $allSaleItems->sum('total');
                    $origSale->total_net = max(0, ($origSale->total_bill_amount - ($origSale->total_extradiscount ?? 0)) + ($origSale->shipping_charges ?? 0) + ($origSale->cutting_charges ?? 0));
                    $origSale->total_items = $allSaleItems->sum('total_pieces');
                    $origSale->save();

                    // Exchange Mode: We DO NOT record the full Sales Return journal entry here.
                    // The difference will be settled later during Sale posting.


                    // --- MANUAL PRODUCT VENDOR RETURN LEDGER ---
                    if (isset($manualVendorReturnsForLedger) && count($manualVendorReturnsForLedger) > 0) {
                        try {
                            $journalService = app(\App\Services\JournalEntryService::class);
                            $balanceService = app(\App\Services\BalanceService::class);
                            $date = now()->format('Y-m-d');
                            $purchasesAccount = \App\Models\Account::where('title', 'like', '%Purchase%')->first();
                            $purchasesAccountId = $purchasesAccount ? $purchasesAccount->id : $balanceService->getSalesRevenueId(); 

                            foreach ($manualVendorReturnsForLedger as $mRetItem) {
                                $vendor = \App\Models\Vendor::find($mRetItem['vendor_id']);
                                if (!$vendor) continue;

                                $cogsReturnAmount = $mRetItem['qty'] * $mRetItem['purchase_price'];

                                // Debit Vendor, Credit Purchases/COGS
                                $journalService->recordEntry(
                                    clone $returnHeader, 
                                    $balanceService->getAccountsPayableId(),
                                    $cogsReturnAmount,
                                    0,
                                    "Manual Purchase Return for POS Sale Exchange #{$sale->invoice_no} ({$mRetItem['product_name']})",
                                    $date,
                                    $vendor
                                );

                                $journalService->recordEntry(
                                    clone $returnHeader,
                                    $purchasesAccountId, 
                                    0,
                                    $cogsReturnAmount,
                                    "Manual Purchase Return for POS Sale Exchange #{$sale->invoice_no} ({$mRetItem['product_name']})",
                                    $date
                                );
                            }
                        } catch (\Exception $e) {
                            \Log::error('Exchange Return Vendor Ledger Error: '.$e->getMessage());
                        }
                    }
                }
            }

            // 4. Handle Status Logic
            if ($status === 'posted' && !in_array($saleType, ['quotation', 'sales_order'])) {
                \Log::info('Proceeding to Auto-Receipt & Ledger logic for Sale #'.$sale->invoice_no);

                // 1. DEDUCT STOCK FROM WAREHOUSE
                // Only deduct if this is a direct sale OR if it doesn't already have confirmed DCs.
                $hasInvoicedDCs = \App\Models\DeliveryChallan::where(function($q) use ($sale) {
                        $q->where('sale_id', $sale->id)->orWhere('invoice_id', $sale->id);
                    })
                    ->where('status', 'confirmed')
                    ->where(function($q) {
                        $q->whereNull('remarks')->orWhere('remarks', 'not like', 'Auto-generated DC for Direct Sale%');
                    })
                    ->exists();
                
                if (!$hasInvoicedDCs) {
                    $this->handleStockImpact($sale, 'out');
                } else {
                    \Log::info("Sale #{$sale->invoice_no} already has DCs. Skipping stock deduction to prevent double deduction.");
                }

                $totalReturnVal = $totalReturnAmountForNet ?? 0;
                $isExchange = $totalReturnVal > 0;
                $trueNetPayable = $sale->total_net - $totalReturnVal;

                // 2. LEGACY LEDGER: Post Invoice First (Increases Balance)
                if ($isExchange) {
                    if ($trueNetPayable !== 0.0) {
                        $this->updateLedger($sale, $trueNetPayable);
                    }
                } else {
                    $this->updateLedger($sale);
                }

                try {
                    $journalService = app(\App\Services\JournalEntryService::class);
                    $balanceService = app(\App\Services\BalanceService::class);
                    $arAccountId = $balanceService->getAccountsReceivableId();
                    $salesAccountId = $balanceService->getSalesRevenueId();
                    $date = $sale->created_at->format('Y-m-d');
                    $custForVoucher = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

                    // --- PROFESSIONAL LEDGER POSTING (ENTRY 1: THE INVOICE) ---
                    if ($isExchange) {
                        if ($trueNetPayable > 0 && $custForVoucher) {
                            $balanceService->createSaleVoucher(
                                $custForVoucher,
                                $trueNetPayable,
                                $sale->invoice_no,
                                $date
                            );
                        } elseif ($trueNetPayable < 0 && $custForVoucher) {
                            $refundAmt = abs($trueNetPayable);
                            
                            // Debit Sales Return (Reduce Revenue)
                            $journalService->recordEntry(
                                clone $sale,
                                $salesAccountId,
                                $refundAmt,
                                0,
                                "Refund for POS Exchange #{$sale->invoice_no}",
                                $date
                            );

                            // Credit Customer (AR)
                            $journalService->recordEntry(
                                clone $sale,
                                $arAccountId,
                                0,
                                $refundAmt,
                                "Refund for POS Exchange #{$sale->invoice_no}",
                                $date,
                                $custForVoucher
                            );
                        }
                    } else {
                        if ($custForVoucher) {
                            $balanceService->createSaleVoucher(
                                $custForVoucher,
                                $sale->total_net,
                                $sale->invoice_no,
                                $date
                            );
                        }
                    }

                    // --- AUTO RECEIPT (ENTRY 2: THE PAYMENT) ---
                    $transactionService = app(\App\Services\TransactionService::class);
                    $transactionService->createReceiptFromSale(
                        $sale,
                        $request->input('receipt_account_id', []),
                        $request->input('receipt_amount', []),
                        $sale->change_account_id
                    );

                    // --- AUTO REFUND (ENTRY 3: IF NET PAYABLE IS NEGATIVE) ---
                    if ($isExchange && $trueNetPayable < 0 && $custForVoucher) {
                        $refundAmt = abs($trueNetPayable);
                        
                        $cashAccountId = $balanceService->getCashAccountId();
                        
                        // Debit AR
                        $journalService->recordEntry(
                            clone $sale,
                            $arAccountId,
                            $refundAmt,
                            0,
                            "Refund Paid for POS Exchange #{$sale->invoice_no}",
                            $date,
                            $custForVoucher
                        );
                        
                        // Credit Cash
                        $journalService->recordEntry(
                            clone $sale,
                            $cashAccountId,
                            0,
                            $refundAmt,
                            "Refund Paid for POS Exchange #{$sale->invoice_no}",
                            $date
                        );

                        // Log refund voucher
                        \App\Models\CustomerPayment::create([
                            'customer_id' => $custForVoucher->id,
                            'admin_or_user_id' => auth()->id(),
                            'payment_date' => $date,
                            'payment_method' => 'Cash',
                            'amount' => $refundAmt,
                            'note' => "Refund Paid for POS Exchange #{$sale->invoice_no}"
                        ]);
                    }

                    // --- MANUAL PRODUCT VENDOR LEDGER ---
                    if (isset($manualItemsForLedger) && count($manualItemsForLedger) > 0) {
                        $purchasesAccount = \App\Models\Account::where('title', 'like', '%Purchase%')->first();
                        $purchasesAccountId = $purchasesAccount ? $purchasesAccount->id : $balanceService->getSalesRevenueId(); 

                        foreach ($manualItemsForLedger as $mItem) {
                            $vendor = \App\Models\Vendor::find($mItem['vendor_id']);
                            if (!$vendor) continue;

                            $cogsAmount = $mItem['qty'] * $mItem['purchase_price'];

                            // 1. Purchase (Vendor Payable)
                            $journalService->recordEntry(
                                clone $sale, // Clone to avoid overriding attributes
                                $purchasesAccountId,
                                $cogsAmount,
                                0,
                                "Manual Purchase for POS Sale #{$sale->invoice_no} ({$mItem['product_name']})",
                                $date
                            );

                            $journalService->recordEntry(
                                clone $sale,
                                $balanceService->getAccountsPayableId(), 
                                0,
                                $cogsAmount,
                                "Manual Purchase for POS Sale #{$sale->invoice_no} ({$mItem['product_name']})",
                                $date,
                                $vendor
                            );

                            // 2. Vendor Payment (if paid)
                            if ($mItem['payment_amount'] > 0 && $mItem['account_id']) {
                                $journalService->recordEntry(
                                    clone $sale,
                                    $balanceService->getAccountsPayableId(),
                                    $mItem['payment_amount'],
                                    0,
                                    "Payment for Manual Purchase - POS Sale #{$sale->invoice_no}",
                                    $date,
                                    $vendor
                                );

                                $journalService->recordEntry(
                                    clone $sale,
                                    $mItem['account_id'],
                                    0,
                                    $mItem['payment_amount'],
                                    "Payment for Manual Purchase - POS Sale #{$sale->invoice_no}",
                                    $date
                                );
                            }
                        }
                    }

                } catch (\Exception $e) {
                    \Log::error('Professional Ledger Posting Error: '.$e->getMessage());
                }

                // Direct sales do not generate Delivery Challans.
                // Mark sale and items as delivered directly.
                if (in_array($sale->sale_type, ['direct_sale', null])) {
                    $sale->delivery_status = 'delivered';
                    $sale->save();
                    foreach ($sale->items as $item) {
                        $item->delivered_qty = (float) ($item->total_pieces > 0 ? $item->total_pieces : $item->qty);
                        $item->save();
                    }
                }
            } elseif ($status === 'booked' && $sale->is_booking) {
                // For Bookings, we don't deduct stock or post the sales invoice to the ledger,
                // BUT we do want to record any advance payment made.
                try {
                    $transactionService = app(\App\Services\TransactionService::class);
                    $transactionService->createReceiptFromSale(
                        $sale,
                        $request->input('receipt_account_id', []),
                        $request->input('receipt_amount', []),
                        $sale->change_account_id
                    );
                } catch (\Exception $e) {
                    \Log::error('Booking Advance Payment Ledger Error: '.$e->getMessage());
                }
            }

            // If AJAX/JSON response needed
            $msgStatus = $status === 'booked' ? ($sale->is_booking ? 'Booked' : 'Quoted') : ucfirst($status);

            if ($request->has('convert_to_so') && $request->convert_to_so == '1' && $sale->sale_type === 'quotation') {
                $sale->load('items'); // Ensure we have the newly saved items, not the old ones
                $existingOrder = \App\Models\Sale::where('parent_quotation_id', $sale->id)->first();
                if (!$existingOrder) {
                    $newOrder = $sale->replicate();
                    $newOrder->uuid = null;
                    $newOrder->sale_type = 'sales_order';
                    $newOrder->delivery_status = 'pending';
                    $newOrder->parent_quotation_id = $sale->id;
                    
                    $soInput = $request->input('Invoice_no') ?: $request->input('invoice_no');
                    if ($soInput) {
                        $newOrder->invoice_no = \App\Models\InvoiceSeries::normalizeNumber($soInput, 'SO');
                    } else {
                        $newOrder->invoice_no = \App\Models\InvoiceSeries::generateNextNo('SO');
                    }
                    \App\Models\InvoiceSeries::incrementCounterForInvoice($newOrder->invoice_no);
                    
                    $newOrder->save();

                    // Replicate the items
                    foreach ($sale->items as $item) {
                        $newItem = $item->replicate();
                        $newItem->sale_id = $newOrder->id;
                        $newItem->save();
                    }
                    
                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json([
                            'ok' => true,
                            'booking_id' => $newOrder->id,
                            'msg' => 'Quotation updated and successfully converted to Sales Order.',
                            'redirect_url' => route('sales_orders.index')
                        ]);
                    }
                    return redirect()->route('sales_orders.index')->with('success', 'Quotation updated and successfully converted to Sales Order.');
                } else {
                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json([
                            'ok' => true,
                            'booking_id' => $existingOrder->id,
                            'msg' => 'This quotation was already converted to Sales Order.',
                            'redirect_url' => route('sales_orders.index')
                        ]);
                    }
                    return redirect()->route('sales_orders.index')->with('info', 'This quotation was already converted to Sales Order.');
                }
            }

            if ($request->has('convert_to_sale') && $request->convert_to_sale == '1' && $sale->sale_type === 'quotation') {
                $sale->load('items');
                $newSale = $sale->replicate();
                $newSale->uuid = null;
                $newSale->sale_type = 'direct_sale';
                $newSale->sale_status = 'posted';
                $newSale->parent_quotation_id = $sale->id;
                
                $invInput = $request->input('Invoice_no') ?: $request->input('invoice_no');
                $chosenPrefix = $request->input('prefix') ?: 'INV';
                if ($invInput) {
                    $newSale->invoice_no = \App\Models\InvoiceSeries::normalizeNumber($invInput, $chosenPrefix);
                } else {
                    $seriesList = \App\Models\InvoiceSeries::orderBy('prefix', 'asc')->get();
                    $defaultSeries = $seriesList->where('is_default', 1)->first() ?: $seriesList->first();
                    $activePrefix = $defaultSeries ? $defaultSeries->prefix : 'INV';
                    $newSale->invoice_no = \App\Models\InvoiceSeries::generateNextNo($activePrefix);
                }
                \App\Models\InvoiceSeries::incrementCounterForInvoice($newSale->invoice_no);
                
                $newSale->save();

                foreach ($sale->items as $item) {
                    $newItem = $item->replicate();
                    $newItem->sale_id = $newSale->id;
                    $newItem->save();
                }

                $this->handleStockImpact($newSale, 'out');
                $this->updateLedger($newSale);

                $custForVoucher = $newSale->customer_relation ?? \App\Models\Customer::find($newSale->customer_id);
                if ($custForVoucher) {
                    $balanceService = app(\App\Services\BalanceService::class);
                    $balanceService->createSaleVoucher(
                        $custForVoucher,
                        $newSale->total_net,
                        (string)$newSale->invoice_no,
                        $newSale->created_at->format('Y-m-d')
                    );
                }
                $transactionService = app(\App\Services\TransactionService::class);
                $transactionService->createReceiptFromSale($newSale);

                // Direct sales do not generate Delivery Challans.
                // Mark sale and items as delivered directly.
                if (in_array($newSale->sale_type, ['direct_sale', null])) {
                    $newSale->delivery_status = 'delivered';
                    $newSale->save();
                    foreach ($newSale->items as $item) {
                        $item->delivered_qty = (float) ($item->total_pieces > 0 ? $item->total_pieces : $item->qty);
                        $item->save();
                    }
                }

                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'ok' => true,
                        'booking_id' => $newSale->id,
                        'msg' => 'Quotation updated and successfully converted to Sale Invoice.',
                        'redirect_url' => route('sale.index')
                    ]);
                }
                return redirect()->route('sale.index')->with('success', 'Quotation converted to Sale Invoice successfully.');
            }

            $targetRoute = 'sale.index';
            $targetParams = [];
            if ($status === 'draft') {
                $targetParams = ['status' => 'draft'];
            } elseif ($sale->sale_type === 'quotation') {
                $targetRoute = 'quotations.index';
            } elseif ($sale->sale_type === 'sales_order') {
                $targetRoute = 'sales_orders.index';
            }

            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $filename = time() . '_' . $file->getClientOriginalName();
                $file->move(public_path('uploads/attachments'), $filename);
                $sale->attachment = $filename;
                $sale->save();
            }

            if ($request->ajax() || $request->wantsJson()) {
                $receiptUrl = route('sales.invoice', $sale->id) . '?from=pos';
                return response()->json([
                    'ok' => true,
                    'booking_id' => $sale->id,
                    'msg' => 'Sale '.$msgStatus.' Successfully',
                    'invoice_url' => $receiptUrl,
                    'receipt_url' => $receiptUrl,
                    'redirect_url' => route($targetRoute, $targetParams)
                ]);
            }

            if ($request->input('action') === 'save_and_print') {
                return redirect()->route('sales.invoice', $sale->id)->with('success', 'Sale saved as '.$msgStatus);
            }
            return redirect()->route($targetRoute, $targetParams)->with('success', 'Sale saved as '.$msgStatus);
        });
        } catch (\Exception $e) {
            $errorMsg = $e->getMessage();
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                $errorMsg = 'Validation Error: ' . implode(', ', collect($e->errors())->flatten()->toArray());
            } else {
                \Log::error('Sale Save Error: ' . $errorMsg . "\n" . $e->getTraceAsString());
            }

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => $errorMsg
                ], 422);
            }
            return redirect()->back()->withInput()->with('error', $errorMsg);
        }
    }

    /**
     * For Direct Sales, auto Delivery Challan creation is disabled.
     * Direct Sales directly deduct warehouse stock and maintain customer ledger.
     */
    public function syncDeliveryChallanForDirectSale(Sale $sale)
    {
        if (in_array($sale->sale_type, ['direct_sale', null])) {
            $sale->delivery_status = 'delivered';
            $sale->save();
            foreach ($sale->items as $item) {
                $item->delivered_qty = (float) ($item->total_pieces > 0 ? $item->total_pieces : $item->qty);
                $item->save();
            }
        }
        return null;
    }

    public function handleStockImpact(Sale $sale, $type = 'out')
    {
        // Type: 'out' (Sale Posted), 'in' (Sale Cancelled), 'return' (Returned)

        // Load items relationship if not already loaded (always re-query so edits
        // don't deduct against the stale pre-edit items collection)
        $sale->load(['items.product', 'items.productSet.items.product']);

        foreach ($sale->items as $item) {
            // Outsourced / Manual products do not affect warehouse stock
            if ($item->is_manual) {
                continue;
            }

            // Handle Product Set items
            if ($item->product_set_id) {
                $set = $item->productSet ?: \App\Models\ProductSet::with('items.product')->find($item->product_set_id);
                if ($set && $set->items) {
                    $setCount = (float)($item->total_pieces > 0 ? $item->total_pieces : ($item->qty > 0 ? $item->qty : 1));
                    $targetWhId = $item->warehouse_id ?: ($sale->warehouse_id ?: (auth()->user()->warehouse_id ?? 1));

                    foreach ($set->items as $setItem) {
                        $p = $setItem->product;
                        if (!$p) continue;

                        $stock = WarehouseStock::where('product_id', $p->id)
                            ->where('warehouse_id', $targetWhId)
                            ->lockForUpdate()
                            ->first();

                        if (! $stock) {
                            $stock = WarehouseStock::create([
                                'warehouse_id' => $targetWhId,
                                'product_id' => $p->id,
                                'total_pieces' => 0,
                                'quantity' => 0,
                            ]);
                        }

                        $pMode = $p->size_mode ?? '';
                        $itemSetQty = (float)$setItem->quantity * $setCount;
                        $qtyDeduct = $itemSetQty;

                        if ($pMode === 'by_kg' || $pMode === 'by_gm') {
                            $conv = (float)($setItem->conv_factor > 0 ? $setItem->conv_factor : 0);
                            $wpp = (float)($setItem->weight_per_piece > 0 ? $setItem->weight_per_piece : 0);
                            $unit = strtolower(trim($setItem->variant_unit ?? ''));

                            if ($unit === 'gm' || $unit === 'g') {
                                $qtyDeduct = $itemSetQty / 1000.0;
                            } elseif (in_array($unit, ['pcs', 'pc', 'piece', 'pieces']) || ($conv > 0 && $conv != 1) || $wpp > 0) {
                                if ($conv > 0 && $conv != 1) {
                                    $qtyDeduct = $itemSetQty * $conv;
                                } elseif ($wpp > 0) {
                                    $qtyDeduct = $itemSetQty * ($wpp / 1000.0);
                                }
                            } else {
                                $qtyDeduct = $itemSetQty;
                            }
                        } elseif ($pMode === 'by_meter' || $pMode === 'by_feet') {
                            $conv = (float)($setItem->conv_factor > 0 ? $setItem->conv_factor : 1);
                            $qtyDeduct = $itemSetQty * ($conv > 0 ? $conv : 1);
                        }

                        $ppb = $p->pieces_per_box > 0 ? $p->pieces_per_box : 1;

                        if ($type === 'out') {
                            $stock->total_pieces -= $qtyDeduct;
                            $stock->quantity = round($stock->total_pieces / $ppb, 2);
                            $stock->save();

                            DB::table('stock_movements')->insert([
                                'product_id' => $p->id,
                                'type' => 'out',
                                'qty' => -$qtyDeduct,
                                'ref_type' => 'sale',
                                'ref_id' => $sale->id,
                                'note' => 'Sale Posted #' . $sale->invoice_no . ' (Set: ' . $set->name . ' x' . $setCount . ')',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        } elseif ($type === 'in' || $type === 'return') {
                            $stock->total_pieces += $qtyDeduct;
                            $stock->quantity = round($stock->total_pieces / $ppb, 2);
                            $stock->save();

                            DB::table('stock_movements')->insert([
                                'product_id' => $p->id,
                                'type' => 'in',
                                'qty' => $qtyDeduct,
                                'ref_type' => 'sale_' . $type,
                                'ref_id' => $sale->id,
                                'note' => 'Sale ' . ucfirst($type) . ' #' . $sale->invoice_no . ' (Set: ' . $set->name . ' x' . $setCount . ')',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
                continue;
            }

            $targetWhId = $item->warehouse_id ?: ($sale->warehouse_id ?: (auth()->user()->warehouse_id ?? 1));

            // Calculate stock deduction quantity (for Kg products, total_pieces in WarehouseStock = total Kg)
            $productMode = $item->product->size_mode ?? '';
            $qtyPieces = (float)$item->total_pieces;

            if ($productMode === 'by_kg' || $productMode === 'by_gm' || $productMode === 'by_meter' || $productMode === 'by_feet') {
                $qtyPieces = (float) ($item->total_pieces > 0 ? $item->total_pieces : $item->qty);
            }

            // Check if item has multi-warehouse breakdown
            $breakdown = null;
            if (!empty($item->warehouse_breakdown)) {
                $decoded = is_array($item->warehouse_breakdown) ? $item->warehouse_breakdown : json_decode($item->warehouse_breakdown, true);
                if (is_array($decoded) && count($decoded) > 0) {
                    $breakdown = $decoded;
                }
            }

            if ($breakdown) {
                // Proportional conversion factor between item input qty and total_pieces
                $itemInputQty = (float) ($item->qty > 0 ? $item->qty : ($qtyPieces > 0 ? $qtyPieces : 1));
                $convFactor = ($qtyPieces > 0 && $itemInputQty > 0) ? ($qtyPieces / $itemInputQty) : 1;
                $ppb = (float) ($item->product->pieces_per_box ?? 1);

                foreach ($breakdown as $alloc) {
                    $allocWhId = (int) ($alloc['wh_id'] ?? $alloc['warehouse_id'] ?? $targetWhId);
                    $allocQty = (float) ($alloc['qty'] ?? 0);
                    if ($allocWhId <= 0 || $allocQty <= 0) continue;

                    $allocPieces = $allocQty * $convFactor;
                    $whName = $alloc['wh_name'] ?? $alloc['warehouse_name'] ?? "Warehouse #{$allocWhId}";

                    $stock = WarehouseStock::where('product_id', $item->product_id)
                        ->where('warehouse_id', $allocWhId)
                        ->lockForUpdate()
                        ->first();

                    if (! $stock) {
                        $stock = WarehouseStock::create([
                            'warehouse_id' => $allocWhId,
                            'product_id' => $item->product_id,
                            'total_pieces' => 0,
                            'quantity' => 0,
                        ]);
                    }

                    if ($type === 'out') {
                        $stock->total_pieces -= $allocPieces;
                        $stock->quantity = round($stock->total_pieces / ($ppb > 0 ? $ppb : 1), 2);
                        $stock->save();

                        DB::table('stock_movements')->insert([
                            'product_id' => $item->product_id,
                            'type' => 'out',
                            'qty' => -$allocPieces,
                            'ref_type' => 'sale',
                            'ref_id' => $sale->id,
                            'note' => 'Sale Posted #'.$sale->invoice_no.' ('.$whName.')',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } elseif ($type === 'in' || $type === 'return') {
                        $stock->total_pieces += $allocPieces;
                        $stock->quantity = round($stock->total_pieces / ($ppb > 0 ? $ppb : 1), 2);
                        $stock->save();

                        DB::table('stock_movements')->insert([
                            'product_id' => $item->product_id,
                            'type' => 'in',
                            'qty' => $allocPieces,
                            'ref_type' => 'sale_'.$type,
                            'ref_id' => $sale->id,
                            'note' => 'Sale '.ucfirst($type).' #'.$sale->invoice_no.' ('.$whName.')',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            } else {
                // Default Single Warehouse Deduction
                $stock = WarehouseStock::where('product_id', $item->product_id)
                    ->where('warehouse_id', $targetWhId)
                    ->lockForUpdate()
                    ->first();

                if (! $stock) {
                    $stock = WarehouseStock::create([
                        'warehouse_id' => $targetWhId,
                        'product_id' => $item->product_id,
                        'total_pieces' => 0,
                        'quantity' => 0,
                    ]);
                }

                $ppb = (float) ($item->product->pieces_per_box ?? 1);

                if ($type === 'out') {
                    $stock->total_pieces -= $qtyPieces;
                    $stock->quantity = round($stock->total_pieces / ($ppb > 0 ? $ppb : 1), 2);
                    $stock->save();

                    DB::table('stock_movements')->insert([
                        'product_id' => $item->product_id,
                        'type' => 'out',
                        'qty' => -$qtyPieces,
                        'ref_type' => 'sale',
                        'ref_id' => $sale->id,
                        'note' => 'Sale Posted #'.$sale->invoice_no,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } elseif ($type === 'in' || $type === 'return') {
                    $stock->total_pieces += $qtyPieces;
                    $stock->quantity = round($stock->total_pieces / ($ppb > 0 ? $ppb : 1), 2);
                    $stock->save();

                    DB::table('stock_movements')->insert([
                        'product_id' => $item->product_id,
                        'type' => 'in',
                        'qty' => $qtyPieces,
                        'ref_type' => 'sale_'.$type,
                        'ref_id' => $sale->id,
                        'note' => 'Sale '.ucfirst($type).' #'.$sale->invoice_no,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function updateLedger(Sale $sale, $customAmount = null)
    {
        $customer_id = $sale->customer_id;
        if (! $customer_id) {
            return;
        }

        // Sales Orders and Quotations must NEVER touch the financial ledger
        if (in_array($sale->sale_type, ['sales_order', 'quotation'])) {
            return;
        }

        $ledger = CustomerLedger::where('customer_id', $customer_id)->latest('id')->first();
        // Fallback: If no ledger, check Customer Master
        if (! $ledger) {
            $cust = \App\Models\Customer::find($customer_id);
            $prev_bal = $cust->previous_balance ?? 0;
        } else {
            $prev_bal = $ledger->closing_balance;
        }

        $amount = $customAmount !== null ? $customAmount : $sale->total_net;
        $new_bal = $prev_bal + $amount;

        \Log::info("Legacy Ledger (Invoice): Customer #{$customer_id}. Prev: {$prev_bal} + Sale: {$sale->total_net} = New: {$new_bal}");

        CustomerLedger::create([
            'customer_id' => $customer_id,
            'admin_or_user_id' => auth()->id() ?? 1,
            'description' => 'Sale Invoice #'.$sale->invoice_no,
            'previous_balance' => $prev_bal,
            'closing_balance' => $new_bal,
            'opening_balance' => 0, // Schema might require this
        ]);

        // Update Customer Master
        $cust = \App\Models\Customer::find($customer_id);
        if ($cust) {
            $cust->previous_balance = $new_bal;
            $cust->save();
        }
    }

    /**
     * Auto-generate receipt voucher when sale is posted
     */
    private function autoGenerateReceiptVoucher(Sale $sale, Request $request)
    {
        // Get account IDs from request (from receipt voucher section)
        $accountIds = $request->input('receipt_account_id', []);
        $amounts = $request->input('receipt_amount', []);

        // If no accounts selected, use default cash account
        if (empty($accountIds) || empty(array_filter($accountIds))) {
            $accountIds = [1]; // Default to account ID 1 (Cash)
            $amounts = [$sale->cash];
        }

        // Generate unique RVID
        $lastRV = \App\Models\ReceiptsVoucher::orderBy('id', 'desc')->first();
        $nextNumber = $lastRV ? (int) preg_replace('/[^0-9]/', '', $lastRV->rvid) + 1 : 1;
        $rvid = 'RV-'.str_pad($nextNumber, 4, '0', STR_PAD_LEFT);

        // Create receipt voucher
        \App\Models\ReceiptsVoucher::create([
            'rvid' => $rvid,
            'party_id' => $sale->customer_id,
            'type' => 'customer',
            'total_amount' => $sale->cash,
            'receipt_date' => now()->format('Y-m-d'),
            'row_account_id' => json_encode($accountIds),
            'row_account_head' => json_encode([]), // Can be populated if needed
            'row_amount' => json_encode($amounts),
            'remarks' => 'Auto-generated from Sale Invoice #'.$sale->invoice_no,
            'processed' => true, // Mark as processed since it's linked to sale
        ]);
    }

    private function _getSaleItems($sale)
    {
        // Legacy support wrapper or direct relation
        // Re-implementing correctly based on new structure
        return $sale->items->map(function ($item) {
            if ($item->product_set_id) {
                $set = $item->productSet ?: \App\Models\ProductSet::find($item->product_set_id);
                $qty = (float) ($item->total_pieces > 0 ? $item->total_pieces : ($item->qty > 0 ? $item->qty : 1));
                $price = (float) $item->price;
                $disc = (float) $item->discount_percent;
                $discAmt = (float) $item->discount_amount;
                $total = (float) $item->total;

                return [
                    'is_manual' => false,
                    'is_set' => true,
                    'product_set_id' => $item->product_set_id,
                    'product_id' => 'set_' . $item->product_set_id,
                    'item_name' => $set ? $set->name : ($item->product_name ?: 'Product Set'),
                    'item_code' => $set ? $set->code : 'SET',
                    'brand' => 'SET',
                    'unit' => 'Set',
                    'qty' => $qty,
                    'qty_box' => (float) $item->qty,
                    'total_pieces' => $qty,
                    'loose_pieces' => 0,
                    'price' => $price,
                    'discount' => $disc,
                    'discount_percent' => $disc,
                    'discount_amount' => $discAmt,
                    'total' => $total,
                    'description' => $item->description ?? '',
                    'variant_name' => '',
                    'color_val' => '',
                    'size_val' => '',
                    'variant_unit' => 'Set',
                    'weight_per_piece' => 0,
                    'color' => [],
                    'pieces_per_box' => 1,
                    'price_per_piece' => ($qty > 0) ? ($total / $qty) : $price,
                    'height' => 0,
                    'width' => 0,
                    'pieces_per_m2' => 0,
                    'size_mode' => 'std',
                ];
            }

            $variant = [];
            if (!empty($item->color)) {
                // Try base64 decode first (since frontend sends base64 variant_data in color field)
                $b64Decoded = base64_decode($item->color, true);
                if ($b64Decoded !== false) {
                    $json = json_decode($b64Decoded, true);
                    if (is_array($json)) {
                        $variant = $json;
                    }
                }
                // Fallback to normal JSON
                if (empty($variant)) {
                    $json = json_decode($item->color, true);
                    if (is_array($json)) {
                        $variant = $json;
                    } else {
                        $variant = ['color' => $item->color];
                    }
                }
            }

            $liveVariant = null;
            if ($item->product && !empty($item->product->color)) {
                $prodVariants = json_decode($item->product->color, true);
                if (is_array($prodVariants)) {
                    if (!empty($variant['barcode'])) {
                        $liveVariant = collect($prodVariants)->firstWhere('barcode', $variant['barcode']);
                    }
                    if (!$liveVariant && !empty($variant['name'])) {
                        $liveVariant = collect($prodVariants)->first(function($v) use ($variant) {
                            $n1 = strtolower(trim($v['name'] ?? ''));
                            $n2 = strtolower(trim($variant['name'] ?? ''));
                            return $n1 === $n2 || ($n1 && $n2 && (str_contains($n1, $n2) || str_contains($n2, $n1)));
                        });
                    }
                    if (!$liveVariant && !empty($variant['size']) && $variant['size'] !== '-') {
                        $liveVariant = collect($prodVariants)->first(function($v) use ($variant) {
                            $s1 = strtolower(trim($v['size'] ?? ''));
                            $s2 = strtolower(trim($variant['size'] ?? ''));
                            return $s1 === $s2 || ($s1 && $s2 && (str_starts_with($s1, $s2) || str_starts_with($s2, $s1)));
                        });
                    }
                    if (!$liveVariant && count($prodVariants) === 1) {
                        $liveVariant = $prodVariants[0];
                    }
                }
            }

            $ppb = 1;
            if ($liveVariant && !empty($liveVariant['conv_factor']) && (float)$liveVariant['conv_factor'] > 0) {
                $ppb = (float)$liveVariant['conv_factor'];
            } elseif ($liveVariant && !empty($liveVariant['pieces_per_box']) && (float)$liveVariant['pieces_per_box'] > 0) {
                $ppb = (float)$liveVariant['pieces_per_box'];
            } elseif ($item->product && (float)$item->product->pieces_per_box > 0) {
                $ppb = (float)$item->product->pieces_per_box;
            } elseif (!empty($variant['conv_factor']) && (float)$variant['conv_factor'] > 0) {
                $ppb = (float)$variant['conv_factor'];
            } elseif (!empty($variant['pieces_per_box']) && (float)$variant['pieces_per_box'] > 0) {
                $ppb = (float)$variant['pieces_per_box'];
            } elseif (!empty($item->pieces_per_box) && (float)$item->pieces_per_box > 0) {
                $ppb = (float)$item->pieces_per_box;
            }

            if ($ppb <= 0) $ppb = 1;

            $variantUnit = $variant['unit'] ?? ($liveVariant['unit'] ?? ($item->product->unit->name ?? ''));

            return [
                'is_manual' => $item->is_manual,
                'product_id' => $item->product_id,
                'item_name' => $item->is_manual ? ($item->product_name ?? 'Manual Product') . ' (Manual)' : ($item->product_name ?? $item->product->item_name ?? 'Item'),
                'item_code' => $item->product->item_code ?? '',
                'brand' => $item->product->brand->name ?? '',
                'unit' => $item->product->unit->name ?? '', // Access name if relation exists
                'qty' => (float) $item->total_pieces, // Use Pieces for Return Logic (Matches Price-Per-Piece)
                'qty_box' => (float) $item->qty, // Store Box Count separately
                'total_pieces' => (float) $item->total_pieces,
                'loose_pieces' => (float) $item->loose_pieces,
                'price' => (float) $item->price, // Price Per Piece / Unit
                'discount' => (float) $item->discount_percent, // Legacy
                'discount_percent' => (float) $item->discount_percent,
                'discount_amount' => (float) $item->discount_amount,
                'total' => (float) $item->total,
                'description' => $item->description ?? '',
                'variant_name' => $variant['name'] ?? '',
                'color_val' => $variant['color'] ?? '',
                'size_val' => $variant['size'] ?? '',
                'variant_unit' => $variantUnit,
                'weight_per_piece' => $variant['weight_per_piece'] ?? $item->product->weight_per_piece ?? 0,
                'color' => is_array($variant) ? $variant : [$item->color], // for legacy compatibility
                'pieces_per_box' => $ppb,
                'price_per_piece' => ($item->total_pieces > 0) ? ($item->total / $item->total_pieces) : 0,
                // Add dimension and m² data from product
                'height' => $item->product->height ?? 0,
                'width' => $item->product->width ?? 0,
                'pieces_per_m2' => $item->product->pieces_per_m2 ?? 0,
                'size_mode' => $item->size_mode ?? $item->product->size_mode ?? 'std',
                'warehouse_breakdown' => $item->warehouse_breakdown,
                'warehouse_id' => $item->warehouse_id,
            ];
        });
    }

    /**
     * Generate a unique invoice number with duplicate checking
     */
    private function generateUniqueInvoiceNo()
    {
        $maxAttempts = 100;
        $attempt = 0;
        
        $lastId = \App\Models\Sale::max('id') ?? 0;

        do {
            $lastId++;
            $invoiceNo = 'INV-'.str_pad($lastId, 4, '0', STR_PAD_LEFT);

            // Check if this invoice number already exists
            $exists = \App\Models\Sale::where('invoice_no', $invoiceNo)->exists();

            if (! $exists) {
                return $invoiceNo;
            }

            $attempt++;
        } while ($attempt < $maxAttempts);

        // Fallback: use timestamp-based unique number
        return 'INV-'.date('YmdHis');
    }

    private function rollbackPostedSale(Sale $sale)
    {
        // 1. Restore Stock
        $hasInvoicedDCs = \App\Models\DeliveryChallan::where(function($q) use ($sale) {
                $q->where('sale_id', $sale->id)->orWhere('invoice_id', $sale->id);
            })
            ->where('status', 'confirmed')
            ->where(function($q) {
                $q->whereNull('remarks')->orWhere('remarks', 'not like', 'Auto-generated DC for Direct Sale%');
            })
            ->exists();
        
        if (!$hasInvoicedDCs) {
            $this->handleStockImpact($sale, 'in');
        } else {
            \Log::info("Sale #{$sale->invoice_no} has DCs. Skipping stock rollback.");
        }

        // NOTE: We intentionally do NOT delete the previous 'sale'/'sale_in' stock movements here.
        // Stock movements are an append-only audit trail. Deleting the original deduction while
        // leaving the restore (sale_in) would make the ledger non-conserving (movement sum would
        // no longer match the warehouse running balance). Each edit appends a fresh
        // restore (sale_in) + deduct (sale) pair so the trail stays truthful and balanced.

        // 2. Reverse and delete Vouchers & Journal Entries
        $journalService = app(\App\Services\JournalEntryService::class);

        // Find all VoucherMaster records related to this sale (JV and RV)
        $vouchers = \App\Models\VoucherMaster::where('remarks', 'like', "%#{$sale->invoice_no}%")->get();
        foreach ($vouchers as $voucher) {
            // Reverse account balances and delete journal entries
            $journalService->reverseEntriesForSource($voucher);

            // Delete details
            \App\Models\VoucherDetail::where('voucher_master_id', $voucher->id)->delete();

            // Delete master
            $voucher->delete();
        }

        // 3. Rollback Legacy Customer Ledger & Customer Master Balance
        $ledgerEntries = \App\Models\CustomerLedger::where('customer_id', $sale->customer_id)
            ->where('description', 'like', "%#{$sale->invoice_no}%")
            ->get();

        $totalNetImpact = 0;
        foreach ($ledgerEntries as $entry) {
            $totalNetImpact += ($entry->closing_balance - $entry->previous_balance);
            $entry->delete();
        }

        if ($totalNetImpact != 0) {
            $cust = \App\Models\Customer::find($sale->customer_id);
            if ($cust) {
                $cust->previous_balance -= $totalNetImpact;
                $cust->save();
            }
        }
    }

    public function confirmBooking($id)
    {
        $sale = Sale::findOrFail($id);

        if (!in_array($sale->sale_status, ['booked', 'draft'])) {
            return redirect()->back()->with('error', 'Only draft or booked sales can be confirmed.');
        }

        DB::beginTransaction();
        try {
            $isDraft = ($sale->sale_status === 'draft');

            // Update status to posted (which is the system-wide confirmed status)
            $sale->sale_status = 'posted';

            // Assign Invoice Number if it doesn't have one
            if (empty($sale->invoice_no)) {
                $seriesList = \App\Models\InvoiceSeries::orderBy('prefix', 'asc')->get();
                $defaultSeries = $seriesList->where('is_default', 1)->first() ?: $seriesList->first();
                $activePrefix = $defaultSeries ? $defaultSeries->prefix : 'INV';
                
                $generatedNo = \App\Models\InvoiceSeries::generateNextNo($activePrefix);
                $sale->invoice_no = $generatedNo;
                \App\Models\InvoiceSeries::incrementCounterForInvoice($generatedNo);
            }

            if ($sale->sale_type === 'quotation') {
                $sale->sale_type = 'direct_sale';
            }

            $sale->save();

            if ($sale->sale_type !== 'sales_order') {
                // 1. DEDUCT STOCK FROM WAREHOUSE
                $this->handleStockImpact($sale, 'out');

                // 2. LEGACY LEDGER: Post Invoice First (Increases Balance)
                $this->updateLedger($sale);

                // 3. PROFESSIONAL LEDGER POSTING (ENTRY 1: THE INVOICE)
                $journalService = app(\App\Services\JournalEntryService::class);
                $balanceService = app(\App\Services\BalanceService::class);

                $custForVoucher = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

                if ($custForVoucher) {
                    $balanceService->createSaleVoucher(
                        $custForVoucher,
                        $sale->total_net,
                        (string)($sale->invoice_no ?: ('INV-' . $sale->id)),
                        $sale->created_at->format('Y-m-d')
                    );
                }

                // 4. AUTO RECEIPT (ENTRY 2: THE PAYMENT)
                $transactionService = app(\App\Services\TransactionService::class);
                $transactionService->createReceiptFromSale($sale);
            }

            // Direct sales do not generate Delivery Challans.
            // Mark sale and items as delivered directly.
            if (in_array($sale->sale_type, ['direct_sale', null])) {
                $sale->delivery_status = 'delivered';
                $sale->save();
                foreach ($sale->items as $item) {
                    $item->delivered_qty = (float) ($item->total_pieces > 0 ? $item->total_pieces : $item->qty);
                    $item->save();
                }
            }

            DB::commit();

            $successMsg = $isDraft ? 'Draft confirmed and posted as sale successfully.' : 'Booking confirmed and converted to sale successfully.';
            return redirect()->back()->with('success', $successMsg);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Booking Confirmation Error: '.$e->getMessage());
            return redirect()->back()->with('error', 'Failed to confirm: '.$e->getMessage());
        }
    }

    /**
     * Fetch all invoice series and generated number
     */
    public function fetchInvoiceSeries(Request $request)
    {
        $exclude = ['PO', 'PINV', 'DC', 'DDC', 'GRN', 'DGRN', 'SR', 'PRET', 'QUO', 'SO', 'SQ', 'INVSLE'];
        $seriesList = \App\Models\InvoiceSeries::whereNotIn('prefix', $exclude)->orderByRaw("CASE WHEN prefix = 'INV' THEN 0 ELSE 1 END, is_default DESC, id ASC")->get();
        $activePrefix = $request->prefix ?: ($seriesList->where('prefix', 'INV')->first()->prefix ?? ($seriesList->first()->prefix ?? 'INV'));
        $invoiceNo = \App\Models\InvoiceSeries::generateNextNo($activePrefix);

        return response()->json([
            'series' => $seriesList,
            'active_prefix' => strtoupper($activePrefix),
            'invoice_no' => $invoiceNo
        ]);
    }

    /**
     * Create or update invoice series prefix
     */
    public function storeInvoiceSeries(Request $request)
    {
        $request->validate([
            'prefix' => 'required|string|max:20',
            'next_number' => 'required|numeric|min:1',
            'padding' => 'nullable|numeric|min:1|max:10',
        ]);

        $prefix = rtrim(strtoupper(trim($request->prefix)), '-');
        $padding = (int) ($request->padding ?: 4);
        $nextNum = (int) $request->next_number;

        $series = \App\Models\InvoiceSeries::updateOrCreate(
            ['prefix' => $prefix],
            [
                'next_number' => $nextNum,
                'padding' => $padding,
                'updated_at' => now()
            ]
        );

        $generatedNo = \App\Models\InvoiceSeries::generateNextNo($prefix);

        return response()->json([
            'success' => true,
            'message' => "Invoice Series {$prefix} saved successfully!",
            'series' => $series,
            'prefix' => $prefix,
            'invoice_no' => $generatedNo
        ]);
    }

    /**
     * Delete an invoice series prefix (if not system-protected and not having linked sales)
     */
    public function deleteInvoiceSeries(Request $request)
    {
        $prefix = strtoupper(trim($request->input('prefix')));
        if (empty($prefix)) {
            return response()->json(['success' => false, 'message' => 'Prefix is required.'], 422);
        }

        if (in_array($prefix, ['INV', 'TAX', 'CO'])) {
            return response()->json([
                'success' => false,
                'message' => "Standard system series ({$prefix}) cannot be deleted."
            ], 422);
        }

        $saleCount = \App\Models\Sale::where('invoice_no', 'LIKE', $prefix . '-%')->count();
        if ($saleCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Series {$prefix} has {$saleCount} linked sales records and cannot be deleted."
            ], 422);
        }

        \App\Models\InvoiceSeries::where('prefix', $prefix)->delete();

        return response()->json([
            'success' => true,
            'message' => "Series {$prefix} deleted successfully!"
        ]);
    }

    /**
     * AJAX endpoint to generate next invoice number for selected prefix
     */
    public function generateInvoiceNoAjax(Request $request)
    {
        $prefix = $request->prefix;
        $invoiceNo = \App\Models\InvoiceSeries::generateNextNo($prefix);
        return response()->json(['invoice_no' => $invoiceNo]);
    }

    public function convertToOrder(Request $request, $id)
    {
        if (auth()->check() && !auth()->user()->can('quotations.convert_to_so') && !auth()->user()->can('sales_orders.create')) {
            abort(403, 'Unauthorized action. You do not have permission to convert quotation to sales order.');
        }

        $sale = Sale::with('items')->findOrFail($id);

        if ($sale->sale_type !== 'quotation') {
            return redirect()->back()->with('error', 'Only quotations can be converted to sales orders.');
        }

        DB::beginTransaction();
        try {
            // Check if already converted
            $existingOrder = Sale::where('parent_quotation_id', $sale->id)->first();
            if ($existingOrder) {
                return redirect()->back()->with('error', 'This quotation has already been converted to a Sales Order.');
            }

            // Create new order by replicating the quotation
            $newOrder = $sale->replicate();
            $newOrder->uuid = null; // Clear UUID to avoid unique constraint violations
            $newOrder->sale_type = 'sales_order';
            $newOrder->delivery_status = 'pending';
            $newOrder->parent_quotation_id = $sale->id;
            
            $newOrder->invoice_no = \App\Models\InvoiceSeries::generateNextNo('SO');
            \App\Models\InvoiceSeries::incrementCounterForInvoice($newOrder->invoice_no);
            
            $newOrder->save();

            // Replicate the items
            foreach ($sale->items as $item) {
                $newItem = $item->replicate();
                $newItem->sale_id = $newOrder->id;
                $newItem->save();
            }

            DB::commit();
            return redirect()->back()->with('success', 'Quotation successfully converted to Sales Order.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Conversion Error: '.$e->getMessage());
            return redirect()->back()->with('error', 'Failed to convert: '.$e->getMessage());
        }
    }

    public function generateInvoice(Request $request, $id)
    {
        if (auth()->check() && !auth()->user()->can('sales_orders.generate_invoice')) {
            abort(403, 'Unauthorized action. You do not have permission to generate invoices for sales orders.');
        }

        $sale = Sale::findOrFail($id);

        if ($sale->sale_type !== 'sales_order') {
            return redirect()->back()->with('error', 'Only Sales Orders can generate invoices.');
        }

        if ($sale->delivery_status !== 'delivered') {
            return redirect()->back()->with('error', 'Cannot generate invoice before complete delivery.');
        }

        if ($sale->sale_status === 'posted') {
            return redirect()->back()->with('error', 'Invoice has already been generated.');
        }

        DB::beginTransaction();
        try {
            // Update status to posted (this is what triggers it being considered a full financial invoice)
            $sale->sale_status = 'posted';
            
            // Allow backdating invoice if sale_date is provided
            if ($request->filled('sale_date')) {
                $sale->created_at = \Carbon\Carbon::parse($request->sale_date)->format('Y-m-d H:i:s');
            }
            $invoiceDate = $sale->created_at ? $sale->created_at->format('Y-m-d') : now()->format('Y-m-d');

            // Assign Invoice Number according to selected prefix
            $chosenPrefix = $request->input('prefix');
            $activePrefix = !empty($chosenPrefix) ? strtoupper(trim($chosenPrefix)) : 'INV';
            
            $customInvNo = $request->input('invoice_no') ?: $request->input('Invoice_no');
            if ($customInvNo) {
                $generatedNo = \App\Models\InvoiceSeries::normalizeNumber($customInvNo, $activePrefix);
            } else {
                $generatedNo = \App\Models\InvoiceSeries::generateNextNo($activePrefix);
            }
            $sale->invoice_no = $generatedNo;
            \App\Models\InvoiceSeries::incrementCounterForInvoice($generatedNo);
            
            $sale->save();

            // Mark all delivery challans for this sale as invoiced
            DeliveryChallan::where('sale_id', $sale->id)->update([
                'is_invoiced' => 1,
                'invoice_id' => $sale->id
            ]);

            // Note: We DO NOT deduct stock here because it was already deducted during Delivery Challan confirmation!
            
            // 2. LEGACY LEDGER: Post Invoice First (Increases Balance)
            $this->updateLedger($sale);

            // 3. PROFESSIONAL LEDGER POSTING (ENTRY 1: THE INVOICE)
            $journalService = app(\App\Services\JournalEntryService::class);
            $balanceService = app(\App\Services\BalanceService::class);

            $custForVoucher = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

            if ($custForVoucher) {
                $balanceService->createSaleVoucher(
                    $custForVoucher,
                    $sale->total_net,
                    $sale->invoice_no,
                    $invoiceDate
                );
            }

            // 4. AUTO RECEIPT (ENTRY 2: THE PAYMENT)
            // Sales orders might have advance payments or pay now. Assuming they pay on invoice generation.
            $transactionService = app(\App\Services\TransactionService::class);
            $transactionService->createReceiptFromSale($sale);

            DB::commit();

            return redirect()->back()->with('success', "Invoice {$sale->invoice_no} ({$activePrefix}) generated successfully with Date: {$invoiceDate}.");
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Invoice Generation Error: '.$e->getMessage());
            return redirect()->back()->with('error', 'Failed to generate invoice: '.$e->getMessage());
        }
    }

    public function orderTrail($id)
    {
        $sale = Sale::with([
            'customer_relation',
            'items.product.unit',
            'deliveryChallans.items.product',
            'deliveryChallans.invoice',
        ])->findOrFail($id);

        $invoiceIds = $sale->deliveryChallans->pluck('invoice_id')->filter()->unique()->toArray();

        $invoices = Sale::with(['items.product', 'customer_relation'])
            ->where(function($q) use ($sale, $invoiceIds) {
                $q->where('parent_quotation_id', $sale->id);
                if (!empty($invoiceIds)) {
                    $q->orWhereIn('id', $invoiceIds);
                }
            })
            ->where('id', '!=', $sale->id)
            ->orderBy('id', 'asc')
            ->get();

        $totalOrderAmount = (float)($sale->total_net > 0 ? $sale->total_net : $sale->total_bill_amount);
        $totalInvoicedAmount = (float)$invoices->sum('total_net');
        $remainingInvoiceAmount = max(0, $totalOrderAmount - $totalInvoicedAmount);

        $totalOrderedPieces = 0;
        $totalDeliveredPieces = 0;
        foreach ($sale->items as $it) {
            $ordered = (float)($it->total_pieces > 0 ? $it->total_pieces : $it->qty);
            $delivered = (float)$it->delivered_qty;
            $totalOrderedPieces += $ordered;
            $totalDeliveredPieces += $delivered;
        }

        $deliveryPct = $totalOrderedPieces > 0 ? min(100, round(($totalDeliveredPieces / $totalOrderedPieces) * 100)) : 0;
        $invoicedPct = $totalOrderAmount > 0 ? min(100, round(($totalInvoicedAmount / $totalOrderAmount) * 100)) : 0;

        return view('admin_panel.sale.partials.order_trail_modal', compact(
            'sale',
            'invoices',
            'totalOrderAmount',
            'totalInvoicedAmount',
            'remainingInvoiceAmount',
            'totalOrderedPieces',
            'totalDeliveredPieces',
            'deliveryPct',
            'invoicedPct'
        ));
    }

    public function destroy($id)
    {
        $sale = Sale::with(['items', 'deliveryChallans.items.product'])->findOrFail($id);

        $currentUser = auth()->user();
        if ($currentUser) {
            if ($sale->sale_type === 'quotation') {
                if (!$currentUser->can('quotations.delete')) {
                    $msg = 'Unauthorized: You do not have permission to delete Quotations.';
                    return request()->ajax() || request()->wantsJson() 
                        ? response()->json(['success' => false, 'message' => $msg], 403)
                        : redirect()->back()->with('error', $msg);
                }
            } elseif ($sale->sale_type === 'sales_order') {
                if (!$currentUser->can('sales_orders.delete')) {
                    $msg = 'Unauthorized: You do not have permission to delete Sales Orders.';
                    return request()->ajax() || request()->wantsJson() 
                        ? response()->json(['success' => false, 'message' => $msg], 403)
                        : redirect()->back()->with('error', $msg);
                }
            } else {
                if (!$currentUser->can('sales.delete')) {
                    $msg = 'Unauthorized: You do not have permission to delete Sales Invoices.';
                    return request()->ajax() || request()->wantsJson() 
                        ? response()->json(['success' => false, 'message' => $msg], 403)
                        : redirect()->back()->with('error', $msg);
                }
            }
        }

        // 1. Quotation check
        if ($sale->sale_type === 'quotation') {
            $convertedOrders = Sale::with('deliveryChallans')->where('parent_quotation_id', $sale->id)->get();
            foreach ($convertedOrders as $co) {
                if ($co->sale_status === 'posted' || $co->deliveryChallans->where('is_invoiced', 1)->count() > 0) {
                    $msg = 'Cannot delete! This quotation has already been converted into an invoiced order.';
                    if (request()->ajax() || request()->wantsJson()) {
                        return response()->json(['success' => false, 'message' => $msg], 422);
                    }
                    return redirect()->back()->with('error', $msg);
                }
            }
        }

        // 2. Sales Order check
        if ($sale->sale_type === 'sales_order') {
            $hasInvoicedDc = $sale->deliveryChallans->where('is_invoiced', 1)->count() > 0;
            if ($sale->sale_status === 'posted' || $hasInvoicedDc) {
                $msg = 'Cannot delete! An invoice has already been generated for this Sales Order.';
                if (request()->ajax() || request()->wantsJson()) {
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
        }

        // 3. Direct Sale / Invoice check
        if ($sale->sale_type === 'direct_sale' || $sale->sale_type === null) {
            if ($sale->returns()->exists()) {
                $msg = 'Cannot delete! A return record exists for this Sale Invoice.';
                if (request()->ajax() || request()->wantsJson()) {
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
        }

        DB::beginTransaction();
        try {
            // If Quotation, cascade delete linked uninvoiced Sales Orders and their DCs
            if ($sale->sale_type === 'quotation') {
                $convertedOrders = Sale::with(['items', 'deliveryChallans.items.product'])->where('parent_quotation_id', $sale->id)->get();
                foreach ($convertedOrders as $co) {
                    foreach ($co->deliveryChallans as $cdc) {
                        // Rollback stock for each DC
                        foreach ($cdc->items as $dci) {
                            if ($dci->product_id) {
                                $product = $dci->product;
                                $ppb = (float) ($product && $product->pieces_per_box > 0 ? $product->pieces_per_box : 1);
                                $stock = WarehouseStock::where('warehouse_id', $dci->warehouse_id ?? 1)->where('product_id', $dci->product_id)->first();
                                if ($stock) {
                                    $stock->total_pieces += (float) ($dci->delivered_qty > 0 ? $dci->delivered_qty : $dci->boxes);
                                    $stock->quantity = $stock->total_pieces / ($ppb > 0 ? $ppb : 1);
                                    $stock->save();
                                }
                            }
                        }
                        StockMovement::where('ref_id', $cdc->id)->whereIn('ref_type', ['DELIVERY_CHALLAN', 'direct_dc', 'dc', 'DIRECT_DELIVERY_CHALLAN'])->delete();
                        $cdc->items()->delete();
                        $cdc->delete();
                    }
                    $co->items()->delete();
                    $co->delete();
                }
            }

            // If Sales Order, rollback & delete linked uninvoiced DCs and cascade delete parent Quotation
            if ($sale->sale_type === 'sales_order') {
                foreach ($sale->deliveryChallans as $sdc) {
                    foreach ($sdc->items as $sdci) {
                        if ($sdci->product_id) {
                            $product = $sdci->product;
                            $ppb = (float) ($product && $product->pieces_per_box > 0 ? $product->pieces_per_box : 1);
                            $stock = WarehouseStock::where('warehouse_id', $sdci->warehouse_id ?? 1)->where('product_id', $sdci->product_id)->first();
                            if ($stock) {
                                $stock->total_pieces += (float) ($sdci->delivered_qty > 0 ? $sdci->delivered_qty : $sdci->boxes);
                                $stock->quantity = $stock->total_pieces / ($ppb > 0 ? $ppb : 1);
                                $stock->save();
                            }
                        }
                    }
                    StockMovement::where('ref_id', $sdc->id)->whereIn('ref_type', ['DELIVERY_CHALLAN', 'direct_dc', 'dc', 'DIRECT_DELIVERY_CHALLAN'])->delete();
                    $sdc->items()->delete();
                    $sdc->delete();
                }

                if ($sale->parent_quotation_id) {
                    $parentQuo = Sale::with('items')->find($sale->parent_quotation_id);
                    if ($parentQuo) {
                        $parentQuo->items()->delete();
                        $parentQuo->delete();
                    }
                }
            }

            // If it's a posted direct sale / invoice, rollback stock & customer ledger / vouchers
            if ($sale->sale_type !== 'quotation' && ($sale->sale_status === 'posted' || $sale->sale_type === 'direct_sale' || empty($sale->sale_type))) {
                
                // 1. Rollback stock if sale was posted
                if ($sale->sale_status === 'posted') {
                    $movs = [];
                    $now = now();

                    foreach ($sale->items as $it) {
                        if ($it->product_set_id) {
                            $set = $it->productSet ?: \App\Models\ProductSet::with('items.product')->find($it->product_set_id);
                            if ($set && $set->items) {
                                $setCount = (float)($it->total_pieces > 0 ? $it->total_pieces : ($it->qty > 0 ? $it->qty : 1));
                                $targetWhId = (int)($it->warehouse_id ?: ($sale->warehouse_id ?: 1));

                                foreach ($set->items as $setItem) {
                                    $p = $setItem->product;
                                    if (!$p) continue;

                                    $pMode = $p->size_mode ?? '';
                                    $itemSetQty = (float)$setItem->quantity * $setCount;
                                    $qtyDeduct = $itemSetQty;

                                    if ($pMode === 'by_kg' || $pMode === 'by_gm') {
                                        $conv = (float)($setItem->conv_factor > 0 ? $setItem->conv_factor : 0);
                                        $wpp = (float)($setItem->weight_per_piece > 0 ? $setItem->weight_per_piece : 0);
                                        $unit = strtolower(trim($setItem->variant_unit ?? ''));

                                        if ($unit === 'gm' || $unit === 'g') {
                                            $qtyDeduct = $itemSetQty / 1000.0;
                                        } elseif (in_array($unit, ['pcs', 'pc', 'piece', 'pieces']) || ($conv > 0 && $conv != 1) || $wpp > 0) {
                                            if ($conv > 0 && $conv != 1) {
                                                $qtyDeduct = $itemSetQty * $conv;
                                            } elseif ($wpp > 0) {
                                                $qtyDeduct = $itemSetQty * ($wpp / 1000.0);
                                            }
                                        } else {
                                            $qtyDeduct = $itemSetQty;
                                        }
                                    } elseif ($pMode === 'by_meter' || $pMode === 'by_feet') {
                                        $conv = (float)($setItem->conv_factor > 0 ? $setItem->conv_factor : 1);
                                        $qtyDeduct = $itemSetQty * ($conv > 0 ? $conv : 1);
                                    }

                                    $ppb = $p->pieces_per_box > 0 ? $p->pieces_per_box : 1;
                                    $stock = WarehouseStock::where('warehouse_id', $targetWhId)->where('product_id', $p->id)->first();
                                    if ($stock) {
                                        $stock->total_pieces += $qtyDeduct;
                                        $stock->quantity = round($stock->total_pieces / $ppb, 2);
                                        $stock->save();
                                    }

                                    $movs[] = [
                                        'product_id' => $p->id,
                                        'type' => 'in',
                                        'qty' => $qtyDeduct,
                                        'ref_type' => 'SALE_DELETE',
                                        'ref_id' => $sale->id,
                                        'note' => 'Reverted on Sale Invoice deletion #' . $sale->invoice_no . ' (Set: ' . $set->name . ' x' . $setCount . ')',
                                        'created_at' => $now,
                                        'updated_at' => $now,
                                    ];
                                }
                            }
                            continue;
                        }

                        if (!empty($it->truck_consignment_item_id)) {
                            if (Schema::hasTable('truck_consignment_items')) {
                                $tItem = \App\Models\TruckConsignmentItem::with('consignment')->find($it->truck_consignment_item_id);
                                if ($tItem && optional($tItem->consignment)->status !== 'completed') {
                                    $soldRestore = (float) ($it->qty > 0 ? $it->qty : ($it->total_pieces ?: 0));
                                    $tItem->sold_qty = max(0, (float) $tItem->sold_qty - $soldRestore);
                                    $tItem->remaining_qty = max(0, (float) $tItem->loaded_qty - (float) $tItem->sold_qty - (float) $tItem->unloaded_qty);
                                    $tItem->save();
                                }
                            }
                            continue;
                        }

                        $pid = (int) $it->product_id;
                        $itemWhId = (int) ($it->warehouse_id ?: ($sale->warehouse_id ?: 1));
                        $qtyPieces = (float) ($it->total_pieces > 0 ? $it->total_pieces : $it->qty);

                        if ($pid > 0 && $qtyPieces > 0) {
                            $itBreakdown = null;
                            if (!empty($it->warehouse_breakdown)) {
                                $dec = is_array($it->warehouse_breakdown) ? $it->warehouse_breakdown : json_decode($it->warehouse_breakdown, true);
                                if (is_array($dec) && count($dec) > 0) {
                                    $itBreakdown = $dec;
                                }
                            }

                            if ($itBreakdown) {
                                $itInputQty = (float) ($it->qty > 0 ? $it->qty : ($qtyPieces > 0 ? $qtyPieces : 1));
                                $convFactor = ($qtyPieces > 0 && $itInputQty > 0) ? ($qtyPieces / $itInputQty) : 1;
                                $product = $it->product ?: Product::find($pid);
                                $ppb = (float) ($product && $product->pieces_per_box > 0 ? $product->pieces_per_box : 1);

                                foreach ($itBreakdown as $alloc) {
                                    $allocWhId = (int) ($alloc['wh_id'] ?? $alloc['warehouse_id'] ?? $itemWhId);
                                    $allocQty = (float) ($alloc['qty'] ?? 0);
                                    if ($allocWhId <= 0 || $allocQty <= 0) continue;
                                    $allocPieces = $allocQty * $convFactor;
                                    $whName = $alloc['wh_name'] ?? $alloc['warehouse_name'] ?? "Warehouse #{$allocWhId}";

                                    $movs[] = [
                                        'product_id' => $pid,
                                        'type' => 'in',
                                        'qty' => $allocPieces,
                                        'ref_type' => 'SALE_DELETE',
                                        'ref_id' => $sale->id,
                                        'note' => 'Reverted on Sale Invoice deletion #'.$sale->invoice_no.' ('.$whName.')',
                                        'created_at' => $now,
                                        'updated_at' => $now,
                                    ];

                                    $stock = WarehouseStock::where('warehouse_id', $allocWhId)->where('product_id', $pid)->first();
                                    if ($stock) {
                                        $stock->total_pieces += $allocPieces;
                                        $stock->quantity = $stock->total_pieces / ($ppb > 0 ? $ppb : 1);
                                        $stock->save();
                                    }
                                }
                            } else {
                                $movs[] = [
                                    'product_id' => $pid,
                                    'type' => 'in',
                                    'qty' => $qtyPieces,
                                    'ref_type' => 'SALE_DELETE',
                                    'ref_id' => $sale->id,
                                    'note' => 'Reverted on Sale Invoice deletion #'.$sale->invoice_no,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];

                                $product = $it->product ?: Product::find($pid);
                                $ppb = (float) ($product && $product->pieces_per_box > 0 ? $product->pieces_per_box : 1);
                                $stock = WarehouseStock::where('warehouse_id', $itemWhId)->where('product_id', $pid)->first();
                                if ($stock) {
                                    $stock->total_pieces += $qtyPieces;
                                    $stock->quantity = $stock->total_pieces / ($ppb > 0 ? $ppb : 1);
                                    $stock->save();
                                }
                            }
                        }
                    }

                    if (!empty($movs)) {
                        DB::table('stock_movements')->insert($movs);
                    }

                    // Clean up original stock movements for this sale
                    DB::table('stock_movements')->where('ref_id', $sale->id)->whereIn('ref_type', ['sale', 'direct_sale', 'sale_invoice'])->delete();
                }

                // 2. Reverse customer ledger / vouchers / journal entries
                $invNo = $sale->invoice_no;
                if (!empty($invNo)) {
                    // (a) Delete linked VoucherMaster (Invoice Journal Voucher & Auto-Receipt Vouchers)
                    $vouchers = \App\Models\VoucherMaster::where(function($q) use ($invNo) {
                        $q->where('remarks', 'like', "%#{$invNo}%")
                          ->orWhere('remarks', 'like', "%Invoice #{$invNo}%");
                    })->get();

                    foreach ($vouchers as $v) {
                        $v->journalEntries()->delete();
                        $v->details()->delete();
                        $v->delete();
                    }

                    // (b) Delete any direct JournalEntry referencing this Sale or Invoice #
                    \App\Models\JournalEntry::where(function($q) use ($sale, $invNo) {
                        $q->where(function($sq) use ($sale) {
                            $sq->where('source_type', Sale::class)->where('source_id', $sale->id);
                        })->orWhere('description', 'like', "%#{$invNo}%");
                    })->delete();

                    // (c) Delete from legacy customer_ledgers table
                    if ($sale->customer_id) {
                        \App\Models\CustomerLedger::where('customer_id', $sale->customer_id)
                            ->where(function($q) use ($invNo) {
                                $q->where('description', 'like', "%#{$invNo}%")
                                  ->orWhere('description', 'like', "%Invoice #{$invNo}%");
                            })->delete();
                    }

                    // (d) Delete from receipts_vouchers table if any
                    \App\Models\ReceiptsVoucher::where('remarks', 'like', "%#{$invNo}%")->delete();

                    // (e) Delete from customer_payments table if any
                    \App\Models\CustomerPayment::where('note', 'like', "%#{$invNo}%")->delete();

                    // (f) Re-calculate & sync Customer previous_balance in Customer master
                    if ($sale->customer_id) {
                        $customer = \App\Models\Customer::find($sale->customer_id);
                        if ($customer) {
                            $balanceService = app(\App\Services\BalanceService::class);
                            $newBal = $balanceService->getCustomerBalance($customer);
                            $customer->previous_balance = $newBal;
                            $customer->save();

                            // Also sync latest remaining CustomerLedger record closing_balance if exists
                            $latestLedger = \App\Models\CustomerLedger::where('customer_id', $sale->customer_id)->orderBy('id', 'desc')->first();
                            if ($latestLedger) {
                                $latestLedger->closing_balance = $newBal;
                                $latestLedger->save();
                            }
                        }
                    }
                }
            }

            $sale->items()->delete();
            $sale->delete();

            DB::commit();

            $typeName = ($sale->sale_type === 'quotation') ? 'Quotation' : (($sale->sale_type === 'sales_order') ? 'Sales Order' : 'Sale Invoice');
            $msg = "{$typeName} deleted successfully. Stock restored and customer ledger updated.";

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => true, 'message' => $msg]);
            }
            return redirect()->back()->with('success', $msg);
        } catch (\Exception $e) {
            DB::rollBack();
            $msg = 'Error deleting record: ' . $e->getMessage();
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 500);
            }
            return redirect()->back()->with('error', $msg);
        }
    }

    /**
     * Get Customer Advance Info for a specific Sale Invoice
     */
    public function getSaleAdvanceInfo($id)
    {
        $sale = Sale::with("customer_relation")->findOrFail($id);

        if (!$sale->customer_id) {
            return response()->json([
                "success" => false,
                "message" => "This invoice does not have a customer assigned."
            ], 422);
        }

        $customer = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

        $allSales = Sale::where("customer_id", $sale->customer_id)->get();
        $totalNet = (float) $allSales->sum("total_net");
        $totalDirectPaid = (float) $allSales->sum(function($s) {
            return (float)($s->cash ?? 0) + (float)($s->card ?? 0);
        });
        $totalAdvAdjusted = (float) $allSales->sum(function($s) {
            return (float)($s->advance_adjusted ?? 0);
        });
        $totalInvoicesDue = max(0, $totalNet - ($totalDirectPaid + $totalAdvAdjusted));

        // Fetch latest closing balance from CustomerLedger
        $lastLedger = \App\Models\CustomerLedger::where("customer_id", $sale->customer_id)
            ->orderBy("id", "desc")
            ->first();
        
        $closingBalance = $lastLedger ? (float) $lastLedger->closing_balance : (float) ($customer->previous_balance ?? 0);

        if ($closingBalance <= 0) {
            $availableAdvance = abs($closingBalance) + max(0, $totalInvoicesDue);
        } else {
            $availableAdvance = max(0, $totalInvoicesDue - $closingBalance);
        }
        $availableAdvance = round($availableAdvance, 2);

        $due = $sale->due_amount;

        $displayName = ($customer && !empty(trim($customer->name ?? ""))) 
            ? trim($customer->name) . ($customer->customer_id ? " (" . $customer->customer_id . ")" : "") 
            : ($customer->customer_id ?? "Customer #" . $sale->customer_id);

        return response()->json([
            "success" => true,
            "sale_id" => $sale->id,
            "invoice_no" => $sale->invoice_no,
            "customer_id" => $sale->customer_id,
            "customer_name" => $displayName,
            "total_net" => (float)$sale->total_net,
            "advance_already_adjusted" => (float)($sale->advance_adjusted ?? 0),
            "due_amount" => round($due, 2),
            "available_advance" => $availableAdvance,
            "can_settle" => ($availableAdvance > 0.001 && $due > 0.001),
            "max_settleable" => round(min($availableAdvance, $due), 2),
        ]);
    }

    /**
     * Settle an existing Unpaid/Partial Sale Invoice from Customer Advance
     */
    public function settleFromAdvance(Request $request, $id)
    {
        $sale = Sale::findOrFail($id);

        if (!$sale->customer_id) {
            return response()->json([
                "success" => false,
                "message" => "No customer is associated with this invoice."
            ], 422);
        }

        $customer = $sale->customer_relation ?? \App\Models\Customer::find($sale->customer_id);

        $allSales = Sale::where("customer_id", $sale->customer_id)->get();
        $totalNet = (float) $allSales->sum("total_net");
        $totalDirectPaid = (float) $allSales->sum(function($s) {
            return (float)($s->cash ?? 0) + (float)($s->card ?? 0);
        });
        $totalAdvAdjusted = (float) $allSales->sum(function($s) {
            return (float)($s->advance_adjusted ?? 0);
        });
        $totalInvoicesDue = max(0, $totalNet - ($totalDirectPaid + $totalAdvAdjusted));

        // Fetch current customer available advance
        $lastLedger = \App\Models\CustomerLedger::where("customer_id", $sale->customer_id)
            ->orderBy("id", "desc")
            ->first();
        $closingBalance = $lastLedger ? (float) $lastLedger->closing_balance : (float) ($customer->previous_balance ?? 0);

        if ($closingBalance <= 0) {
            $availableAdvance = abs($closingBalance) + max(0, $totalInvoicesDue);
        } else {
            $availableAdvance = max(0, $totalInvoicesDue - $closingBalance);
        }
        $availableAdvance = round($availableAdvance, 2);

        if ($availableAdvance <= 0.001) {
            return response()->json([
                "success" => false,
                "message" => "Customer does not have any advance balance available to adjust."
            ], 422);
        }

        $due = $sale->due_amount;
        if ($due <= 0.001) {
            return response()->json([
                "success" => false,
                "message" => "This invoice is already fully paid."
            ], 422);
        }

        $requestedAmount = $request->filled("amount") ? (float)$request->input("amount") : $due;
        if ($requestedAmount <= 0) {
            return response()->json([
                "success" => false,
                "message" => "Settlement amount must be greater than zero."
            ], 422);
        }

        $settleAmount = min($requestedAmount, $availableAdvance, $due);
        $settleAmount = round($settleAmount, 2);

        if ($settleAmount <= 0) {
            return response()->json([
                "success" => false,
                "message" => "Invalid settlement amount."
            ], 422);
        }

        // Increment sale advance_adjusted
        $sale->advance_adjusted = round((float)($sale->advance_adjusted ?? 0) + $settleAmount, 2);
        
        $note = "Settled Rs. " . number_format($settleAmount, 2) . " from Customer Advance on " . now()->format("d M Y, h:i A");
        if (!empty($sale->advance_settlement_note)) {
            $sale->advance_settlement_note .= " | " . $note;
        } else {
            $sale->advance_settlement_note = $note;
        }

        $sale->save();

        return response()->json([
            "success" => true,
            "message" => "Rs. " . number_format($settleAmount, 2) . " successfully settled from Customer Advance for Invoice #" . $sale->invoice_no . "!",
            "sale_id" => $sale->id,
            "invoice_no" => $sale->invoice_no,
            "advance_adjusted" => (float)$sale->advance_adjusted,
            "due_amount" => round($sale->due_amount, 2),
            "is_fully_paid" => ($sale->due_amount <= 0.001)
        ]);
    }


    public function uploadAttachment(Request $request, $id)
    {
        $request->validate([
            'attachment' => 'required|file|mimes:jpeg,png,jpg,gif,svg,pdf,doc,docx,xlsx,xls,txt|max:20480',
        ]);

        $sale = Sale::findOrFail($id);

        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9_\.-]/', '_', $file->getClientOriginalName());

            $publicDest = public_path('uploads/attachments');
            if (!file_exists($publicDest)) {
                @mkdir($publicDest, 0777, true);
            }
            $file->move($publicDest, $filename);

            $rootDest = base_path('uploads/attachments');
            if ($rootDest !== $publicDest && file_exists(base_path('uploads'))) {
                if (!file_exists($rootDest)) {
                    @mkdir($rootDest, 0777, true);
                }
                @copy($publicDest . '/' . $filename, $rootDest . '/' . $filename);
            }

            $sale->attachment = $filename;
            $sale->save();

            return response()->json([
                'success' => true,
                'message' => 'Attachment uploaded successfully!',
                'attachment' => $filename,
                'attachment_url' => asset('uploads/attachments/' . $filename),
            ]);
        }

        return response()->json(['success' => false, 'message' => 'No file provided.'], 400);
    }
}
