<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    // protected $fillable = [
    //     'creater_id', 'category_id', 'sub_category_id', 'item_code', 'item_name', 'size',
    //     'opening_carton_quantity', 'carton_quantity', 'loose_pieces', 'pcs_in_carton',
    //     'wholesale_price', 'retail_price', 'initial_stock', 'alert_quantity'
    // ];
    // app/Models/Product.php
    public function getNameAttribute()
    {
        return $this->item_name;
    }

    public function getPurchasePriceAttribute()
    {
        return $this->purchase_price_per_piece;
    }

    /**
     * Keep product catalog purchase cost & base variant cost in sync across purchases/GRNs/truck unloads.
     */
    public static function syncPurchasePriceById(int $productId, float $price, string $unit = 'Pcs'): void
    {
        if ($productId <= 0 || $price <= 0) {
            return;
        }

        try {
            $prod = static::find($productId);
            if (!$prod) {
                return;
            }

            $u = strtolower(trim($unit));
            $ppb = ($prod->pieces_per_box > 0) ? (float) $prod->pieces_per_box : 1.0;
            $ppm2 = (float) ($prod->pieces_per_m2 ?? 0);
            $sizeMode = $prod->size_mode ?? '';
            $isCartonUnit = in_array($u, ['carton', 'ctn', 'box', 'pack', 'dozen', 'dzn', 'bundle', 'roll'])
                || (in_array($sizeMode, ['by_cartons', 'by_box']) && !in_array($u, ['pcs', 'pc', 'piece', 'pieces']));

            $updateData = [];
            $piecePrice = $price;

            if ($sizeMode === 'by_size') {
                $updateData['purchase_price_per_m2'] = $price;
                if ($ppm2 > 0) {
                    $piecePrice = round($price / $ppm2, 2);
                    $updateData['purchase_price_per_piece'] = $piecePrice;
                    $updateData['purchase_price_per_box'] = round($piecePrice * $ppb, 2);
                }
            } elseif ($isCartonUnit) {
                $updateData['purchase_price_per_box'] = $price;
                $piecePrice = $ppb > 0 ? round($price / $ppb, 2) : $price;
                $updateData['purchase_price_per_piece'] = $piecePrice;
                if ($ppm2 > 0) {
                    $updateData['purchase_price_per_m2'] = round($piecePrice * $ppm2, 2);
                }
            } else {
                $updateData['purchase_price_per_piece'] = $price;
                $updateData['purchase_price_per_box'] = round($price * $ppb, 2);
                if ($ppm2 > 0) {
                    $updateData['purchase_price_per_m2'] = round($price * $ppm2, 2);
                }
            }

            if (!empty($prod->color)) {
                $rawVariants = $prod->color;
                $b64 = base64_decode($rawVariants, true);
                if ($b64 !== false && (str_starts_with(trim($b64), '[') || str_starts_with(trim($b64), '{'))) {
                    $rawVariants = $b64;
                }
                $decoded = json_decode($rawVariants, true);
                if (is_string($decoded)) {
                    $decoded = json_decode($decoded, true);
                }
                if (is_array($decoded) && count($decoded) > 0) {
                    $modified = false;
                    foreach ($decoded as $idx => &$v) {
                        if (!empty($v['is_base_variant']) || (isset($v['conv_factor']) && (float) $v['conv_factor'] == 1) || $idx === 0) {
                            $v['purch_price'] = $piecePrice;
                            $modified = true;
                        }
                    }
                    unset($v);
                    if ($modified) {
                        $updateData['color'] = json_encode($decoded);
                    }
                }
            }

            if (!empty($updateData)) {
                $prod->update($updateData);
            }
        } catch (\Throwable $e) {
            \Log::warning("Product Purchase Price Sync Notice (Product #{$productId}): " . $e->getMessage());
        }
    }

    public function warehouses()
    {
        return $this->belongsToMany(Warehouse::class, 'warehouse_stocks', 'product_id', 'warehouse_id')
            ->withPivot('quantity', 'price', 'remarks');
    }

    // app/Models/Product.php

    public function activeDiscount()
    {
        return $this->hasOne(ProductDiscount::class, 'product_id')
            ->where('status', 1); // only active discount
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function category_relation()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function subcategory()
    {
        return $this->belongsTo(Subcategory::class, 'sub_category_id');
    }

    public function sub_category_relation()
    {
        return $this->belongsTo(Subcategory::class, 'sub_category_id');
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function getUnitNameAttribute()
    {
        if ($this->relationLoaded('unit') && $this->unit && $this->unit->name) {
            return $this->unit->name;
        }

        if ($this->unit_id) {
            $u = Unit::find($this->unit_id);
            if ($u) return $u->name;
        }

        return match ($this->size_mode) {
            'by_kg'      => 'Kg',
            'by_gm'      => 'Gm',
            'by_ton'     => 'Ton',
            'by_meter'   => 'Mtr',
            'by_feet'    => 'Ft',
            'by_cartons' => 'Carton',
            'by_box'     => 'Box',
            'by_exr'     => 'EXR',
            'by_set'     => 'Set',
            'by_pack'    => 'Pack',
            'by_dozen'   => 'Dozen',
            'by_bundle'  => 'Bundle',
            'by_roll'    => 'Roll',
            'by_pieces'  => 'Pcs',
            default      => 'Pcs',
        };
    }
    public function isMultiplierUnit(): bool
    {
        if ((float)($this->pieces_per_box ?? 0) > 1) return true;
        return in_array($this->size_mode, ['by_cartons', 'by_box', 'by_exr', 'by_set', 'by_pack', 'by_dozen', 'by_bundle', 'by_roll']);
    }


    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function stock()
    {
        return $this->hasOne(Stock::class);
    }

    public function warehouseStocks()
    {
        return $this->hasMany(\App\Models\WarehouseStock::class);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function scopeWithAvailable($q)
    {
        return $q->withSum('movements as available_qty', 'qty'); // sum of ledger
    }

    public function webImages()
    {
        return $this->hasMany(ProductWebImage::class)->orderBy('sort_order', 'asc');
    }

    public function sets()
    {
        return $this->belongsToMany(ProductSet::class, 'product_set_items', 'product_id', 'product_set_id')
            ->withPivot('id', 'quantity')
            ->withTimestamps();
    }

    public function productLinks()
    {
        return $this->hasMany(ProductLink::class, 'product_id');
    }

    public function linkedProducts()
    {
        return $this->belongsToMany(Product::class, 'product_links', 'product_id', 'linked_product_id')
            ->withPivot('id', 'variant_key', 'variant_unit', 'variant_name', 'variant_data', 'default_qty')
            ->withTimestamps();
    }

    protected static function booted()
    {
        static::saved(function ($product) {
            if (!is_null($product->alert_quantity)) {
                $totalPieces = \App\Models\WarehouseStock::where('product_id', $product->id)->sum('total_pieces');
                if ($totalPieces < $product->alert_quantity) {
                    \App\Models\SystemNotification::createStockAlertNotification($product, $totalPieces);
                }
            }
        });
    }
}
