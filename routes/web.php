
<?php

use App\Http\Controllers\AccountsHeadController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CombinedLedgerController;
use App\Http\Controllers\CustomerTypeController;
use App\Http\Controllers\DiscountController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\InwardgatepassController;
use App\Http\Controllers\NarrationController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProductBookingController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductSetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\TruckPurchaseController;
use App\Http\Controllers\GoodsReceivingNoteController;
use App\Http\Controllers\DirectGRNController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SalesOfficerController;
use App\Http\Controllers\StocksController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\SubcategoryController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WarehouseStockController;
use App\Http\Controllers\ZoneController;
use Illuminate\Support\Facades\Route;

/*
    |--------------------------------------------------------------------------
    | Web Routes
    |--------------------------------------------------------------------------
    |
    | Here is where you can register web routes for your application. These
    | routes are loaded by the RouteServiceProvider and all of them will
    | be assigned to the "web" middleware group. Make something great!
    |
    */

// 1. Direct Domain / Root: Redirects to Next.js Storefront Website (Prevents self-redirect loops)
Route::get('/', function () {
    $frontendUrl = env('FRONTEND_URL');

    // Only redirect if FRONTEND_URL is set and points to an external port/host (e.g. localhost:3000 or Vercel)
    if (!empty($frontendUrl)) {
        $parsedHost = parse_url($frontendUrl, PHP_URL_HOST);
        $parsedPort = parse_url($frontendUrl, PHP_URL_PORT);
        $currentHost = request()->getHost();
        $currentPort = request()->getPort();

        // Check if destination is different from current request
        if (($parsedHost && $parsedHost !== $currentHost) || ($parsedPort && $parsedPort != $currentPort)) {
            return redirect()->away($frontendUrl);
        }
    }

    // If static Next.js build exists in public folder, serve it
    if (file_exists(public_path('index.html'))) {
        return response()->file(public_path('index.html'));
    }

    // Fallback: If on same domain without separate Node app, open software
    return redirect('/software');
})->name('website');

// 2. /software: Software Login Page (or Dashboard if already logged in)
Route::get('/software', function () {
    if (auth()->check()) {
        return redirect()->route('home');
    }
    return view('auth.login');
})->name('software');

Route::get('/home', [HomeController::class, 'index'])->middleware('auth')->name('home');
Route::post('/admin/sync-to-cloud', [SyncController::class, 'syncToCloud'])->middleware('auth')->name('admin.sync_to_cloud');

// Route::get('/adminpage', [HomeController::class, 'adminpage'])->middleware(['auth','admin'])->name('adminpage');

Route::get('/test-log', function () {
    try {
        \Illuminate\Support\Facades\Log::info('Test log entry');

        return 'Log written successfully to '.storage_path('logs/laravel.log');
    } catch (\Exception $e) {
        return 'Log write failed: '.$e->getMessage();
    }
});

