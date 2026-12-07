<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\InvoiceSeries;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\TruckConsignment;
use App\Models\TruckConsignmentItem;
use App\Models\Vendor;
use App\Models\VendorLedger;
use App\Models\VoucherDetail;
use App\Models\VoucherMaster;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\BalanceService;
use App\Services\TransactionService;
use App\Services\VoucherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TruckPurchaseController extends Controller
{
    /**
     * Display listing of all Truck Consignments
     */
    public function index(Request $request)
    {
        $query = TruckConsignment::with(['warehouse', 'purchases.vendor', 'items.product', 'items.vendor', 'sales'])
            ->withCount(['purchases', 'sales']);

        if ($request->filled('truck_no')) {
            $query->where('truck_no', 'like', '%' . $request->truck_no . '%');
        }

        if ($request->filled('driver_name')) {
            $query->where('driver_name', 'like', '%' . $request->driver_name . '%');
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('arrival_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('arrival_date', '<=', $request->date_to);
        }

        $consignments = $query->orderByDesc('arrival_date')
            ->orderByDesc('id')
            ->paginate(15);

        $totalSales = (float) Sale::whereNotNull('truck_consignment_id')->sum('total_net');
        $soldCost = (float) TruckConsignmentItem::selectRaw('SUM(sold_qty * purchase_price) as total_cogs')->value('total_cogs');
        $totalProfit = $totalSales - $soldCost;

        $stats = [
            'total_consignments' => TruckConsignment::count(),
            'in_transit'         => TruckConsignment::where('status', 'in_transit')->count(),
            'completed'          => TruckConsignment::where('status', 'completed')->count(),
            'remaining_units'    => (float) TruckConsignmentItem::whereHas('consignment', function ($q) {
                $q->where('status', 'in_transit');
            })->sum('remaining_qty'),
            'total_sales'        => $totalSales,
            'total_profit'       => $totalProfit,
        ];

        return view('admin_panel.purchase.truck.index', compact('consignments', 'stats'));
    }

    /**
     * Show form for Multi-Vendor Truck Purchase (Initial Truck Load)
     */
    public function create()
    {
        $vendors = Vendor::orderBy('name')->get();
        $warehouses = Warehouse::orderByRaw("id = 1 DESC, id ASC")->get();
        $products = Product::with('unit')
            ->select('id', 'item_name', 'item_code', 'purchase_price_per_piece', 'pieces_per_box', 'size_mode', 'unit_id')
            ->where('is_active', true)
            ->orderBy('item_name')
            ->get();

        $nextConsignmentNo = TruckConsignment::generateNextConsignmentNo();

        $savedTrucks = TruckConsignment::select('id', 'truck_no', 'driver_name', 'driver_phone', 'transporter_name')
            ->whereNotNull('truck_no')
            ->where('truck_no', '!=', '')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->unique('truck_no')
            ->take(50)
            ->values();

        return view('admin_panel.purchase.truck.create', compact(
            'vendors',
            'warehouses',
            'products',
            'nextConsignmentNo',
            'savedTrucks'
        ));
    }

    /**
     * Helper to parse cartons & loose pieces
     */
    public static function parseCartonQty($qty)
    {
        $qtyStr = (string) $qty;
        if (is_numeric($qtyStr)) {
            $qtyStr = rtrim(rtrim(sprintf('%.6f', (float) $qtyStr), '0'), '.');
        }
        $qtyStr = trim($qtyStr);
        if (str_starts_with($qtyStr, '.')) {
            $qtyStr = '0' . $qtyStr;
        }
        if (strpos($qtyStr, '.') !== false) {
            $parts = explode('.', $qtyStr);
            $boxes = (int) ($parts[0] ?? 0);
            $loose = (int) ($parts[1] ?? 0);
        } else {
            $boxes = (int) ($qtyStr ?: 0);
            $loose = 0;
        }
        return [$boxes, $loose];
    }

    /**
     * Upsert warehouse stocks
     */
    private function upsertStocks(int $productId, float $qtyPiecesDelta, int $warehouseId): void
    {
        $stock = WarehouseStock::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        $product = Product::find($productId);
        $ppb = ($product && $product->pieces_per_box > 0) ? (float) $product->pieces_per_box : 1.0;

        if ($stock) {
            $stock->total_pieces += $qtyPiecesDelta;
            $stock->quantity = $stock->total_pieces / $ppb;
            $stock->save();
        } else {
            WarehouseStock::create([
                'warehouse_id' => $warehouseId,
                'product_id'   => $productId,
                'total_pieces' => $qtyPiecesDelta,
                'quantity'     => $qtyPiecesDelta / $ppb,
            ]);
        }
    }

    /**
     * Store Multi-Vendor Truck Purchase (Initial Loading)
     */
    public function store(Request $request)
    {
        $request->validate([
            'truck_no'     => 'required|string|max:100',
            'arrival_date' => 'required|date',
            'warehouse_id' => 'required|exists:warehouses,id',
            'vendors'      => 'required|array|min:1',
            'vendors.*.vendor_id' => 'required|exists:vendors,id',
            'vendors.*.items'     => 'required|array|min:1',
            'vendors.*.items.*.product_id' => 'required|exists:products,id',
            'vendors.*.items.*.qty'        => 'required|numeric|min:0.001',
            'vendors.*.items.*.price'      => 'required|numeric|min:0',
        ]);

        try {
            $consignment = DB::transaction(function () use ($request) {
                // 1. Create Consignment Header with status: 'in_transit'
                $consignmentNo = $request->consignment_no ?: TruckConsignment::generateNextConsignmentNo();
                
                while (TruckConsignment::where('consignment_no', $consignmentNo)->exists()) {
                    $prefix = 'TRK-' . date('Ym') . '-';
                    $rand = str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
                    $consignmentNo = $prefix . $rand;
                }

                $truckNo = trim($request->truck_no);
                $driverName = trim($request->driver_name ?? '');
                $driverPhone = trim($request->driver_phone ?? '');
                $transporterName = trim($request->transporter_name ?? '');
                $biltyNo = trim($request->bilty_no ?? '');
                $warehouseId = (int) $request->warehouse_id;
                $arrivalDate = $request->arrival_date ?: now()->toDateString();
                $totalFreight = (float) ($request->total_freight ?? 0);

                $consignment = TruckConsignment::create([
                    'consignment_no'   => $consignmentNo,
                    'truck_no'         => $truckNo,
                    'driver_name'      => $driverName,
                    'driver_phone'     => $driverPhone,
                    'transporter_name' => $transporterName,
                    'bilty_no'         => $biltyNo,
                    'warehouse_id'     => $warehouseId,
                    'arrival_date'     => $arrivalDate,
                    'total_freight'    => $totalFreight,
                    'status'           => 'in_transit', // Loaded & on route for direct deliveries
                    'remarks'          => $request->remarks,
                    'created_by'       => Auth::id() ?? 1,
                ]);

                // 2. Process each Vendor Block
                $vendorBlocks = (array) $request->input('vendors', []);
                $transactionService = app(TransactionService::class);
                $headerMeta = [
                    'truck_no'         => $truckNo,
                    'driver_name'      => $driverName,
                    'driver_phone'     => $driverPhone,
                    'transporter_name' => $transporterName,
                    'bilty_no'         => $biltyNo,
                    'warehouse_id'     => $warehouseId,
                    'arrival_date'     => $arrivalDate,
                ];

                $affectedVendorIds = [];
                $fallbackDeltas = [];
                foreach ($vendorBlocks as $vData) {
                    $result = $this->createVendorPurchaseBlock($consignment, (array) $vData, $headerMeta, $transactionService);
                    if (!$result) {
                        continue;
                    }
                    $affectedVendorIds[] = $result['vendor_id'];
                    if (!$result['voucher_synced']) {
                        $fallbackDeltas[$result['vendor_id']] = ($fallbackDeltas[$result['vendor_id']] ?? 0) + $result['net_amount'];
                    }
                }

                $this->syncVendorLedgers($affectedVendorIds, $fallbackDeltas);

                return $consignment;
            });

            if ($request->ajax()) {
                return response()->json([
                    'success'      => true,
                    'message'      => "Truck Consignment #{$consignment->consignment_no} loaded and registered in transit!",
                    'redirect_url' => route('truck-purchase.show', $consignment->id),
                ]);
            }

            return redirect()->route('truck-purchase.show', $consignment->id)
                ->with('success', "Truck Consignment #{$consignment->consignment_no} loaded successfully! You can now make direct sales from this truck on route.");

        } catch (\Throwable $e) {
            Log::error("Truck Purchase Store Error: " . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error saving truck purchase: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()->with('error', 'Error: ' . $e->getMessage());
        }
    }

    /**
     * Show Form to Edit a Truck Consignment & its Vendor Purchases
     */
    public function edit($id)
    {
        $consignment = TruckConsignment::with([
            'warehouse',
            'purchases.vendor',
            'purchases.items.product',
            'purchases.returns',
            'items.product',
            'items.vendor',
        ])->findOrFail($id);

        $vendors = Vendor::orderBy('name')->get();
        $warehouses = Warehouse::orderByRaw("id = 1 DESC, id ASC")->get();
        $products = Product::with('unit')
            ->select('id', 'item_name', 'item_code', 'purchase_price_per_piece', 'pieces_per_box', 'size_mode', 'unit_id')
            ->where('is_active', true)
            ->orderBy('item_name')
            ->get();

        // Keep any inactive product already referenced on this consignment selectable
        $existingProductIds = $consignment->items->pluck('product_id')
            ->merge($consignment->purchases->flatMap(fn ($p) => $p->items->pluck('product_id')))
            ->unique()
            ->filter()
            ->values()
            ->all();
        $missingProductIds = array_diff($existingProductIds, $products->pluck('id')->all());
        if (!empty($missingProductIds)) {
            $extraProducts = Product::with('unit')
                ->select('id', 'item_name', 'item_code', 'purchase_price_per_piece', 'pieces_per_box', 'size_mode', 'unit_id')
                ->whereIn('id', $missingProductIds)
                ->get();
            $products = $products->concat($extraProducts)->sortBy('item_name')->values();
        }

        $savedTrucks = TruckConsignment::select('id', 'truck_no', 'driver_name', 'driver_phone', 'transporter_name')
            ->whereNotNull('truck_no')
            ->where('truck_no', '!=', '')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->unique('truck_no')
            ->take(50)
            ->values();

        // Group TruckConsignmentItem rows by purchase_id -> product_id in creation order
        $tItemPools = [];
        foreach ($consignment->items->sortBy('id') as $tItem) {
            $pKey = $tItem->purchase_id ?: ('v_' . $tItem->vendor_id);
            $tItemPools[$pKey][$tItem->product_id][] = $tItem;
        }

        $existingVendorBlocks = [];
        foreach ($consignment->purchases->sortBy('id') as $purchase) {
            $rows = [];
            foreach ($purchase->items->sortBy('id') as $pItem) {
                $tItem = null;
                if (!empty($tItemPools[$purchase->id][$pItem->product_id])) {
                    $tItem = array_shift($tItemPools[$purchase->id][$pItem->product_id]);
                } elseif (!empty($tItemPools['v_' . $purchase->vendor_id][$pItem->product_id])) {
                    $tItem = array_shift($tItemPools['v_' . $purchase->vendor_id][$pItem->product_id]);
                }

                $rows[] = [
                    't_item_id'     => $tItem ? $tItem->id : null,
                    'product_id'    => (int) $pItem->product_id,
                    'unit'          => $pItem->unit ?: ($tItem->unit ?? 'Pcs'),
                    'boxes_qty'     => (float) ($pItem->boxes_qty ?? 0) > 0 ? (int) $pItem->boxes_qty : '',
                    'loose_qty'     => (float) ($pItem->loose_qty ?? 0) > 0 ? (int) $pItem->loose_qty : '',
                    'qty'           => (float) $pItem->qty,
                    'price'         => (float) $pItem->price,
                    'item_discount' => (float) ($pItem->item_discount ?? 0),
                    'sold_qty'      => $tItem ? (float) $tItem->sold_qty : 0.0,
                    'unloaded_qty'  => $tItem ? (float) $tItem->unloaded_qty : 0.0,
                    'remaining_qty' => $tItem ? (float) $tItem->remaining_qty : (float) $pItem->qty,
                ];
            }

            $hasLockedStock = collect($rows)->contains(fn ($r) => ($r['sold_qty'] > 0 || $r['unloaded_qty'] > 0));
            $hasPaymentsOrReturns = ((float) $purchase->paid_amount > 0)
                || ((float) $purchase->advance_adjusted > 0)
                || $purchase->returns->isNotEmpty();

            $existingVendorBlocks[] = [
                'purchase_id'      => $purchase->id,
                'invoice_no'       => $purchase->invoice_no,
                'vendor_id'        => (int) $purchase->vendor_id,
                'vendor_bill_no'   => $purchase->vendor_bill_no ?? '',
                'discount'         => (float) ($purchase->discount ?? 0),
                'freight_share'    => (float) ($purchase->shipping_charges ?? 0),
                'paid_amount'      => (float) ($purchase->paid_amount ?? 0),
                'is_vendor_locked' => $hasLockedStock || $hasPaymentsOrReturns,
                'lock_reason'      => $hasPaymentsOrReturns
                    ? 'Payment or return exists on this vendor bill'
                    : ($hasLockedStock ? 'Stock from this vendor has already been sold or unloaded' : ''),
                'items'            => $rows,
            ];
        }

        return view('admin_panel.purchase.truck.edit', compact(
            'consignment',
            'vendors',
            'warehouses',
            'products',
            'savedTrucks',
            'existingVendorBlocks'
        ));
    }

    /**
     * Update an existing Truck Consignment, its Vendor Bills, Stock Tracking & Vouchers
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'truck_no'                     => 'required|string|max:100',
            'arrival_date'                 => 'required|date',
            'warehouse_id'                 => 'required|exists:warehouses,id',
            'vendors'                      => 'required|array|min:1',
            'vendors.*.vendor_id'          => 'required|exists:vendors,id',
            'vendors.*.items'              => 'required|array|min:1',
            'vendors.*.items.*.product_id' => 'required|exists:products,id',
            'vendors.*.items.*.qty'        => 'required|numeric|min:0.001',
            'vendors.*.items.*.price'      => 'required|numeric|min:0',
        ]);

        try {
            $consignment = DB::transaction(function () use ($request, $id) {
                $consignment = TruckConsignment::with(['purchases.items', 'purchases.returns', 'items.product'])
                    ->lockForUpdate()
                    ->findOrFail($id);

                $isCompleted = ($consignment->status === 'completed');

                $truckNo = trim($request->truck_no);
                $driverName = trim($request->driver_name ?? '');
                $driverPhone = trim($request->driver_phone ?? '');
                $transporterName = trim($request->transporter_name ?? '');
                $biltyNo = trim($request->bilty_no ?? '');
                $warehouseId = $isCompleted ? (int) $consignment->warehouse_id : (int) $request->warehouse_id;
                $arrivalDate = $request->arrival_date ?: ($consignment->arrival_date?->format('Y-m-d') ?? now()->toDateString());
                $totalFreight = (float) ($request->total_freight ?? 0);

                $consignment->update([
                    'truck_no'         => $truckNo,
                    'driver_name'      => $driverName,
                    'driver_phone'     => $driverPhone,
                    'transporter_name' => $transporterName,
                    'bilty_no'         => $biltyNo,
                    'warehouse_id'     => $warehouseId,
                    'arrival_date'     => $arrivalDate,
                    'total_freight'    => $totalFreight,
                    'remarks'          => $request->remarks,
                ]);

                $headerMeta = [
                    'truck_no'         => $truckNo,
                    'driver_name'      => $driverName,
                    'driver_phone'     => $driverPhone,
                    'transporter_name' => $transporterName,
                    'bilty_no'         => $biltyNo,
                    'warehouse_id'     => $warehouseId,
                    'arrival_date'     => $arrivalDate,
                ];

                $existingPurchases = $consignment->purchases->keyBy('id');
                $existingTruckItems = $consignment->items->keyBy('id');
                $transactionService = app(TransactionService::class);

                $submittedPurchaseIds = [];
                $submittedTruckItemIds = [];
                $affectedVendorIds = [];
                $fallbackDeltas = [];

                foreach ((array) $request->input('vendors', []) as $vData) {
                    $vData = (array) $vData;
                    $purchaseId = !empty($vData['purchase_id']) ? (int) $vData['purchase_id'] : null;
                    $vendorId = (int) ($vData['vendor_id'] ?? 0);
                    $itemsData = array_values(array_filter((array) ($vData['items'] ?? []), function ($row) {
                        return !empty($row['product_id']) && (float) ($row['qty'] ?? 0) > 0;
                    }));

                    if (!$vendorId || empty($itemsData)) {
                        throw new \Exception('Har vendor section mein vendor aur kam az kam aik valid product zaroori hai.');
                    }

                    $affectedVendorIds[] = $vendorId;

                    if (!$purchaseId || !$existingPurchases->has($purchaseId)) {
                        if ($isCompleted) {
                            throw new \Exception('Completed/Unloaded truck mein naya vendor shamil nahi kiya ja sakta.');
                        }
                        $created = $this->createVendorPurchaseBlock($consignment, $vData, $headerMeta, $transactionService);
                        if ($created) {
                            $submittedPurchaseIds[] = $created['purchase']->id;
                            $submittedTruckItemIds = array_merge($submittedTruckItemIds, $created['truck_item_ids']);
                            if (!$created['voucher_synced']) {
                                $fallbackDeltas[$vendorId] = ($fallbackDeltas[$vendorId] ?? 0) + $created['net_amount'];
                            }
                        }
                        continue;
                    }

                    // Update existing Purchase block
                    $purchase = $existingPurchases->get($purchaseId);
                    $submittedPurchaseIds[] = $purchase->id;
                    $oldVendorId = (int) $purchase->vendor_id;
                    $oldNetAmount = (float) $purchase->net_amount;
                    $affectedVendorIds[] = $oldVendorId;

                    $purchaseTruckItems = $existingTruckItems->where('purchase_id', $purchase->id);
                    $hasLockedPurchaseStock = $purchaseTruckItems->contains(function ($ti) {
                        return (float) $ti->sold_qty > 0 || (float) $ti->unloaded_qty > 0;
                    });
                    $hasPaymentsOrReturns = ((float) $purchase->paid_amount > 0)
                        || ((float) $purchase->advance_adjusted > 0)
                        || $purchase->returns->isNotEmpty();

                    if ($vendorId !== $oldVendorId && ($hasLockedPurchaseStock || $hasPaymentsOrReturns)) {
                        throw new \Exception("Bill #{$purchase->invoice_no} ka vendor tabdeel nahi ho sakta kyunke is par sale, unload, payment ya return darj ho chuki hai.");
                    }

                    $vendorBillNo = trim($vData['vendor_bill_no'] ?? '');
                    $vendorDiscount = (float) ($vData['discount'] ?? 0);
                    $freightShare = (float) ($vData['freight_share'] ?? 0);
                    $vendorNotes = trim($vData['notes'] ?? '');
                    $resolvedNote = $vendorNotes ?: (
                        (!$purchase->note || str_starts_with($purchase->note, 'Loaded on Truck #'))
                            ? "Loaded on Truck #{$truckNo} (Consignment: {$consignment->consignment_no})"
                            : $purchase->note
                    );

                    // Replace PurchaseItems while updating or creating TruckConsignmentItems cleanly
                    $purchase->items()->delete();
                    $subtotal = 0;

                    foreach ($itemsData as $itemRow) {
                        $tItemId = !empty($itemRow['t_item_id']) ? (int) $itemRow['t_item_id'] : null;
                        $productId = (int) ($itemRow['product_id'] ?? 0);
                        $qty = (float) ($itemRow['qty'] ?? 0);
                        $price = (float) ($itemRow['price'] ?? 0);
                        $itemDiscount = (float) ($itemRow['item_discount'] ?? 0);
                        $unit = trim($itemRow['unit'] ?? 'Pcs');

                        $product = Product::findOrFail($productId);
                        $ppb = ($product->pieces_per_box > 0) ? (float) $product->pieces_per_box : 1.0;
                        $sizeMode = $product->size_mode ?? 'default';
                        $boxesQty = (float) ($itemRow['boxes_qty'] ?? 0);
                        $looseQty = (float) ($itemRow['loose_qty'] ?? 0);

                        $lineTotal = max(0, ($qty * $price) - $itemDiscount);
                        $subtotal += $lineTotal;

                        PurchaseItem::create([
                            'purchase_id'    => $purchase->id,
                            'product_id'     => $productId,
                            'warehouse_id'   => $warehouseId,
                            'qty'            => $qty,
                            'received_qty'   => $qty,
                            'price'          => $price,
                            'unit'           => $unit,
                            'item_discount'  => $itemDiscount,
                            'line_total'     => $lineTotal,
                            'boxes_qty'      => $boxesQty,
                            'loose_qty'      => $looseQty,
                            'pieces_per_box' => $ppb,
                            'size_mode'      => $sizeMode,
                        ]);

                        if ($tItemId && $existingTruckItems->has($tItemId)) {
                            $tItem = $existingTruckItems->get($tItemId);
                            $submittedTruckItemIds[] = $tItem->id;

                            $soldQty = (float) $tItem->sold_qty;
                            $unloadedQty = (float) $tItem->unloaded_qty;
                            $lockedQty = $soldQty + $unloadedQty;

                            if ($lockedQty > 0 && (int) $tItem->product_id !== $productId) {
                                throw new \Exception("Product '" . ($tItem->product->item_name ?? "#{$tItem->product_id}") . "' tabdeel nahi ho sakta kyunke {$lockedQty} unit(s) sale ya unload ho chuki hain.");
                            }
                            if ($isCompleted && abs($qty - (float) $tItem->loaded_qty) > 0.0001) {
                                throw new \Exception("Completed/Unloaded truck par loaded quantity tabdeel nahi ho sakti. Sirf rate, discount ya truck details edit karein.");
                            }
                            if ($qty + 0.0001 < $lockedQty) {
                                throw new \Exception("Product '{$product->item_name}' ki quantity {$qty} nahi ho sakti kyunke {$lockedQty} unit(s) pehle hi sale ya unload ho chuki hain.");
                            }

                            $tItem->update([
                                'purchase_id'    => $purchase->id,
                                'vendor_id'      => $vendorId,
                                'product_id'     => $productId,
                                'unit'           => $unit,
                                'loaded_qty'     => $qty,
                                'purchase_price' => $price,
                                'remaining_qty'  => max(0, $qty - $lockedQty),
                            ]);

                            // Keep direct route sales COGS synced if purchase rate changed
                            SaleItem::where('truck_consignment_item_id', $tItem->id)
                                ->update([
                                    'purchase_price' => $price,
                                    'vendor_id'      => $vendorId,
                                ]);

                            $this->syncProductPurchasePrice($productId, $price, $unit);
                        } else {
                            if ($isCompleted) {
                                throw new \Exception("Completed/Unloaded truck mein naya product '{$product->item_name}' shamil nahi kiya ja sakta.");
                            }
                            $newTItem = TruckConsignmentItem::create([
                                'truck_consignment_id' => $consignment->id,
                                'purchase_id'          => $purchase->id,
                                'vendor_id'            => $vendorId,
                                'product_id'           => $productId,
                                'unit'                 => $unit,
                                'loaded_qty'           => $qty,
                                'purchase_price'       => $price,
                                'sold_qty'             => 0,
                                'unloaded_qty'         => 0,
                                'remaining_qty'        => $qty,
                            ]);
                            $submittedTruckItemIds[] = $newTItem->id;
                            $this->syncProductPurchasePrice($productId, $price, $unit);
                        }
                    }

                    $netAmount = max(0, $subtotal - $vendorDiscount + $freightShare);
                    $alreadySettled = (float) $purchase->paid_amount + (float) $purchase->advance_adjusted;
                    if ($netAmount + 0.01 < $alreadySettled) {
                        throw new \Exception("Vendor Bill #{$purchase->invoice_no} ka net total (Rs. " . number_format($netAmount, 2) . ") pehle se ada shuda raqam (Rs. " . number_format($alreadySettled, 2) . ") se kam nahi ho sakta.");
                    }

                    $purchase->update([
                        'warehouse_id'     => $warehouseId,
                        'vendor_id'        => $vendorId,
                        'purchase_date'    => $arrivalDate,
                        'vendor_bill_no'   => $vendorBillNo,
                        'truck_no'         => $truckNo,
                        'driver_name'      => $driverName,
                        'driver_phone'     => $driverPhone,
                        'transporter_name' => $transporterName,
                        'bilty_no'         => $biltyNo,
                        'shipping_charges' => $freightShare,
                        'discount'         => $vendorDiscount,
                        'note'             => $resolvedNote,
                        'subtotal'         => $subtotal,
                        'net_amount'       => $netAmount,
                        'due_amount'       => max(0, $netAmount - $alreadySettled),
                    ]);

                    $voucherSynced = $this->syncPurchaseVoucher($purchase);
                    if (!$voucherSynced) {
                        if ($oldVendorId !== $vendorId) {
                            $fallbackDeltas[$oldVendorId] = ($fallbackDeltas[$oldVendorId] ?? 0) - $oldNetAmount;
                            $fallbackDeltas[$vendorId] = ($fallbackDeltas[$vendorId] ?? 0) + $netAmount;
                        } else {
                            $fallbackDeltas[$vendorId] = ($fallbackDeltas[$vendorId] ?? 0) + ($netAmount - $oldNetAmount);
                        }
                    }
                }

                // 3. Remove TruckConsignmentItems omitted during edit (only if unsold/non-unloaded)
                foreach ($existingTruckItems as $oldItem) {
                    if (in_array($oldItem->id, $submittedTruckItemIds, true)) {
                        continue;
                    }
                    if ((float) $oldItem->sold_qty > 0 || (float) $oldItem->unloaded_qty > 0) {
                        $pName = $oldItem->product->item_name ?? ('Product #' . $oldItem->product_id);
                        throw new \Exception("Product '{$pName}' delete nahi ho sakta kyunke is mein se stock sale ya unload ho chuka hai.");
                    }
                    $oldItem->delete();
                }

                // 4. Remove Purchase bills omitted during edit
                foreach ($existingPurchases as $oldPurchase) {
                    if (in_array($oldPurchase->id, $submittedPurchaseIds, true)) {
                        continue;
                    }
                    if ($oldPurchase->returns->isNotEmpty()) {
                        throw new \Exception("Vendor Bill #{$oldPurchase->invoice_no} delete nahi ho sakta kyunke is par purchase returns darj hain.");
                    }
                    if ((float) $oldPurchase->paid_amount > 0 || (float) $oldPurchase->advance_adjusted > 0) {
                        throw new \Exception("Vendor Bill #{$oldPurchase->invoice_no} delete nahi ho sakta kyunke is bill ki payment darj ho chuki hai.");
                    }

                    $affectedVendorIds[] = (int) $oldPurchase->vendor_id;
                    $voucherDeleted = $this->deletePurchaseVoucher($oldPurchase);
                    if (!$voucherDeleted) {
                        $fallbackDeltas[(int) $oldPurchase->vendor_id] = ($fallbackDeltas[(int) $oldPurchase->vendor_id] ?? 0) - (float) $oldPurchase->net_amount;
                    }

                    $oldPurchase->items()->delete();
                    $oldPurchase->delete();
                }

                // 5. Synchronize affected Vendor Ledgers
                $this->syncVendorLedgers($affectedVendorIds, $fallbackDeltas);

                return $consignment;
            });

            if ($request->ajax()) {
                return response()->json([
                    'success'      => true,
                    'message'      => "Truck Consignment #{$consignment->consignment_no} updated successfully!",
                    'redirect_url' => route('truck-purchase.show', $consignment->id),
                ]);
            }

            return redirect()->route('truck-purchase.show', $consignment->id)
                ->with('success', "Truck Consignment #{$consignment->consignment_no} successfully update ho gaya!");

        } catch (\Throwable $e) {
            Log::error("Truck Purchase Update Error: " . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * Create a vendor Purchase bill, PurchaseItems, TruckConsignmentItems and Voucher
     */
    private function createVendorPurchaseBlock(TruckConsignment $consignment, array $vData, array $headerMeta, TransactionService $transactionService): ?array
    {
        $vendorId = (int) ($vData['vendor_id'] ?? 0);
        $itemsData = (array) ($vData['items'] ?? []);

        if (!$vendorId || empty($itemsData)) {
            return null;
        }

        $invoiceNo = InvoiceSeries::generateNextNo('PINV');
        while (Purchase::where('invoice_no', $invoiceNo)->exists()) {
            InvoiceSeries::incrementCounterForInvoice($invoiceNo);
            $invoiceNo = InvoiceSeries::generateNextNo('PINV');
        }
        InvoiceSeries::incrementCounterForInvoice($invoiceNo);

        $vendorBillNo = trim($vData['vendor_bill_no'] ?? '');
        $vendorDiscount = (float) ($vData['discount'] ?? 0);
        $freightShare = (float) ($vData['freight_share'] ?? 0);
        $vendorNotes = trim($vData['notes'] ?? '');

        $purchase = Purchase::create([
            'purchase_type'        => 'direct_purchase',
            'purchase_status'      => 'posted',
            'status_purchase'      => 'approved',
            'receiving_status'     => 'received',
            'branch_id'            => 1,
            'warehouse_id'         => $headerMeta['warehouse_id'],
            'vendor_id'            => $vendorId,
            'purchase_date'        => $headerMeta['arrival_date'],
            'credit_days'          => 0,
            'invoice_no'           => $invoiceNo,
            'purchase_prefix'      => 'PINV',
            'vendor_bill_no'       => $vendorBillNo,
            'truck_consignment_id' => $consignment->id,
            'truck_no'             => $headerMeta['truck_no'],
            'driver_name'          => $headerMeta['driver_name'],
            'driver_phone'         => $headerMeta['driver_phone'],
            'transporter_name'     => $headerMeta['transporter_name'],
            'bilty_no'             => $headerMeta['bilty_no'],
            'shipping_charges'     => $freightShare,
            'discount'             => $vendorDiscount,
            'note'                 => $vendorNotes ?: "Loaded on Truck #{$headerMeta['truck_no']} (Consignment: {$consignment->consignment_no})",
            'subtotal'             => 0,
            'extra_cost'           => 0,
            'net_amount'           => 0,
            'paid_amount'          => 0,
            'due_amount'           => 0,
        ]);

        $subtotal = 0;
        $truckItemIds = [];

        foreach ($itemsData as $itemRow) {
            $productId = (int) ($itemRow['product_id'] ?? 0);
            $qty = (float) ($itemRow['qty'] ?? 0);
            $price = (float) ($itemRow['price'] ?? 0);
            $itemDiscount = (float) ($itemRow['item_discount'] ?? 0);
            $unit = trim($itemRow['unit'] ?? 'Pcs');

            if (!$productId || $qty <= 0) {
                continue;
            }

            $product = Product::find($productId);
            $ppb = ($product && $product->pieces_per_box > 0) ? (float) $product->pieces_per_box : 1.0;
            $sizeMode = $product->size_mode ?? 'default';

            $boxesQty = (float) ($itemRow['boxes_qty'] ?? 0);
            $looseQty = (float) ($itemRow['loose_qty'] ?? 0);

            $lineTotal = max(0, ($qty * $price) - $itemDiscount);
            $subtotal += $lineTotal;

            PurchaseItem::create([
                'purchase_id'    => $purchase->id,
                'product_id'     => $productId,
                'warehouse_id'   => $headerMeta['warehouse_id'],
                'qty'            => $qty,
                'received_qty'   => $qty,
                'price'          => $price,
                'unit'           => $unit,
                'item_discount'  => $itemDiscount,
                'line_total'     => $lineTotal,
                'boxes_qty'      => $boxesQty,
                'loose_qty'      => $looseQty,
                'pieces_per_box' => $ppb,
                'size_mode'      => $sizeMode,
            ]);

            $tItem = TruckConsignmentItem::create([
                'truck_consignment_id' => $consignment->id,
                'purchase_id'          => $purchase->id,
                'vendor_id'            => $vendorId,
                'product_id'           => $productId,
                'unit'                 => $unit,
                'loaded_qty'           => $qty,
                'purchase_price'       => $price,
                'sold_qty'             => 0,
                'unloaded_qty'         => 0,
                'remaining_qty'        => $qty,
            ]);
            $truckItemIds[] = $tItem->id;
            $this->syncProductPurchasePrice($productId, $price, $unit);
        }

        $netAmount = max(0, $subtotal - $vendorDiscount + $freightShare);
        $purchase->update([
            'subtotal'   => $subtotal,
            'net_amount' => $netAmount,
            'due_amount' => $netAmount,
        ]);

        $voucherSynced = false;
        try {
            $transactionService->createPurchaseVoucher($purchase);
            $voucherSynced = VoucherMaster::where('remarks', "Purchase Voucher #{$purchase->invoice_no}")->exists();
        } catch (\Throwable $e) {
            Log::error("Truck Purchase Voucher Error: " . $e->getMessage());
        }

        return [
            'purchase'       => $purchase,
            'vendor_id'      => $vendorId,
            'net_amount'     => $netAmount,
            'truck_item_ids' => $truckItemIds,
            'voucher_synced' => $voucherSynced,
        ];
    }

    /**
     * Update or recreate the Journal Voucher for an edited Purchase
     */
    private function syncPurchaseVoucher(Purchase $purchase): bool
    {
        try {
            $balanceService = app(BalanceService::class);
            $voucherService = app(VoucherService::class);
            $transactionService = app(TransactionService::class);

            $expenseAccountId = $balanceService->getPurchaseExpenseId();
            $apAccountId = $balanceService->getAccountsPayableId();

            $purchase->load('vendor');
            $netAmount = (float) $purchase->net_amount;
            $voucherDate = $purchase->purchase_date
                ? \Carbon\Carbon::parse($purchase->purchase_date)->format('Y-m-d')
                : now()->format('Y-m-d');

            $purchaseVoucher = VoucherMaster::where('remarks', "Purchase Voucher #{$purchase->invoice_no}")->first();
            if ($purchaseVoucher) {
                $purchaseVoucher->journalEntries()->delete();
                $purchaseVoucher->details()->delete();

                if ($netAmount <= 0) {
                    $purchaseVoucher->delete();
                    return true;
                }

                $purchaseVoucher->total_amount = $netAmount;
                $purchaseVoucher->date = $voucherDate;
                $purchaseVoucher->party_id = $purchase->vendor_id;
                $purchaseVoucher->status = VoucherMaster::STATUS_DRAFT;
                $purchaseVoucher->save();

                VoucherDetail::create([
                    'voucher_master_id' => $purchaseVoucher->id,
                    'account_id'        => $expenseAccountId,
                    'debit'             => $netAmount,
                    'credit'            => 0,
                    'narration'         => "Purchase Invoice #{$purchase->invoice_no}",
                ]);
                VoucherDetail::create([
                    'voucher_master_id' => $purchaseVoucher->id,
                    'account_id'        => $apAccountId,
                    'debit'             => 0,
                    'credit'            => $netAmount,
                    'narration'         => "Payable to Vendor " . ($purchase->vendor->name ?? ''),
                ]);

                $voucherService->postVoucher($purchaseVoucher);
                return true;
            }

            if ($netAmount > 0) {
                $transactionService->createPurchaseVoucher($purchase);
                return VoucherMaster::where('remarks', "Purchase Voucher #{$purchase->invoice_no}")->exists();
            }

            return true;
        } catch (\Throwable $e) {
            Log::error("Truck Purchase Voucher Sync Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete the Journal Voucher & JournalEntries belonging to a removed Purchase
     */
    private function deletePurchaseVoucher(Purchase $purchase): bool
    {
        try {
            $purchaseVoucher = VoucherMaster::where('remarks', "Purchase Voucher #{$purchase->invoice_no}")->first();
            if (!$purchaseVoucher) {
                return false;
            }
            $purchaseVoucher->journalEntries()->delete();
            $purchaseVoucher->details()->delete();
            $purchaseVoucher->delete();
            return true;
        } catch (\Throwable $e) {
            Log::error("Truck Purchase Voucher Delete Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Synchronize VendorLedger closing balances after truck create / edit / delete
     */
    private function syncVendorLedgers(array $vendorIds, array $fallbackDeltas = []): void
    {
        $balanceService = app(BalanceService::class);
        foreach (array_unique(array_filter($vendorIds)) as $vendorId) {
            $vendorId = (int) $vendorId;
            if (isset($fallbackDeltas[$vendorId]) && abs((float) $fallbackDeltas[$vendorId]) > 0.001) {
                $prevClosing = (float) (VendorLedger::where('vendor_id', $vendorId)->orderByDesc('id')->value('closing_balance') ?? 0);
                VendorLedger::updateOrCreate(
                    ['vendor_id' => $vendorId],
                    [
                        'vendor_id'        => $vendorId,
                        'admin_or_user_id' => Auth::id() ?? 1,
                        'previous_balance' => $prevClosing,
                        'opening_balance'  => $prevClosing,
                        'closing_balance'  => max(0, $prevClosing + (float) $fallbackDeltas[$vendorId]),
                    ]
                );
                continue;
            }

            $currentVendorBalance = $balanceService->getVendorBalance($vendorId);
            $ledger = VendorLedger::where('vendor_id', $vendorId)->orderByDesc('id')->first();
            if ($ledger) {
                $ledger->closing_balance = $currentVendorBalance;
                $ledger->save();
            } else {
                VendorLedger::create([
                    'vendor_id'        => $vendorId,
                    'admin_or_user_id' => Auth::id() ?? 1,
                    'previous_balance' => 0,
                    'opening_balance'  => 0,
                    'closing_balance'  => $currentVendorBalance,
                ]);
            }
        }
    }

    /**
     * Keep product catalog purchase cost & base variant cost in sync with truck purchases/unloads
     */
    private function syncProductPurchasePrice(int $productId, float $price, string $unit = 'Pcs'): void
    {
        Product::syncPurchasePriceById($productId, $price, $unit);
    }

    /**
     * Display a specific Truck Consignment Summary & Live Balance Sheet
     */
    public function show($id)
    {
        $consignment = TruckConsignment::with([
            'warehouse',
            'unloadedWarehouse',
            'creator',
            'purchases.vendor',
            'items.product',
            'items.vendor',
            'sales.customer_relation',
            'sales.items.product',
            'sales.items.vendor',
            'sales.items.truckItem',
        ])->findOrFail($id);

        $warehouses = Warehouse::orderByRaw("id = 1 DESC, id ASC")->get();

        return view('admin_panel.purchase.truck.show', compact('consignment', 'warehouses'));
    }

    /**
     * Show Form to Make a Direct Sale From this Truck
     */
    public function createSale($id)
    {
        $consignment = TruckConsignment::with([
            'items.product',
            'items.vendor'
        ])->findOrFail($id);

        if ($consignment->status === 'completed') {
            return redirect()->route('truck-purchase.show', $id)
                ->with('error', 'This truck consignment has already been unloaded and completed. No further sales can be made from it.');
        }

        $customers = Customer::where(function($q) {
            $q->where('status', 'active')->orWhereNull('status')->orWhere('status', '1');
        })->orderBy('customer_name')->get();
        $availableItems = $consignment->items->where('remaining_qty', '>', 0);

        if ($availableItems->isEmpty()) {
            return redirect()->route('truck-purchase.show', $id)
                ->with('error', 'All items on this truck have already been sold or unloaded.');
        }

        $cashAndBankAccounts = Account::whereHas('head', function ($q) {
            $q->whereIn('name', ['Cash', 'Bank']);
        })->where('status', 1)->orderBy('id')->get();

        return view('admin_panel.purchase.truck.create_sale', compact('consignment', 'customers', 'availableItems', 'cashAndBankAccounts'));
    }

    /**
     * Store Direct Sale From this Truck
     */
    public function storeSale(Request $request, $id)
    {
        $consignment = TruckConsignment::with('items')->findOrFail($id);

        if ($consignment->status === 'completed') {
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => 'This truck consignment has already been completed.'], 400);
            }
            return back()->with('error', 'This truck consignment has already been completed.');
        }

        // Filter out items with 0 or empty qty before validation
        $rawItems = (array) $request->input('items', []);
        $validItems = array_values(array_filter($rawItems, function ($item) {
            return isset($item['qty']) && (float) $item['qty'] > 0;
        }));
        $request->merge(['items' => $validItems]);

        $request->validate([
            'customer_id'        => 'required|exists:customers,id',
            'sale_date'          => 'required|date',
            'receipt_account_id' => 'nullable|exists:accounts,id',
            'items'              => 'required|array|min:1',
            'items.*.truck_consignment_item_id' => 'required|exists:truck_consignment_items,id',
            'items.*.qty'                       => 'required|numeric|min:0.001',
            'items.*.price'                     => 'required|numeric|min:0',
        ], [
            'customer_id.required' => 'Customer select karna lazmi hai.',
            'items.required'       => 'Kam az kam aik product ki deliver quantity (Qty > 0) enter karein.',
            'items.min'            => 'Kam az kam aik product ki deliver quantity (Qty > 0) enter karein.',
            'items.*.qty.min'      => 'Product ki quantity kam az kam 0.001 honi chahiye.',
        ]);

        try {
            $sale = DB::transaction(function () use ($request, $consignment) {
                // Generate next Invoice No for Sale (INV)
                $invoiceNo = InvoiceSeries::generateNextNo('INV');
                while (Sale::where('invoice_no', $invoiceNo)->exists()) {
                    InvoiceSeries::incrementCounterForInvoice($invoiceNo);
                    $invoiceNo = InvoiceSeries::generateNextNo('INV');
                }
                InvoiceSeries::incrementCounterForInvoice($invoiceNo);

                $customerId = (int) $request->customer_id;
                $customer = Customer::find($customerId);
                $saleDate = $request->sale_date ?: now()->toDateString();
                $discount = (float) ($request->discount ?? 0);
                $shipping = (float) ($request->shipping_charges ?? 0);
                $paidAmount = (float) ($request->paid_amount ?? 0);
                $whId = $consignment->warehouse_id ?: 1;

                $sale = new Sale();
                $sale->invoice_no           = $invoiceNo;
                $sale->customer_id          = $customerId;
                $sale->warehouse_id         = $whId;
                $sale->truck_consignment_id = $consignment->id;
                $refNote = trim($request->comment ?? '');
                $sale->reference            = $consignment->consignment_no . ($refNote ? " - {$refNote}" : '');
                $sale->sale_status          = 'posted';
                $sale->sale_type            = 'direct_sale';
                $sale->delivery_status      = 'delivered';
                $sale->total_items          = 0;
                $sale->total_bill_amount    = 0;
                $sale->total_net            = 0;
                $sale->cash                 = $paidAmount;
                $sale->change               = 0;
                $sale->shipping_charges     = $shipping;
                $sale->total_extradiscount  = $discount;
                if (\Illuminate\Support\Facades\Schema::hasColumn('sales', 'comment')) {
                    $sale->comment          = $request->comment ?: "Direct delivery from Truck #{$consignment->truck_no}";
                }
                $sale->created_at           = \Carbon\Carbon::parse($saleDate)->format('Y-m-d H:i:s');
                $sale->save();

                $subtotal = 0;
                $totalPieces = 0;
                $itemsCount = 0;

                foreach ($request->input('items', []) as $line) {
                    $truckItemId = (int) ($line['truck_consignment_item_id'] ?? 0);
                    $sellQty = (float) ($line['qty'] ?? 0);
                    $sellPrice = (float) ($line['price'] ?? 0);
                    $lineDisc = (float) ($line['discount'] ?? 0);

                    if (!$truckItemId || $sellQty <= 0) {
                        continue;
                    }

                    $truckItem = TruckConsignmentItem::where('truck_consignment_id', $consignment->id)
                        ->lockForUpdate()
                        ->findOrFail($truckItemId);

                    if ($sellQty > (float)$truckItem->remaining_qty) {
                        throw new \Exception("Cannot sell {$sellQty} of {$truckItem->product->item_name}. Only {$truckItem->remaining_qty} remaining in truck.");
                    }

                    $lineTotal = max(0, ($sellQty * $sellPrice) - $lineDisc);
                    $subtotal += $lineTotal;
                    $totalPieces += $sellQty;
                    $itemsCount++;

                    $product = $truckItem->product;
                    $itemColor = null;
                    if ($product && !empty($product->color)) {
                        $parsed = json_decode($product->color, true);
                        if (is_array($parsed) && count($parsed) > 0) {
                            $baseVar = collect($parsed)->firstWhere('is_base_variant', 1) 
                                ?: collect($parsed)->firstWhere('conv_factor', 1) 
                                ?: $parsed[0];
                            $itemColor = base64_encode(json_encode($baseVar));
                        }
                    }

                    // Create SaleItem
                    SaleItem::create([
                        'sale_id'                   => $sale->id,
                        'warehouse_id'              => $whId,
                        'truck_consignment_id'      => $consignment->id,
                        'truck_consignment_item_id' => $truckItemId,
                        'vendor_id'                 => $truckItem->vendor_id,
                        'product_id'                => $truckItem->product_id,
                        'product_name'              => $truckItem->product->item_name ?? 'Product #'.$truckItem->product_id,
                        'color'                     => $itemColor,
                        'qty'                       => $sellQty,
                        'total_pieces'              => $sellQty,
                        'delivered_qty'             => $sellQty,
                        'price'                     => $sellPrice,
                        'purchase_price'            => $truckItem->purchase_price,
                        'discount_amount'           => $lineDisc,
                        'total'                     => $lineTotal,
                        'unit_id'                   => $truckItem->product->unit_id,
                    ]);

                    // Update Truck Consignment Item Stock
                    $truckItem->sold_qty += $sellQty;
                    $truckItem->remaining_qty = max(0, $truckItem->loaded_qty - $truckItem->sold_qty - $truckItem->unloaded_qty);
                    $truckItem->save();
                }

                $totalNet = max(0, $subtotal - $discount + $shipping);

                $sale->update([
                    'total_items'       => $totalPieces,
                    'total_bill_amount' => $subtotal,
                    'total_net'         => $totalNet,
                ]);

                // 1. Legacy Customer Ledger (Invoice Debit)
                $lastLedger = CustomerLedger::where('customer_id', $customerId)->latest('id')->first();
                $prevBal = $lastLedger ? (float)$lastLedger->closing_balance : (float)($customer->previous_balance ?? 0);
                $balAfterInvoice = $prevBal + $totalNet;

                CustomerLedger::create([
                    'customer_id'      => $customerId,
                    'admin_or_user_id' => Auth::id() ?? 1,
                    'description'      => "Sale Invoice #{$invoiceNo} via Truck #{$consignment->truck_no}",
                    'previous_balance' => $prevBal,
                    'closing_balance'  => $balAfterInvoice,
                    'opening_balance'  => 0,
                ]);

                if ($customer) {
                    $customer->previous_balance = $balAfterInvoice;
                    $customer->save();
                }

                // 2. General Ledger (Sale Voucher + Receipt Voucher for Cash/Bank & Receivables)
                try {
                    $balanceService = app(BalanceService::class);
                    $transactionService = app(TransactionService::class);
                    $saleDateStr = \Carbon\Carbon::parse($saleDate)->format('Y-m-d');

                    if ($customer && $totalNet > 0) {
                        $balanceService->createSaleVoucher(
                            $customer,
                            $totalNet,
                            (string) $invoiceNo,
                            $saleDateStr
                        );
                    }

                    if ($paidAmount > 0) {
                        $receiptAccountId = $request->input('receipt_account_id') ?: $balanceService->getCashAccountId();
                        $voucherNo = $transactionService->createReceiptFromSale(
                            $sale,
                            [$receiptAccountId],
                            [$paidAmount]
                        );
                        // Fallback if receipt voucher creation returned nothing
                        if (empty($voucherNo)) {
                            $newBal = $balAfterInvoice - $paidAmount;
                            CustomerLedger::create([
                                'customer_id'      => $customerId,
                                'admin_or_user_id' => Auth::id() ?? 1,
                                'description'      => "Cash Received for Truck Sale #{$invoiceNo}",
                                'previous_balance' => $balAfterInvoice,
                                'closing_balance'  => $newBal,
                                'opening_balance'  => 0,
                            ]);
                            if ($customer) {
                                $customer->previous_balance = $newBal;
                                $customer->save();
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error("Truck Sale Accounting Error: " . $e->getMessage());
                }

                return $sale;
            });

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "Sale #{$sale->invoice_no} successfully delivered directly from Truck to Customer!",
                    'redirect_url' => route('truck-purchase.show', $consignment->id),
                ]);
            }
            return redirect()->route('truck-purchase.show', $consignment->id)
                ->with('success', "Sale #{$sale->invoice_no} successfully delivered directly from Truck to Customer!");

        } catch (\Throwable $e) {
            Log::error("Truck Sale Error: " . $e->getMessage());
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 400);
            }
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * Unload Remaining Truck Stock to Main Warehouse
     */
    public function unloadToWarehouse(Request $request, $id)
    {
        $consignment = TruckConsignment::with(['items.product'])->findOrFail($id);

        if ($consignment->status === 'completed') {
            return back()->with('error', 'This truck consignment has already been completed and unloaded.');
        }

        $warehouseId = (int) ($request->warehouse_id ?: $consignment->warehouse_id ?: 1);

        try {
            DB::transaction(function () use ($consignment, $warehouseId) {
                $movRows = [];

                foreach ($consignment->items as $item) {
                    $remaining = (float) $item->remaining_qty;

                    if ($remaining > 0) {
                        $product = $item->product;
                        $ppb = ($product && $product->pieces_per_box > 0) ? (float) $product->pieces_per_box : 1.0;
                        $u = strtolower(trim($item->unit ?? ''));

                        if (in_array($u, ['in', 'inch', 'inches'])) {
                            $basePieces = $remaining / 12.0;
                        } elseif (in_array($u, ['gm', 'g', 'gram', 'grams', 'mm'])) {
                            $basePieces = $remaining / 1000.0;
                        } elseif (in_array($u, ['carton', 'ctn', 'box']) || ($product && ($product->size_mode === 'by_cartons' || $product->size_mode === 'by_box') && !in_array($u, ['pcs', 'pc', 'piece', 'pieces']))) {
                            [$b, $l] = self::parseCartonQty($remaining);
                            $basePieces = ($b * $ppb) + $l;
                        } else {
                            $basePieces = $remaining;
                        }

                        // Add remaining to target warehouse stock
                        $this->upsertStocks($item->product_id, +$basePieces, $warehouseId);
                        $this->syncProductPurchasePrice((int) $item->product_id, (float) $item->purchase_price, $item->unit ?: 'Pcs');

                        // Stock Movement record
                        $movRows[] = [
                            'product_id' => $item->product_id,
                            'type'       => 'in',
                            'qty'        => $basePieces,
                            'ref_type'   => 'TRUCK_UNLOAD',
                            'ref_id'     => $consignment->id,
                            'note'       => "Remaining stock offloaded from Truck #{$consignment->truck_no} into Warehouse",
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];

                        // Mark item as unloaded
                        $item->unloaded_qty += $remaining;
                        $item->remaining_qty = 0;
                        $item->save();
                    }
                }

                if (!empty($movRows)) {
                    DB::table('stock_movements')->insert($movRows);
                }

                $consignment->update([
                    'status'                => 'completed',
                    'unloaded_at'           => now(),
                    'unloaded_warehouse_id' => $warehouseId,
                ]);
            });

            return redirect()->route('truck-purchase.show', $consignment->id)
                ->with('success', "All remaining stock from Truck #{$consignment->truck_no} has been successfully unloaded into Warehouse. Consignment trip is marked Completed!");

        } catch (\Throwable $e) {
            Log::error("Truck Unload Error: " . $e->getMessage());
            return back()->with('error', "Error unloading stock: " . $e->getMessage());
        }
    }

    /**
     * Printable Truck Inward Gate Pass / Receiving Note
     */
    public function print($id)
    {
        $consignment = TruckConsignment::with([
            'warehouse',
            'unloadedWarehouse',
            'creator',
            'purchases.vendor',
            'items.product',
            'items.vendor',
            'sales.customer_relation',
            'sales.items.product'
        ])->findOrFail($id);

        return view('admin_panel.purchase.truck.print', compact('consignment'));
    }

    /**
     * Delete a consignment (if allowed)
     */
    public function destroy($id)
    {
        $consignment = TruckConsignment::with(['purchases', 'sales'])->findOrFail($id);

        if ($consignment->sales()->exists()) {
            return back()->with('error', "Cannot delete consignment because sales have already been made from this truck. Delete the sales first.");
        }

        foreach ($consignment->purchases as $p) {
            if ($p->returns()->exists()) {
                return back()->with('error', "Cannot delete consignment because Purchase #{$p->invoice_no} has returns.");
            }
        }

        DB::transaction(function () use ($consignment) {
            // If already unloaded, reverse warehouse stocks
            if ($consignment->status === 'completed') {
                foreach ($consignment->items as $item) {
                    if ((float)$item->unloaded_qty > 0) {
                        $this->upsertStocks($item->product_id, -(float)$item->unloaded_qty, $consignment->unloaded_warehouse_id ?: $consignment->warehouse_id);
                    }
                }
                DB::table('stock_movements')->where('ref_type', 'TRUCK_UNLOAD')->where('ref_id', $consignment->id)->delete();
            }

            $affectedVendorIds = [];
            $fallbackDeltas = [];
            foreach ($consignment->purchases as $purchase) {
                $affectedVendorIds[] = (int) $purchase->vendor_id;
                $voucherDeleted = $this->deletePurchaseVoucher($purchase);
                if (!$voucherDeleted) {
                    $fallbackDeltas[(int) $purchase->vendor_id] = ($fallbackDeltas[(int) $purchase->vendor_id] ?? 0) - (float) $purchase->net_amount;
                }

                $purchase->items()->delete();
                $purchase->delete();
            }

            $this->syncVendorLedgers($affectedVendorIds, $fallbackDeltas);

            $consignment->items()->delete();
            $consignment->delete();
        });

        return redirect()->route('truck-purchase.index')->with('success', 'Truck Consignment deleted successfully.');
    }
}
