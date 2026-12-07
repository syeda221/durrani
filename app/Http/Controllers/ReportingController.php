<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Category;
use App\Models\Warehouse;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportingController extends Controller
{
    private function applyFinalizedSalesFilterForProfitLoss($query, string $table = 'sales')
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

    private function applyApprovedReturnsFilterForProfitLoss($query, string $table = 'sale_returns')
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
    public function onhand()
    {
        $rows = Product::leftJoin('v_stock_onhand as soh', 'soh.product_id', '=', 'products.id')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('units', 'units.id', '=', 'products.unit_id')
            ->selectRaw('
                products.id,
                products.item_code,
                products.item_name,
                COALESCE(brands.name, "") as brand_name,
                COALESCE(units.name, "") as unit_name,
                COALESCE(soh.onhand_qty, 0) as onhand_qty
            ')
            ->orderBy('products.item_name')
            ->get();

        return view('admin_panel.Reporting.onhand', compact('rows'));
    }

    public function item_stock_report()
    {
        $user = auth()->user();
        $categories = Category::orderBy('name')->get();
        $units      = Unit::orderBy('name')->get();

        // Warehouse Permission Filter: Show warehouses only if user has warehouse permission
        if ($user && ($user->email === 'admin@admin.com' || $user->hasRole('Super Admin') || $user->hasRole('Admin') || $user->can('warehouse.view') || $user->can('warehouse.stock.view'))) {
            $warehouses = Warehouse::orderBy('warehouse_name')->get();
        } else {
            $warehouses = collect();
        }

        return view('admin_panel.reporting.item_stock_report', compact('categories', 'warehouses', 'units'));
    }

    // AJAX endpoint to fetch report rows
    public function fetchItemStock(Request $request)
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);
        $productId   = $request->product_id;
        $variantKey  = $request->variant_key;
        $categoryId  = $request->category_id;
        $warehouseId = $request->warehouse_id;
        $unitType    = $request->unit_type; // 'all', 'cartons_pcs', 'weight_kg', 'area_m2'
        $reportMode  = $request->report_mode ?: 'summary'; // 'summary' vs 'ledger'
        $dateFrom    = $request->date_from;
        $dateTo      = $request->date_to;

        $productsQuery = Product::with(['warehouseStocks', 'unit', 'category_relation']);

        if ($productId && $productId !== 'all') {
            $productsQuery->where('id', $productId);
        }
        if ($categoryId && $categoryId !== 'all') {
            $productsQuery->where('category_id', $categoryId);
        }

        // Unit Mode Filter
        if ($unitType && $unitType !== 'all') {
            if ($unitType === 'weight_kg') {
                $productsQuery->whereIn('size_mode', ['by_kg', 'by_gm', 'by_ton']);
            } elseif ($unitType === 'area_m2') {
                $productsQuery->whereIn('size_mode', ['by_size', 'by_m2', 'by_meter', 'by_feet']);
            } elseif ($unitType === 'cartons_pcs') {
                $productsQuery->whereIn('size_mode', ['by_cartons', 'by_pieces', 'std']);
            }
        }

        $perPage = $request->input('per_page', 50);
        // Order by item_code naturally (by casting the numerical part if possible, otherwise just string sort)
        $paginator = $productsQuery->orderByRaw("CAST(SUBSTRING_INDEX(item_code, '-', -1) AS UNSIGNED) ASC, item_code ASC")->paginate($perPage);
        $products = $paginator->items();

        $rows = [];
        $grandTotalValue   = 0;
        $totalCurrentStock = 0;
        $totalAdjustments  = 0;
        $totalSoldAmount   = 0;

        foreach ($products as $product) {
            // Determine default purchase price per piece
            $productPurchPrice = 0;
            if ($product->size_mode === 'by_size' || $product->size_mode === 'by_m2') {
                $m2PerPiece         = (float) ($product->pieces_per_m2 ?? 0);
                $purchPerM2         = (float) ($product->purchase_price_per_m2 ?? 0);
                $productPurchPrice  = $m2PerPiece * $purchPerM2;
            } else {
                $productPurchPrice = (float) ($product->purchase_price_per_piece ?? 0);
            }

            // Determine size mode & unit display label
            $unitName = $product->unit->name ?? 'Pcs';
            $sizeMode = $product->size_mode ?: 'std';

            // Check if product has variants
            $parsedVariants = [];
            if ($product->color) {
                try {
                    $decoded = json_decode($product->color, true);
                    if (is_array($decoded) && count($decoded) > 0 && isset($decoded[0]['name'])) {
                        $parsedVariants = $decoded;
                    }
                } catch (\Exception $e) {}
            }

            if (count($parsedVariants) > 0) {
                if (count($parsedVariants) <= 1 || in_array($product->size_mode, ['by_kg', 'by_gm', 'by_ton', 'by_meter', 'by_feet', 'by_cartons', 'by_box', 'by_size', 'by_m2'])) {
                    // Fetch parent level weight stock and transactions
                    if ($warehouseId && $warehouseId !== 'all') {
                        $parentClosing = (float) $product->warehouseStocks->where('warehouse_id', $warehouseId)->sum('total_pieces');
                    } else {
                        $parentClosing = (float) $product->warehouseStocks->sum('total_pieces');
                    }

                    [$parentPurchased, $parentPurchaseAmount] = $this->getPurchasedQtyAndNetAmount($product->id, ['from' => $dateFrom, 'to' => $dateTo], $warehouseId);

                    // Parent Sold qty & amount
                    $saleStatsQuery = DB::table('sale_items')
                        ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                        ->where('sale_items.product_id', $product->id)
                        ->whereIn('sales.sale_status', ['posted', 'returned'])->where('sales.sale_type', '!=', 'sales_order');
                    if ($warehouseId && $warehouseId !== 'all') $saleStatsQuery->where('sale_items.warehouse_id', $warehouseId);
                    if ($dateFrom) $saleStatsQuery->whereDate('sale_items.created_at', '>=', $dateFrom);
                    if ($dateTo)   $saleStatsQuery->whereDate('sale_items.created_at', '<=', $dateTo);
                    $saleStats = $saleStatsQuery->selectRaw('COALESCE(SUM(sale_items.total_pieces),0) as total_qty, COALESCE(SUM(sale_items.total),0) as total_amount')->first();
                    $parentSold       = (float) $saleStats->total_qty;
                    $parentSaleAmount = (float) $saleStats->total_amount;
                    // Add DC quantities to sold
                    $dcStatsQuery = DB::table('delivery_challan_items as dci')
                        ->join('delivery_challans as dc', 'dc.id', '=', 'dci.delivery_challan_id')
                        ->leftJoin('sale_items as si', 'si.id', '=', 'dci.sale_item_id')
                        ->leftJoin('sales', 'sales.id', '=', 'dc.sale_id')
                        ->where('dci.product_id', $product->id)
                        ->where(function($q) {
                            $q->whereNull('dc.sale_id')
                              ->orWhere('sales.sale_type', '=', 'sales_order');
                        });
                    if ($warehouseId && $warehouseId !== 'all') $dcStatsQuery->where('dci.warehouse_id', $warehouseId);
                    if ($dateFrom) $dcStatsQuery->whereDate('dci.created_at', '>=', $dateFrom);
                    if ($dateTo)   $dcStatsQuery->whereDate('dci.created_at', '<=', $dateTo);
                    
                    $dcStats = $dcStatsQuery->selectRaw('COALESCE(SUM(dci.delivered_qty),0) as total_qty, COALESCE(SUM(dci.delivered_qty * (COALESCE(si.price, 0) - COALESCE(si.discount_amount, 0))),0) as total_amount')->first();
                    
                    $parentSold += (float) $dcStats->total_qty;
                    $parentSaleAmount += (float) $dcStats->total_amount;

                    // Parent Returned qty
                    $retQuery = DB::table('stock_movements')
                        ->where('product_id', $product->id)
                        ->where('type', 'sale_return');
                    if ($warehouseId && $warehouseId !== 'all') {
                        $retQuery->where('note', 'like', "%Warehouse #{$warehouseId}%");
                    }
                    if ($dateFrom) $retQuery->whereDate('created_at', '>=', $dateFrom);
                    if ($dateTo)   $retQuery->whereDate('created_at', '<=', $dateTo);
                    $parentReturnedQty = (float) $retQuery->sum('qty');

                    // Parent Purchase Returned qty
                    $pRetQuery = DB::table('purchase_return_items as pri')
                        ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
                        ->where('pri.product_id', $product->id);
                    if ($warehouseId && $warehouseId !== 'all') {
                        $pRetQuery->where('pr.warehouse_id', $warehouseId);
                    }
                    if ($dateFrom) $pRetQuery->whereDate('pr.created_at', '>=', $dateFrom);
                    if ($dateTo)   $pRetQuery->whereDate('pr.created_at', '<=', $dateTo);
                    $parentPReturned = (float) $pRetQuery->sum('pri.qty');

                    // Parent Adjustments
                    $adjQuery = DB::table('stock_movements')
                        ->where('product_id', $product->id)
                        ->where('type', 'adjustment')
                        ->where(function($q) {
                            $q->whereNull('ref_type')->orWhere('ref_type', '!=', 'INIT');
                        });
                    if ($warehouseId && $warehouseId !== 'all') {
                        $adjQuery->where('note', 'like', "%Warehouse #{$warehouseId}%");
                    }
                    if ($dateFrom) $adjQuery->whereDate('created_at', '>=', $dateFrom);
                    if ($dateTo)   $adjQuery->whereDate('created_at', '<=', $dateTo);
                    $parentAdjustments = (float) $adjQuery->sum('qty');

                    // Parent Opening stock
                    $parentOpening = max(0, $parentClosing - $parentPurchased + $parentSold - $parentReturnedQty + $parentPReturned - $parentAdjustments);
                } else {
                    // Fetch all sales and returns for this product to distribute
                    $salesQuery = DB::table('sale_items')
                        ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                        ->where('sale_items.product_id', $product->id)
                        ->whereIn('sales.sale_status', ['posted', 'returned'])->where('sales.sale_type', '!=', 'sales_order');
                    if ($warehouseId && $warehouseId !== 'all') {
                        $salesQuery->where('sale_items.warehouse_id', $warehouseId);
                    }
                    if ($dateFrom) $salesQuery->whereDate('sale_items.created_at', '>=', $dateFrom);
                    if ($dateTo)   $salesQuery->whereDate('sale_items.created_at', '<=', $dateTo);
                    $salesList = $salesQuery->select('sale_items.total_pieces', 'sale_items.total', 'sale_items.color')->get();

                    // Fetch confirmed web sales
                    $webSalesQuery = DB::table('ecommerce_order_items as eoi')
                        ->join('ecommerce_orders as eo', 'eo.id', '=', 'eoi.ecommerce_order_id')
                        ->where('eoi.product_id', $product->id)
                        ->where('eo.is_stock_deducted', 1);

                    if ($warehouseId && $warehouseId !== 'all' && $warehouseId != 1) {
                        $webSalesQuery->whereRaw('1 = 0');
                    }
                    if ($dateFrom) $webSalesQuery->whereDate('eo.created_at', '>=', $dateFrom);
                    if ($dateTo)   $webSalesQuery->whereDate('eo.created_at', '<=', $dateTo);

                    $webSalesList = $webSalesQuery->select('eoi.quantity as total_pieces', 'eoi.total', 'eoi.color', 'eoi.size')->get();

                    $salesListArray = $salesList->toArray();
                    foreach ($webSalesList as $wItem) {
                        $salesListArray[] = (object) [
                            'total_pieces' => $wItem->total_pieces,
                            'total' => $wItem->total,
                            'color' => json_encode([
                                'color' => $wItem->color ?: '-',
                                'size' => $wItem->size ?: '-'
                            ])
                        ];
                    }
                    $dcList = DB::table('delivery_challan_items as dci')
                        ->join('delivery_challans as dc', 'dc.id', '=', 'dci.delivery_challan_id')
                        ->leftJoin('sale_items as si', 'si.id', '=', 'dci.sale_item_id')
                        ->leftJoin('sales', 'sales.id', '=', 'dc.sale_id')
                        ->leftJoin('sales as s_inv', 's_inv.id', '=', 'dc.invoice_id')
                        ->where('dci.product_id', $p->id ?? $product->id)
                        ->where(function($q) {
                            $q->whereNull('dc.sale_id')
                              ->orWhere('sales.sale_type', '=', 'sales_order');
                        })
                        ->where(function($q) {
                            $q->where('dc.is_invoiced', 0)
                              ->orWhereNull('dc.invoice_id')
                              ->orWhere('s_inv.sale_type', '=', 'sales_order');
                        })
                        ->select('dci.delivered_qty as total_pieces', DB::raw('COALESCE(dci.color, si.color) as color'))
                        ->get();
                foreach ($dcList as $dcItem) {
                    $salesListArray[] = (object) [
                        'total_pieces' => $dcItem->total_pieces,
                        'total' => 0, // DCs don't hold price natively in this array
                        'color' => $dcItem->color
                    ];
                }
                $salesList = collect($salesListArray);

                    $returnsQuery = DB::table('sale_return_items as sri')
                        ->join('sale_returns as sr', 'sr.id', '=', 'sri.sale_return_id')
                        ->where('sri.product_id', $product->id);
                    if ($warehouseId && $warehouseId !== 'all') {
                        $returnsQuery->where('sri.warehouse_id', $warehouseId);
                    }
                    if ($dateFrom) $returnsQuery->whereDate('sr.created_at', '>=', $dateFrom);
                    if ($dateTo)   $returnsQuery->whereDate('sr.created_at', '<=', $dateTo);
                    $returnsList = $returnsQuery->select('sri.qty', 'sri.color', 'sr.sale_id')->get();

                    // Fetch all approved/returned purchases
                    $purchasesQuery = DB::table('purchase_items as pi')
                        ->join('purchases as pur', 'pur.id', '=', 'pi.purchase_id')->whereNull('pur.deleted_at')
                        ->where('pi.product_id', $product->id)
                        ->whereIn('pur.status_purchase', ['approved', 'Returned', 'Partial']);
                    if ($warehouseId && $warehouseId !== 'all') {
                        $purchasesQuery->where('pur.warehouse_id', $warehouseId);
                    }
                    if ($dateFrom) $purchasesQuery->whereDate('pur.created_at', '>=', $dateFrom);
                    if ($dateTo)   $purchasesQuery->whereDate('pur.created_at', '<=', $dateTo);
                    $purchasesList = $purchasesQuery->select('pi.qty', 'pi.unit', 'pi.pieces_per_box', 'pi.boxes_qty', 'pi.loose_qty', 'pi.line_total', 'pi.color')->get();

                    // Fetch all purchase returns
                    $pReturnsQuery = DB::table('purchase_return_items as pri')->where('pri.product_id', $product->id);
                    if ($dateFrom) $pReturnsQuery->whereDate('pri.created_at', '>=', $dateFrom);
                    if ($dateTo)   $pReturnsQuery->whereDate('pri.created_at', '<=', $dateTo);
                    $purchaseReturnsList = $pReturnsQuery->select('pri.qty', 'pri.line_total', 'pri.color')->get();

                    // Fetch Stock Adjustments
                    $adjQuery = DB::table('stock_movements')
                        ->where('product_id', $product->id)
                        ->where('type', 'adjustment')
                        ->where(function($q) {
                            $q->whereNull('ref_type')->orWhere('ref_type', '!=', 'INIT');
                        });
                    if ($warehouseId && $warehouseId !== 'all') {
                        $adjQuery->where('note', 'like', "%Warehouse #{$warehouseId}%");
                    }
                    if ($dateFrom) $adjQuery->whereDate('created_at', '>=', $dateFrom);
                    if ($dateTo)   $adjQuery->whereDate('created_at', '<=', $dateTo);
                    $adjList = $adjQuery->select('qty', 'note', 'ref_type')->get();

                    $saleIds = $returnsList->pluck('sale_id')->unique()->toArray();
                    $saleItemsMap = [];
                    if (!empty($saleIds)) {
                        $siList = DB::table('sale_items')
                            ->whereIn('sale_id', $saleIds)
                            ->where('product_id', $product->id)
                            ->select('sale_id', 'color')
                            ->get();
                        foreach ($siList as $si) {
                            $saleItemsMap[$si->sale_id][] = $si->color;
                        }
                    }
                }
                $hasBaseVar = collect($parsedVariants)->contains(function ($item) {
                    return !empty($item['is_base_variant']) || (isset($item['conv_factor']) && (float)$item['conv_factor'] == 1);
                });

                foreach ($parsedVariants as $vIdx => $v) {
                    $isDefaultVariant = (!$hasBaseVar && $vIdx === 0);
                    $vName = $v['name'] ?? $product->item_name;
                    $vSize = $v['size'] ?? '-';
                    $vColor = $v['color'] ?? '-';
                    $vKey = trim($vName) . '|' . trim($vSize) . '|' . trim($vColor);

                    if ($variantKey && $variantKey !== 'all' && $variantKey !== '') {
                        if ($vKey !== trim($variantKey) && trim($v['name'] ?? '') !== trim($variantKey)) {
                            continue;
                        }
                    }

                    // Variant Unit Logic
                    $vUnitName = $v['unit'] ?? $unitName;
                    $vUnitLower = strtolower(trim($vUnitName));
                    $isPcsUnit = ($vUnitLower === 'pcs' || $vUnitLower === 'piece');
                    $isCartonType = in_array($product->size_mode, ['by_cartons', 'by_box']);
                    $isCartonMode = $isCartonType && !$isPcsUnit;

                    // Cartons / Loose / Unit Formatting
                    $ppb = (float) ($product->pieces_per_box ?? 1);
                    if ($ppb <= 0) $ppb = 1;

                    if (count($parsedVariants) <= 1 || in_array($product->size_mode, ['by_kg', 'by_gm', 'by_ton', 'by_meter', 'by_feet', 'by_cartons', 'by_box', 'by_size', 'by_m2'])) {
                        if ($isCartonType) {
                            $isBase = !empty($v['is_base_variant']) || (!$isPcsUnit && in_array($vUnitLower, ['carton', 'ctn', 'box']));
                            $factor = $isBase ? $ppb : 1.0;
                        } else {
                            $factor = isset($v['conv_factor']) ? (float)$v['conv_factor'] : 1.0;
                            $factor = $factor > 0 ? $factor : 1.0;
                            $isBase = !empty($v['is_base_variant']) || $factor == 1.0;
                        }

                        $initial        = round($parentOpening / $factor, 4);
                        $purchased      = round($parentPurchased / $factor, 4);
                        $purchaseAmount = $parentPurchaseAmount;
                        $sold           = round($parentSold / $factor, 4);
                        $saleAmount     = $parentSaleAmount;
                        $returnedQty    = round($parentReturnedQty / $factor, 4);
                        $pReturned      = round($parentPReturned / $factor, 4);
                        $adjustments    = round($parentAdjustments / $factor, 4);
                        $balance        = round($parentClosing / $factor, 4);
                    } else {
                        // Initial Stock in Pieces
                        $vRawStock = (string) ($v['stock'] ?? '0');
                        if ($isCartonMode && $ppb > 1) {
                            if (strpos($vRawStock, '.') !== false) {
                                $parts = explode('.', $vRawStock);
                                $boxes = (int) ($parts[0] ?? 0);
                                $looseP = (int) ($parts[1] ?? 0);
                                $initial = ($boxes * $ppb) + $looseP;
                            } else {
                                $initial = (float) $vRawStock * $ppb;
                            }
                        } else {
                            $initial = (float) $vRawStock;
                        }

                        // Purchased for variant
                        $purchased = 0; $purchaseAmount = 0;
                        foreach ($purchasesList as $pItem) {
                            if ($this->matchSaleItemToVariant($pItem, $v, $isDefaultVariant)) {
                                $pUnit = strtolower(trim($pItem->unit ?? ''));
                                $pPPB = (float) ($pItem->pieces_per_box > 0 ? $pItem->pieces_per_box : $ppb);
                                if ($pPPB <= 0) $pPPB = 1;

                                if (in_array($pUnit, ['carton', 'ctn', 'box'])) {
                                    if (isset($pItem->boxes_qty) && ($pItem->boxes_qty > 0 || $pItem->loose_qty > 0)) {
                                        $pPieces = (((int) $pItem->boxes_qty) * $pPPB) + ((int) $pItem->loose_qty);
                                    } else {
                                        [$b, $l] = \App\Http\Controllers\PurchaseController::parseCartonQty($pItem->qty);
                                        $pPieces = ($b * $pPPB) + $l;
                                    }
                                } elseif (in_array($pUnit, ['gm', 'g'])) {
                                    $pPieces = ((float) $pItem->qty) / 1000.0;
                                } else {
                                    $pPieces = (float) $pItem->qty;
                                }

                                $purchased += $pPieces;
                                $purchaseAmount += (float) $pItem->line_total;
                            }
                        }

                        // Purchase Returned for variant
                        $pReturned = 0; $pReturnAmount = 0;
                        foreach ($purchaseReturnsList as $prItem) {
                            if ($this->matchSaleItemToVariant($prItem, $v, $isDefaultVariant)) {
                                $pReturned += (float) $prItem->qty;
                                $pReturnAmount += (float) $prItem->line_total;
                            }
                        }

                        // Sold for variant
                        $sold = 0; $saleAmount = 0;
                        foreach ($salesList as $sItem) {
                            if ($this->matchSaleItemToVariant($sItem, $v, $isDefaultVariant)) {
                                $sold += (float) $sItem->total_pieces;
                                $saleAmount += (float) $sItem->total;
                            }
                        }

                        // Returned for variant
                        $returnedQty = 0;
                        foreach ($returnsList as $rItem) {
                            $rColor = $rItem->color;
                            if (empty($rColor)) {
                                $saleColors = $saleItemsMap[$rItem->sale_id] ?? [];
                                $rColor = !empty($saleColors) ? $saleColors[0] : '';
                            }
                            $rItemCopy = (object)['qty' => $rItem->qty, 'color' => $rColor];
                            if ($this->matchSaleItemToVariant($rItemCopy, $v, $isDefaultVariant)) {
                                $returnedQty += (float) $rItem->qty;
                            }
                        }

                        // Adjustments for variant
                        $adjustments = 0;
                        foreach ($adjList as $adjItem) {
                            if ($this->matchAdjustmentToVariant($adjItem, $v)) {
                                $adjustments += (float) $adjItem->qty;
                            }
                        }

                        // Balance in Total Pieces = Initial + Purchased - Sold + Returned - Purchased Returned + Adjustments
                        $balance = $initial + $purchased - $sold + $returnedQty - $pReturned + $adjustments;
                    }

                    // Weighted Average Purchase Price
                    $vPurchPrice = (float) ($v['purch_price'] ?? $productPurchPrice);
                    $initialAmount = $initial * $vPurchPrice;
                    $totalQtyIn = $initial + $purchased;
                    $totalAmountIn = $initialAmount + $purchaseAmount;
                    $averagePrice = $totalQtyIn > 0 ? ($totalAmountIn / $totalQtyIn) : $vPurchPrice;

                    $stockValue = $balance * $averagePrice;

                    $isMultiUnit = in_array($product->size_mode, ['by_kg', 'by_meter', 'by_feet', 'by_cartons', 'by_box']);
                    if (!$isMultiUnit || $isBase || ($variantKey && $variantKey !== 'all' && $variantKey !== '')) {
                        $grandTotalValue += $stockValue;
                        $totalCurrentStock += $balance;
                        $totalAdjustments  += $adjustments;
                        $totalSoldAmount   += $saleAmount;
                    }

                    $isNegative = $balance < 0;
                    $absBalance = abs($balance);
                    $sign = $isNegative ? '-' : '';

                    if ($isCartonType) {
                        if ($isBase) {
                            $cartons = (int) floor($absBalance);
                            $loose   = (int) round(($absBalance - $cartons) * $ppb);
                            if ($cartons > 0 && $loose > 0) {
                                $formattedStock = "{$sign}{$cartons} Ctn + {$loose} Pcs";
                            } elseif ($cartons > 0) {
                                $formattedStock = "{$sign}{$cartons} Ctn";
                            } else {
                                $formattedStock = "{$sign}{$loose} Pcs";
                            }
                            $cartonDisplay = "{$formattedStock} <span class='text-muted small'>({$ppb} pcs/ctn)</span>";
                            if ($isNegative) {
                                $cartons = -$cartons;
                                $loose   = -$loose;
                            }
                        } else {
                            $cartons = '-';
                            $loose   = $balance;
                            $cleanBal = ($balance == (int)$balance) ? (int)$balance : round($balance, 2);
                            $formattedStock = "{$cleanBal} Pcs";
                            $cartonDisplay = '—';
                        }
                    } elseif ($ppb > 1 && $product->size_mode === 'by_size') {
                        $cartons = (int) floor($absBalance / $ppb);
                        $loose   = (int) round($absBalance - ($cartons * $ppb));
                        if ($cartons > 0 && $loose > 0) {
                            $formattedStock = "{$sign}{$cartons} Box . {$loose} Pcs";
                        } elseif ($cartons > 0) {
                            $formattedStock = "{$sign}{$cartons} Boxes";
                        } else {
                            $formattedStock = "{$sign}{$loose} Pcs";
                        }
                        $cartonDisplay = ($cartons > 0 && $loose > 0) ? "{$sign}{$cartons} Box + {$loose} Pcs" : "{$sign}{$cartons} Box";
                        if ($isNegative) {
                            $cartons = -$cartons;
                            $loose   = -$loose;
                        }
                    } else {
                        $cartons = '-';
                        $loose   = $balance;
                        $decimals = ($balance == (int)$balance) ? 0 : (in_array($product->size_mode, ['by_kg','by_gm','by_ton','by_meter','by_feet']) ? 2 : 3);
                        $formattedNum = ($decimals > 0) ? rtrim(rtrim(number_format($balance, $decimals, '.', ''), '0'), '.') : number_format($balance, 0, '.', '');
                        $formattedStock = "{$formattedNum} {$vUnitName}";
                        $cartonDisplay = '—';
                    }

                    // Stock Status Badge
                    $status = 'healthy';
                    if ($balance < 0) $status = 'negative_stock';
                    elseif ($balance == 0) $status = 'out_of_stock';
                    elseif ($product->alert_quantity && $balance < $product->alert_quantity) $status = 'low_stock';

                    $rows[] = [
                        'id'              => $product->id,
                        'item_code'       => $product->item_code,
                        'item_name'       => (($vSize !== '-' && $vSize !== '') || ($vColor !== '-' && $vColor !== '')) ? ($vName . ' (' . $vSize . ' | ' . $vColor . ')') : $vName,
                        'category_name'   => $product->category_relation->name ?? 'Standard',
                        'unit_name'       => $vUnitName,
                        'size_mode'       => $sizeMode,
                        'initial_stock'   => $initial,
                        'purchased'       => $purchased,
                        'purchase_amount' => $purchaseAmount,
                        'sold'            => $sold,
                        'sale_amount'     => $saleAmount,
                        'returned_qty'    => $returnedQty,
                        'purch_returned_qty' => $pReturned,
                        'adjustments'     => $adjustments,
                        'balance'         => $balance,
                        'formatted_stock' => $formattedStock,
                        'carton_display'  => $cartonDisplay,
                        'cartons'         => $cartons,
                        'loose'           => $loose,
                        'average_price'   => $averagePrice,
                        'stock_value'     => $stockValue,
                        'status'          => $status,
                    ];
                }
            } else {
                // Product has no variants
                if ($variantKey && $variantKey !== 'all' && $variantKey !== '') {
                    continue;
                }

                if ($warehouseId && $warehouseId !== 'all') {
                    $balance = (float) $product->warehouseStocks->where('warehouse_id', $warehouseId)->sum('total_pieces');
                } else {
                    $balance = (float) $product->warehouseStocks->sum('total_pieces');
                }

                [$purchased, $purchaseAmount] = $this->getPurchasedQtyAndNetAmount($product->id, ['from' => $dateFrom, 'to' => $dateTo], $warehouseId);

                // Sold qty & amount
                $saleStatsQuery = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->whereIn('sales.sale_status', ['posted', 'returned'])->where('sales.sale_type', '!=', 'sales_order')->where('sale_items.product_id', $product->id);
                if ($warehouseId && $warehouseId !== 'all') $saleStatsQuery->where('sale_items.warehouse_id', $warehouseId);
                if ($dateFrom) $saleStatsQuery->whereDate('sale_items.created_at', '>=', $dateFrom);
                if ($dateTo)   $saleStatsQuery->whereDate('sale_items.created_at', '<=', $dateTo);
                $saleStats = $saleStatsQuery->selectRaw('COALESCE(SUM(sale_items.total_pieces),0) as total_qty, COALESCE(SUM(sale_items.total),0) as total_amount')->first();

                $sold       = (float) $saleStats->total_qty;
                $saleAmount = (float) $saleStats->total_amount;
                $dcStatsQuery = DB::table('delivery_challan_items as dci')
                    ->join('delivery_challans as dc', 'dc.id', '=', 'dci.delivery_challan_id')
                    ->leftJoin('sale_items as si', 'si.id', '=', 'dci.sale_item_id')
                    ->leftJoin('sales', 'sales.id', '=', 'dc.sale_id')
                    ->where('dci.product_id', $product->id)
                    ->where(function($q) {
                        $q->whereNull('dc.sale_id')
                          ->orWhere('sales.sale_type', '=', 'sales_order');
                    });
                if ($warehouseId && $warehouseId !== 'all') $dcStatsQuery->where('dci.warehouse_id', $warehouseId);
                if ($dateFrom) $dcStatsQuery->whereDate('dci.created_at', '>=', $dateFrom);
                if ($dateTo)   $dcStatsQuery->whereDate('dci.created_at', '<=', $dateTo);
                $dcStats = $dcStatsQuery->selectRaw('COALESCE(SUM(dci.delivered_qty),0) as total_qty, COALESCE(SUM(dci.delivered_qty * (COALESCE(si.price, 0) - COALESCE(si.discount_amount, 0))),0) as total_amount')->first();
                
                $sold += (float) $dcStats->total_qty;
                $saleAmount += (float) $dcStats->total_amount;

                // Returned qty
                $retQuery = DB::table('stock_movements')
                    ->where('product_id', $product->id)
                    ->where('type', 'sale_return');
                if ($warehouseId && $warehouseId !== 'all') {
                    $retQuery->where('note', 'like', "%Warehouse #{$warehouseId}%");
                }
                if ($dateFrom) $retQuery->whereDate('created_at', '>=', $dateFrom);
                if ($dateTo)   $retQuery->whereDate('created_at', '<=', $dateTo);
                $returnedQty = (float) $retQuery->sum('qty');

                // Purchase Returned qty
                $pRetQuery = DB::table('purchase_return_items as pri')
                    ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
                    ->where('pri.product_id', $product->id);
                if ($warehouseId && $warehouseId !== 'all') {
                    $pRetQuery->where('pr.warehouse_id', $warehouseId);
                }
                if ($dateFrom) $pRetQuery->whereDate('pr.created_at', '>=', $dateFrom);
                if ($dateTo)   $pRetQuery->whereDate('pr.created_at', '<=', $dateTo);
                $pReturned = (float) $pRetQuery->sum('pri.qty');

                // Stock Adjustments
                $adjQuery = DB::table('stock_movements')
                    ->where('product_id', $product->id)
                    ->where('type', 'adjustment')
                    ->where(function($q) {
                        $q->whereNull('ref_type')->orWhere('ref_type', '!=', 'INIT');
                    });
                if ($warehouseId && $warehouseId !== 'all') {
                    $adjQuery->where('note', 'like', "%Warehouse #{$warehouseId}%");
                }
                if ($dateFrom) $adjQuery->whereDate('created_at', '>=', $dateFrom);
                if ($dateTo)   $adjQuery->whereDate('created_at', '<=', $dateTo);
                $adjustments = (float) $adjQuery->sum('qty');

                // Opening stock
                $initial = max(0, $balance - $purchased + $sold - $returnedQty + $pReturned - $adjustments);

                // Weighted Average Purchase Price
                $initialAmount  = $initial * $productPurchPrice;
                $totalQtyIn     = $initial + $purchased;
                $totalAmountIn  = $initialAmount + $purchaseAmount;
                $averagePrice   = $totalQtyIn > 0 ? ($totalAmountIn / $totalQtyIn) : $productPurchPrice;

                $stockValue        = $balance * $averagePrice;
                $grandTotalValue  += $stockValue;
                $totalCurrentStock += $balance;
                $totalAdjustments  += $adjustments;
                $totalSoldAmount   += $saleAmount;

                // Cartons / Loose
                $isCartonMode = (in_array($product->size_mode, ['by_cartons', 'by_box']) || in_array(strtolower($unitName), ['carton', 'ctn', 'box', 'bale']));
                $ppb = (float) ($product->pieces_per_box ?? 1);
                if ($ppb <= 0) $ppb = 1;

                $isNegative = $balance < 0;
                $absBalance = abs($balance);
                $sign = $isNegative ? '-' : '';

                if ($isCartonMode) {
                    $cartons = (int) floor($absBalance / $ppb);
                    $loose   = (int) round($absBalance - ($cartons * $ppb));
                    if ($cartons > 0 && $loose > 0) {
                        $formattedStock = "{$sign}{$cartons} Ctn + {$loose} Pcs";
                    } elseif ($cartons > 0) {
                        $formattedStock = "{$sign}{$cartons} Ctn";
                    } else {
                        $formattedStock = "{$sign}{$loose} Pcs";
                    }
                    $cartonDisplay = "{$formattedStock} <span class='text-muted small'>({$ppb} pcs/ctn)</span>";
                    if ($isNegative) {
                        $cartons = -$cartons;
                        $loose   = -$loose;
                    }
                } elseif ($ppb > 1 && $product->size_mode === 'by_size') {
                    $cartons = (int) floor($absBalance / $ppb);
                    $loose   = (int) round($absBalance - ($cartons * $ppb));
                    if ($cartons > 0 && $loose > 0) {
                        $formattedStock = "{$sign}{$cartons} Box . {$loose} Pcs";
                    } elseif ($cartons > 0) {
                        $formattedStock = "{$sign}{$cartons} Boxes";
                    } else {
                        $formattedStock = "{$sign}{$loose} Pcs";
                    }
                    $cartonDisplay = ($cartons > 0 && $loose > 0) ? "{$sign}{$cartons} Box + {$loose} Pcs" : "{$sign}{$cartons} Box";
                    if ($isNegative) {
                        $cartons = -$cartons;
                        $loose   = -$loose;
                    }
                } else {
                    $cartons = '-';
                    $loose   = $balance;
                    $decimals = in_array($product->size_mode, ['by_kg','by_gm','by_ton','by_meter','by_feet']) ? 2 : (($balance == (int)$balance) ? 0 : 3);
                    $formattedNum = ($decimals > 0) ? rtrim(rtrim(number_format($balance, $decimals, '.', ''), '0'), '.') : number_format($balance, 0, '.', '');
                    $formattedStock = "{$formattedNum} {$unitName}";
                    $cartonDisplay = '—';
                }

                // Stock Status Badge
                $status = 'healthy';
                if ($balance < 0) $status = 'negative_stock';
                elseif ($balance == 0) $status = 'out_of_stock';
                elseif ($product->alert_quantity && $balance < $product->alert_quantity) $status = 'low_stock';

                $rows[] = [
                    'id'              => $product->id,
                    'item_code'       => $product->item_code,
                    'item_name'       => $product->item_name,
                    'category_name'   => $product->category_relation->name ?? 'Standard',
                    'unit_name'       => $unitName,
                    'size_mode'       => $sizeMode,
                    'initial_stock'   => $initial,
                    'purchased'       => $purchased,
                    'purchase_amount' => $purchaseAmount,
                    'sold'            => $sold,
                    'sale_amount'     => $saleAmount,
                    'returned_qty'    => $returnedQty,
                    'purch_returned_qty' => $pReturned,
                    'adjustments'     => $adjustments,
                    'balance'         => $balance,
                    'formatted_stock' => $formattedStock,
                    'carton_display'  => $cartonDisplay,
                    'cartons'         => $cartons,
                    'loose'           => $loose,
                    'average_price'   => $averagePrice,
                    'stock_value'     => $stockValue,
                    'status'          => $status,
                ];
            }
        }

        return response()->json([
            'data'                  => $rows,
            'grand_total'           => $grandTotalValue,
            'total_current_stock'   => $totalCurrentStock,
            'total_adjustments_qty' => $totalAdjustments,
            'total_sold_amount'     => $totalSoldAmount,
            'pagination'            => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'total'        => $paginator->total(),
            ]
        ]);
    }

    /**
     * AJAX endpoint to fetch variants for a specific product for filtering
     */
    public function getProductVariants(Request $request, $productId)
    {
        $product = Product::find($productId);
        if (!$product) {
            return response()->json(['success' => false, 'variants' => []]);
        }

        $variants = [];
        if ($product->color) {
            try {
                $decoded = is_string($product->color) ? json_decode($product->color, true) : $product->color;
                if (is_array($decoded) && count($decoded) > 0) {
                    foreach ($decoded as $v) {
                        $vName = $v['name'] ?? $product->item_name;
                        $vSize = $v['size'] ?? '-';
                        $vColor = $v['color'] ?? '-';
                        $vKey = trim($vName) . '|' . trim($vSize) . '|' . trim($vColor);
                        $vText = $vName . ' (' . $vSize . ' | ' . $vColor . ')';
                        if (!empty($v['barcode'])) {
                            $vText .= ' - [' . $v['barcode'] . ']';
                        }
                        $variants[] = [
                            'key'   => $vKey,
                            'name'  => $vName,
                            'size'  => $vSize,
                            'color' => $vColor,
                            'text'  => $vText,
                        ];
                    }
                }
            } catch (\Exception $e) {}
        }

        return response()->json([
            'success'      => true,
            'has_variants' => count($variants) > 0,
            'variants'     => $variants,
        ]);
    }

    /**
     * AJAX endpoint to fetch full chronological movement timeline history for a product
     */
    public function fetchProductHistory(Request $request, $productId)
    {
        $product = Product::findOrFail($productId);

        $movements = DB::table('stock_movements')
            ->where('product_id', $productId)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($m) {
                $typeBadge = 'info';
                $typeLabel = strtoupper($m->type);
                if ($m->type === 'in' || $m->type === 'assembly_in') {
                    $typeBadge = 'success';
                    $typeLabel = 'INWARD (+)';
                } elseif ($m->type === 'out' || $m->type === 'assembly_out') {
                    $typeBadge = 'danger';
                    $typeLabel = 'OUTWARD (-)';
                } elseif ($m->type === 'adjustment') {
                    $typeBadge = 'warning';
                    $typeLabel = 'ADJUSTMENT (' . ($m->qty >= 0 ? '+' : '') . ')';
                }

                return [
                    'id'          => $m->id,
                    'date'        => date('d M Y h:i A', strtotime($m->created_at)),
                    'type'        => $typeLabel,
                    'type_badge'  => $typeBadge,
                    'qty'         => (float) $m->qty,
                    'ref_type'    => $m->ref_type ?: 'GENERAL',
                    'note'        => $m->note ?: 'N/A',
                ];
            });

        return response()->json([
            'success'      => true,
            'product_name' => $product->item_name,
            'item_code'    => $product->item_code,
            'history'      => $movements
        ]);
    }

    public function profit_loss_report()
    {
        $products = Product::orderBy('item_name')->get();
        $categories = Category::orderBy('name')->get();
        $customers = DB::table('customers')->orderBy('customer_name')->get();

        return view('admin_panel.reporting.profit_loss_report', compact('products', 'categories', 'customers'));
    }

    public function fetchProfitLoss(Request $request)
    {
        $start = $request->start_date ?: now()->startOfDay()->toDateTimeString();
        $end = $request->end_date ?: now()->endOfDay()->toDateTimeString();

        $start = str_replace('T', ' ', $start);
        $end = str_replace('T', ' ', $end);

        if (strlen($start) === 10) {
            $start .= ' 00:00:00';
        } elseif (strlen($start) === 16) {
            $start .= ':00';
        }

        if (strlen($end) === 10) {
            $end .= ' 23:59:59';
        } elseif (strlen($end) === 16) {
            $end .= ':59';
        }

        $productId = $request->product_id;
        $categoryId = $request->category_id;
        $customerId = $request->customer_id;

        $productsQuery = Product::query();
        if ($productId && $productId !== 'all') {
            $productsQuery->where('id', $productId);
        } else {
            // Performance optimization: only load products that have finalized activity in the date range
            $soldProdIds = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereBetween('sales.created_at', [$start, $end]);
            $this->applyFinalizedSalesFilterForProfitLoss($soldProdIds, 'sales');
            if ($customerId && $customerId !== 'all') {
                $soldProdIds->where('sales.customer_id', $customerId);
            }
            $activePids = $soldProdIds->pluck('sale_items.product_id')->filter()->unique()->toArray();

            $retProdIdsQuery = DB::table('sale_return_items')
                ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                ->whereBetween('sale_returns.created_at', [$start, $end]);
            $this->applyApprovedReturnsFilterForProfitLoss($retProdIdsQuery, 'sale_returns');
            $retProdIds = $retProdIdsQuery->pluck('sale_return_items.product_id')->filter()->unique()->toArray();

            $allPids = array_unique(array_merge($activePids, $retProdIds));
            if (!empty($allPids)) {
                $productsQuery->whereIn('id', $allPids);
            } else {
                $productsQuery->whereRaw('1 = 0');
            }
        }
        if ($categoryId && $categoryId !== 'all') {
            $productsQuery->where('category_id', $categoryId);
        }
        
        $products = $productsQuery->get();
        $productStats = [];
        $totalGrossProfit = 0;
        $avgPriceMap = [];

        foreach ($products as $product) {
            // Determine default purchase price per piece
            $productPurchPrice = 0;
            if ($product->size_mode === 'by_size') {
                $m2PerPiece = (float) ($product->pieces_per_m2 ?? 0);
                $purchPerM2 = (float) ($product->purchase_price_per_m2 ?? 0);
                $productPurchPrice = $m2PerPiece * $purchPerM2;
            } else {
                $productPurchPrice = (float) ($product->purchase_price_per_piece ?? 0);
            }

            // Calculate overall product average price (for fallback)
            $initial = (float) DB::table('stock_movements')
                ->where('product_id', $product->id)
                ->where('ref_type', 'INIT')
                ->sum('qty');

            [$purchased, $purchaseAmount] = $this->getPurchasedQtyAndNetAmount($product->id);

            $initialAmount = $initial * $productPurchPrice;
            $totalQtyIn = $initial + $purchased;
            $totalAmountIn = $initialAmount + $purchaseAmount;
            $averagePrice = $totalQtyIn > 0 ? ($totalAmountIn / $totalQtyIn) : $productPurchPrice;
            $avgPriceMap[$product->id] = $averagePrice;

            // Check if product has variants
            $parsedVariants = [];
            if ($product->color) {
                try {
                    $decoded = json_decode($product->color, true);
                    if (is_array($decoded) && count($decoded) > 0 && isset($decoded[0]['name'])) {
                        $parsedVariants = $decoded;
                    }
                } catch (\Exception $e) {}
            }

            if (count($parsedVariants) > 0) {
                // Fetch finalized sales and approved returns for this product to distribute
                $saleQuery = DB::table('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                    ->where('sale_items.product_id', $product->id);
                $this->applyFinalizedSalesFilterForProfitLoss($saleQuery, 'sales');

                if ($start && $end) {
                    $saleQuery->whereBetween('sales.created_at', [$start, $end]);
                }
                if ($customerId && $customerId !== 'all') {
                    $saleQuery->where('sales.customer_id', $customerId);
                }

                $salesList = $saleQuery->select(
                    'sale_items.total_pieces',
                    'sale_items.qty',
                    'sale_items.total',
                    'sale_items.purchase_price',
                    'sale_items.color',
                    'sales.total_extradiscount',
                    'sales.total_bill_amount'
                )->get();

                // Fetch confirmed web sales
                $webSalesQuery = DB::table('ecommerce_order_items as eoi')
                    ->join('ecommerce_orders as eo', 'eo.id', '=', 'eoi.ecommerce_order_id')
                    ->where('eoi.product_id', $product->id)
                    ->where('eo.is_stock_deducted', 1);

                if ($start && $end) {
                    $webSalesQuery->whereBetween('eo.created_at', [$start, $end]);
                }
                if ($customerId && $customerId !== 'all') {
                    $webSalesQuery->whereRaw('1 = 0');
                }

                $webSalesList = $webSalesQuery->select(
                    'eoi.quantity as total_pieces',
                    'eoi.quantity as qty',
                    'eoi.total',
                    'eoi.color',
                    'eoi.size',
                    'eo.discount as total_extradiscount',
                    'eo.subtotal as total_bill_amount'
                )->get();

                $salesListArray = $salesList->toArray();
                foreach ($webSalesList as $wItem) {
                    $salesListArray[] = (object) [
                        'total_pieces' => $wItem->total_pieces,
                        'qty' => $wItem->qty,
                        'total' => $wItem->total,
                        'total_extradiscount' => $wItem->total_extradiscount,
                        'total_bill_amount' => $wItem->total_bill_amount,
                        'color' => json_encode([
                            'color' => $wItem->color ?: '-',
                            'size' => $wItem->size ?: '-'
                        ])
                    ];
                }
                $dcList = DB::table('delivery_challan_items as dci')
                    ->join('delivery_challans as dc', 'dc.id', '=', 'dci.delivery_challan_id')
                    ->leftJoin('sale_items as si', 'si.id', '=', 'dci.sale_item_id')
                    ->leftJoin('sales', 'sales.id', '=', 'dc.sale_id')
                    ->leftJoin('sales as s_inv', 's_inv.id', '=', 'dc.invoice_id')
                    ->where('dci.product_id', $product->id)
                    ->where(function($q) {
                        $q->whereNull('dc.sale_id')
                          ->orWhere('sales.sale_type', '=', 'sales_order');
                    })
                    ->where(function($q) {
                        $q->where('dc.is_invoiced', 0)
                          ->orWhereNull('dc.invoice_id')
                          ->orWhere('s_inv.sale_type', '=', 'sales_order');
                    })
                    ->select('dci.delivered_qty as total_pieces', DB::raw('COALESCE(dci.color, si.color) as color'))
                    ->get();
                foreach ($dcList as $dcItem) {
                    $salesListArray[] = (object) [
                        'total_pieces' => $dcItem->total_pieces,
                        'qty' => $dcItem->total_pieces,
                        'total' => 0, // DCs don't hold price natively in this array
                        'total_extradiscount' => 0,
                        'total_bill_amount' => 0,
                        'color' => $dcItem->color
                    ];
                }
                $salesList = collect($salesListArray);

                $returnQuery = DB::table('sale_return_items as sri')
                    ->join('sale_returns as sr', 'sr.id', '=', 'sri.sale_return_id')
                    ->where('sri.product_id', $product->id);
                $this->applyApprovedReturnsFilterForProfitLoss($returnQuery, 'sr');
                
                if ($start && $end) {
                    $returnQuery->whereBetween('sr.created_at', [$start, $end]);
                }
                $returnsList = $returnQuery->select('sri.qty', 'sri.color', 'sr.sale_id', 'sri.line_total')
                    ->get();

                $saleIds = $returnsList->pluck('sale_id')->unique()->toArray();
                $saleItemsMap = [];
                if (!empty($saleIds)) {
                    $siList = DB::table('sale_items')
                        ->whereIn('sale_id', $saleIds)
                        ->where('product_id', $product->id)
                        ->select('sale_id', 'color')
                        ->get();
                    foreach ($siList as $si) {
                        $saleItemsMap[$si->sale_id][] = $si->color;
                    }
                }

                $hasBaseVar = collect($parsedVariants)->contains(function ($item) {
                    return !empty($item['is_base_variant']) || (isset($item['conv_factor']) && (float)$item['conv_factor'] == 1);
                });

                foreach ($parsedVariants as $vIdx => $v) {
                    $isDefaultVariant = (!$hasBaseVar && $vIdx === 0);
                    $vName = $v['name'] ?? $product->item_name;
                    $vSize = $v['size'] ?? '-';
                    $vColor = $v['color'] ?? '-';
                    $vUnit = $v['unit'] ?? ($product->unit->name ?? 'Pcs');
                    $vConv = (float)($v['conv_factor'] ?? 1);
                    $isBase = (int)($v['is_base_variant'] ?? 0);
                    $ppb = (float)($product->pieces_per_box ?? 1);
                    if ($ppb <= 0) $ppb = 1;

                    // Determine Unit Badge
                    $unitBadge = '';
                    if ($product->size_mode === 'by_cartons') {
                        $cartonPpb = $vConv > 1 ? $vConv : $ppb;
                        $unitBadge = "Carton ({$cartonPpb} pcs/ctn)";
                    } elseif ($product->size_mode === 'by_kg') {
                        if ($isBase == 1 || $vConv == 1) {
                            $unitBadge = "Kg (Base)";
                        } else {
                            $gm = (int) round($vConv * 1000);
                            $unitBadge = "Kg / Pcs ({$gm}g)";
                        }
                    } elseif ($product->size_mode === 'by_meter') {
                        if ($isBase == 1 || $vConv == 1) {
                            $unitBadge = "Meter (Base)";
                        } else {
                            $mm = (int) round($vConv * 1000);
                            $unitBadge = "Meter / Pcs ({$mm}mm)";
                        }
                    } elseif ($product->size_mode === 'by_feet') {
                        if ($isBase == 1 || $vConv == 1) {
                            $unitBadge = "Feet (Base)";
                        } else {
                            $inVal = (int) round($vConv * 12);
                            $unitBadge = "Feet / Pcs ({$inVal}in)";
                        }
                    } elseif ($product->size_mode === 'by_gm') {
                        $unitBadge = "Gm";
                    } elseif ($product->size_mode === 'by_size') {
                        $unitBadge = "M²";
                    } else {
                        $unitBadge = "Pcs";
                    }

                    $soldQty = 0;
                    $soldQtyPieces = 0;
                    $soldAmount = 0;
                    $explicitCogs = 0;
                    $explicitQtyPieces = 0;
                    foreach ($salesList as $sItem) {
                        if ($this->matchSaleItemToVariant($sItem, $v, $isDefaultVariant)) {
                            $itemQty = isset($sItem->qty) ? (float) $sItem->qty : (float) ($sItem->total_pieces ?? 0);
                            $itemPieces = isset($sItem->total_pieces) && (float) $sItem->total_pieces > 0
                                ? (float) $sItem->total_pieces
                                : $itemQty;
                            $soldQty += $itemQty;
                            $soldQtyPieces += $itemPieces;
                            
                            $itemNet = (float) ($sItem->total ?? 0);
                            $billAmt = (float) ($sItem->total_bill_amount ?? 0);
                            $extraDisc = (float) ($sItem->total_extradiscount ?? 0);
                            if ($billAmt > 0 && $extraDisc > 0) {
                                $proportion = $itemNet / $billAmt;
                                $itemNet -= ($extraDisc * $proportion);
                            }
                            $soldAmount += $itemNet;

                            if (isset($sItem->purchase_price) && (float)$sItem->purchase_price > 0) {
                                $explicitCogs += $itemPieces * (float)$sItem->purchase_price;
                                $explicitQtyPieces += $itemPieces;
                            }
                        }
                    }

                    $returnedQtyPieces = 0;
                    $returnedAmount = 0;
                    foreach ($returnsList as $rItem) {
                        $rColor = $rItem->color;
                        if (empty($rColor)) {
                            $saleColors = $saleItemsMap[$rItem->sale_id] ?? [];
                            $rColor = !empty($saleColors) ? $saleColors[0] : '';
                        }
                        $rItemCopy = (object)[
                            'qty' => $rItem->qty,
                            'color' => $rColor
                        ];
                        if ($this->matchSaleItemToVariant($rItemCopy, $v, $isDefaultVariant)) {
                            $returnedQtyPieces += (float) $rItem->qty;
                            $returnedAmount += (float) $rItem->line_total;
                        }
                    }

                    $vFallbackPrice = (float) ($v['purch_price'] ?? 0);
                    if ($vFallbackPrice > 0 && in_array($product->size_mode, ['by_kg', 'by_meter', 'by_feet']) && ! $isBase && $vConv > 0) {
                        $vFallbackPrice = $vFallbackPrice / $vConv;
                    }
                    if ($vFallbackPrice <= 0) {
                        $vFallbackPrice = (float) ($averagePrice > 0 ? $averagePrice : $productPurchPrice);
                    }

                    $nonExplicitQty = max(0, $soldQtyPieces - $explicitQtyPieces);
                    $grossSoldCogs = $explicitCogs + ($nonExplicitQty * $vFallbackPrice);
                    $vAveragePrice = $soldQtyPieces > 0 ? ($grossSoldCogs / $soldQtyPieces) : $vFallbackPrice;

                    $netSoldAmount = $soldAmount - $returnedAmount;
                    $netQtyPieces = $soldQtyPieces - $returnedQtyPieces;
                    $costOfGoodsSold = $grossSoldCogs - ($returnedQtyPieces * $vAveragePrice);
                    $grossProfit = $netSoldAmount - $costOfGoodsSold;

                    if ($soldQtyPieces > 0 || $returnedQtyPieces > 0) {
                        // Format Sold Qty Display
                        if ($product->size_mode === 'by_cartons') {
                            $cartonPpb = $vConv > 1 ? $vConv : $ppb;
                            $soldBoxes = (int) floor($soldQtyPieces / $cartonPpb);
                            $soldLoose = (int) round($soldQtyPieces - ($soldBoxes * $cartonPpb));
                            if ($soldBoxes > 0 && $soldLoose > 0) {
                                $soldQtyDisplay = "{$soldBoxes} Ctn . {$soldLoose} Pcs";
                            } elseif ($soldBoxes > 0) {
                                $soldQtyDisplay = ($soldBoxes == 1) ? "1 Carton" : "{$soldBoxes} Cartons";
                            } else {
                                $soldQtyDisplay = "{$soldQtyPieces} Pcs";
                            }

                            $retBoxes = (int) floor($returnedQtyPieces / $cartonPpb);
                            $retLoose = (int) round($returnedQtyPieces - ($retBoxes * $cartonPpb));
                            if ($retBoxes > 0 && $retLoose > 0) {
                                $retQtyDisplay = "{$retBoxes} Ctn . {$retLoose} Pcs";
                            } elseif ($retBoxes > 0) {
                                $retQtyDisplay = ($retBoxes == 1) ? "1 Carton" : "{$retBoxes} Cartons";
                            } else {
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? "{$returnedQtyPieces} Pcs" : "0";
                            }
                        } elseif ($product->size_mode === 'by_kg') {
                            if ($isBase == 1 || $vConv == 1) {
                                $soldQtyDisplay = number_format($soldQty, 2) . " Kg";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " Kg") : "0";
                            } else {
                                $pcsFactor = ($vConv > 0) ? $vConv : 1;
                                $soldQtyDisplay = number_format(($soldQtyPieces / $pcsFactor), 0) . " Pcs";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format(($returnedQtyPieces / $pcsFactor), 0) . " Pcs") : "0";
                            }
                        } elseif ($product->size_mode === 'by_meter') {
                            if ($isBase == 1 || $vConv == 1) {
                                $soldQtyDisplay = number_format($soldQty, 2) . " Mtr";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " Mtr") : "0";
                            } else {
                                $pcsFactor = ($vConv > 0) ? $vConv : 1;
                                $soldQtyDisplay = number_format(($soldQtyPieces / $pcsFactor), 0) . " Pcs";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format(($returnedQtyPieces / $pcsFactor), 0) . " Pcs") : "0";
                            }
                        } elseif ($product->size_mode === 'by_feet') {
                            if ($isBase == 1 || $vConv == 1) {
                                $soldQtyDisplay = number_format($soldQty, 2) . " Ft";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " Ft") : "0";
                            } else {
                                $pcsFactor = ($vConv > 0) ? $vConv : 1;
                                $soldQtyDisplay = number_format(($soldQtyPieces / $pcsFactor), 0) . " Pcs";
                                $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format(($returnedQtyPieces / $pcsFactor), 0) . " Pcs") : "0";
                            }
                        } elseif ($product->size_mode === 'by_gm') {
                            $soldQtyDisplay = number_format($soldQty, 2) . " Gm";
                            $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " Gm") : "0";
                        } else {
                            $soldQtyDisplay = ((int)$soldQtyPieces) . " Pcs";
                            $retQtyDisplay = ($returnedQtyPieces > 0) ? (((int)$returnedQtyPieces) . " Pcs") : "0";
                        }

                        // Format Item Display Name
                        $displayName = $vName;
                        $extras = [];
                        if ($vSize !== '-' && !empty($vSize)) $extras[] = $vSize;
                        if ($vColor !== '-' && !empty($vColor)) $extras[] = $vColor;
                        if ($product->size_mode === 'by_kg' && $isBase != 1 && $vConv > 0 && $vConv != 1) {
                            $gm = (int) round($vConv * 1000);
                            $extras[] = "{$gm}g";
                        } elseif ($product->size_mode === 'by_meter' && $isBase != 1 && $vConv > 0 && $vConv != 1) {
                            $mm = (int) round($vConv * 1000);
                            $extras[] = "{$mm}mm";
                        } elseif ($product->size_mode === 'by_feet' && $isBase != 1 && $vConv > 0 && $vConv != 1) {
                            $inVal = (int) round($vConv * 12);
                            $extras[] = "{$inVal}in";
                        }
                        if (!empty($extras)) {
                            $displayName .= ' (' . implode(' | ', $extras) . ')';
                        }

                        $productStats[] = [
                            'item_code' => $product->item_code,
                            'item_name' => $displayName,
                            'unit_badge' => $unitBadge,
                            'sold_qty' => $soldQtyDisplay,
                            'returned_qty' => $retQtyDisplay,
                            'revenue' => $netSoldAmount,
                            'avg_cost' => $vAveragePrice,
                            'cogs' => $costOfGoodsSold,
                            'profit' => $grossProfit
                        ];
                        $totalGrossProfit += $grossProfit;
                    }
                }
            } else {
                // Product has no variants: finalized sales only
                $saleQuery = DB::table('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                    ->where('sale_items.product_id', $product->id);
                $this->applyFinalizedSalesFilterForProfitLoss($saleQuery, 'sales');

                if ($start && $end) {
                    $saleQuery->whereBetween('sales.created_at', [$start, $end]);
                }

                if ($customerId && $customerId !== 'all') {
                    $saleQuery->where('sales.customer_id', $customerId);
                }

                $salesList = $saleQuery->select(
                    'sale_items.total_pieces',
                    'sale_items.qty',
                    'sale_items.total',
                    'sale_items.purchase_price',
                    'sales.total_extradiscount',
                    'sales.total_bill_amount'
                )->get();

                $soldQty = 0;
                $soldQtyPieces = 0;
                $soldAmount = 0;
                $explicitCogs = 0;
                $explicitQtyPieces = 0;
                foreach ($salesList as $sItem) {
                    $itemQty = isset($sItem->qty) ? (float) $sItem->qty : (float) ($sItem->total_pieces ?? 0);
                    $itemPieces = isset($sItem->total_pieces) && (float) $sItem->total_pieces > 0
                        ? (float) $sItem->total_pieces
                        : $itemQty;
                    $soldQty += $itemQty;
                    $soldQtyPieces += $itemPieces;
                    
                    $itemNet = (float) ($sItem->total ?? 0);
                    $billAmt = (float) ($sItem->total_bill_amount ?? 0);
                    $extraDisc = (float) ($sItem->total_extradiscount ?? 0);
                    if ($billAmt > 0 && $extraDisc > 0) {
                        $proportion = $itemNet / $billAmt;
                        $itemNet -= ($extraDisc * $proportion);
                    }
                    $soldAmount += $itemNet;

                    if (isset($sItem->purchase_price) && (float)$sItem->purchase_price > 0) {
                        $explicitCogs += $itemPieces * (float)$sItem->purchase_price;
                        $explicitQtyPieces += $itemPieces;
                    }
                }
                
                $returnQuery = DB::table('sale_return_items as sri')
                    ->join('sale_returns as sr', 'sr.id', '=', 'sri.sale_return_id')
                    ->where('sri.product_id', $product->id);
                $this->applyApprovedReturnsFilterForProfitLoss($returnQuery, 'sr');
                
                if ($start && $end) {
                    $returnQuery->whereBetween('sr.created_at', [$start, $end]);
                }
                $returnsList = $returnQuery->select('sri.qty', 'sri.line_total')->get();

                $returnedQtyPieces = 0;
                $returnedAmount = 0;
                foreach ($returnsList as $rItem) {
                    $returnedQtyPieces += (float) $rItem->qty;
                    $returnedAmount += (float) $rItem->line_total;
                }

                $fallbackAvgPrice = $averagePrice > 0 ? $averagePrice : $productPurchPrice;
                $nonExplicitQty = max(0, $soldQtyPieces - $explicitQtyPieces);
                $grossSoldCogs = $explicitCogs + ($nonExplicitQty * $fallbackAvgPrice);
                $effectiveAveragePrice = $soldQtyPieces > 0 ? ($grossSoldCogs / $soldQtyPieces) : $fallbackAvgPrice;

                $netSoldAmount = $soldAmount - $returnedAmount;
                $netQtyPieces = $soldQtyPieces - $returnedQtyPieces;
                $costOfGoodsSold = $grossSoldCogs - ($returnedQtyPieces * $effectiveAveragePrice);
                $grossProfit = $netSoldAmount - $costOfGoodsSold;

                if ($soldQtyPieces > 0 || $returnedQtyPieces > 0) {
                    $ppb = (float)($product->pieces_per_box ?? 1);
                    if ($ppb <= 0) $ppb = 1;

                    // Determine Unit Badge
                    $unitBadge = '';
                    if ($product->size_mode === 'by_cartons') {
                        $unitBadge = "Carton ({$ppb} pcs/ctn)";
                    } elseif ($product->size_mode === 'by_kg') {
                        $unitBadge = "Kg";
                    } elseif ($product->size_mode === 'by_gm') {
                        $unitBadge = "Gm";
                    } elseif ($product->size_mode === 'by_meter') {
                        $unitBadge = "Meter";
                    } elseif ($product->size_mode === 'by_feet') {
                        $unitBadge = "Ft";
                    } elseif ($product->size_mode === 'by_size') {
                        $unitBadge = "M²";
                    } else {
                        $unitBadge = "Pcs";
                    }

                    // Format Sold / Returned Qty
                    if ($product->size_mode === 'by_cartons') {
                        $soldBoxes = (int) floor($soldQtyPieces / $ppb);
                        $soldLoose = (int) round($soldQtyPieces - ($soldBoxes * $ppb));
                        if ($soldBoxes > 0 && $soldLoose > 0) {
                            $soldQtyDisplay = "{$soldBoxes} Ctn . {$soldLoose} Pcs";
                        } elseif ($soldBoxes > 0) {
                            $soldQtyDisplay = ($soldBoxes == 1) ? "1 Carton" : "{$soldBoxes} Cartons";
                        } else {
                            $soldQtyDisplay = "{$soldQtyPieces} Pcs";
                        }

                        $retBoxes = (int) floor($returnedQtyPieces / $ppb);
                        $retLoose = (int) round($returnedQtyPieces - ($retBoxes * $ppb));
                        if ($retBoxes > 0 && $retLoose > 0) {
                            $retQtyDisplay = "{$retBoxes} Ctn . {$retLoose} Pcs";
                        } elseif ($retBoxes > 0) {
                            $retQtyDisplay = ($retBoxes == 1) ? "1 Carton" : "{$retBoxes} Cartons";
                        } else {
                            $retQtyDisplay = ($returnedQtyPieces > 0) ? "{$returnedQtyPieces} Pcs" : "0";
                        }
                    } elseif ($product->size_mode === 'by_kg') {
                        $soldQtyDisplay = number_format($soldQty, 2) . " Kg";
                        $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " Kg") : "0";
                    } elseif (in_array($product->size_mode, ['by_meter', 'by_feet', 'by_gm'])) {
                        $uom = match($product->size_mode) {
                            'by_meter' => 'Mtr',
                            'by_feet' => 'Ft',
                            'by_gm' => 'Gm',
                            default => 'Pcs'
                        };
                        $soldQtyDisplay = number_format($soldQty, 2) . " {$uom}";
                        $retQtyDisplay = ($returnedQtyPieces > 0) ? (number_format($returnedQtyPieces, 2) . " {$uom}") : "0";
                    } else {
                        $soldQtyDisplay = ((int)$soldQtyPieces) . " Pcs";
                        $retQtyDisplay = ($returnedQtyPieces > 0) ? (((int)$returnedQtyPieces) . " Pcs") : "0";
                    }

                    $productStats[] = [
                        'item_code' => $product->item_code,
                        'item_name' => $product->item_name,
                        'unit_badge' => $unitBadge,
                        'sold_qty' => $soldQtyDisplay,
                        'returned_qty' => $retQtyDisplay,
                        'revenue' => $netSoldAmount,
                        'avg_cost' => $averagePrice,
                        'cogs' => $costOfGoodsSold,
                        'profit' => $grossProfit
                    ];
                    $totalGrossProfit += $grossProfit;
                }
            }
        }

        // 2b. Manual Products P&L (Finalized Sales Only)
        $manualSaleQuery = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sale_items.is_manual', 1);
        $this->applyFinalizedSalesFilterForProfitLoss($manualSaleQuery, 'sales');

        if ($start && $end) {
            $manualSaleQuery->whereBetween('sales.created_at', [$start, $end]);
        }
        if ($customerId && $customerId !== 'all') {
            $manualSaleQuery->where('sales.customer_id', $customerId);
        }

        $manualSalesList = $manualSaleQuery->select(
            'sale_items.product_name',
            'sale_items.total_pieces',
            'sale_items.qty',
            'sale_items.total',
            'sale_items.purchase_price',
            'sales.total_extradiscount',
            'sales.total_bill_amount'
        )->get();

        if ($manualSalesList->isNotEmpty()) {
            $manualGrouped = $manualSalesList->groupBy('product_name');

            foreach ($manualGrouped as $mName => $mItems) {
                $soldQty = 0;
                $soldQtyPieces = 0;
                $soldAmount = 0;
                $cogs = 0;

                foreach ($mItems as $sItem) {
                    $soldQty += (float) $sItem->qty;
                    $soldQtyPieces += (float) $sItem->total_pieces;
                    $cogs += ((float) $sItem->total_pieces) * ((float) $sItem->purchase_price);

                    $itemNet = (float) $sItem->total;
                    if ($sItem->total_bill_amount > 0 && $sItem->total_extradiscount > 0) {
                        $proportion = $itemNet / (float) $sItem->total_bill_amount;
                        $itemNet -= ($sItem->total_extradiscount * $proportion);
                    }
                    $soldAmount += $itemNet;
                }

                $manualRetQuery = DB::table('sale_return_items')
                    ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                    ->where('sale_return_items.is_manual', 1)
                    ->where('sale_return_items.product_name', $mName);
                $this->applyApprovedReturnsFilterForProfitLoss($manualRetQuery, 'sale_returns');

                if ($start && $end) {
                    $manualRetQuery->whereBetween('sale_returns.created_at', [$start, $end]);
                }
                if ($customerId && $customerId !== 'all') {
                    $manualRetQuery->where('sale_returns.customer_id', $customerId);
                }

                $manualReturns = $manualRetQuery->select(
                    'sale_return_items.qty',
                    'sale_return_items.line_total',
                    'sale_return_items.purchase_price'
                )->get();

                $returnedQtyPieces = 0;
                foreach ($manualReturns as $mr) {
                    $returnedQtyPieces += (float) $mr->qty;
                    $soldAmount -= (float) $mr->line_total;
                    $cogs -= ((float) $mr->qty) * ((float) $mr->purchase_price);
                }

                $grossProfit = $soldAmount - $cogs;
                $averageCost = $soldQtyPieces > 0 ? ($cogs / $soldQtyPieces) : 0;

                if ($soldQty > 0 || $returnedQtyPieces > 0) {
                     $productStats[] = [
                        'item_code' => 'MANUAL',
                        'item_name' => $mName ? $mName . ' (Manual)' : 'Manual Product',
                        'sold_qty' => $soldQty,
                        'returned_qty' => $returnedQtyPieces,
                        'revenue' => $soldAmount,
                        'avg_cost' => $averageCost,
                        'cogs' => $cogs,
                        'profit' => $grossProfit
                    ];
                    $totalGrossProfit += $grossProfit;
                }
            }
        }

        // 3. Calculate Expenses (Exclude cancelled/draft vouchers)
        $expenseQueryV1 = DB::table('expense_vouchers');
        $expenseQueryV2 = DB::table('voucher_masters')
            ->where('voucher_type', 'expense')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'posted');
            });

        if ($start && $end) {
            $expenseQueryV1->whereBetween('entry_date', [$start, $end]);
            $expenseQueryV2->whereBetween('date', [$start, $end]);
        }

        $totalExpenses = $expenseQueryV1->sum('total_amount') + $expenseQueryV2->sum('total_amount');

        // 4. Top 10 Customers by Profit (Finalized Sales Only)
        $activeCustomerIds = DB::table('sales')
            ->whereBetween('created_at', [$start, $end]);
        $this->applyFinalizedSalesFilterForProfitLoss($activeCustomerIds, 'sales');
        if ($customerId && $customerId !== 'all') {
            $activeCustomerIds->where('customer_id', $customerId);
        }
        $activeCustomerIds = $activeCustomerIds->pluck('customer_id')->filter()->unique()->toArray();
        $allCustomers = !empty($activeCustomerIds) ? DB::table('customers')->whereIn('id', $activeCustomerIds)->get() : collect();
        $customerProfits = [];

        $balanceService = app(\App\Services\BalanceService::class);
        foreach ($allCustomers as $customer) {
            $custSaleQuery = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.customer_id', $customer->id);
            $this->applyFinalizedSalesFilterForProfitLoss($custSaleQuery, 'sales');

            if ($start && $end) {
                $custSaleQuery->whereBetween('sales.created_at', [$start, $end]);
            }

            $custSaleItems = $custSaleQuery->select(
                'sale_items.product_id',
                'sale_items.is_manual',
                'sale_items.purchase_price',
                'sale_items.color',
                'sale_items.qty',
                'sale_items.total_pieces',
                'sale_items.total',
                'sales.total_extradiscount',
                'sales.total_bill_amount'
            )->get();

            $custRevenue = 0;
            $custCogs = 0;

            foreach ($custSaleItems as $item) {
                $qtyPieces = (float) (($item->total_pieces ?? 0) > 0 ? $item->total_pieces : ($item->qty ?? 0));
                $avgPrice = 0;

                if ($item->is_manual || (float) ($item->purchase_price ?? 0) > 0) {
                    $avgPrice = (float) $item->purchase_price;
                } else {
                    $product = $products->firstWhere('id', $item->product_id);
                    if ($product) {
                        $itemColor = $item->color;
                        $itemVariant = null;
                        if (!empty($itemColor)) {
                            $b64Decoded = base64_decode($itemColor, true);
                            if ($b64Decoded !== false) {
                                $itemVariant = json_decode($b64Decoded, true);
                            }
                            if (empty($itemVariant)) {
                                $itemVariant = json_decode($itemColor, true);
                            }
                        }

                        if (is_array($itemVariant) && isset($itemVariant['color'])) {
                            $vColor = strtolower(trim($itemVariant['color'] ?? '-'));
                            $vSize = strtolower(trim($itemVariant['size'] ?? '-'));
                            if ($vColor === '') $vColor = '-';
                            if ($vSize === '') $vSize = '-';

                            $decoded = json_decode($product->color, true);
                            if (is_array($decoded)) {
                                foreach ($decoded as $v) {
                                    $vC = strtolower(trim($v['color'] ?? '-'));
                                    $vS = strtolower(trim($v['size'] ?? '-'));
                                    if ($vC === '') $vC = '-';
                                    if ($vS === '') $vS = '-';

                                    if ($vC === $vColor && $vS === $vSize) {
                                        $vPurch = (float) ($v['purch_price'] ?? 0);
                                        if ($vPurch > 0 && in_array($product->size_mode, ['by_kg', 'by_meter', 'by_feet'])) {
                                            $vConv = (float) ($v['conv_factor'] ?? 1);
                                            $avgPrice = $vConv > 0 ? ($vPurch / $vConv) : $vPurch;
                                        } else {
                                            $avgPrice = $vPurch;
                                        }
                                        break;
                                    }
                                }
                            }
                        }

                        if ($avgPrice <= 0) {
                            $avgPrice = $avgPriceMap[$item->product_id] ?? 0;
                        }
                    }
                }

                $itemNet = (float) $item->total;
                if ($item->total_bill_amount > 0 && $item->total_extradiscount > 0) {
                    $proportion = $itemNet / (float) $item->total_bill_amount;
                    $itemNet -= ($item->total_extradiscount * $proportion);
                }

                $custRevenue += $itemNet;
                $custCogs += $qtyPieces * $avgPrice;
            }

            $custProfit = $custRevenue - $custCogs;

            if ($custRevenue > 0) {
                $customerProfits[] = [
                    'id' => $customer->id,
                    'name' => $customer->customer_name,
                    'balance' => $balanceService->getCustomerBalance($customer->id),
                    'revenue' => round($custRevenue, 2),
                    'cogs' => round($custCogs, 2),
                    'profit' => round($custProfit, 2),
                ];
            }
        }

        // Sort by profit descending and take top 10
        usort($customerProfits, function($a, $b) {
            return $b['profit'] <=> $a['profit'];
        });
        $topCustomers = array_slice($customerProfits, 0, 10);

        return response()->json([
            'products' => $productStats,
            'total_gross_profit' => round($totalGrossProfit, 2),
            'total_expenses' => round($totalExpenses, 2),
            'net_profit' => round($totalGrossProfit - $totalExpenses, 2),
            'top_customers' => $topCustomers
        ]);
    }

    public function purchase_report()
    {
        $products = \App\Models\Product::orderBy('item_name')->get();
        $vendors = \App\Models\Vendor::orderBy('name')->get();
        return view('admin_panel.reporting.purchase_report', compact('products', 'vendors'));
    }

    public function fetchPurchaseReport(Request $request)
    {
        $startDate = $request->start_date;
        $endDate = $request->end_date;
        $productId = $request->product_id;
        $vendorId = $request->vendor_id;

        $query = DB::table('purchases')
            ->join('purchase_items', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->join('vendors', 'purchases.vendor_id', '=', 'vendors.id') // join vendor table
            ->leftJoin('units', 'products.unit_id', '=', 'units.id')
            ->select(
                'purchases.purchase_date',
                'purchases.invoice_no',
                'vendors.name as vendor_name', // vendor name
                'products.item_code',
                'products.item_name',
                'purchase_items.qty',
                DB::raw('COALESCE(units.name, purchase_items.unit, "-") as unit'), // Fix null unit
                'purchase_items.price',
                'purchase_items.item_discount',
                'purchase_items.line_total',
                'purchases.subtotal',
                'purchases.discount',
                'purchases.extra_cost',
                'purchases.net_amount',
                'purchases.paid_amount',
                'purchases.due_amount'
            );

        if ($startDate && $endDate) {
            $query->whereBetween('purchases.purchase_date', [$startDate, $endDate]);
        }
        if ($productId && $productId !== 'all') {
            $query->where('purchase_items.product_id', $productId);
        }
        if ($vendorId && $vendorId !== 'all') {
            $query->where('purchases.vendor_id', $vendorId);
        }

        $results = $query->orderBy('purchases.purchase_date', 'asc')->get();

        // Attach returns to each row
        $rows = $results->map(function ($row) {
            $returns = DB::table('purchase_return_items')
                ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                ->join('products', 'products.id', '=', 'purchase_return_items.product_id')
                ->where('purchase_returns.purchase_id', DB::table('purchases')->where('invoice_no', $row->invoice_no)->value('id'))
                ->where('purchase_return_items.product_id', DB::table('products')->where('item_code', $row->item_code)->value('id'))
                ->select('products.item_name', 'purchase_return_items.qty', 'purchase_return_items.line_total')
                ->get();

            $row->returns = $returns;
            return $row;
        });

        // Add manual/outsourced purchases
        $manualQuery = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('vendors', 'sale_items.vendor_id', '=', 'vendors.id')
            ->where('sale_items.is_manual', 1)
            ->select(
                'sales.created_at as purchase_date',
                'sales.invoice_no',
                DB::raw('COALESCE(vendors.name, "Unknown Vendor") as vendor_name'),
                DB::raw('"MANUAL" as item_code'),
                DB::raw('CONCAT(sale_items.product_name, " (Outsourced)") as item_name'),
                'sale_items.qty',
                DB::raw('"pc" as unit'),
                'sale_items.purchase_price as price',
                DB::raw('0 as item_discount'),
                DB::raw('(sale_items.qty * sale_items.purchase_price) as line_total'),
                DB::raw('(sale_items.qty * sale_items.purchase_price) as subtotal'),
                DB::raw('0 as discount'),
                DB::raw('0 as extra_cost'),
                DB::raw('(sale_items.qty * sale_items.purchase_price) as net_amount'),
                DB::raw('(sale_items.qty * sale_items.purchase_price) as paid_amount'), // Assumed fully paid or handled in ledger
                DB::raw('0 as due_amount')
            );

        if ($startDate && $endDate) {
            $manualQuery->whereBetween('sales.created_at', [
                \Carbon\Carbon::parse($startDate)->startOfDay()->format('Y-m-d H:i:s'),
                \Carbon\Carbon::parse($endDate)->endOfDay()->format('Y-m-d H:i:s')
            ]);
        }
        if ($vendorId && $vendorId !== 'all') {
            $manualQuery->where('sale_items.vendor_id', $vendorId);
        }

        if (!$productId || $productId === 'all') {
            $manualPurchases = $manualQuery->get();
            $manualPurchases = $manualPurchases->map(function ($row) {
                // Check if any returns exist for this manual product in this sale
                $returns = DB::table('sale_return_items')
                    ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                    ->where('sale_returns.sale_id', DB::table('sales')->where('invoice_no', $row->invoice_no)->value('id'))
                    ->where('sale_return_items.is_manual', 1)
                    ->where('sale_return_items.product_name', str_replace(' (Outsourced)', '', $row->item_name))
                    ->select(
                        DB::raw('CONCAT(sale_return_items.product_name, " (Outsourced)") as item_name'),
                        'sale_return_items.qty',
                        DB::raw('(sale_return_items.qty * sale_return_items.purchase_price) as line_total')
                    )
                    ->get();
                $row->returns = $returns;
                return $row;
            });
            
            $rows = $rows->concat($manualPurchases);
        }

        // Sort by date after merging
        $rows = $rows->sortBy('purchase_date')->values();

        return response()->json([
            'data' => $rows
        ]);
    }

    public function sale_report()
    {
        $customers = \App\Models\Customer::orderBy('customer_name')->get();
        return view('admin_panel.reporting.sale_report', compact('customers'));
    }

    public function fetchsaleReport(Request $request)
    {
        if ($request->ajax()) {
            $start = $request->start_date;
            $end = $request->end_date;
            $customerId = $request->customer_id;

            // Use Eloquent to handle relations and new table structure (Only include finalized sale invoices, exclude quotations and sales orders)
            $query = \App\Models\Sale::with(['customer_relation', 'items.product', 'returns'])
                ->where(function ($q) {
                    $q->whereNull('sale_type')
                      ->orWhere('sale_type', 'direct_sale')
                      ->orWhere(function ($q2) {
                          $q2->where('sale_type', 'sales_order')
                             ->where('sale_status', 'posted')
                             ->where('invoice_no', 'not like', 'SO-%');
                      });
                })
                ->where(function ($q) {
                    $q->whereNull('sale_status')
                      ->orWhereIn('sale_status', ['posted', 'returned']);
                })
                ->where('sale_type', '!=', 'quotation')
                ->where('invoice_no', 'not like', 'SO-%')
                ->where('invoice_no', 'not like', 'QUO-%');

            if ($start && $end) {
                $query->whereBetween('created_at', [
                    \Carbon\Carbon::parse($start)->startOfDay()->format('Y-m-d H:i:s'),
                    \Carbon\Carbon::parse($end)->endOfDay()->format('Y-m-d H:i:s')
                ]);
            } elseif ($start) {
                $query->where('created_at', '>=', \Carbon\Carbon::parse($start)->startOfDay()->format('Y-m-d H:i:s'));
            } elseif ($end) {
                $query->where('created_at', '<=', \Carbon\Carbon::parse($end)->endOfDay()->format('Y-m-d H:i:s'));
            }

            if ($customerId && $customerId !== 'all') {
                $query->where('customer_id', $customerId);
            }

            $sales = $query->orderBy('created_at', 'desc')->get();

            // Transform to match the structure expected by the frontend (CSV strings)
            $transformed = $sales->map(function ($sale) {
                // Construct comma-separated strings for legacy frontend support
                $productNames = $sale->items->map(function ($item) {
                    if (!$item->product) {
                        return $item->is_manual ? ($item->product_name ?? 'Manual Product') . ' (Manual)' : 'Unknown';
                    }
                    
                    $vStr = '';
                    if (!empty($item->color)) {
                        $itemVariant = [];
                        $b64Decoded = base64_decode($item->color, true);
                        if ($b64Decoded !== false) {
                            $json = json_decode($b64Decoded, true);
                            if (is_array($json)) {
                                $itemVariant = $json;
                            }
                        }
                        if (empty($itemVariant)) {
                            $json = json_decode($item->color, true);
                            if (is_array($json)) {
                                $itemVariant = $json;
                            }
                        }

                        if (!empty($itemVariant)) {
                            $sizeVal = $itemVariant['size'] ?? ($itemVariant['size_val'] ?? '');
                            $colorVal = $itemVariant['color'] ?? ($itemVariant['color_val'] ?? '');
                            $vParts = array_filter([$sizeVal, $colorVal]);
                            if (count($vParts) > 0) {
                                $vStr = ' (' . implode(' | ', $vParts) . ')';
                            }
                        } else {
                            $vStr = ' (' . $item->color . ')';
                        }
                    }
                    return $item->product->item_name . $vStr;
                })->implode(',');

                // Use SKU or Name as per preference, usually Name for reports
                $productCodes = $sale->items->map(function ($item) {
                    return $item->product ? $item->product->item_code : ($item->is_manual ? 'MANUAL' : '-');
                })->implode(',');

                // Use formatted string for display, and decimal for calculation
                $qtys = $sale->items->map(function ($item) {
                    $ppb = $item->product && $item->product->pieces_per_box > 0 ? (int) $item->product->pieces_per_box : 1;
                    $tp = (int) $item->total_pieces;
                    $mode = $item->product ? $item->product->size_mode : 'by_pieces';
                    
                    if ($mode == 'by_pieces') {
                        return $tp . ' Pcs';
                    } else {
                        $b = floor($tp / $ppb);
                        $l = $tp % $ppb;
                        $uom = $mode == 'by_cartons' ? 'Ctn' : 'Box';
                        if ($b > 0 && $l > 0) {
                            return $b . ' ' . $uom . ' + ' . $l . ' Pcs';
                        } elseif ($b > 0) {
                            return $b . ' ' . $uom;
                        } else {
                            return $l . ' Pcs';
                        }
                    }
                })->implode(',');
                
                $qty_decimals = $sale->items->pluck('qty')->implode(',');
                $total_pieces_arr = $sale->items->pluck('total_pieces')->implode(',');
                $prices = $sale->items->pluck('price')->implode(','); // Unit Price
                $totals = $sale->items->pluck('total')->implode(','); // Line Total
                $isExchange = \Illuminate\Support\Str::startsWith($sale->reference ?? '', 'Exchange for');
                $netAmount = (float)$sale->total_net;

                if ($isExchange) {
                    $collected = (float)$sale->cash - (float)$sale->change;
                    if ($collected > 0) {
                        $netAmount = $collected;
                    } elseif ($collected <= 0) {
                        $refundPayment = \App\Models\CustomerPayment::where('note', 'Refund Paid for POS Exchange #'.$sale->invoice_no)->first();
                        if ($refundPayment) {
                            $netAmount = -(float)$refundPayment->amount;
                        } else {
                            $netAmount = 0;
                        }
                    }
                }

                return [
                    'id' => $sale->id,
                    'invoice_no' => $sale->invoice_no ?? ('INVSLE-' . $sale->id),
                    'reference' => $sale->reference ?? '-',
                    'product' => $productNames,      // Names
                    'product_code' => $productCodes, // Codes
                    'brand' => '-',                  // Could extract from items if needed
                    'unit' => '-',                   // Could extract
                    'per_price' => $prices,
                    'per_discount' => 0,             
                    'qty' => $qtys,
                    'qty_decimal' => $qty_decimals,
                    'total_pieces' => $total_pieces_arr,
                    'per_total' => $totals,
                    'total_net' => $netAmount,
                    'created_at' => $sale->created_at ? $sale->created_at->format('Y-m-d h:i A') : '-',
                    'customer_name' => $sale->customer_relation ? $sale->customer_relation->customer_name : ($sale->walkin_name ?: 'Walk-in'),
                    'returns' => $sale->returns->map(function($ret) {
                         // Robust return display handling both legacy strings and new relation items
                         $retItems = $ret->items;
                         if ($retItems && $retItems->count() > 0) {
                             $pNames = $retItems->map(function($i) {
                                 if ($i->is_manual) {
                                     return $i->product_name . ' (Manual)';
                                 }
                                 if (!$i->product) return 'Unknown';
                                 
                                 $vStr = '';
                                 if (!empty($i->color)) {
                                     $itemVariant = [];
                                     $b64Decoded = base64_decode($i->color, true);
                                     if ($b64Decoded !== false) {
                                         $json = json_decode($b64Decoded, true);
                                         if (is_array($json)) {
                                             $itemVariant = $json;
                                         }
                                     }
                                     if (empty($itemVariant)) {
                                         $json = json_decode($i->color, true);
                                         if (is_array($json)) {
                                             $itemVariant = $json;
                                         }
                                     }

                                     if (!empty($itemVariant)) {
                                         $sizeVal = $itemVariant['size'] ?? ($itemVariant['size_val'] ?? '');
                                         $colorVal = $itemVariant['color'] ?? ($itemVariant['color_val'] ?? '');
                                         $vParts = array_filter([$sizeVal, $colorVal]);
                                         if (count($vParts) > 0) {
                                             $vStr = ' (' . implode(' | ', $vParts) . ')';
                                         }
                                     }
                                 }
                                 return $i->product->item_name . $vStr;
                             })->implode(', ');
                             
                             $pQtys = $retItems->pluck('qty')->implode(', ');
                             $pTotal = $retItems->sum('line_total');
                         } else {
                             $pNames = $ret->product ?? '-';
                             $pQtys = $ret->qty ?? 0;
                             $pTotal = $ret->net_amount ?? 0;
                         }

                         return [
                            'product' => $pNames,
                            'qty' => $pQtys,
                            'per_total' => $pTotal
                         ];
                    })
                ];
            });

            // Calculate Expenses for date range
            $expenseQueryV1 = DB::table('expense_vouchers');
            $expenseQueryV2 = DB::table('voucher_masters')->where('voucher_type', 'expense');

            if ($start && $end) {
                $startDt = \Carbon\Carbon::parse($start)->startOfDay()->format('Y-m-d H:i:s');
                $endDt   = \Carbon\Carbon::parse($end)->endOfDay()->format('Y-m-d H:i:s');
                $expenseQueryV1->whereBetween('entry_date', [$startDt, $endDt]);
                $expenseQueryV2->whereBetween('date', [$startDt, $endDt]);
            }

            $totalExpenses = (float) $expenseQueryV1->sum('total_amount') + (float) $expenseQueryV2->sum('total_amount');

            // Calculate Total COGS for fetched sales
            $totalCogs = 0;
            foreach ($sales as $sale) {
                foreach ($sale->items as $item) {
                    $purchPrice = 0;
                    if (isset($item->purchase_price) && (float)$item->purchase_price > 0) {
                        $purchPrice = (float) $item->purchase_price;
                    } elseif ($item->product) {
                        $purchPrice = (float) ($item->product->purchase_price_per_piece ?? 0);
                    }
                    $totalCogs += ((float) $item->total_pieces) * $purchPrice;
                }
            }

            return response()->json([
                'sales' => $transformed,
                'summary' => [
                    'expenses' => $totalExpenses,
                    'cogs'     => $totalCogs,
                ]
            ]);
        }

        return view('admin_panel.reporting.sale_report');
    }

    public function customer_ledger_report()
    {
        $customers = DB::table('customers')->select('id', 'customer_name', 'zone', 'linked_vendor_id')->get();
        $zones = \App\Models\Zone::orderBy('zone')->get();

        return view('admin_panel.reporting.customer_ledger_report', compact('customers', 'zones'));
    }

    public function fetch_customer_ledger(Request $request)
    {
        $customerId = $request->customer_id;
        $zoneId = $request->zone_id;
        $start = $request->start_date ?: '2000-01-01';
        $end = $request->end_date ?: date('Y-m-d');

        $balanceService = app(\App\Services\BalanceService::class);

        // If "all" or empty, fetch for ALL customers
        if (!$customerId || $customerId === 'all') {
            // Get all customers who have journal entries
            $customerIds = \App\Models\JournalEntry::where('party_type', \App\Models\Customer::class)
                ->distinct()
                ->pluck('party_id')
                ->toArray();

            // Also include customers with opening balance
            $obCustomerIds = \App\Models\Customer::where('opening_balance', '>', 0)
                ->pluck('id')
                ->toArray();

            $allIds = array_unique(array_merge($customerIds, $obCustomerIds));

            // Apply zone filter if provided
            if ($zoneId) {
                // Filter allIds to only those customers who belong to the selected zone
                $validZoneIds = \App\Models\Customer::where('zone', $zoneId)->pluck('id')->toArray();
                $allIds = array_intersect($allIds, $validZoneIds);
            }

            $allTransactions = [];
            $totalOpening = 0;
            $totalClosing = 0;

            foreach ($allIds as $cid) {
                $ledgerData = $balanceService->getCustomerLedger($cid, $start, $end);
                $customerName = $ledgerData['customer']->customer_name ?? 'Unknown';
                $totalOpening += $ledgerData['opening_balance'];

                foreach ($ledgerData['transactions'] as $row) {
                    $desc = $row['description'] ?? '';

                    // Try to find payment account name for receipt entries
                    $accountName = '';
                    if ($row['credit'] > 0 && $row['source_type']) {
                        $accountName = $this->getPaymentAccountName($row['source_type'], $row['source_id']);
                    }
                    if ($accountName) {
                        $desc .= ' [A/C: ' . $accountName . ']';
                    }

                    $ref = '-';
                    if (preg_match('/(INV-[\w-]+|SO-[\w-]+|PINV-[\w-]+|PUR-[\w-]+|PO-[\w-]+|TAX-[\w-]+|PRET-[\w-]+|RVID-[\w-]+|PVID-[\w-]+|RV-[\w-]+|PV-[\w-]+|JV-[\w-]+)/i', $desc, $matches)) {
                        $ref = strtoupper(rtrim($matches[1], '],.)'));
                    } elseif (preg_match('/(?:Invoice|Receipt|Bill|Payment|Ref)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                        $ref = strtoupper(rtrim($matches[1], '],.)'));
                    } elseif (preg_match('/Invoice\s+#(\S+)/i', $desc, $matches)) {
                        $ref = rtrim($matches[1], '],.)');
                    } elseif (preg_match('/Receipt\s+#(\S+)/i', $desc, $matches)) {
                        $ref = rtrim($matches[1], '],.)');
                    }

                    if ($ref === '-' && !empty($row['source_type']) && !empty($row['source_id'])) {
                        if (in_array($row['source_type'], ['VoucherMaster', \App\Models\VoucherMaster::class, 'App\Models\VoucherMaster'])) {
                            $vm = \App\Models\VoucherMaster::find($row['source_id']);
                            if ($vm && $vm->voucher_no) {
                                $ref = $vm->voucher_no;
                            }
                        } elseif (in_array($row['source_type'], ['ReceiptsVoucher', \App\Models\ReceiptsVoucher::class])) {
                            $rv = \App\Models\ReceiptsVoucher::find($row['source_id']);
                            if ($rv && $rv->rvid) {
                                $ref = $rv->rvid;
                            }
                        }
                    }

                    $entryDate = $row['date'];
                    if ($entryDate instanceof \Carbon\Carbon) {
                        $formattedDate = $entryDate->format('d-M-Y');
                        $sortDate = $entryDate->format('Y-m-d');
                    } else {
                        $formattedDate = \Carbon\Carbon::parse($entryDate)->format('d-M-Y');
                        $sortDate = \Carbon\Carbon::parse($entryDate)->format('Y-m-d');
                    }

                    $allTransactions[] = [
                        'sort_date' => $sortDate,
                        'date' => $formattedDate,
                        'invoice' => $ref,
                        'description' => $desc,
                        'customer_name' => $customerName,
                        'debit' => $row['debit'] ?? 0,
                        'credit' => $row['credit'] ?? 0,
                        'balance' => $row['balance'] ?? 0,
                    ];
                }

                $totalClosing += $ledgerData['closing_balance'] ?? $ledgerData['opening_balance'];
            }

            // Sort by date
            usort($allTransactions, function ($a, $b) {
                return strcmp($a['sort_date'], $b['sort_date']);
            });

            // Recalculate running balance across all
            $running = $totalOpening;
            foreach ($allTransactions as &$t) {
                $running += ($t['debit'] - $t['credit']);
                $t['balance'] = $running;
            }

            return response()->json([
                'customer' => (object)['customer_name' => 'All Customers'],
                'opening_balance' => $totalOpening,
                'closing_balance' => $totalClosing,
                'transactions' => $allTransactions,
                'report_period' => "$start to $end",
            ]);
        }

        // Single customer
        $customer = DB::table('customers')->where('id', $customerId)->first();
        if (!$customer) {
            return response()->json(['error' => 'Customer not found'], 400);
        }

        $ledgerData = $balanceService->getCustomerLedger($customerId, $start, $end);

        $transactions = collect($ledgerData['transactions'])->map(function ($row) {
            $desc = $row['description'] ?? '';

            // Try to find payment account name for receipt entries
            $accountName = '';
            if ($row['credit'] > 0 && ($row['source_type'] ?? null)) {
                $accountName = $this->getPaymentAccountName($row['source_type'], $row['source_id']);
            }
            if ($accountName) {
                $desc .= ' [A/C: ' . $accountName . ']';
            }

            $ref = '-';
            if (preg_match('/(INV-[\w-]+|SO-[\w-]+|PINV-[\w-]+|PUR-[\w-]+|PO-[\w-]+|TAX-[\w-]+|PRET-[\w-]+|RVID-[\w-]+|PVID-[\w-]+|RV-[\w-]+|PV-[\w-]+|JV-[\w-]+)/i', $desc, $matches)) {
                $ref = strtoupper(rtrim($matches[1], '],.)'));
            } elseif (preg_match('/(?:Invoice|Receipt|Bill|Payment|Ref)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                $ref = strtoupper(rtrim($matches[1], '],.)'));
            } elseif (preg_match('/Invoice\s+#(\S+)/i', $desc, $matches)) {
                $ref = rtrim($matches[1], '],.)');
            } elseif (preg_match('/Receipt\s+#(\S+)/i', $desc, $matches)) {
                $ref = rtrim($matches[1], '],.)');
            }

            if ($ref === '-' && !empty($row['source_type']) && !empty($row['source_id'])) {
                if (in_array($row['source_type'], ['VoucherMaster', \App\Models\VoucherMaster::class, 'App\Models\VoucherMaster'])) {
                    $vm = \App\Models\VoucherMaster::find($row['source_id']);
                    if ($vm && $vm->voucher_no) {
                        $ref = $vm->voucher_no;
                    }
                } elseif (in_array($row['source_type'], ['ReceiptsVoucher', \App\Models\ReceiptsVoucher::class])) {
                    $rv = \App\Models\ReceiptsVoucher::find($row['source_id']);
                    if ($rv && $rv->rvid) {
                        $ref = $rv->rvid;
                    }
                }
            }

            $entryDate = $row['date'];
            if ($entryDate instanceof \Carbon\Carbon) {
                $formattedDate = $entryDate->format('d-M-Y');
            } else {
                $formattedDate = \Carbon\Carbon::parse($entryDate)->format('d-M-Y');
            }

            return [
                'date' => $formattedDate,
                'invoice' => $ref,
                'description' => $desc,
                'debit' => $row['debit'] ?? 0,
                'credit' => $row['credit'] ?? 0,
                'balance' => $row['balance'] ?? 0,
            ];
        });

        return response()->json([
            'customer' => $customer,
            'opening_balance' => $ledgerData['opening_balance'],
            'closing_balance' => $ledgerData['closing_balance'] ?? $ledgerData['opening_balance'],
            'transactions' => $transactions,
            'report_period' => "$start to $end",
        ]);
    }

    /**
     * Get the payment account name from voucher source
     */
    private function getPaymentAccountName($sourceType, $sourceId)
    {
        try {
            if ($sourceType === \App\Models\VoucherMaster::class && $sourceId) {
                // Look at VoucherDetail for the debit side (cash/bank account)
                $voucherDetail = \App\Models\VoucherDetail::where('voucher_master_id', $sourceId)
                    ->where('debit', '>', 0)
                    ->first();
                if ($voucherDetail && $voucherDetail->account_id) {
                    $account = \App\Models\Account::find($voucherDetail->account_id);
                    return $account ? $account->title : '';
                }
            } elseif ($sourceType === \App\Models\PaymentVoucher::class && $sourceId) {
                $pv = \App\Models\PaymentVoucher::find($sourceId);
                if ($pv && $pv->row_account_id) {
                    $account = \App\Models\Account::find($pv->row_account_id);
                    return $account ? $account->title : '';
                }
            }
        } catch (\Exception $e) {
            // Silently fail
        }
        return '';
    }

    public function vendor_ledger_report()
    {
        $vendors = DB::table('vendors')
            ->select('id', 'name', DB::raw('(SELECT id FROM customers WHERE linked_vendor_id = vendors.id LIMIT 1) as linked_customer_id'))
            ->orderBy('name')
            ->get();

        return view('admin_panel.reporting.vendor_ledger_report', compact('vendors'));
    }

    public function fetch_vendor_ledger(Request $request)
    {
        $vendorId = $request->vendor_id;
        $start = $request->start_date ?: '2000-01-01';
        $end = $request->end_date ?: date('Y-m-d');

        $balanceService = app(\App\Services\BalanceService::class);

        // If "all" or empty, fetch for ALL vendors
        if (!$vendorId || $vendorId === 'all') {
            $vendorIds = \App\Models\JournalEntry::where('party_type', \App\Models\Vendor::class)
                ->distinct()
                ->pluck('party_id')
                ->toArray();

            // Also include vendors with opening balance
            $obVendorIds = \App\Models\Vendor::where('opening_balance', '>', 0)
                ->pluck('id')
                ->toArray();

            // Also include all vendors with purchases
            $purchVendorIds = DB::table('purchases')->whereNull('deleted_at')
                ->where('purchase_type', '!=', 'purchase_order')
                ->where('status_purchase', '!=', 'draft')
                ->distinct()
                ->pluck('vendor_id')
                ->toArray();

            $allVendorMasterIds = \App\Models\Vendor::pluck('id')->toArray();

            $allIds = array_unique(array_merge($vendorIds, $obVendorIds, $purchVendorIds, $allVendorMasterIds));

            $allTransactions = [];
            $totalOpening = 0;
            $totalClosing = 0;

            foreach ($allIds as $vid) {
                $ledgerData = $balanceService->getVendorLedger($vid, $start, $end);
                if (empty($ledgerData['vendor'])) {
                    continue;
                }
                $vendorName = $ledgerData['vendor']->name ?? 'Unknown';
                $totalOpening += $ledgerData['opening_balance'];

                foreach ($ledgerData['transactions'] as $row) {
                    $desc = $row['description'] ?? '';
                    $sourceType = $row['source_type'] ?? null;
                    $sourceId = $row['source_id'] ?? null;
                    $voucherRef = null;

                    if ($sourceType && in_array($sourceType, ['VoucherMaster', \App\Models\VoucherMaster::class, 'App\Models\VoucherMaster'])) {
                        $vm = \App\Models\VoucherMaster::find($sourceId);
                        if ($vm) {
                            if (!empty($vm->remarks) && ($desc === 'Payment to vendor' || empty($desc) || strpos($desc, 'Payment to') === 0)) {
                                $desc = $vm->remarks;
                            }
                            if (!empty($vm->voucher_no)) {
                                $voucherRef = $vm->voucher_no;
                            }
                        }
                    }

                    $accountName = '';
                    if ($row['debit'] > 0 && $sourceType) {
                        $accountName = $this->getPaymentAccountName($sourceType, $sourceId);
                    }
                    if ($accountName) {
                        $desc .= ' [A/C: ' . $accountName . ']';
                    }

                    $ref = '-';
                    if (preg_match('/(PINV-[\w-]+|PUR-[\w-]+|PO-[\w-]+|TAX-[\w-]+|INV-[\w-]+|SO-[\w-]+|PRET-[\w-]+|PVID-[\w-]+|RVID-[\w-]+|PA-[\w-]+|PV-[\w-]+|RV-[\w-]+|JV-[\w-]+)/i', $desc, $matches)) {
                        $ref = strtoupper(rtrim($matches[1], '],.)'));
                    } elseif (preg_match('/(?:Bill|Invoice|Receipt|Ref)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                        $ref = strtoupper(rtrim($matches[1], '],.)'));
                    } elseif (preg_match('/(?:Purchase\s+Invoice|Purchase\s+Return|Payment\s+Voucher|Receipt\s+Voucher)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                        $ref = strtoupper(rtrim($matches[1], '],.)'));
                    }

                    if ($ref === '-') {
                        if ($voucherRef) {
                            $ref = $voucherRef;
                        } elseif ($sourceType && in_array($sourceType, ['PaymentVoucher', \App\Models\PaymentVoucher::class])) {
                            $pv = \App\Models\PaymentVoucher::find($sourceId);
                            if ($pv && $pv->pvid) {
                                $ref = $pv->pvid;
                            }
                        }
                    }

                    $entryDate = $row['date'];
                    if ($entryDate instanceof \Carbon\Carbon) {
                        $formattedDate = $entryDate->format('d-M-Y');
                        $sortDate = $entryDate->format('Y-m-d');
                    } else {
                        $formattedDate = \Carbon\Carbon::parse($entryDate)->format('d-M-Y');
                        $sortDate = \Carbon\Carbon::parse($entryDate)->format('Y-m-d');
                    }

                    $allTransactions[] = [
                        'sort_date' => $sortDate,
                        'date' => $formattedDate,
                        'invoice' => $ref,
                        'description' => $desc,
                        'vendor_name' => $vendorName,
                        'debit' => $row['debit'] ?? 0,
                        'credit' => $row['credit'] ?? 0,
                        'balance' => $row['balance'] ?? 0,
                    ];
                }

                $totalClosing += $ledgerData['closing_balance'] ?? $ledgerData['opening_balance'];
            }

            // Sort by date
            usort($allTransactions, function ($a, $b) {
                return strcmp($a['sort_date'], $b['sort_date']);
            });

            // Recalculate running balance across all
            $running = $totalOpening;
            foreach ($allTransactions as &$t) {
                $running += ($t['credit'] - $t['debit']);
                $t['balance'] = $running;
            }

            return response()->json([
                'vendor' => (object)['name' => 'All Vendors'],
                'opening_balance' => $totalOpening,
                'closing_balance' => $totalClosing,
                'transactions' => $allTransactions,
                'report_period' => "$start to $end",
            ]);
        }

        // Single vendor
        $vendor = DB::table('vendors')->where('id', $vendorId)->first();
        if (!$vendor) {
            return response()->json(['error' => 'Vendor not found'], 400);
        }

        $ledgerData = $balanceService->getVendorLedger($vendorId, $start, $end);

        $transactions = collect($ledgerData['transactions'])->map(function ($row) {
            $desc = $row['description'] ?? '';
            $sourceType = $row['source_type'] ?? null;
            $sourceId = $row['source_id'] ?? null;
            $voucherRef = null;

            if ($sourceType && in_array($sourceType, ['VoucherMaster', \App\Models\VoucherMaster::class, 'App\Models\VoucherMaster'])) {
                $vm = \App\Models\VoucherMaster::find($sourceId);
                if ($vm) {
                    if (!empty($vm->remarks) && ($desc === 'Payment to vendor' || empty($desc) || strpos($desc, 'Payment to') === 0)) {
                        $desc = $vm->remarks;
                    }
                    if (!empty($vm->voucher_no)) {
                        $voucherRef = $vm->voucher_no;
                    }
                }
            }

            $accountName = '';
            if ($row['debit'] > 0 && $sourceType) {
                $accountName = $this->getPaymentAccountName($sourceType, $sourceId);
            }
            if ($accountName) {
                $desc .= ' [A/C: ' . $accountName . ']';
            }

            $ref = '-';
            if (preg_match('/(PINV-[\w-]+|PUR-[\w-]+|PO-[\w-]+|TAX-[\w-]+|INV-[\w-]+|SO-[\w-]+|PRET-[\w-]+|PVID-[\w-]+|RVID-[\w-]+|PA-[\w-]+|PV-[\w-]+|RV-[\w-]+|JV-[\w-]+)/i', $desc, $matches)) {
                $ref = strtoupper(rtrim($matches[1], '],.)'));
            } elseif (preg_match('/(?:Bill|Invoice|Receipt|Ref)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                $ref = strtoupper(rtrim($matches[1], '],.)'));
            } elseif (preg_match('/(?:Purchase\s+Invoice|Purchase\s+Return|Payment\s+Voucher|Receipt\s+Voucher)[\s:#]+([A-Za-z0-9\-_]+)/i', $desc, $matches)) {
                $ref = strtoupper(rtrim($matches[1], '],.)'));
            }

            if ($ref === '-') {
                if ($voucherRef) {
                    $ref = $voucherRef;
                } elseif ($sourceType && in_array($sourceType, ['PaymentVoucher', \App\Models\PaymentVoucher::class])) {
                    $pv = \App\Models\PaymentVoucher::find($sourceId);
                    if ($pv && $pv->pvid) {
                        $ref = $pv->pvid;
                    }
                }
            }

            $entryDate = $row['date'];
            if ($entryDate instanceof \Carbon\Carbon) {
                $formattedDate = $entryDate->format('d-M-Y');
            } else {
                $formattedDate = \Carbon\Carbon::parse($entryDate)->format('d-M-Y');
            }

            return [
                'date' => $formattedDate,
                'invoice' => $ref,
                'description' => $desc,
                'debit' => $row['debit'] ?? 0,
                'credit' => $row['credit'] ?? 0,
                'balance' => $row['balance'] ?? 0,
            ];
        });

        return response()->json([
            'vendor' => $vendor,
            'opening_balance' => $ledgerData['opening_balance'],
            'closing_balance' => $ledgerData['closing_balance'] ?? $ledgerData['opening_balance'],
            'transactions' => $transactions,
            'report_period' => "$start to $end",
        ]);
    }

    public function balance_sheet_report()
    {
        return view('admin_panel.reporting.balance_sheet');
    }

    public function fetch_balance_sheet(Request $request)
    {
        $date = $request->date ?: date('Y-m-d');
        // Let's get "As Of Date" balances. If a future date is given, it still acts up to that point.
        // We will include ending day inclusive so we add time OR use <=
        $dateEnd = $date . ' 23:59:59';

        $balanceService = app(\App\Services\BalanceService::class);

        // 1. Current Assets
        // Cash in Hand (head_id = 1)
        // Cash at Bank (Usually head_id = 1, we can split them if we can identify them, but we'll show all assets)
        $assetAccounts = DB::table('accounts')->whereIn('head_id', [1, 2])->get();
        $cashAccounts = [];
        $totalCashBank = 0;

        foreach ($assetAccounts as $acc) {
            // Need balance up to Date from Journal Entries
            $balance = DB::table('journal_entries')
                ->where('account_id', $acc->id)
                ->where('entry_date', '<=', $dateEnd)
                ->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as total')
                ->value('total') ?? 0;
            
            $computed_balance = $acc->opening_balance + $balance;
            if ($computed_balance != 0) {
                $cashAccounts[] = [
                    'name' => $acc->title,
                    'balance' => $computed_balance
                ];
                $totalCashBank += $computed_balance;
            }
        }

        // Account Receivables
        $customers = DB::table('customers')->get();
        $totalReceivables = 0;
        foreach ($customers as $c) {
            $bal = $balanceService->getCustomerBalanceBeforeDate($c->id, $dateEnd);
            $totalReceivables += $bal;
        }

        // Stock in Trade
        // Current Stock = Initial + Purchased - Sold
        $products = DB::table('products')->get();
        $totalInventory = 0;
        foreach ($products as $p) {
            // Initial
            $initial = (float) DB::table('stock_movements')
                ->where('product_id', $p->id)
                ->where('ref_type', 'INIT')
                ->where('created_at', '<=', $dateEnd)
                ->sum('qty');

            // Purchased
            [$purchased, $purchaseAmount] = $this->getPurchasedQtyAndNetAmount($p->id, ['before' => $dateEnd]);

            // Sold
            $saleStats = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sale_items.product_id', $p->id)
                ->where('sales.created_at', '<=', $dateEnd)
                ->selectRaw('COALESCE(SUM(sale_items.qty),0) as total_qty')
                ->first();

            $sold = (float) $saleStats->total_qty;

            $balance = $initial + $purchased - $sold;

            // Average Cost
            $productPurchPrice = 0;
            if ($p->size_mode === 'by_size') {
                $m2PerPiece = (float) ($p->pieces_per_m2 ?? 0);
                $purchPerM2 = (float) ($p->purchase_price_per_m2 ?? 0);
                $productPurchPrice = $m2PerPiece * $purchPerM2;
            } else {
                $productPurchPrice = (float) ($p->purchase_price_per_piece ?? 0);
            }

            $initialAmount = $initial * $productPurchPrice;
            $totalQtyIn = $initial + $purchased;
            $avgCost = $totalQtyIn > 0 ? ($initialAmount + $purchaseAmount) / $totalQtyIn : $productPurchPrice;

            if ($balance > 0) {
                $totalInventory += ($balance * $avgCost);
            }
        }

        $currentAssetsTotal = $totalCashBank + $totalReceivables + $totalInventory;
        $fixedAssetsTotal = 0; // if you have fixed assets head, you can add here
        $totalAssets = $currentAssetsTotal + $fixedAssetsTotal;

        // 2. Liabilities
        $vendors = DB::table('vendors')->get();
        $totalPayables = 0;
        foreach ($vendors as $v) {
            $bal = $balanceService->getVendorBalanceBeforeDate($v->id, $dateEnd);
            $totalPayables += $bal; // Vendor Balance (Cr is positive from BalanceService view)
        }
        $currentLiabilitiesTotal = $totalPayables;

        // 3. Owner's Equity (Equity = Assets - Liabilities)
        $equityTotal = $totalAssets - $currentLiabilitiesTotal;
        $totalLiabilitiesAndEquity = $currentLiabilitiesTotal + $equityTotal;

        return response()->json([
            'date' => date('d-M-Y', strtotime($date)),
            'assets' => [
                'cash_bank' => $cashAccounts,
                'total_cash_bank' => $totalCashBank,
                'receivables' => $totalReceivables,
                'inventory' => $totalInventory,
                'current_total' => $currentAssetsTotal,
                'fixed_total' => $fixedAssetsTotal,
                'total' => $totalAssets
            ],
            'liabilities' => [
                'payables' => $totalPayables,
                'current_total' => $currentLiabilitiesTotal,
                'equity' => $equityTotal,
                'total' => $totalLiabilitiesAndEquity
            ]
        ]);
    }

    public function recovery_report()
    {
        return view('admin_panel.reporting.recovery_report');
    }

    public function fetch_recovery(Request $request)
    {
        $startDate = $request->start_date ?: '2000-01-01';
        $endDate = $request->end_date ?: date('Y-m-d');
        $dateEndParams = $endDate . ' 23:59:59';
        
        $balanceService = app(\App\Services\BalanceService::class);
        $customers = DB::table('customers')->orderBy('customer_name')->get();
        
        $rows = [];
        $totalOpening = 0;
        $totalSales = 0;
        $totalReceived = 0;
        $totalFinal = 0;

        foreach ($customers as $index => $c) {
            $initialOpening = (float) ($c->opening_balance ?? 0);

            $priorStats = DB::table('journal_entries')
                ->where('party_type', \App\Models\Customer::class)
                ->where('party_id', $c->id)
                ->where('entry_date', '<', $startDate)
                ->where('description', 'NOT LIKE', 'Opening Balance%')
                ->selectRaw('COALESCE(SUM(debit), 0) as debits, COALESCE(SUM(credit), 0) as credits')
                ->first();

            $priorDebits = (float) ($priorStats->debits ?? 0);
            $priorCredits = (float) ($priorStats->credits ?? 0);

            $opening = $initialOpening + $priorDebits - $priorCredits;

            $periodStats = DB::table('journal_entries')
                ->where('party_type', \App\Models\Customer::class)
                ->where('party_id', $c->id)
                ->whereBetween('entry_date', [$startDate, $dateEndParams])
                ->where('description', 'NOT LIKE', 'Opening Balance%')
                ->selectRaw('COALESCE(SUM(debit), 0) as debits, COALESCE(SUM(credit), 0) as credits')
                ->first();

            $sales = (float) ($periodStats->debits ?? 0);
            $received = (float) ($periodStats->credits ?? 0);

            $final = $opening + $sales - $received;

            if (abs($opening) > 0 || abs($sales) > 0 || abs($received) > 0 || abs($final) > 0) {
                $rows[] = [
                    'sr' => count($rows) + 1,
                    'party' => $c->customer_name,
                    'opening' => $opening,
                    'sales' => $sales,
                    'received' => $received,
                    'final' => $final
                ];

                $totalOpening += $opening;
                $totalSales += $sales;
                $totalReceived += $received;
                $totalFinal += $final;
            }
        }

        return response()->json([
            'date_range' => date('d-m-Y', strtotime($startDate)) . ' to ' . date('d-m-Y', strtotime($endDate)),
            'rows' => $rows,
            'totals' => [
                'opening' => $totalOpening,
                'sales' => $totalSales,
                'received' => $totalReceived,
                'final' => $totalFinal
            ]
        ]);
    }

    public function payable_report()
    {
        return view('admin_panel.reporting.payable_report');
    }

    public function fetch_payable(Request $request)
    {
        $startDate = $request->start_date ?: '2000-01-01';
        $endDate = $request->end_date ?: date('Y-m-d');
        $dateEndParams = $endDate . ' 23:59:59';
        
        $balanceService = app(\App\Services\BalanceService::class);
        $vendors = DB::table('vendors')->orderBy('name')->get();
        $apId = $balanceService->getAccountsPayableId();
        
        $rows = [];
        $totalOpening = 0;
        $totalPurchases = 0;
        $totalPaid = 0;
        $totalFinal = 0;

        foreach ($vendors as $v) {
            $initialOpening = (float) ($v->opening_balance ?? 0);

            $priorStats = DB::table('journal_entries')
                ->where('party_type', \App\Models\Vendor::class)
                ->where('party_id', $v->id)
                ->where('entry_date', '<', $startDate)
                ->where('description', 'NOT LIKE', 'Opening Balance%')
                ->selectRaw('COALESCE(SUM(credit), 0) as credits, COALESCE(SUM(debit), 0) as debits')
                ->first();

            $priorCredits = (float) ($priorStats->credits ?? 0);
            $priorDebits = (float) ($priorStats->debits ?? 0);

            $opening = $initialOpening + $priorCredits - $priorDebits;
            
            $purchasesRaw = DB::table('purchases')
                ->where('vendor_id', $v->id)
                ->where('status_purchase', 'approved')
                ->whereBetween('purchase_date', [$startDate, $endDate])
                ->sum('net_amount');

            $returnsRaw = DB::table('purchase_returns')
                ->where('vendor_id', $v->id)
                ->whereBetween('return_date', [$startDate, $endDate])
                ->sum('net_amount');
            
            $purchases = (float) $purchasesRaw - (float) $returnsRaw;

            $paid = (float) \App\Models\JournalEntry::where('party_type', \App\Models\Vendor::class)
                ->where('party_id', $v->id)
                ->where('account_id', $apId)
                ->whereBetween('entry_date', [$startDate, $dateEndParams])
                ->where('description', 'NOT LIKE', 'Opening Balance%')
                ->sum('debit');
            
            $final = $opening + $purchases - $paid;

            if (abs($opening) > 0.01 || abs($purchases) > 0.01 || abs($paid) > 0.01 || abs($final) > 0.01) {
                $rows[] = [
                    'sr' => count($rows) + 1,
                    'party' => $v->name,
                    'opening' => $opening,
                    'purchases' => $purchases,
                    'paid' => $paid,
                    'final' => $final
                ];

                $totalOpening += $opening;
                $totalPurchases += $purchases;
                $totalPaid += $paid;
                $totalFinal += $final;
            }
        }

        return response()->json([
            'date_range' => date('d-m-Y', strtotime($startDate)) . ' to ' . date('d-m-Y', strtotime($endDate)),
            'rows' => $rows,
            'totals' => [
                'opening' => $totalOpening,
                'purchases' => $totalPurchases,
                'paid' => $totalPaid,
                'final' => $totalFinal
            ]
        ]);
    }

    public function parties_balance_report()
    {
        return view('admin_panel.reporting.parties_balance_report');
    }

    public function fetch_parties_balance(Request $request)
    {
        $reportType = $request->report_type ?: 'BOTH'; // RECEIVABLE, PAYABLE, BOTH
        $showZero = $request->show_zero == 'true';
        $searchParty = $request->party_name;
        $searchMobile = $request->mobile;
        
        $balanceService = app(\App\Services\BalanceService::class);
        $apId = $balanceService->getAccountsPayableId();
        
        $parties = [];
        
        // Fetch Customers in 1 Batch Query
        if ($reportType == 'BOTH' || $reportType == 'RECEIVABLE') {
            $custBalances = DB::table('journal_entries')
                ->where('party_type', \App\Models\Customer::class)
                ->selectRaw('party_id, COALESCE(SUM(debit) - SUM(credit), 0) as balance')
                ->groupBy('party_id')
                ->pluck('balance', 'party_id');

            $customers = DB::table('customers')->get();
            foreach ($customers as $c) {
                if ($searchParty && stripos($c->customer_name, $searchParty) === false) continue;
                if ($searchMobile && stripos($c->mobile, $searchMobile) === false) continue;
                
                $balance = (float) ($custBalances[$c->id] ?? 0);
                $parties[] = [
                    'code' => sprintf("C%04d", $c->id),
                    'title' => $c->customer_name,
                    'mobile' => $c->mobile,
                    'balance' => $balance,
                    'type' => 'customer'
                ];
            }
        }

        // Fetch Vendors in 1 Batch Query
        if ($reportType == 'BOTH' || $reportType == 'PAYABLE') {
            $vendorBalances = DB::table('journal_entries')
                ->where('party_type', \App\Models\Vendor::class)
                ->where('account_id', $apId)
                ->selectRaw('party_id, COALESCE(SUM(credit) - SUM(debit), 0) as balance')
                ->groupBy('party_id')
                ->pluck('balance', 'party_id');

            $vendors = DB::table('vendors')->get();
            foreach ($vendors as $v) {
                if ($searchParty && stripos($v->name, $searchParty) === false) continue;
                if ($searchMobile && stripos($v->phone, $searchMobile) === false) continue;
                
                $balance = (float) ($vendorBalances[$v->id] ?? 0);
                $parties[] = [
                    'code' => sprintf("V%04d", $v->id),
                    'title' => $v->name,
                    'mobile' => $v->phone,
                    'balance' => -$balance,
                    'type' => 'vendor'
                ];
            }
        }

        $rows = [];
        $totalReceivable = 0;
        $totalPayable = 0;
        $sr = 1;

        foreach ($parties as $p) {
            $bal = $p['balance'];
            
            $receivable = 0;
            $payable = 0;

            if ($bal > 0) {
                $receivable = $bal;
            } elseif ($bal < 0) {
                $payable = abs($bal);
            }

            // Apply strict type filters if there's any overflow
            if ($reportType == 'RECEIVABLE' && $receivable == 0 && !$showZero) continue;
            if ($reportType == 'PAYABLE' && $payable == 0 && !$showZero) continue;
            
            if (!$showZero && $receivable == 0 && $payable == 0) continue;

            $rows[] = [
                'sr' => $sr++,
                'code' => $p['code'],
                'title' => $p['title'],
                'mobile' => $p['mobile'] ?? '-',
                'receivable' => $receivable,
                'payable' => $payable,
                'notes' => ''
            ];

            $totalReceivable += $receivable;
            $totalPayable += $payable;
        }

        return response()->json([
            'rows' => $rows,
            'totals' => [
                'receivable' => $totalReceivable,
                'payable' => $totalPayable
            ]
        ]);
    }
    public function aging_report()
    {
        return view('admin_panel.reporting.aging_report');
    }

    public function fetch_aging(Request $request)
    {
        $type     = $request->type ?: 'receivable'; // receivable | payable
        $asOfDate = $request->as_of_date ?: date('Y-m-d');
        $today    = \Carbon\Carbon::parse($asOfDate);

        $balanceService = app(\App\Services\BalanceService::class);

        $rows = [];
        $grandTotal     = 0;
        $grandCurrent   = 0;
        $grand15        = 0;
        $grand30        = 0;
        $grand45        = 0;
        $grand60        = 0;
        $grand75        = 0;
        $grand90plus    = 0;

        if ($type === 'receivable') {
            // Customer Aging: Each Sale invoice outstanding
            $customers = DB::table('customers')->get();

            foreach ($customers as $c) {
                $totalBalance = $balanceService->getCustomerBalance($c->id);
                if ($totalBalance <= 0) continue; // skip if no balance

                // Get all sale invoices for this customer
                $invoices = DB::table('sales')
                    ->where('customer_id', $c->id)
                    ->where('created_at', '<=', $asOfDate . ' 23:59:59')
                    ->select('id', 'invoice_no', 'total_net', 'created_at')
                    ->orderBy('created_at')
                    ->get();

                // Distribute total balance across invoices by age (FIFO)
                $remaining = $totalBalance;

                $bucket_current = 0;
                $bucket_15 = 0;
                $bucket_30 = 0;
                $bucket_45 = 0;
                $bucket_60 = 0;
                $bucket_75 = 0;
                $bucket_90plus = 0;

                foreach ($invoices as $inv) {
                    if ($remaining <= 0) break;
                    $invAmt  = min((float) $inv->total_net, $remaining);
                    $days    = (int) \Carbon\Carbon::parse($inv->created_at)->diffInDays($today);
                    $remaining -= $invAmt;

                    if ($days == 0)      $bucket_current += $invAmt;
                    elseif ($days <= 15) $bucket_15      += $invAmt;
                    elseif ($days <= 30) $bucket_30      += $invAmt;
                    elseif ($days <= 45) $bucket_45      += $invAmt;
                    elseif ($days <= 60) $bucket_60      += $invAmt;
                    elseif ($days <= 75) $bucket_75      += $invAmt;
                    else                 $bucket_90plus  += $invAmt;
                }

                // Any remaining (from opening balance) goes to 90+
                if ($remaining > 0) $bucket_90plus += $remaining;

                $rows[] = [
                    'name'      => $c->customer_name,
                    'mobile'    => $c->mobile ?? '',
                    'total'     => $totalBalance,
                    'current'   => $bucket_current,
                    '15d'       => $bucket_15,
                    '30d'       => $bucket_30,
                    '45d'       => $bucket_45,
                    '60d'       => $bucket_60,
                    '75d'       => $bucket_75,
                    '90plus'    => $bucket_90plus,
                ];

                $grandTotal   += $totalBalance;
                $grandCurrent += $bucket_current;
                $grand15      += $bucket_15;
                $grand30      += $bucket_30;
                $grand45      += $bucket_45;
                $grand60      += $bucket_60;
                $grand75      += $bucket_75;
                $grand90plus  += $bucket_90plus;
            }
        } else {
            // Vendor Aging (Payable)
            $vendors = DB::table('vendors')->get();

            foreach ($vendors as $v) {
                $totalBalance = $balanceService->getVendorBalance($v->id);
                if ($totalBalance <= 0) continue; // we owe them

                $invoices = DB::table('purchases')->whereNull('deleted_at')
                    ->where('vendor_id', $v->id)
                    ->where('purchase_date', '<=', $asOfDate)
                    ->where('status_purchase', 'approved')
                    ->select('id', 'invoice_no', 'net_amount', 'purchase_date')
                    ->orderBy('purchase_date')
                    ->get();

                $remaining = $totalBalance;

                $bucket_current = 0;
                $bucket_15 = 0;
                $bucket_30 = 0;
                $bucket_45 = 0;
                $bucket_60 = 0;
                $bucket_75 = 0;
                $bucket_90plus = 0;

                foreach ($invoices as $inv) {
                    if ($remaining <= 0) break;
                    $invAmt  = min((float) $inv->net_amount, $remaining);
                    $days    = (int) \Carbon\Carbon::parse($inv->purchase_date)->diffInDays($today);
                    $remaining -= $invAmt;

                    if ($days == 0)      $bucket_current += $invAmt;
                    elseif ($days <= 15) $bucket_15      += $invAmt;
                    elseif ($days <= 30) $bucket_30      += $invAmt;
                    elseif ($days <= 45) $bucket_45      += $invAmt;
                    elseif ($days <= 60) $bucket_60      += $invAmt;
                    elseif ($days <= 75) $bucket_75      += $invAmt;
                    else                 $bucket_90plus  += $invAmt;
                }

                if ($remaining > 0) $bucket_90plus += $remaining;

                $rows[] = [
                    'name'      => $v->name,
                    'mobile'    => $v->phone ?? '',
                    'total'     => $totalBalance,
                    'current'   => $bucket_current,
                    '15d'       => $bucket_15,
                    '30d'       => $bucket_30,
                    '45d'       => $bucket_45,
                    '60d'       => $bucket_60,
                    '75d'       => $bucket_75,
                    '90plus'    => $bucket_90plus,
                ];

                $grandTotal   += $totalBalance;
                $grandCurrent += $bucket_current;
                $grand15      += $bucket_15;
                $grand30      += $bucket_30;
                $grand45      += $bucket_45;
                $grand60      += $bucket_60;
                $grand75      += $bucket_75;
                $grand90plus  += $bucket_90plus;
            }
        }

        return response()->json([
            'as_of_date' => $today->format('d-M-Y'),
            'rows'       => $rows,
            'totals'     => [
                'total'     => $grandTotal,
                'current'   => $grandCurrent,
                '15d'       => $grand15,
                '30d'       => $grand30,
                '45d'       => $grand45,
                '60d'       => $grand60,
                '75d'       => $grand75,
                '90plus'    => $grand90plus,
            ]
        ]);
    }
    public function executive_report()
    {
        return view('admin_panel.reporting.executive_report');
    }

    public function fetch_executive_report(Request $request)
    {
        $today = date('Y-m-d');
        $startOfMonth = date('Y-m-01');
        $endOfMonth = date('Y-m-t');

        // Sales
        $salesToday = DB::table('sales')->whereDate('created_at', $today)->sum('total_net');
        $salesMonth = DB::table('sales')->whereBetween('created_at', [$startOfMonth . ' 00:00:00', $endOfMonth . ' 23:59:59'])->sum('total_net');

        // Purchases
        $purchasesToday = DB::table('purchases')->whereNull('deleted_at')->whereDate('purchase_date', $today)->sum('net_amount');
        $purchasesMonth = DB::table('purchases')->whereNull('deleted_at')->whereBetween('purchase_date', [$startOfMonth, $endOfMonth])->sum('net_amount');

        // Expenses
        $expensesTodayV1 = DB::table('expense_vouchers')->where('entry_date', $today)->sum('total_amount');
        $expensesTodayV2 = DB::table('voucher_masters')->where('voucher_type', 'expense')->where('date', $today)->sum('total_amount');
        $expensesToday = $expensesTodayV1 + $expensesTodayV2;

        $expensesMonthV1 = DB::table('expense_vouchers')->whereBetween('entry_date', [$startOfMonth, $endOfMonth])->sum('total_amount');
        $expensesMonthV2 = DB::table('voucher_masters')->where('voucher_type', 'expense')->whereBetween('date', [$startOfMonth, $endOfMonth])->sum('total_amount');
        $expensesMonth = $expensesMonthV1 + $expensesMonthV2;

        // Cash & Bank Balances
        $cashAccounts = DB::table('accounts')
            ->join('account_heads', 'accounts.head_id', '=', 'account_heads.id')
            ->where('account_heads.name', 'like', '%Cash%')
            ->select('accounts.title', 'accounts.current_balance')
            ->get();

        $bankAccounts = DB::table('accounts')
            ->join('account_heads', 'accounts.head_id', '=', 'account_heads.id')
            ->where('account_heads.name', 'like', '%Bank%')
            ->select('accounts.title', 'accounts.current_balance')
            ->get();

        $balanceService = app(\App\Services\BalanceService::class);
        
        // Receivables (Customers) in Single Query
        $totalReceivables = DB::table('journal_entries')
            ->where('party_type', \App\Models\Customer::class)
            ->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as total')
            ->value('total') ?? 0;

        // Payables (Vendors) in Single Query
        $apId = $balanceService->getAccountsPayableId();
        $totalPayables = DB::table('journal_entries')
            ->where('party_type', \App\Models\Vendor::class)
            ->where('account_id', $apId)
            ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as total')
            ->value('total') ?? 0;

        // Top 10 Customers by Profit
        $customers = DB::table('customers')->get();
        $customerProfits = [];
        foreach ($customers as $c) {
            $saleStats = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('products', 'products.id', '=', 'sale_items.product_id')
                ->where('sales.customer_id', $c->id)
                ->selectRaw('
                    SUM(sale_items.total) as revenue, 
                    SUM(sale_items.total_pieces * products.purchase_price_per_piece) as cogs
                ')
                ->first();

            $revenue = (float) ($saleStats->revenue ?? 0);
            $cogs = (float) ($saleStats->cogs ?? 0);
            $profit = $revenue - $cogs;

            if ($revenue > 0) {
                $customerProfits[] = [
                    'id' => $c->id,
                    'name' => $c->customer_name,
                    'profit' => $profit,
                    'revenue' => $revenue,
                    'balance' => $balanceService->getCustomerBalance($c->id)
                ];
            }
        }

        // Sort by profit descending
        usort($customerProfits, fn($a, $b) => $b['profit'] <=> $a['profit']);
        $topCustomers = array_slice($customerProfits, 0, 10);

        return response()->json([
            'sales' => [
                'today' => $salesToday,
                'month' => $salesMonth,
            ],
            'purchases' => [
                'today' => $purchasesToday,
                'month' => $purchasesMonth,
            ],
            'expenses' => [
                'today' => $expensesToday,
                'month' => $expensesMonth,
            ],
            'accounts' => [
                'cash' => $cashAccounts,
                'bank' => $bankAccounts,
            ],
            'receivables' => $totalReceivables,
            'payables' => $totalPayables,
            'top_customers' => $topCustomers,
        ]);
    }

    private function getPurchasedQtyAndNetAmount(int $productId, $dateFilter = [], $warehouseId = null): array
    {
        $query = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')->whereNull('purchases.deleted_at')
            ->where('purchase_items.product_id', $productId)
            ->whereIn('purchases.status_purchase', ['approved', 'posted', 'Returned', 'Partial']);

        if ($warehouseId && $warehouseId !== 'all') {
            $query->where('purchases.warehouse_id', $warehouseId);
        }

        if (is_array($dateFilter) && !empty($dateFilter)) {
            if (isset($dateFilter['before'])) {
                $query->where('purchases.purchase_date', '<=', $dateFilter['before']);
            }
            if (isset($dateFilter['from']) && !empty($dateFilter['from'])) {
                $query->whereDate('purchases.created_at', '>=', $dateFilter['from']);
            }
            if (isset($dateFilter['to']) && !empty($dateFilter['to'])) {
                $query->whereDate('purchases.created_at', '<=', $dateFilter['to']);
            }
        }

        $result = $query->select(DB::raw("
            COALESCE(SUM(
                CASE
                    WHEN LOWER(purchase_items.unit) IN ('carton', 'ctn', 'box')
                    THEN purchase_items.qty * COALESCE(NULLIF(purchase_items.pieces_per_box, 0), 1)
                    WHEN LOWER(purchase_items.unit) IN ('gm', 'g')
                    THEN purchase_items.qty / 1000.0
                    ELSE purchase_items.qty
                END
            ), 0) as total_qty,
            COALESCE(SUM(
                CASE
                    WHEN COALESCE(purchases.subtotal, 0) > 0
                    THEN purchase_items.line_total / purchases.subtotal * purchases.net_amount
                    ELSE purchase_items.line_total
                END
            ), 0) as total_net_amount
        "))->first();

        return [(float) $result->total_qty, (float) $result->total_net_amount];
    }

    /**
     * Match a sale item to a specific variant based on size and color stored in color field.
     */
    private function matchSaleItemToVariant($saleItem, $variant, $isDefaultVariant = false)
    {
        $itemColor = $saleItem->color ?? null;
        if (empty($itemColor)) {
            return !empty($variant['is_base_variant']) 
                || (isset($variant['conv_factor']) && (float)$variant['conv_factor'] == 1)
                || $isDefaultVariant;
        }

        $itemVariant = [];
        $b64Decoded = base64_decode($itemColor, true);
        if ($b64Decoded !== false) {
            $json = json_decode($b64Decoded, true);
            if (is_array($json)) {
                $itemVariant = $json;
            }
        }
        if (empty($itemVariant)) {
            $json = json_decode($itemColor, true);
            if (is_array($json)) {
                $itemVariant = $json;
            }
        }

        if (empty($itemVariant)) {
            // Simple string comparison
            return strtolower(trim($itemColor)) === strtolower(trim($variant['color'] ?? ''));
        }

        // 1. Compare barcodes if present on both sides
        $vBarcode = trim($variant['barcode'] ?? '');
        $itemBarcode = trim($itemVariant['barcode'] ?? '');
        if (!empty($vBarcode) && !empty($itemBarcode)) {
            return $vBarcode === $itemBarcode;
        }

        // 2. Compare base variant status if present
        if (isset($variant['is_base_variant']) && isset($itemVariant['is_base_variant'])) {
            $vIsBase = (int) $variant['is_base_variant'];
            $itemIsBase = (int) $itemVariant['is_base_variant'];
            if ($vIsBase !== $itemIsBase) {
                return false;
            }
        }

        // 3. Compare conversion factors if present
        if (isset($variant['conv_factor']) && isset($itemVariant['conv_factor'])) {
            $vConv = (float) $variant['conv_factor'];
            $itemConv = (float) $itemVariant['conv_factor'];
            if ($vConv > 0 && $itemConv > 0 && abs($vConv - $itemConv) > 0.0001) {
                return false;
            }
        }

        // 4. Compare unit names if present
        $vUnit = strtolower(trim($variant['unit'] ?? ''));
        $itemUnit = strtolower(trim($itemVariant['unit'] ?? ''));
        if (!empty($vUnit) && !empty($itemUnit) && $vUnit !== $itemUnit) {
            return false;
        }

        // 5. Compare name, color and size
        $vColor = strtolower(trim($variant['color'] ?? '-'));
        $vSize = strtolower(trim($variant['size'] ?? '-'));
        $vName = strtolower(trim($variant['name'] ?? ''));

        $itemVColor = strtolower(trim($itemVariant['color'] ?? ($itemVariant['color_val'] ?? '-')));
        $itemVSize = strtolower(trim($itemVariant['size'] ?? ($itemVariant['size_val'] ?? '-')));
        $itemVName = strtolower(trim($itemVariant['name'] ?? ''));

        if ($vColor === '') $vColor = '-';
        if ($vSize === '') $vSize = '-';
        if ($itemVColor === '') $itemVColor = '-';
        if ($itemVSize === '') $itemVSize = '-';

        $colorSizeMatch = ($vColor === $itemVColor && $vSize === $itemVSize);

        if ($vName !== '' && $itemVName !== '') {
            return $colorSizeMatch && ($vName === $itemVName);
        }

        return $colorSizeMatch;
    }

    /**
     * Match a stock adjustment note to a specific variant based on size and color.
     */
    private function matchAdjustmentToVariant($adjItem, $variant)
    {
        if (isset($adjItem->ref_type) && $adjItem->ref_type === 'INIT') {
            return false;
        }

        $note = strtolower($adjItem->note ?? '');
        if (empty($note) || $note === 'initial stock') {
            return false;
        }

        $vSize  = strtolower(trim($variant['size'] ?? '-'));
        $vColor = strtolower(trim($variant['color'] ?? '-'));
        $vName  = strtolower(trim($variant['name'] ?? ''));

        $sizeMatch = true;
        if ($vSize !== '-' && !empty($vSize)) {
            $pattern = '/\b' . preg_quote($vSize, '/') . '\b/i';
            $sizeMatch = preg_match($pattern, $note) === 1;
        }

        $colorMatch = true;
        if ($vColor !== '-' && !empty($vColor)) {
            $pattern = '/\b' . preg_quote($vColor, '/') . '\b/i';
            $colorMatch = preg_match($pattern, $note) === 1;
        }

        return $sizeMatch && $colorMatch;
    }

    /**
     * Product Sale Customer Wise Report View
     */
    public function product_sale_customer_wise_report(Request $request)
    {
        $customers  = \App\Models\Customer::orderBy('customer_name')->get();
        $products   = \App\Models\Product::orderBy('item_name')->get();
        $categories = \App\Models\Category::orderBy('name')->get();
        $brands     = \App\Models\Brand::orderBy('name')->get();

        return view('admin_panel.reporting.product_sale_customer_wise_report', compact('customers', 'products', 'categories', 'brands'));
    }

    /**
     * Fetch Product Sale Customer Wise Report Data (AJAX with Multi-Select)
     */
    public function fetchProductSaleCustomerWise(Request $request)
    {
        $fromDate = $request->from_date;
        $toDate   = $request->to_date;

        // Normalize filters into arrays for Multi-Select support
        $customerIds = is_array($request->customer_id) ? $request->customer_id : ($request->customer_id && $request->customer_id !== 'all' ? [$request->customer_id] : []);
        $productIds  = is_array($request->product_id) ? $request->product_id : ($request->product_id && $request->product_id !== 'all' ? [$request->product_id] : []);
        $categoryIds = is_array($request->category_id) ? $request->category_id : ($request->category_id && $request->category_id !== 'all' ? [$request->category_id] : []);
        $brandIds    = is_array($request->brand_id) ? $request->brand_id : ($request->brand_id && $request->brand_id !== 'all' ? [$request->brand_id] : []);

        // Filter out 'all' values
        $customerIds = array_filter($customerIds, fn($v) => $v !== 'all' && !empty($v));
        $productIds  = array_filter($productIds, fn($v) => $v !== 'all' && !empty($v));
        $categoryIds = array_filter($categoryIds, fn($v) => $v !== 'all' && !empty($v));
        $brandIds    = array_filter($brandIds, fn($v) => $v !== 'all' && !empty($v));

        // 1. Query Sales Items
        $salesQuery = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('customers', 'sales.customer_id', '=', 'customers.id')
            ->leftJoin('products', 'sale_items.product_id', '=', 'products.id')
            ->leftJoin('brands', 'products.brand_id', '=', 'brands.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->select(
                'sales.customer_id',
                DB::raw("COALESCE(customers.customer_name, 'Walking Customer') as customer_name"),
                DB::raw("COALESCE(customers.customer_id, 'N/A') as customer_code"),
                'customers.mobile as customer_mobile',
                'customers.address as customer_city',
                'sale_items.product_id',
                DB::raw("COALESCE(products.item_code, 'MANUAL') as product_code"),
                DB::raw("COALESCE(sale_items.product_name, products.item_name) as product_name"),
                DB::raw("COALESCE(brands.name, '-') as brand_name"),
                DB::raw("COALESCE(categories.name, '-') as category_name"),
                DB::raw("SUM(sale_items.total_pieces) as sold_qty"),
                DB::raw("SUM(sale_items.total) as gross_amount"),
                DB::raw("COUNT(DISTINCT sales.id) as invoice_count")
            )
            ->where(function ($q) {
                $q->whereNull('sales.sale_type')
                  ->orWhere('sales.sale_type', 'direct_sale')
                  ->orWhere(function ($q2) {
                      $q2->where('sales.sale_type', 'sales_order')
                         ->where('sales.sale_status', 'posted')
                         ->where('sales.invoice_no', 'not like', 'SO-%');
                  });
            })
            ->where(function ($q) {
                $q->whereNull('sales.sale_status')
                  ->orWhereIn('sales.sale_status', ['posted', 'completed', 'returned']);
            })
            ->where('sales.sale_type', '!=', 'quotation')
            ->where('sales.invoice_no', 'not like', 'SO-%')
            ->where('sales.invoice_no', 'not like', 'QUO-%');

        if ($fromDate) {
            $salesQuery->whereDate('sales.created_at', '>=', $fromDate);
        }
        if ($toDate) {
            $salesQuery->whereDate('sales.created_at', '<=', $toDate);
        }
        if (!empty($customerIds)) {
            $salesQuery->whereIn('sales.customer_id', $customerIds);
        }
        if (!empty($productIds)) {
            $salesQuery->whereIn('sale_items.product_id', $productIds);
        }
        if (!empty($categoryIds)) {
            $salesQuery->whereIn('products.category_id', $categoryIds);
        }
        if (!empty($brandIds)) {
            $salesQuery->whereIn('products.brand_id', $brandIds);
        }

        $salesData = $salesQuery->groupBy(
            'sales.customer_id',
            'customers.customer_name',
            'customers.customer_id',
            'customers.mobile',
            'customers.address',
            'sale_items.product_id',
            'products.item_code',
            'sale_items.product_name',
            'products.item_name',
            'brands.name',
            'categories.name'
        )->get();

        // 2. Query Returns Data
        $returnQuery = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->select(
                'sale_returns.customer_id',
                'sale_return_items.product_id',
                DB::raw("SUM(sale_return_items.qty) as return_qty"),
                DB::raw("SUM(sale_return_items.line_total) as return_amount")
            )
            ->whereIn('sale_returns.status', ['approved', 'posted', 'completed']);

        if ($fromDate) {
            $returnQuery->whereDate('sale_returns.created_at', '>=', $fromDate);
        }
        if ($toDate) {
            $returnQuery->whereDate('sale_returns.created_at', '<=', $toDate);
        }
        if (!empty($customerIds)) {
            $returnQuery->whereIn('sale_returns.customer_id', $customerIds);
        }
        if (!empty($productIds)) {
            $returnQuery->whereIn('sale_return_items.product_id', $productIds);
        }

        $returnsData = $returnQuery->groupBy('sale_returns.customer_id', 'sale_return_items.product_id')->get();

        // Build Lookup key for returns: "cust_id_prod_id"
        $returnsLookup = [];
        foreach ($returnsData as $r) {
            $key = ($r->customer_id ?? 0) . '_' . ($r->product_id ?? 0);
            $returnsLookup[$key] = [
                'return_qty' => (float) $r->return_qty,
                'return_amount' => (float) $r->return_amount,
            ];
        }

        // 3. Group by Customer
        $grouped = [];
        $totalInvoicesCount = 0;
        $totalSoldQty = 0;
        $totalReturnQty = 0;
        $totalNetQty = 0;
        $totalGrossAmount = 0;
        $totalReturnAmount = 0;
        $totalNetSaleAmount = 0;

        foreach ($salesData as $row) {
            $custId = $row->customer_id ?? 0;
            $custName = $row->customer_name ?: 'Walking Customer';

            if (!isset($grouped[$custId])) {
                $grouped[$custId] = [
                    'customer_id' => $custId,
                    'customer_name' => $custName,
                    'customer_code' => $row->customer_code,
                    'customer_mobile' => $row->customer_mobile ?: '-',
                    'customer_city' => $row->customer_city ?: '-',
                    'gross_amount' => 0,
                    'return_amount' => 0,
                    'net_amount' => 0,
                    'sold_qty' => 0,
                    'return_qty' => 0,
                    'net_qty' => 0,
                    'products' => [],
                ];
            }

            $prodId = $row->product_id ?? 0;
            $lookupKey = $custId . '_' . $prodId;
            $retQty = isset($returnsLookup[$lookupKey]) ? $returnsLookup[$lookupKey]['return_qty'] : 0;
            $retAmt = isset($returnsLookup[$lookupKey]) ? $returnsLookup[$lookupKey]['return_amount'] : 0;

            $soldQty = (float) $row->sold_qty;
            $grossAmt = (float) $row->gross_amount;
            $netQty = $soldQty - $retQty;
            $netAmt = $grossAmt - $retAmt;
            $avgPrice = $soldQty > 0 ? ($grossAmt / $soldQty) : 0;

            $grouped[$custId]['products'][] = [
                'product_id' => $prodId,
                'product_code' => $row->product_code,
                'product_name' => $row->product_name,
                'brand_name' => $row->brand_name,
                'category_name' => $row->category_name,
                'sold_qty' => $soldQty,
                'avg_price' => $avgPrice,
                'gross_amount' => $grossAmt,
                'return_qty' => $retQty,
                'return_amount' => $retAmt,
                'net_qty' => $netQty,
                'net_amount' => $netAmt,
            ];

            $grouped[$custId]['gross_amount'] += $grossAmt;
            $grouped[$custId]['return_amount'] += $retAmt;
            $grouped[$custId]['net_amount'] += $netAmt;
            $grouped[$custId]['sold_qty'] += $soldQty;
            $grouped[$custId]['return_qty'] += $retQty;
            $grouped[$custId]['net_qty'] += $netQty;

            $totalSoldQty += $soldQty;
            $totalReturnQty += $retQty;
            $totalNetQty += $netQty;
            $totalGrossAmount += $grossAmt;
            $totalReturnAmount += $retAmt;
            $totalNetSaleAmount += $netAmt;
            $totalInvoicesCount += (int) $row->invoice_count;
        }

        $totalCustomersCount = count($grouped);

        $summary = [
            'total_customers' => $totalCustomersCount,
            'total_invoices' => $totalInvoicesCount,
            'total_qty' => number_format($totalSoldQty, 2),
            'total_return_qty' => number_format($totalReturnQty, 2),
            'net_qty' => number_format($totalNetQty, 2),
            'gross_amount' => 'Rs ' . number_format($totalGrossAmount, 2),
            'return_amount' => 'Rs ' . number_format($totalReturnAmount, 2),
            'net_sale_amount' => 'Rs ' . number_format($totalNetSaleAmount, 2),
        ];

        return response()->json([
            'summary' => $summary,
            'customers' => array_values($grouped)
        ]);
    }

    /**
     * Product Stock Movement Ledger Report Page
     */
    public function product_ledger_report(Request $request)
    {
        $categories = \App\Models\Category::orderBy("name")->get();
        $brands = \App\Models\Brand::orderBy("name")->get();
        $units = \App\Models\Unit::orderBy("name")->get();
        $warehouses = \App\Models\Warehouse::orderBy("warehouse_name")->get();

        $selectedProductId = $request->query("product_id");
        $selectedProduct = null;
        if ($selectedProductId) {
            $selectedProduct = \App\Models\Product::with("unit")->find($selectedProductId);
        }

        // Default initial products for quick selection
        $initialProducts = \App\Models\Product::with("unit")
            ->where("is_active", 1)
            ->orderBy("item_name")
            ->take(50)
            ->get();

        return view("admin_panel.reporting.product_ledger_report", compact(
            "categories",
            "brands",
            "units",
            "warehouses",
            "selectedProduct",
            "initialProducts"
        ));
    }

    /**
     * AJAX Search Products for Ledger
     */
    public function searchProductsForLedger(Request $request)
    {
        $term = trim($request->input("q", ""));

        $query = \App\Models\Product::with(["unit", "brand", "category"])
            ->where("is_active", 1);

        if (!empty($term)) {
            $query->where(function ($q) use ($term) {
                $q->where("item_name", "like", "%{$term}%")
                  ->orWhere("item_code", "like", "%{$term}%")
                  ->orWhere("model", "like", "%{$term}%");
            });
        }

        $products = $query->orderBy("item_name")->take(40)->get();

        $results = [];
        foreach ($products as $p) {
            $unitName = $p->unit->name ?? "Pcs";
            $stock = (float)($p->total_stock_qty ?? 0);
            $results[] = [
                "id" => $p->id,
                "text" => ($p->item_code ? "[" . $p->item_code . "] " : "") . $p->item_name . " (" . $unitName . ")",
                "item_name" => $p->item_name,
                "item_code" => $p->item_code ?: "N/A",
                "unit" => $unitName,
                "stock" => $stock,
                "brand" => $p->brand->name ?? "-",
                "category" => $p->category->name ?? "-",
            ];
        }

        return response()->json(["results" => $results]);
    }

    /**
     * AJAX Fetch Product Stock Movement Ledger
     */
    public function fetchProductLedger(Request $request)
    {
        $productId = $request->input("product_id");
        if (!$productId) {
            return response()->json(["success" => false, "message" => "Please select a product."], 422);
        }

        $product = \App\Models\Product::with(["unit", "category", "brand"])->findOrFail($productId);
        $baseUnit = $product->unit->name ?? "Pcs";

        $startDate = $request->input("start_date", "2000-01-01");
        $endDate   = $request->input("end_date", date("Y-m-d"));
        $filterType = $request->input("movement_type", "all");

        // 1. Calculate Opening Stock (all movements before start_date 00:00:00)
        $openingMovements = DB::table("stock_movements")
            ->where("product_id", $productId)
            ->where("created_at", "<", $startDate . " 00:00:00")
            ->get();

        $openingStock = 0;
        foreach ($openingMovements as $om) {
            $omQty = (float)$om->qty;
            if ($om->type === "in" || ($om->type === "adjustment" && $omQty >= 0)) {
                $openingStock += abs($omQty);
            } else {
                $openingStock -= abs($omQty);
            }
        }
        $openingStock = round($openingStock, 4);

        // 2. Fetch movements in date range
        $query = DB::table("stock_movements")
            ->where("product_id", $productId)
            ->whereBetween("created_at", [$startDate . " 00:00:00", $endDate . " 23:59:59"])
            ->orderBy("created_at", "asc")
            ->orderBy("id", "asc");

        if ($filterType === "sale") {
            $query->whereIn("ref_type", ["sale", "DELIVERY_CHALLAN", "direct_dc"]);
        } elseif ($filterType === "purchase") {
            $query->whereIn("ref_type", ["PURCHASE", "GRN"]);
        } elseif ($filterType === "return") {
            $query->whereIn("ref_type", ["SALE_RETURN", "PURCHASE_RETURN", "sale_in"]);
        } elseif ($filterType === "adjustment") {
            $query->whereIn("ref_type", ["adjustment", "INIT", "IMPORT", "EDIT_INIT"]);
        }

        $movements = $query->get();

        // 3. Batch load related records for party names & links
        $saleIds   = $movements->where("ref_type", "sale")->pluck("ref_id")->filter()->unique()->toArray();
        $purchIds  = $movements->whereIn("ref_type", ["PURCHASE", "PURCHASE_DELETE", "PURCHASE_EDIT"])->pluck("ref_id")->filter()->unique()->toArray();
        $srIds     = $movements->where("ref_type", "SALE_RETURN")->pluck("ref_id")->filter()->unique()->toArray();
        $prIds     = $movements->where("ref_type", "PURCHASE_RETURN")->pluck("ref_id")->filter()->unique()->toArray();
        $dcIds     = $movements->whereIn("ref_type", ["DELIVERY_CHALLAN", "direct_dc"])->pluck("ref_id")->filter()->unique()->toArray();
        $adjIds    = $movements->where("ref_type", "adjustment")->pluck("ref_id")->filter()->unique()->toArray();

        $salesMap   = !empty($saleIds) ? \App\Models\Sale::with("customer_relation")->whereIn("id", $saleIds)->get()->keyBy("id") : collect();
        $saleItems  = !empty($saleIds) ? \App\Models\SaleItem::whereIn("sale_id", $saleIds)->where("product_id", $productId)->get()->groupBy("sale_id") : collect();

        $purchMap   = !empty($purchIds) ? \App\Models\Purchase::with("vendor")->whereIn("id", $purchIds)->get()->keyBy("id") : collect();
        $purchItems = !empty($purchIds) ? \App\Models\PurchaseItem::whereIn("purchase_id", $purchIds)->where("product_id", $productId)->get()->groupBy("purchase_id") : collect();

        $srMap      = !empty($srIds) ? \App\Models\SaleReturn::with("customer")->whereIn("id", $srIds)->get()->keyBy("id") : collect();
        $prMap      = !empty($prIds) ? \App\Models\PurchaseReturn::with("vendor")->whereIn("id", $prIds)->get()->keyBy("id") : collect();
        $dcMap      = !empty($dcIds) ? \App\Models\DeliveryChallan::whereIn("id", $dcIds)->get()->keyBy("id") : collect();
        $adjMap     = !empty($adjIds) ? \App\Models\StockAdjustment::whereIn("id", $adjIds)->get()->keyBy("id") : collect();

        // 4. Chronological Running Balance Computation
        $runningBalance = $openingStock;
        $totalInward = 0;
        $totalOutward = 0;
        $rows = [];

        foreach ($movements as $idx => $m) {
            $mQty = (float)$m->qty;
            $isInward = ($m->type === "in" || ($m->type === "adjustment" && $mQty >= 0));
            
            $inQty  = 0;
            $outQty = 0;

            if ($isInward) {
                $inQty = abs($mQty);
                $runningBalance += $inQty;
                $totalInward += $inQty;
            } else {
                $outQty = abs($mQty);
                $runningBalance -= $outQty;
                $totalOutward += $outQty;
            }

            // Defaults
            $typeBadge = "secondary";
            $typeLabel = strtoupper($m->type);
            $voucherNo = "REF #" . ($m->ref_id ?: $m->id);
            $voucherUrl = null;
            $partyName = "—";
            $variantDetail = "";
            $adjMode = "";
            $note = $m->note ?: "";

            $refTypeLower = strtolower(trim($m->ref_type ?? ""));

            if ($refTypeLower === "sale") {
                $typeBadge = "danger";
                $typeLabel = "Sale";
                $sale = $salesMap->get($m->ref_id);
                if ($sale) {
                    $voucherNo = $sale->invoice_no ?: "INV-" . $sale->id;
                    $voucherUrl = route("sales.invoice", $sale->id);
                    $cust = $sale->customer_relation;
                    $partyName = $cust ? ($cust->name . ($cust->customer_id ? " (" . $cust->customer_id . ")" : "")) : "Walk-in Customer";
                }
                // Check if SaleItem was in a variant or pieces
                $sItems = $saleItems->get($m->ref_id);
                if ($sItems && $sItems->count() > 0) {
                    $sItem = $sItems->first();
                    $sPcs = (float)($sItem->total_pieces > 0 ? $sItem->total_pieces : $sItem->qty);
                    if ($sPcs > 0 && abs($sPcs - $outQty) > 0.001) {
                        $variantDetail = number_format($sPcs, 0) . " Pcs";
                    }
                }
            } elseif ($refTypeLower === "purchase") {
                $typeBadge = "success";
                $typeLabel = "Purchase";
                $purch = $purchMap->get($m->ref_id);
                if ($purch) {
                    $voucherNo = $purch->purchase_invoice ?: "PINV-" . $purch->id;
                    $voucherUrl = route("purchase.invoice", $purch->id);
                    $partyName = $purch->vendor->name ?? "Vendor #" . $purch->vendor_id;
                }
            } elseif ($refTypeLower === "purchase_delete") {
                $typeBadge = "dark";
                $typeLabel = "Purchase Cancel";
                $partyName = "Reversal";
            } elseif ($refTypeLower === "sale_return" || $refTypeLower === "sale_in") {
                $typeBadge = "info";
                $typeLabel = "Sale Return";
                $sr = $srMap->get($m->ref_id);
                if ($sr) {
                    $voucherNo = $sr->return_invoice ?: "SR-" . $sr->id;
                    $partyName = $sr->customer->name ?? "Customer";
                }
            } elseif ($refTypeLower === "purchase_return") {
                $typeBadge = "warning";
                $typeLabel = "Purchase Return";
                $pr = $prMap->get($m->ref_id);
                if ($pr) {
                    $voucherNo = $pr->return_invoice ?: "PR-" . $pr->id;
                    $partyName = $pr->vendor->name ?? "Vendor";
                }
            } elseif (in_array($refTypeLower, ["delivery_challan", "direct_dc"])) {
                $typeBadge = "primary";
                $typeLabel = "Delivery Challan";
                $dc = $dcMap->get($m->ref_id);
                if ($dc) {
                    $voucherNo = $dc->challan_no ?: "DC-" . $dc->id;
                    $voucherUrl = \Route::has("sales.dc_print") ? route("sales.dc_print", $dc->id) : null;
                    $partyName = $dc->customer->name ?? "Customer";
                }
            } elseif (in_array($refTypeLower, ["import", "init", "opening_stock", "edit_init"])) {
                $typeBadge = "secondary";
                $typeLabel = "Opening Stock";
                $voucherNo = "INIT-STOCK";
                $partyName = "System Initial";
            } elseif ($refTypeLower === "adjustment") {
                $typeBadge = "warning";
                $typeLabel = "Stock Adjustment";
                $adj = $adjMap->get($m->ref_id);
                if ($adj) {
                    $voucherNo = "ADJ-" . $adj->id;
                    $partyName = "Audit (" . ucfirst($adj->type) . ")";
                    $adjMode = ucfirst($adj->type);
                    if ($adj->type === "set") {
                        $adjMode .= " (" . (float)$adj->old_stock . " -> " . (float)$adj->new_stock . ")";
                    }
                    if ($adj->reason) {
                        $note = $adj->reason . ($note ? " | " . $note : "");
                    }
                }
            }

            $rows[] = [
                "index" => $idx + 1,
                "id" => $m->id,
                "date" => date("d M Y", strtotime($m->created_at)),
                "time" => date("h:i A", strtotime($m->created_at)),
                "datetime_raw" => $m->created_at,
                "type_badge" => $typeBadge,
                "type_label" => $typeLabel,
                "voucher_no" => $voucherNo,
                "voucher_url" => $voucherUrl,
                "party_name" => $partyName,
                "variant_detail" => $variantDetail,
                "in_qty" => $inQty > 0 ? round($inQty, 4) : 0,
                "out_qty" => $outQty > 0 ? round($outQty, 4) : 0,
                "running_balance" => round($runningBalance, 4),
                "adj_mode" => $adjMode,
                "note" => $note,
            ];
        }

        $netMovement = round($totalInward - $totalOutward, 4);
        $closingStock = round($runningBalance, 4);

        return response()->json([
            "success" => true,
            "product" => [
                "id" => $product->id,
                "item_name" => $product->item_name,
                "item_code" => $product->item_code ?: "N/A",
                "category" => $product->category->name ?? "-",
                "brand" => $product->brand->name ?? "-",
                "base_unit" => $baseUnit,
                "pieces_per_box" => (float)($product->pieces_per_box ?? 1),
                "sale_price" => (float)($product->sale_price_per_piece ?: $product->sale_price_per_box ?: 0),
                "purchase_price" => (float)($product->purchase_price_per_piece ?: $product->purchase_price_per_box ?: 0),
                "master_stock" => (float)($product->total_stock_qty ?? 0),
            ],
            "kpi" => [
                "opening_stock" => $openingStock,
                "total_inward" => round($totalInward, 4),
                "total_outward" => round($totalOutward, 4),
                "net_movement" => $netMovement,
                "closing_stock" => $closingStock,
                "base_unit" => $baseUnit,
                "is_stock_synced" => abs($closingStock - (float)($product->total_stock_qty ?? 0)) < 0.01,
            ],
            "start_date" => date("d M Y", strtotime($startDate)),
            "end_date" => date("d M Y", strtotime($endDate)),
            "rows" => $rows,
            "total_movements" => count($rows),
        ]);
    }

}