Route::get('/dashboard', function () {
    $lowStockProducts = \App\Models\Product::select('id', 'item_name', 'item_code', 'pieces_per_box', 'alert_carton_quantity')
        ->withSum('warehouseStocks', 'total_pieces')
        ->whereNotNull('alert_carton_quantity')
        ->get()
        ->filter(function ($product) {
            $totalPieces = (float)($product->warehouse_stocks_sum_total_pieces ?? 0);
            $ppb = $product->pieces_per_box > 0 ? $product->pieces_per_box : 1;
            $cartons = floor($totalPieces / $ppb);
            $product->current_cartons = $cartons;
            return $cartons < $product->alert_carton_quantity;
        })->values();

    return view('dashboard', compact('lowStockProducts'));
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    route::get('/category', [CategoryController::class, 'index'])->middleware('permission:categories.view')->name('Category.home');
    Route::get('/category/delete/{id}', [CategoryController::class, 'delete'])->middleware('permission:categories.delete')->name('delete.category');
    route::post('/category/store', [CategoryController::class, 'store'])->middleware('permission:categories.create|categories.edit')->name('store.category');
    Route::get('/search-categories', [CategoryController::class, 'searchCategories'])->name('search.categories');

    Route::get('/expense-categories', [ExpenseCategoryController::class, 'index'])->middleware('permission:expense.voucher.view')->name('expense_categories.index');
    Route::post('/expense-categories/store', [ExpenseCategoryController::class, 'store'])->middleware('permission:expense.voucher.create')->name('expense_categories.store');
    Route::get('/expense-categories/delete/{id}', [ExpenseCategoryController::class, 'delete'])->middleware('permission:expense.voucher.create')->name('expense_categories.delete');

    route::get('/Brand', [BrandController::class, 'index'])->middleware('permission:brands.view')->name('Brand.home');
    Route::get('/Brand/delete/{id}', [BrandController::class, 'delete'])->middleware('permission:brands.delete')->name('delete.Brand');
    route::post('/Brand/store', [BrandController::class, 'store'])->middleware('permission:brands.create|brands.edit')->name('store.Brand');

    route::get('/Unit', [UnitController::class, 'index'])->middleware('permission:units.view')->name('Unit.home');
    Route::get('/Unit/delete/{id}', [UnitController::class, 'delete'])->middleware('permission:units.delete')->name('delete.Unit');
    route::post('/Unit/store', [UnitController::class, 'store'])->middleware('permission:units.create|units.edit')->name('store.Unit');

    route::get('/subcategory', [SubcategoryController::class, 'index'])->middleware('permission:subcategories.view')->name('subcategory.home');
    Route::get('/subcategory/delete/{id}', [SubcategoryController::class, 'delete'])->middleware('permission:subcategories.delete')->name('delete.subcategory');
    route::post('/subcategory/store', [SubcategoryController::class, 'store'])->middleware('permission:subcategories.create|subcategories.edit')->name('store.subcategory');

    Route::get('productget', [ProductController::class, 'productget'])->name('productget');

    Route::get('/product', [ProductController::class, 'Product'])->middleware('permission:products.view')->name('product');
    Route::get('/productview/{id}', [ProductController::class, 'productview'])->name('productview');
    Route::get('/products/search', [ProductController::class, 'searchProducts'])->name('products.search');

    // //////////
    Route::get('/products/price', [ProductController::class, 'getPrice'])
        ->name('products.price');

    // ////////
    Route::get('/create_prodcut', [ProductController::class, 'view_store'])->middleware('permission:products.create')->name('store');
    Route::post('/store-product', [ProductController::class, 'store_product'])->middleware('permission:products.create|products.edit')->name('store-product');
    Route::put('/product/update/{id}', [ProductController::class, 'update'])->middleware('permission:products.edit')->name('product.update');
    Route::post('/products/bulk-update', [ProductController::class, 'bulkUpdate'])->middleware('permission:products.edit')->name('products.bulk-update');
    Route::post('/product/{id}/toggle-active', [ProductController::class, 'toggleActive'])->middleware('permission:products.edit')->name('product.toggle.active');

    Route::get('/product/quick-edit-data/{id}', [ProductController::class, 'quickEditData'])->middleware('permission:products.edit')->name('product.quick_edit_data');
    Route::post('/product/quick-update/{id}', [ProductController::class, 'quickUpdate'])->middleware('permission:products.edit')->name('product.quick_update');
    Route::post('/product/validate-form', [ProductController::class, 'validateForm'])->name('product.validate');
    Route::get('/products/{id}/edit', [ProductController::class, 'edit'])->middleware('permission:products.edit')->name('products.edit');
    Route::get('/generate-barcode-image', [ProductController::class, 'generateBarcode'])->name('generate-barcode-image');
    Route::get('/products/check-item-code', [ProductController::class, 'checkItemCode'])->name('products.check_item_code');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('permission:products.delete|products.edit')->name('products.destroy');
    Route::delete('/product/delete/{id}', [ProductController::class, 'destroy'])->middleware('permission:products.delete|products.edit')->name('product.destroy');

    // â”€â”€ Product Sets / Bundles (Pairing) â”€â”€
    Route::get('/product-sets', [ProductSetController::class, 'index'])->name('product-sets.index');
    Route::post('/product-sets', [ProductSetController::class, 'store'])->name('product-sets.store');
    Route::get('/product-sets/next-code', [ProductSetController::class, 'nextCode'])->name('product-sets.next_code');
    Route::get('/product-sets/ajax-products', [ProductSetController::class, 'ajaxProducts'])->name('product-sets.ajax-products');
    Route::get('/product-sets/{id}', [ProductSetController::class, 'show'])->name('product-sets.show');
    Route::delete('/product-sets/{id}', [ProductSetController::class, 'destroy'])->name('product-sets.destroy');
    Route::get('/product-sets/check-product/{id}', [ProductSetController::class, 'checkProductSet'])->name('product-sets.check_product');

    // â”€â”€ Product Links (Complementary / Upsell) â”€â”€
    Route::get('/product-links/{productId}', [App\Http\Controllers\ProductLinkController::class, 'getLinks'])->name('product-links.get');
    Route::post('/product-links', [App\Http\Controllers\ProductLinkController::class, 'storeLink'])->name('product-links.store');
    Route::delete('/product-links/{id}', [App\Http\Controllers\ProductLinkController::class, 'deleteLink'])->name('product-links.delete');
    Route::get('/sales/check-linked-products/{productId}', [App\Http\Controllers\ProductLinkController::class, 'checkLinkedProducts'])->name('sales.check-linked-products');

    // â”€â”€ Product Pricing & Valuation (Spreadsheet / Inline Edit) â”€â”€
    Route::get('/products/pricing-valuation', [App\Http\Controllers\ProductPricingController::class, 'index'])
        ->middleware('permission:products.view')->name('products.pricing_valuation');
    Route::post('/products/pricing/inline-update', [App\Http\Controllers\ProductPricingController::class, 'inlineUpdate'])
        ->middleware('permission:products.edit')->name('products.pricing.inline_update');
    Route::post('/products/pricing/update-item-code', [App\Http\Controllers\ProductPricingController::class, 'updateItemCode'])
        ->middleware('permission:products.edit')->name('products.pricing.update_item_code');

    // â”€â”€ Product Import / Export â”€â”€
    Route::get('/products/export',   [App\Http\Controllers\ProductImportExportController::class, 'export'])
        ->middleware('permission:products.view')->name('products.export');
    Route::get('/products/template', [App\Http\Controllers\ProductImportExportController::class, 'template'])
        ->middleware('permission:products.view')->name('products.template');
        
    // Import process
    Route::post('/products/import/validate',  [App\Http\Controllers\ProductImportExportController::class, 'importValidate'])
        ->middleware('permission:products.create')->name('products.import.validate');
    Route::get('/products/import/preview',  [App\Http\Controllers\ProductImportExportController::class, 'importPreview'])
        ->middleware('permission:products.create')->name('products.import.preview');
    Route::post('/products/import/confirm',  [App\Http\Controllers\ProductImportExportController::class, 'importConfirm'])
        ->middleware('permission:products.create')->name('products.import.confirm');

    // Route::get('/barcode/{id}', [ProductController::class, 'barcode'])->name('product.barcode');
    // Searches
    Route::get('/generate-barcode-image', [ProductController::class, 'generateBarcode'])->name('generate-barcode-image');
    Route::get('/get-subcategories/{category_id}', [ProductController::class, 'getSubcategories'])->name('fetch-subcategories');
    Route::get('/get-all-subcategories', [ProductController::class, 'getAllSubcategoriesJson'])->name('get-all-subcategories');
    Route::get('/get-categories', [ProductController::class, 'getCategoriesJson'])->name('get-categories');
    Route::get('/get-brands', [ProductController::class, 'getBrandsJson'])->name('get-brands');

    // Direct Delivery Challans
    Route::get('/direct-dc', [App\Http\Controllers\DirectDCController::class, 'index'])->middleware('permission:direct_dc.view')->name('direct-dc.index');
    Route::get('/direct-dc/create', [App\Http\Controllers\DirectDCController::class, 'create'])->middleware('permission:direct_dc.create')->name('direct-dc.create');
    Route::post('/direct-dc/store', [App\Http\Controllers\DirectDCController::class, 'store'])->middleware('permission:direct_dc.create')->name('direct-dc.store');
    Route::get('/direct-dc/{id}/edit', [App\Http\Controllers\DirectDCController::class, 'edit'])->middleware('permission:direct_dc.edit')->name('direct-dc.edit');
    Route::post('/direct-dc/{id}/update', [App\Http\Controllers\DirectDCController::class, 'update'])->middleware('permission:direct_dc.edit')->name('direct-dc.update');
    Route::delete('/direct-dc/{id}', [App\Http\Controllers\DirectDCController::class, 'destroy'])->middleware('permission:direct_dc.delete')->name('direct-dc.destroy');
    Route::get('/direct-dc-consolidate', [App\Http\Controllers\DirectDCController::class, 'consolidateIndex'])->middleware('permission:direct_dc.consolidate')->name('direct-dc.consolidate');
    Route::get('/direct-dc/api/fetch-dcs/{customer_id}', [App\Http\Controllers\DirectDCController::class, 'fetchCustomerDCs'])->middleware('permission:direct_dc.view');
    Route::match(['get', 'post'], '/direct-dc-consolidate/preview', [App\Http\Controllers\DirectDCController::class, 'consolidatePreview'])->middleware('permission:direct_dc.consolidate|delivery_challans.generate_invoice')->name('direct-dc.consolidate.preview');
    Route::post('/direct-dc-consolidate/store', [App\Http\Controllers\DirectDCController::class, 'consolidateStore'])->middleware('permission:direct_dc.consolidate|delivery_challans.generate_invoice')->name('direct-dc.consolidate.store');

    Route::prefix('discount')->group(function () {
        Route::get('/', [DiscountController::class, 'index'])->middleware('permission:discount.products.view')->name('discount.index');
        Route::get('/create', [DiscountController::class, 'create'])->middleware('permission:discount.products.create')->name('discount.create');
        Route::post('/store', [DiscountController::class, 'store'])->middleware('permission:discount.products.create')->name('discount.store');
        Route::post('/toggle-status/{id}', [DiscountController::class, 'toggleStatus'])->middleware('permission:discount.products.edit')->name('discount.toggleStatus');
        Route::get('/barcode/{id}', [DiscountController::class, 'barcode'])->middleware('permission:discount.products.view')->name('discount.barcode');
    });

    // routes/web.php

    // Customer Routes
    // Dropdown list (by type)
    Route::get('sale/customers', [CustomerController::class, 'saleindex'])->middleware('permission:customers.view')->name('salecustomers.index');

    // Single customer detail
    Route::get('sale/customers/{id}', [CustomerController::class, 'show'])->middleware('permission:customers.view')->name('salecustomers.show');
    // Cutomer create
    Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers.view')->name('customers.index');
    Route::get('/customers/create', [CustomerController::class, 'create'])->middleware('permission:customers.create')->name('customers.create');
    Route::post('/customers/store', [CustomerController::class, 'store'])->middleware('permission:customers.create')->name('customers.store');
    Route::get('/customers/edit/{id}', [CustomerController::class, 'edit'])->middleware('permission:customers.edit')->name('customers.edit');
    Route::post('/customers/update/{id}', [CustomerController::class, 'update'])->middleware('permission:customers.edit')->name('customers.update');
    Route::get('/customers/delete/{id}', [CustomerController::class, 'destroy'])->middleware('permission:customers.delete')->name('customers.destroy');

    // New
    Route::get('/customers/inactive', [CustomerController::class, 'inactiveCustomers'])->name('customers.inactive');
    Route::get('/customers/inactive/{id}', [CustomerController::class, 'markInactive'])->name('customers.markInactive');
    Route::get('customers/toggle-status/{id}', [CustomerController::class, 'toggleStatus'])->name('customers.toggleStatus');
    Route::get('/customers/ledger', [CustomerController::class, 'customer_ledger'])->name('customers.ledger');
    Route::get('/customers/combined-ledger', [CombinedLedgerController::class, 'index'])->name('customers.combined_ledger');
    Route::get('/customer/payments', [CustomerController::class, 'customer_payments'])->name('customer.payments');
    Route::post('/customer/payments', [CustomerController::class, 'store_customer_payment'])->name('customer.payments.store');
    Route::post('/customers/snooze-reminder/{id}', [CustomerController::class, 'snoozeReminder'])->name('customers.snoozeReminder');
    Route::get('/customers/payment-reminders', [CustomerController::class, 'getReminders'])->name('customers.reminders');
    // web.php
    Route::get('/customer/ledger/{id}', [CustomerController::class, 'getCustomerLedger']);
    Route::delete('/customer-payments/{id}', [CustomerController::class, 'destroy_payment'])->name('customer.payments.destroy');

    // Customer Type Routes
    Route::get('/customer-types', [CustomerTypeController::class, 'index'])->middleware('permission:customer_types.view')->name('customer-types.index');
    Route::post('/customer-types/store', [CustomerTypeController::class, 'store'])->middleware('permission:customer_types.create|customer_types.edit')->name('customer-types.store');
    Route::get('/customer-types/delete/{id}', [CustomerTypeController::class, 'destroy'])->middleware('permission:customer_types.delete')->name('customer-types.destroy');


    // Vendor Routes
    Route::get('/vendor', [VendorController::class,'index'])->middleware('permission:vendors.view')->name('vendors.index');
    Route::post('/vendor/store', [VendorController::class, 'store'])->name('vendors.store.ajax')->middleware('permission:vendors.create|vendors.edit');
    Route::get('/vendor/delete/{id}', [VendorController::class, 'delete'])->middleware('permission:vendors.delete');
    Route::get('/vendors-ledger', [VendorController::class, 'vendors_ledger'])->middleware('permission:vendors.view')->name('vendors-ledger');
    Route::get('/vendor/payments', [VendorController::class, 'vendor_payments'])->middleware('permission:vendors.view')->name('vendor.payments');
    Route::post('/vendor/payments', [VendorController::class, 'store_vendor_payment'])->middleware('permission:vendors.create')->name('vendor.payments.store');
    Route::get('/vendor/bilties', [VendorController::class, 'vendor_bilties'])->middleware('permission:vendors.view')->name('vendor.bilties');
    Route::post('/vendor/bilties', [VendorController::class, 'store_vendor_bilty'])->middleware('permission:vendors.create')->name('vendor.bilties.store');
    Route::get('/vendor/{vendor}/ledger', [VendorController::class, 'ledger'])->middleware('permission:vendors.view')->name('vendor.ledger');
    Route::get('/vendor/{vendor}/balance', [VendorController::class, 'getVendorBalance'])->name('vendor.balance');
    Route::get('/vendor/{vendor}/ledger-json', [VendorController::class, 'getVendorLedgerJson'])->name('vendor.ledger.json');

    // Warehouse Routes
    // ///
    Route::get('/warehouses/get/', [WarehouseController::class, 'getWarehouses'])->name('warehouses.get');

    // ///
    Route::get('/warehouse', [WarehouseController::class, 'index'])->middleware('permission:warehouse.view');
    Route::post('/warehouse/store', [WarehouseController::class, 'store'])->middleware('permission:warehouse.create|warehouse.edit');
    Route::get('/warehouse/delete/{id}', [WarehouseController::class, 'delete'])->middleware('permission:warehouse.delete');

    // Branches
    // Branches
    Route::get('/branch', [BranchController::class, 'index'])->name('branch.index')->middleware('permission:branches.view');
    Route::post('/branch', [BranchController::class, 'store'])->name('branch.store')->middleware('permission:branches.create|branches.edit');
    Route::get('/branch/delete/{id}', [BranchController::class, 'delete'])->name('branch.delete')->middleware('permission:branches.delete');

    // Roles
    Route::get('/roles', [RoleController::class, 'index'])->name('roles.index')->middleware('permission:roles.view');
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store')->middleware('permission:roles.create|roles.edit');
    Route::get('/roles/delete/{id}', [RoleController::class, 'delete'])->name('roles.delete')->middleware('permission:roles.delete');
    Route::post('/admin/roles/update-permission', [RoleController::class, 'updatePermissions'])->name('roles.update.permission')->middleware('permission:roles.edit');

    // Permissions
    Route::get('/permissions', [PermissionController::class, 'index'])->name('permissions.index')->middleware('permission:permissions.view');
    Route::post('/permissions', [PermissionController::class, 'store'])->name('permissions.store')->middleware('permission:permissions.create|permissions.edit');
    Route::get('/permissions/delete/{id}', [PermissionController::class, 'delete'])->name('permission.delete')->middleware('permission:permissions.delete');

    // Users
    Route::get('/users', [UserController::class, 'index'])->name('users.index')->middleware('permission:users.view');
    Route::post('/users', [UserController::class, 'store'])->name('users.store')->middleware('permission:users.create|users.edit');
    Route::get('/users/delete/{id}', [UserController::class, 'delete'])->name('users.delete')->middleware('permission:users.delete');
    Route::post('/admin/users/update-roles', [UserController::class, 'updateRoles'])->name('users.update.roles')->middleware('permission:users.edit');
    // Route::put('/users/{id}/roles', [UserController::class, 'updateRoles'])->name('users.update.roles');

    // Zone
    Route::get('zone', [ZoneController::class, 'index'])->middleware('permission:zones.view')->name('zone.index');
    Route::post('zones/store', [ZoneController::class, 'store'])->middleware('permission:zones.create|zones.edit')->name('zone.store');
    Route::get('zones/edit/{id}', [ZoneController::class, 'edit'])->middleware('permission:zones.edit')->name('zone.edit');
    Route::get('zones/delete/{id}', [ZoneController::class, 'destroy'])->middleware('permission:zones.delete')->name('zone.delete');

    // Sales Officer
    Route::get('sales-officers', [SalesOfficerController::class, 'index'])->middleware('permission:sales.officers.view')->name('sales.officer.index');
    Route::post('sales-officers/store', [SalesOfficerController::class, 'store'])->middleware('permission:sales.officers.create')->name('sales-officer.store');
    Route::get('sales-officers/edit/{id}', [SalesOfficerController::class, 'edit'])->middleware('permission:sales.officers.edit')->name('sales.officer.edit');
    Route::delete('sales-officers/{id}', [SalesOfficerController::class, 'destroy'])->middleware('permission:sales.officers.delete')->name('sales-officer.delete');

    // products

    route::get('/Purchase', [PurchaseController::class, 'index'])->middleware('permission:purchases.view')->name('Purchase.home');
    Route::get('/purchase-orders', [PurchaseController::class, 'purchaseOrders'])->middleware('permission:purchase_orders.view')->name('purchase_orders.index');
    route::get('/add/Purchase', [PurchaseController::class, 'add_purchase'])->middleware('permission:purchases.create|purchase_orders.create')->name('add_purchase');
    Route::get('/purchase/quick', [PurchaseController::class, 'quickCreate'])->middleware('permission:purchases.create')->name('purchase.quick_create');
    Route::post('/purchase/quick', [PurchaseController::class, 'quickStore'])->middleware('permission:purchases.create')->name('purchase.quick_store');
    
    // Purchase POS Routes
    Route::get('/purchase-pos', [App\Http\Controllers\PurchasePOSController::class, 'index'])->middleware('permission:purchase_pos.create')->name('purchase-pos.index');
    Route::post('/purchase-pos/store', [App\Http\Controllers\PurchasePOSController::class, 'store'])->middleware('permission:purchase_pos.create')->name('purchase-pos.store');
    route::post('/Purchase/store', [PurchaseController::class, 'store'])->middleware('permission:purchases.create|purchases.edit|purchase_orders.create|purchase_orders.edit')->name('store.Purchase');
    Route::get('/purchase/{id}/edit', [PurchaseController::class, 'edit'])->middleware('permission:purchases.edit|purchase_orders.edit')->name('purchase.edit');
    Route::put('/purchase/{id}', [PurchaseController::class, 'update'])->middleware('permission:purchases.edit|purchase_orders.edit')->name('purchase.update');
    Route::post('/purchases/bulk-additional-discount', [PurchaseController::class, 'bulkAdditionalDiscount'])->middleware('permission:purchases.edit|purchase_orders.edit')->name('purchases.bulk-additional-discount');
    Route::match(['get', 'post'], '/purchase/{id}/confirm', [PurchaseController::class, 'confirm'])->middleware('permission:purchases.create|purchases.edit|purchase_orders.create')->name('purchase.confirm');
    Route::get('/purchases/{id}/advance-info', [PurchaseController::class, 'getPurchaseAdvanceInfo'])->name('purchases.advance_info');
    Route::post('/purchases/{id}/upload-attachment', [PurchaseController::class, 'uploadAttachment'])->middleware('permission:purchases.edit|purchase_orders.edit')->name('purchase.upload_attachment');
    Route::post('/purchases/{id}/settle-advance', [PurchaseController::class, 'settleFromAdvance'])->middleware('permission:purchases.create|purchases.edit')->name('purchases.settle_advance');
    Route::delete('/purchase/{id}', [PurchaseController::class, 'destroy'])->middleware('permission:purchases.delete|purchase_orders.delete')->name('purchase.destroy');
    Route::get('/search-products', [ProductController::class, 'searchProducts'])->name('search-products');
    Route::get('/products/ajax-search', [ProductController::class, 'ajaxSearch'])->name('products.ajax.search');
    Route::get('/get-price', [ProductController::class, 'getPrice'])->name('get-price');
    Route::get('/purchase/{id}/invoice', [PurchaseController::class, 'Invoice'])->middleware('permission:purchases.print|purchase_orders.print')->name('purchase.invoice');
    Route::get('/purchase/{id}/receipt', [PurchaseController::class, 'receipt'])->middleware('permission:purchases.print')->name('purchase.receipt');

    // Truck Consignment & Multi-Vendor Purchase Routes
    Route::prefix('truck-purchase')->name('truck-purchase.')->group(function () {
        Route::get('/', [TruckPurchaseController::class, 'index'])->name('index');
        Route::get('/create', [TruckPurchaseController::class, 'create'])->name('create');
        Route::post('/store', [TruckPurchaseController::class, 'store'])->name('store');
        Route::get('/{id}', [TruckPurchaseController::class, 'show'])->name('show');
        Route::get('/{id}/edit', [TruckPurchaseController::class, 'edit'])->name('edit');
        Route::put('/{id}', [TruckPurchaseController::class, 'update'])->name('update');
        Route::get('/{id}/sale', [TruckPurchaseController::class, 'createSale'])->name('sale.create');
        Route::post('/{id}/sale', [TruckPurchaseController::class, 'storeSale'])->name('sale.store');
        Route::post('/{id}/unload', [TruckPurchaseController::class, 'unloadToWarehouse'])->name('unload');
        Route::get('/{id}/print', [TruckPurchaseController::class, 'print'])->name('print');
        Route::delete('/{id}', [TruckPurchaseController::class, 'destroy'])->name('destroy');
    });

    Route::get('purchase/return', [PurchaseController::class, 'purchaseReturnIndex'])->name('purchase.return.index');
    Route::get('purchase/return/{id}/view', [PurchaseController::class, 'viewReturn'])->name('purchase.return.view');
    Route::get('purchase/return/{id}', [PurchaseController::class, 'showReturnForm'])->name('purchase.return.show');
    Route::post('purchase/return/store', [PurchaseController::class, 'storeReturn'])->name('purchase.return.store');

    // Goods Receiving Note (GRN / Purchase DC) Routes
    Route::get('/purchases/{id}/grns', [GoodsReceivingNoteController::class, 'index'])->middleware('permission:grn.view')->name('purchases.grn.index');
    Route::get('/purchases/{id}/grn/create', [GoodsReceivingNoteController::class, 'create'])->middleware('permission:grn.create')->name('purchases.grn.create');
    Route::post('/purchases/{id}/grn', [GoodsReceivingNoteController::class, 'store'])->middleware('permission:grn.create')->name('purchases.grn.store');
    Route::get('/grn/{id}/print', [GoodsReceivingNoteController::class, 'print'])->middleware('permission:grn.print|direct_grn.print')->name('purchases.grn.print');
    Route::post('/grn/{id}/generate-invoice', [GoodsReceivingNoteController::class, 'generateInvoiceForGrn'])->middleware('permission:grn.generate_invoice')->name('purchases.grn.generate_invoice');
    Route::delete('/grn/{id}', [GoodsReceivingNoteController::class, 'destroy'])->middleware('permission:grn.delete')->name('purchases.grn.destroy');

    // Direct GRN & Consolidation Routes
    Route::get('/direct-grn', [DirectGRNController::class, 'index'])->middleware('permission:direct_grn.view')->name('direct-grn.index');
    Route::get('/direct-grn/create', [DirectGRNController::class, 'create'])->middleware('permission:direct_grn.create')->name('direct-grn.create');
    Route::post('/direct-grn/store', [DirectGRNController::class, 'store'])->middleware('permission:direct_grn.create')->name('direct-grn.store');
    Route::get('/direct-grn/{id}/edit', [DirectGRNController::class, 'edit'])->middleware('permission:direct_grn.edit|grn.edit')->name('direct-grn.edit');
    Route::post('/direct-grn/{id}/update', [DirectGRNController::class, 'update'])->middleware('permission:direct_grn.edit|grn.edit')->name('direct-grn.update');
    Route::delete('/direct-grn/{id}', [DirectGRNController::class, 'destroy'])->middleware('permission:direct_grn.delete')->name('direct-grn.destroy');
    Route::match(['get', 'post'], '/direct-grn/consolidate/preview', [DirectGRNController::class, 'consolidatePreview'])->middleware('permission:direct_grn.consolidate')->name('direct-grn.consolidate.preview');
    Route::post('/direct-grn/consolidate/store', [DirectGRNController::class, 'consolidateStore'])->middleware('permission:direct_grn.consolidate')->name('direct-grn.consolidate.store');

    // Inward Gatepass Routes
    Route::get('/InwardGatepass', [InwardgatepassController::class, 'index'])->middleware('permission:inward.gatepass.view')->name('InwardGatepass.home');
    Route::get('/add/InwardGatepass', [InwardgatepassController::class, 'create'])->middleware('permission:inward.gatepass.create')->name('add_inwardgatepass');
    Route::post('/InwardGatepass/store', [InwardgatepassController::class, 'store'])->middleware('permission:inward.gatepass.create')->name('store.InwardGatepass');
    Route::get('/InwardGatepass/{id}', [InwardgatepassController::class, 'show'])->middleware('permission:inward.gatepass.view')->name('InwardGatepass.show');

    // edit/update/delete abhi comment kiye hue hain
    Route::get('/InwardGatepass/{id}/edit', [InwardgatepassController::class, 'edit'])->middleware('permission:inward.gatepass.edit')->name('InwardGatepass.edit');
    Route::put('/InwardGatepass/{id}', [InwardgatepassController::class, 'update'])->middleware('permission:inward.gatepass.edit')->name('InwardGatepass.update');
    Route::get('/inward-gatepass/{id}/pdf', [InwardgatepassController::class, 'pdf'])->name('InwardGatepass.pdf');

    Route::delete('/InwardGatepass/{id}', [InwardgatepassController::class, 'destroy'])->middleware('permission:inward.gatepass.delete')->name('InwardGatepass.destroy');
    // Products search
    Route::get('/search-products', [InwardgatepassController::class, 'searchProducts'])->name('search-products');

    // Show Add Bill Form
    Route::get('inward-gatepass/{id}/add-bill', [PurchaseController::class, 'addBill'])->middleware('permission:inward.gatepass.create')->name('add_bill');
    // Store Bill
    Route::post('inward-gatepass/{id}/store-bill', [PurchaseController::class, 'store'])->middleware('permission:inward.gatepass.create')->name('store.bill');
    // Purchase Return Routes

    // Route::get('/fetch-product', [PurchaseController::class, 'fetchProduct'])->name('item.search');
    // Route::post('/fetch-item-details', [PurchaseController::class, 'fetchItemDetails']);
    // Route::get('/Purchase/create', function () {
    //     return view('admin_panel.purchase.add_purchase');
    // });
    // Route::get('/get-items-by-category/{categoryId}', [PurchaseController::class, 'getItemsByCategory'])->name('get-items-by-category');
    // Route::get('/get-product-details/{productName}', [ProductController::class, 'getProductDetails'])->name('get-product-details');

    // Route::get('booking/system', [SaleController::class,'booking-system'])->name('booking.index');
    Route::get('sale', [SaleController::class, 'index'])->middleware('permission:sales.view')->name('sale.index');
    Route::get('quotations', [SaleController::class, 'quotations'])->middleware('permission:quotations.view')->name('quotations.index');
    Route::get('sales-orders', [SaleController::class, 'salesOrders'])->middleware('permission:sales_orders.view')->name('sales_orders.index');
    Route::get('sale/create', [SaleController::class, 'addsale'])->middleware('permission:sales.create|sales_orders.create|quotations.create')->name('sale.add');
    Route::get('/invoice-series/fetch', [SaleController::class, 'fetchInvoiceSeries'])->name('invoice_series.fetch');
    Route::post('/invoice-series/store', [SaleController::class, 'storeInvoiceSeries'])->name('invoice_series.store');
    Route::post('/invoice-series/delete', [SaleController::class, 'deleteInvoiceSeries'])->name('invoice_series.delete');
    Route::get('/invoice-series/generate-no', [SaleController::class, 'generateInvoiceNoAjax'])->name('invoice_series.generate_no');
    Route::get('pos', [App\Http\Controllers\POSController::class, 'index'])->middleware('permission:sales.create')->name('pos.index');
    Route::post('/pos/search-invoice', [App\Http\Controllers\POSController::class, 'searchInvoice'])->middleware('permission:sales.create')->name('pos.search_invoice');
    Route::get('/products/search', [ProductController::class, 'searchProducts'])->name('products.search');
    Route::get('/search-product-name', [SaleController::class, 'searchpname'])->name('search-product-name');
    Route::post('/sales/store', [SaleController::class, 'store'])->middleware('permission:sales.create|sales_orders.create|quotations.create')->name('sales.store');
    Route::post('/sales/post-final', [SaleController::class, 'postFinal'])->middleware('permission:sales.create')->name('sales.post_final');

    // Sale Return Routes - NEW SYSTEM
    Route::get('sale/return', [App\Http\Controllers\SaleReturnController::class, 'saleReturnIndex'])->middleware('permission:sales.view')->name('sale.return.index');
    Route::get('sale/return/create-direct', [App\Http\Controllers\SaleReturnController::class, 'createDirectReturn'])->middleware('permission:sales.create')->name('sale.return.create_direct');
    Route::post('sale/return/store-direct', [App\Http\Controllers\SaleReturnController::class, 'storeDirectReturn'])->middleware('permission:sales.create')->name('sale.return.store_direct');
    Route::get('sale/return/{id}/view', [App\Http\Controllers\SaleReturnController::class, 'viewReturn'])->middleware('permission:sales.view')->name('sale.return.view');
    Route::get('sale/return/{id}', [App\Http\Controllers\SaleReturnController::class, 'showReturnForm'])->middleware('permission:sales.create')->name('sale.return.show');
    Route::post('sale/return/store', [App\Http\Controllers\SaleReturnController::class, 'processSaleReturn'])->middleware('permission:sales.create')->name('sale.return.store');

    Route::get('/sales/{id}/invoice', [SaleController::class, 'saleinvoice'])->middleware('permission:sales.print|sales_orders.print|quotations.print|sales.view|sales.create|truck_purchases.view|truck_purchases.create')->name('sales.invoice');
    Route::get('/sale/{id}', function ($id) {
        return redirect()->route('sales.invoice', $id);
    })->middleware('permission:sales.print|sales_orders.print|quotations.print|sales.view|sales.create|truck_purchases.view|truck_purchases.create');
    Route::get('/sales/{id}/edit', [SaleController::class, 'saleedit'])->middleware('permission:sales.edit|sales_orders.edit|quotations.edit')->name('sales.edit');
    Route::put('/sales/{id}', [SaleController::class, 'updatesale'])->middleware('permission:sales.edit|sales_orders.edit|quotations.edit')->name('sales.update');
    Route::get('/sales/{id}/dc', [SaleController::class, 'saledc'])->middleware('permission:delivery_challans.print|direct_dc.print')->name('sales.dc');
    Route::get('/sales/{id}/dc-thermal', [SaleController::class, 'saledcThermal'])->middleware('permission:delivery_challans.print|direct_dc.print')->name('sales.dc_thermal');
    Route::get('/sales/{id}/recepit', [SaleController::class, 'salereceipt'])->middleware('permission:sales.print')->name('sales.receipt');

    // booking system

    Route::get('bookings', [ProductBookingController::class, 'index'])->middleware('permission:bookings.view')->name('bookings.index');
    Route::get('bookings/create', [ProductBookingController::class, 'create'])->middleware('permission:bookings.create')->name('bookings.create');
    Route::post('bookings/store', [ProductBookingController::class, 'store'])->middleware('permission:bookings.create')->name('bookings.store');
    Route::get('booking/receipt/{id}', [ProductBookingController::class, 'receipt'])->middleware('permission:bookings.view')->name('booking.receipt');
    Route::get('/sales/from-booking/{id}', [SaleController::class, 'convertFromBooking'])->name('sales.from.booking');
    Route::post('/sales/{id}/confirm', [SaleController::class, 'confirmBooking'])->middleware('permission:sales.create|sales_orders.create')->name('sales.confirm');
    Route::get('/sales/{id}/advance-info', [SaleController::class, 'getSaleAdvanceInfo'])->name('sales.advance_info');
    Route::post('/sales/{id}/upload-attachment', [SaleController::class, 'uploadAttachment'])->middleware('permission:sales.edit|sales_orders.edit|quotations.edit')->name('sales.upload_attachment');
    Route::post('/sales/{id}/settle-advance', [SaleController::class, 'settleFromAdvance'])->middleware('permission:sales.create|sales.edit')->name('sales.settle_advance');

    // Quotation to Sales Order
    Route::post('/sales/{id}/convert-to-order', [SaleController::class, 'convertToOrder'])->middleware('permission:quotations.convert_to_so|sales_orders.create')->name('sales.convert_to_order');
    Route::get('/sales/{id}/create-dc', [App\Http\Controllers\DeliveryChallanController::class, 'create'])->middleware('permission:delivery_challans.create')->name('sales.create_dc');
    Route::post('/sales/{id}/store-dc', [App\Http\Controllers\DeliveryChallanController::class, 'store'])->middleware('permission:delivery_challans.create')->name('sales.store_dc');
    Route::get('/sales/{id}/dc-list', [App\Http\Controllers\DeliveryChallanController::class, 'index'])->middleware('permission:delivery_challans.view')->name('sales.dc_list');
    Route::get('/dc/{id}/print', [App\Http\Controllers\DeliveryChallanController::class, 'print'])->middleware('permission:delivery_challans.print|direct_dc.print')->name('sales.dc_print');
    Route::post('/dc/{id}/generate-invoice', [App\Http\Controllers\DeliveryChallanController::class, 'generateInvoiceForDc'])->middleware('permission:delivery_challans.generate_invoice')->name('sales.dc_generate_invoice');
    Route::delete('/dc/{id}', [App\Http\Controllers\DeliveryChallanController::class, 'destroy'])->middleware('permission:delivery_challans.delete')->name('sales.dc_destroy');
    Route::post('/sales/{id}/generate-invoice', [SaleController::class, 'generateInvoice'])->middleware('permission:sales_orders.generate_invoice')->name('sales.generate_invoice');
    Route::delete('/sales/{id}', [SaleController::class, 'destroy'])->middleware('permission:sales.delete|sales_orders.delete|quotations.delete')->name('sales.destroy');
    Route::get('/sales-order/{id}/trail', [SaleController::class, 'orderTrail'])->middleware('permission:sales_orders.view|sales.view')->name('sales_orders.trail');

    // web.php
    Route::get('/warehouse-stock-quantity', [StockTransferController::class, 'getStockQuantity'])->middleware('permission:stock.transfer.view')->name('warehouse.stock.quantity');
    Route::get('/get-products-by-warehouse', [StockTransferController::class, 'getProductsByWarehouse'])->middleware('permission:stock.transfer.view')->name('get.products.by.warehouse');
    Route::get('/stock-transfers/search-products', [StockTransferController::class, 'searchProducts'])->middleware('permission:stock.transfer.view|stock.transfer.create')->name('stock_transfers.search_products');
    Route::get('/stock-transfers/product-sources/{productId}', [StockTransferController::class, 'getProductSources'])->middleware('permission:stock.transfer.view')->name('stock_transfers.product_sources');

    // narratiions
    Route::get('/get-customers-by-type', [CustomerController::class, 'getByType'])->middleware('permission:customers.view');
    Route::resource('warehouse_stocks', WarehouseStockController::class)->middleware(['permission:warehouse.stock.view|opening.stock.view|opening.stock.create|warehouse.stock.create']);
    Route::get('/opening-stock', [WarehouseStockController::class, 'create'])->name('opening_stock.index')->middleware(['permission:opening.stock.view|opening.stock.create|warehouse.stock.create|warehouse.stock.view']);

    // Warehouse Stock AJAX Extensions
    Route::get('/warehouse-stock/search-products', [WarehouseStockController::class, 'searchProducts'])
        ->middleware('permission:warehouse.stock.view|opening.stock.view|opening.stock.create')
        ->name('warehouse_stock.search-products');

    Route::get('/warehouse-stock/search-warehouses', [WarehouseStockController::class, 'searchWarehouses'])
        ->middleware('permission:warehouse.stock.view|opening.stock.view|opening.stock.create')
        ->name('warehouse_stock.search-warehouses');

    Route::get('/warehouse-stock/get-current', [WarehouseStockController::class, 'getWarehouseStock'])
        ->middleware('permission:warehouse.stock.view|opening.stock.view|opening.stock.create')
        ->name('warehouse_stock.get-stock');

    Route::get('/warehouse-stock/{id}/edit-data', [WarehouseStockController::class, 'editData'])
        ->middleware('permission:warehouse.stock.view|warehouse.stock.edit|opening.stock.edit')
        ->name('warehouse_stock.edit-data');

    Route::get('/warehouse-stock/product-details/{id}', [WarehouseStockController::class, 'getProductDetails'])
        ->middleware('permission:warehouse.stock.view|opening.stock.view|opening.stock.create')
        ->name('warehouse_stock.product-details');

    Route::resource('stock_transfers', StockTransferController::class)->middleware(['permission:stock.transfer.view|stock.transfer.create']);
    
    // Stock Adjustments
    Route::get('/stock-adjustments', [StockAdjustmentController::class, 'index'])->name('stock_adjustments.index')->middleware('permission:stock.adjust.view|stock.adjust.create');
    Route::get('/stock-adjustments/create', [StockAdjustmentController::class, 'create'])->name('stock_adjustments.create')->middleware('permission:stock.adjust.create');
    Route::get('/stock-adjustments/search-products', [StockAdjustmentController::class, 'searchProducts'])->name('stock_adjustments.search_products')->middleware('permission:stock.adjust.create|stock.adjust.view');
    Route::post('/stock-adjustments', [StockAdjustmentController::class, 'store'])->name('stock_adjustments.store')->middleware('permission:stock.adjust.create');
    Route::post('/stock-adjustments/store-batch', [StockAdjustmentController::class, 'storeBatch'])->name('stock_adjustments.store_batch')->middleware('permission:stock.adjust.create');
    Route::get('/stock-adjustments/product-variants/{productId}', [StockAdjustmentController::class, 'getProductVariants'])->name('stock_adjustments.product_variants')->middleware('permission:stock.adjust.create|stock.adjust.view');
    // //////////
    Route::get('/get-stock/{product}', [StocksController::class, 'getStock'])
        ->name('get.stock');
    // ////////
    Route::get('/narrations', [NarrationController::class, 'index'])->name('narrations.index')->middleware('permission:narrations.view');
    Route::get('/narrations/fetch', [NarrationController::class, 'fetch'])->name('narrations.fetch');
    Route::post('/narrations', [NarrationController::class, 'store'])->name('narrations.store')->middleware('permission:narrations.create');
    Route::delete('/narrations/{narration}', [NarrationController::class, 'destroy'])->name('narrations.destroy')->middleware('permission:narrations.delete');
    Route::get('/vouchers/create', [VoucherController::class, 'createUnified'])->middleware('permission:vouchers.create')->name('vouchers.create');
    Route::get('/vouchers/receive-payment', [VoucherController::class, 'receivePayment'])->middleware('permission:vouchers.receive_payment|vouchers.create|receipts.voucher.view|receipts.voucher.create')->name('vouchers.receive_payment');
    Route::post('/vouchers/receive-payment/store', [VoucherController::class, 'storeReceivePayment'])->middleware('permission:vouchers.receive_payment|vouchers.create|receipts.voucher.view|receipts.voucher.create')->name('vouchers.receive_payment.store');
    Route::get('/vouchers/make-payment', [VoucherController::class, 'makePayment'])->middleware('permission:vouchers.make_payment|vouchers.create|payment.voucher.view|payment.voucher.create')->name('vouchers.make_payment');
    Route::post('/vouchers/make-payment/store', [VoucherController::class, 'storeMakePayment'])->middleware('permission:vouchers.make_payment|vouchers.create|payment.voucher.view|payment.voucher.create')->name('vouchers.make_payment.store');
    
    // Cheque Management & Clearance (Inward / Outward / Alerts)
    Route::get('/cheques', [\App\Http\Controllers\ChequeController::class, 'index'])->middleware('permission:cheques.view|vouchers.create|vouchers.view')->name('cheques.index');
    Route::post('/cheques/{id}/clear-inward', [\App\Http\Controllers\ChequeController::class, 'clearInward'])->name('cheques.clear_inward');
    Route::post('/cheques/{id}/bounce', [\App\Http\Controllers\ChequeController::class, 'bounce'])->name('cheques.bounce');
    Route::get('/cheques/run-checks', [\App\Http\Controllers\ChequeController::class, 'runChecks'])->name('cheques.run_checks');
    Route::post('/vouchers/store-party-to-party', [VoucherController::class, 'store_party_to_party'])->middleware('permission:vouchers.create')->name('store_party_to_party');
    Route::post('/vouchers/store-account-transfer', [VoucherController::class, 'store_account_transfer'])->middleware('permission:vouchers.create')->name('store_account_transfer');
    Route::get('/vouchers/get-party-balance', [VoucherController::class, 'getPartyBalance'])->name('vouchers.get_party_balance');
    Route::delete('/journal-vouchers/{id}', [VoucherController::class, 'destroyJournalVoucher'])->name('journal_vouchers.destroy');
    Route::get('vouchers/{type}', [VoucherController::class, 'index'])->middleware('permission:vouchers.view|all.vouchers.view')->name('vouchers.index');
    Route::post('vouchers/store', [VoucherController::class, 'store'])->middleware('permission:vouchers.create')->name('vouchers.store');
    Route::get('/view_all', [AccountsHeadController::class, 'index'])->name('view_all');
    Route::get('/accounts/{id}/ledger', [AccountsHeadController::class, 'showLedger'])->name('accounts.ledger');

    // Unified All Vouchers History
    Route::get('/all-vouchers', [VoucherController::class, 'voucherHistory'])->middleware('permission:all.vouchers.view')->name('voucher.history');
    Route::get('/all-vouchers/data', [VoucherController::class, 'voucherHistoryData'])->middleware('permission:all.vouchers.view')->name('voucher.history.data');

    // Vouchers (Receipts, Payments, Expenses)
    Route::get('/all_recepit_vochers', [VoucherController::class, 'all_recepit_vochers'])->name('all_recepit_vochers');
    Route::get('/recepit_vochers', [VoucherController::class, 'recepit_vochers'])->name('recepit_vochers');
    Route::post('/store_rec_vochers', [VoucherController::class, 'store_rec_vochers'])->name('store_rec_vochers');
    Route::delete('/recepit_vochers/{id}', [VoucherController::class, 'destroyReceiptVoucher'])->name('receipt_vouchers.destroy');
    Route::get('/print/{id}', [VoucherController::class, 'print'])->name('print');
    Route::get('/journalprint/{id}', [VoucherController::class, 'journalprint'])->name('journalprint');

    Route::get('/all_Payment_vochers', [VoucherController::class, 'all_Payment_vochers'])->name('all_Payment_vochers');
    Route::get('/Payment_vochers', [VoucherController::class, 'Payment_vochers'])->name('Payment_vochers');
    Route::post('/store_Pay_vochers', [VoucherController::class, 'store_Pay_vochers'])->name('store_Pay_vochers');
    Route::delete('/Payment_vochers/{id}', [VoucherController::class, 'destroyPaymentVoucher'])->name('payment_vouchers.destroy');
    Route::get('/Paymentprint/{id}', [VoucherController::class, 'Paymentprint'])->name('Paymentprint');

    Route::get('/all_expense_vochers', [VoucherController::class, 'all_expense_vochers'])->name('all_expense_vochers');
    Route::get('/expense_vochers', [VoucherController::class, 'expense_vochers'])->name('expense_vochers');
    Route::post('/store_expense_vochers', [VoucherController::class, 'store_expense_vochers'])->name('store_expense_vochers');
    Route::get('/expense_vochers/{id}/edit', [VoucherController::class, 'edit_expense_voucher'])->name('expense_vouchers.edit');
    Route::match(['put', 'patch', 'post'], '/expense_vochers/{id}', [VoucherController::class, 'update_expense_voucher'])->name('expense_vouchers.update');
    Route::delete('/expense_vochers/{id}', [VoucherController::class, 'destroyExpenseVoucher'])->name('expense_vouchers.destroy');
    Route::get('/expenseprint/{id}', [VoucherController::class, 'expenseprint'])->name('expenseprint');

    // AJAX helpers for vouchers
    Route::get('/get-accounts-by-head/{id}', [VoucherController::class, 'getAccountsByHead']);
    Route::get('/getOpeningBalance/{type}/{id}', [VoucherController::class, 'getOpeningBalance']);
    Route::get('/party-list', [VoucherController::class, 'partyList'])->name('party.list');
    Route::get('/receipt-vouchers/fetch', [VoucherController::class, 'fetchReceiptVouchers'])->name('receipt_vouchers.fetch');
    Route::get('/vouchers/customer-unpaid-invoices/{customerId}', [VoucherController::class, 'getCustomerUnpaidInvoices'])->name('vouchers.customer_unpaid_invoices');
    Route::get('/vouchers/vendor-unpaid-bills/{vendorId}', [VoucherController::class, 'getVendorUnpaidBills'])->name('vouchers.vendor_unpaid_bills');

    Route::post('/accounts-head/store', [AccountsHeadController::class, 'storeHead'])->name('account-heads.store');
    Route::post('/accounts/store', [AccountsHeadController::class, 'storeAccount'])->name('accounts.store');
    Route::post('/accounts/{id}/update', [AccountsHeadController::class, 'updateAccount'])->name('accounts.update');
    Route::post('/accounts/{id}/toggle-status', [AccountsHeadController::class, 'toggleStatus'])->name('accounts.toggleStatus');

    // reporting routes
    Route::get('/report/recovery', [ReportingController::class, 'recovery_report'])->name('report.recovery');
    Route::get('/report/recovery-fetch', [ReportingController::class, 'fetch_recovery'])->name('report.recovery.fetch');
    
    Route::get('/report/payable', [ReportingController::class, 'payable_report'])->name('report.payable');
    Route::get('/report/payable-fetch', [ReportingController::class, 'fetch_payable'])->name('report.payable.fetch');
    
    Route::get('/report/parties-balance', [ReportingController::class, 'parties_balance_report'])->name('report.parties_balance');
    Route::get('/report/parties-balance-fetch', [ReportingController::class, 'fetch_parties_balance'])->name('report.parties_balance.fetch');
    
    Route::get('/report/aging', [ReportingController::class, 'aging_report'])->name('report.aging');
    Route::get('/report/aging-fetch', [ReportingController::class, 'fetch_aging'])->name('report.aging.fetch');
    
    Route::get('/report/executive', [ReportingController::class, 'executive_report'])->middleware('permission:executive.report.view')->name('report.executive');
    Route::get('/report/executive-fetch', [ReportingController::class, 'fetch_executive_report'])->middleware('permission:executive.report.view')->name('report.executive.fetch');
    
    Route::get('/report/balance-sheet', [ReportingController::class, 'balance_sheet_report'])->name('report.balance_sheet');
    Route::get('/report/balance-sheet-fetch', [ReportingController::class, 'fetch_balance_sheet'])->name('report.balance_sheet.fetch');

    Route::get('/report/item-stock', [ReportingController::class, 'item_stock_report'])->middleware('permission:item.stock.report.view')->name('report.item_stock');
    Route::post('/report/item-stock-fetch', [ReportingController::class, 'fetchItemStock'])->middleware('permission:item.stock.report.view')->name('report.item_stock.fetch');
    Route::get('/report/product-variants/{productId}', [ReportingController::class, 'getProductVariants'])->middleware('permission:item.stock.report.view')->name('report.product_variants');
    Route::get('/report/item-stock-history/{productId}', [ReportingController::class, 'fetchProductHistory'])->middleware('permission:item.stock.report.view')->name('report.item_stock.history');

    Route::get('report/purchase', [ReportingController::class, 'purchase_report'])->middleware('permission:purchase.report.view')->name('report.purchase');
    Route::post('report/purchase/fetch', [ReportingController::class, 'fetchPurchaseReport'])->middleware('permission:purchase.report.view')->name('report.purchase.fetch');

    Route::get('report/sale', [ReportingController::class, 'sale_report'])->middleware('permission:sale.report.view')->name('report.sale');
    Route::get('report/sale/fetch', [ReportingController::class, 'fetchsaleReport'])->middleware('permission:sale.report.view')->name('report.sale.fetch');

    Route::get('report/product-sale-customer-wise', [ReportingController::class, 'product_sale_customer_wise_report'])->middleware('permission:sale.report.view')->name('report.product_sale_customer_wise');
    Route::get('report/product-sale-customer-wise/fetch', [ReportingController::class, 'fetchProductSaleCustomerWise'])->middleware('permission:sale.report.view')->name('report.product_sale_customer_wise.fetch');

    Route::get('report/customer/ledger', [ReportingController::class, 'customer_ledger_report'])->middleware('permission:customer.ledger.view')->name('report.customer.ledger');
    Route::get('report/customer-ledger/fetch', [ReportingController::class, 'fetch_customer_ledger'])->middleware('permission:customer.ledger.view')->name('report.customer.ledger.fetch');

    Route::get('report/profit-loss', [ReportingController::class, 'profit_loss_report'])->middleware('permission:profit.loss.report.view')->name('report.profit_loss');
    Route::post('report/profit-loss/fetch', [ReportingController::class, 'fetchProfitLoss'])->middleware('permission:profit.loss.report.view')->name('report.profit_loss.fetch');

    Route::get('report/vendor/ledger', [ReportingController::class, 'vendor_ledger_report'])->middleware('permission:vendor.ledger.view')->name('report.vendor.ledger');
    Route::get('report/vendor-ledger/fetch', [ReportingController::class, 'fetch_vendor_ledger'])->middleware('permission:vendor.ledger.view')->name('report.vendor.ledger.fetch');

    Route::get('reports/onhand', [ReportingController::class, 'onhand'])->middleware('permission:inventory.onhand.view')->name('reports.onhand');
    
    // Product Stock Movement Ledger Report
    Route::get('report/product/ledger', [ReportingController::class, 'product_ledger_report'])->name('report.product.ledger');
    Route::get('report/product-ledger/fetch', [ReportingController::class, 'fetchProductLedger'])->name('report.product.ledger.fetch');
    Route::get('report/product-ledger/search-products', [ReportingController::class, 'searchProductsForLedger'])->name('report.product.ledger.search');

    // Return modules list for permission dropdowns (AJAX)
    Route::get('/modules/list', function () {
        return response()->json(\Illuminate\Support\Facades\DB::table('modules')->pluck('name'));
    })->name('modules.list');

    // Settings & Notifications
    Route::get('/settings', [App\Http\Controllers\SettingsController::class, 'index'])->middleware('permission:settings.view|settings.read')->name('settings.index');
    Route::post('/settings', [App\Http\Controllers\SettingsController::class, 'update'])->middleware('permission:settings.edit|settings.update')->name('settings.update');
    Route::post('/settings/invoice-series', [App\Http\Controllers\SettingsController::class, 'updateInvoiceSeries'])->middleware('permission:settings.edit|settings.update')->name('settings.invoice_series.update');

    // Website Settings
    Route::get('/website-settings', [App\Http\Controllers\WebsiteSettingsController::class, 'index'])->middleware('permission:website-settings.view')->name('website_settings.index');
    Route::post('/website-settings', [App\Http\Controllers\WebsiteSettingsController::class, 'update'])->middleware('permission:website-settings.edit|website-settings.update|website-settings.create|website-settings.delete|website-settings.upload_manage')->name('website_settings.update');
    Route::post('/website-settings/categories', [App\Http\Controllers\WebsiteSettingsController::class, 'updateCategories'])->middleware('permission:website-settings.edit|website-settings.update|website-settings.create|website-settings.delete|website-settings.upload_manage')->name('website_settings.categories.update');

    // Web Orders
    Route::get('/web-orders', [App\Http\Controllers\WebOrderController::class, 'index'])->middleware('permission:web_orders.view|web_orders.read')->name('web_orders.index');
    Route::get('/web-orders/dashboard', [App\Http\Controllers\WebOrderController::class, 'dashboard'])->middleware('permission:web_orders.view|web_orders.read')->name('web_orders.dashboard');
    Route::get('/web-orders/{id}', [App\Http\Controllers\WebOrderController::class, 'show'])->middleware('permission:web_orders.view|web_orders.read')->name('web_orders.show');
    Route::post('/web-orders/{id}/status', [App\Http\Controllers\WebOrderController::class, 'updateStatus'])->middleware('permission:web_orders.edit')->name('web_orders.status');
    Route::post('/web-orders/{id}/verify-payment', [App\Http\Controllers\WebOrderController::class, 'verifyPayment'])->middleware('permission:web_orders.edit')->name('web_orders.verify_payment');

    // Web Products (Quick Manage)
    Route::get('/web-products', [App\Http\Controllers\WebProductController::class, 'index'])->middleware('permission:web_products.view|web_products.read')->name('web_products.index');
    Route::post('/web-products/ajax-update', [App\Http\Controllers\WebProductController::class, 'updateAjax'])->middleware('permission:web_products.edit')->name('web_products.update_ajax');
    Route::get('/web-products/{id}/settings', [App\Http\Controllers\WebProductController::class, 'getWebSettings'])->middleware('permission:web_products.view|web_products.read')->name('web_products.get_settings');
    Route::post('/web-products/{id}/settings', [App\Http\Controllers\WebProductController::class, 'updateWebSettings'])->middleware('permission:web_products.edit')->name('web_products.update_settings');

    // Coupons
    Route::get('/coupons', [App\Http\Controllers\CouponController::class, 'index'])->middleware('permission:coupons.view|coupons.read')->name('admin.coupons.index');
    Route::post('/coupons', [App\Http\Controllers\CouponController::class, 'store'])->middleware('permission:coupons.create|coupons.add')->name('admin.coupons.store');
    Route::put('/coupons/{coupon}', [App\Http\Controllers\CouponController::class, 'update'])->middleware('permission:coupons.edit')->name('admin.coupons.update');
    Route::delete('/coupons/{coupon}', [App\Http\Controllers\CouponController::class, 'destroy'])->middleware('permission:coupons.delete')->name('admin.coupons.destroy');

    // Web Users (Separate Module)
    Route::get('/web-users', [App\Http\Controllers\WebUserController::class, 'index'])->middleware('permission:web_users.view|web_users.read')->name('web_users.index');
    Route::delete('/web-users/{id}', [App\Http\Controllers\WebUserController::class, 'destroy'])->middleware('permission:web_users.delete')->name('web_users.destroy');

    // Return Policy Settings
    Route::get('/settings/return-policy', [App\Http\Controllers\SettingsController::class, 'returnSettings'])->middleware('permission:settings.view|settings.read')->name('settings.return-policy');
    Route::post('/settings/return-policy', [App\Http\Controllers\SettingsController::class, 'updateReturnSettings'])->middleware('permission:settings.edit|settings.update')->name('settings.return-policy.update');

    // Return Approvers Management
    Route::get('/settings/return-approvers', [App\Http\Controllers\SettingsController::class, 'returnApprovers'])->middleware('permission:settings.view|settings.read')->name('settings.return-approvers');
    Route::post('/settings/return-approvers/update', [App\Http\Controllers\SettingsController::class, 'updateReturnApprovers'])->middleware('permission:settings.edit|settings.update')->name('settings.return-approvers.update');

    Route::get('/notifications', [App\Http\Controllers\SystemNotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/count', [App\Http\Controllers\SettingsController::class, 'notificationCount'])->name('notifications.count');
    Route::post('/notifications/{id}/read', [App\Http\Controllers\SettingsController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [App\Http\Controllers\SettingsController::class, 'markAllAsRead'])->name('notifications.readAll');

    // Checkbook / Cashbook
    Route::get('/checkbook', [\App\Http\Controllers\CheckbookController::class, 'index'])->name('checkbook.index');
    Route::get('/checkbook/transactions', [\App\Http\Controllers\CheckbookController::class, 'transactions'])->name('checkbook.transactions');
    Route::post('/day-closing/open', [\App\Http\Controllers\CheckbookController::class, 'openDay'])->name('day-closing.open');
    Route::post('/day-closing/close', [\App\Http\Controllers\CheckbookController::class, 'closeDay'])->name('day-closing.close');
    Route::post('/drawer-transaction/store', [\App\Http\Controllers\CheckbookController::class, 'storeDrawerTransaction'])->name('drawer-transaction.store');
    Route::post('/drawer-transaction/{id}/return', [\App\Http\Controllers\CheckbookController::class, 'returnDrawerTransaction'])->name('drawer-transaction.return');

});
// Temporary debug route to inspect authenticated user's roles & permissions (remove after use)
Route::get('/debug-perms', function () {
    $u = auth()->user();
    if (! $u) {
        return response()->json(['error' => 'not_authenticated'], 401);
    }

    return response()->json([
        'user' => $u->only('id', 'name', 'email'),
        'roles' => $u->getRoleNames(),
        'permissions' => $u->getAllPermissions()->pluck('name'),
        'can_products_read' => $u->can('products.read'),
        'can_any_products_or_users' => $u->canAny(['products.read', 'users.read']),
    ]);
})->middleware('auth');

Route::get('/notifications/fetch', [\App\Http\Controllers\SystemNotificationController::class, 'fetch'])
    ->middleware('auth')
    ->name('notifications.fetch');

require __DIR__.'/auth.php';

require __DIR__.'/hr.php';

Route::post('/item-code-series', function(Illuminate\Http\Request $request) {
    $prefix = trim($request->prefix ?? '');
    if (empty($prefix)) {
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => false, 'message' => 'Series prefix is required.'], 422);
        }
        return back()->withErrors(['prefix' => 'Series prefix is required.']);
    }

    if (!str_ends_with($prefix, '-')) {
        $prefix .= '-';
    }
    
    // validate after modifying
    if(\App\Models\ItemCodeSeries::where('prefix', $prefix)->exists()) {
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => false, 'message' => 'This series already exists.'], 422);
        }
        return back()->withErrors(['prefix' => 'This series already exists.']);
    }
    
    // Find highest existing number for this prefix in products
    $existingMax = \App\Models\Product::where('item_code', 'LIKE', $prefix.'%')
                    ->pluck('item_code')
                    ->map(function($code) use ($prefix) {
                        return (int) str_replace($prefix, '', $code);
                    })
                    ->max();
                    
    $next_number = $existingMax ? $existingMax + 1 : 1;
    
    $series = \App\Models\ItemCodeSeries::create(['prefix' => $prefix, 'next_number' => $next_number]);

    if ($request->wantsJson() || $request->ajax()) {
        $formatted_next = $series->prefix . str_pad($series->next_number, 4, '0', STR_PAD_LEFT);
        return response()->json([
            'success' => true,
            'message' => 'Series created successfully',
            'series' => [
                'id' => $series->id,
                'prefix' => $series->prefix,
                'label' => trim($series->prefix, '-'),
                'next_number' => $series->next_number,
                'formatted_next' => $formatted_next
            ]
        ]);
    }

    return back()->with('success', 'Series created');
})->name('item-code-series.store');
