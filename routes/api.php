<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\BillingCheckoutController;
use App\Http\Controllers\Api\BillingPaypalController;
use App\Http\Controllers\Api\BillingStripeController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\OpportunityController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\QuotationController;
use App\Http\Controllers\Api\RagController;
use App\Http\Controllers\Api\SalesOrderController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Controllers\Api\WarehouseController;
use App\Http\Controllers\Billing\PaypalController;
use App\Http\Controllers\Billing\StripeWebhookController;
use App\Http\Middleware\EnsureTokenAbility;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| VentureX ERP & CRM REST API
| All routes are prefixed with /api
| Authentication: Bearer token via Laravel Sanctum
|
*/

// Provider server-to-server callbacks. CSRF is intentionally exempt;
// authenticity is proven by Stripe's signed payload and PayPal's IPN postback
// plus HMAC-signed custom data. Never expose these as browser-authenticated
// activation endpoints.
Route::middleware([SecurityHeaders::class, 'throttle:60,1'])->group(function () {
    Route::post('/billing/stripe/webhook', [StripeWebhookController::class, 'handle'])
        ->name('api.billing.stripe.webhook');
    Route::post('/billing/paypal/ipn', [PaypalController::class, 'ipn'])
        ->name('api.billing.paypal.ipn');
});

// Protected API routes
// SecurityHeaders runs first so every response — including 401/403/429
// short-circuits from later middleware — carries the full header set.
Route::middleware([
    SecurityHeaders::class,
    'auth:sanctum',
    'throttle:api',
    EnsureTokenAbility::class,
])->name('api.')->group(function () {

    // ─── Token Management ──────────────────────────────────────────────
    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::post('/tokens', [TokenController::class, 'store'])->middleware('throttle:ai')->name('tokens.create');
    Route::delete('/tokens/{id}', [TokenController::class, 'destroy'])->name('tokens.destroy');

    // ─── CRM ───────────────────────────────────────────────────────────
    Route::prefix('crm')->group(function () {
        Route::apiResource('customers', CustomerController::class);
        Route::apiResource('contacts', ContactController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
        Route::apiResource('leads', LeadController::class);
        Route::apiResource('opportunities', OpportunityController::class);
    });

    // ─── Sales ─────────────────────────────────────────────────────────
    Route::prefix('sales')->group(function () {
        Route::apiResource('quotations', QuotationController::class);
        Route::apiResource('orders', SalesOrderController::class)->parameters(['orders' => 'salesOrder']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::apiResource('payments', PaymentController::class);
    });

    // ─── Inventory ─────────────────────────────────────────────────────
    Route::prefix('inventory')->group(function () {
        Route::apiResource('products', ProductController::class);
        Route::apiResource('warehouses', WarehouseController::class);
        Route::apiResource('stock-movements', StockMovementController::class)->only(['index', 'store', 'show', 'destroy']);
    });

    // ─── Procurement ───────────────────────────────────────────────────
    Route::prefix('procurement')->group(function () {
        Route::apiResource('suppliers', SupplierController::class);
        Route::apiResource('purchase-orders', PurchaseOrderController::class);
    });

    // ─── Finance ───────────────────────────────────────────────────────
    Route::prefix('finance')->group(function () {
        Route::apiResource('accounts', AccountController::class);
        Route::apiResource('journal-entries', JournalEntryController::class);
    });

    // ─── AI ────────────────────────────────────────────────────────────
    Route::prefix('ai')->middleware('throttle:ai')->group(function () {
        Route::get('/conversations', [AiController::class, 'conversations'])->name('conversations');
        Route::post('/conversations', [AiController::class, 'storeConversation'])->name('conversations.store');
        Route::get('/conversations/{conversation}', [AiController::class, 'showConversation'])->name('conversations.show');
        Route::post('/conversations/{conversation}/messages', [AiController::class, 'sendMessage'])->name('conversations.messages');
        Route::get('/insights', [AiController::class, 'insights'])->name('insights');

        // Enterprise RAG pipelines (84 modular retrieval pipelines).
        Route::prefix('rag')->name('rag.')->group(function () {
            Route::get('/pipelines', [RagController::class, 'pipelines'])->name('pipelines');
            Route::get('/stats', [RagController::class, 'stats'])->name('stats');
            Route::post('/query', [RagController::class, 'query'])->name('query');
            Route::post('/sync', [RagController::class, 'sync'])->name('sync');
        });
    });

    // ─── Support ───────────────────────────────────────────────────────
    Route::prefix('support')->group(function () {
        Route::apiResource('tickets', SupportTicketController::class);
    });

    // ─── Billing & Growth API (Stripe + PayPal) ─────────────────────────
    Route::prefix('billing')->name('billing.')->group(function () {
        Route::get('/status', [BillingCheckoutController::class, 'status'])->name('status');
        Route::post('/checkout', [BillingCheckoutController::class, 'checkout'])
            ->middleware('throttle:30,1')
            ->name('checkout');

        Route::prefix('stripe')->name('stripe.')->group(function () {
            Route::get('/status', [BillingStripeController::class, 'status'])->name('status');
            Route::post('/checkout', [BillingStripeController::class, 'checkout'])
                ->middleware('throttle:30,1')
                ->name('checkout');
            Route::post('/portal', [BillingStripeController::class, 'portal'])
                ->middleware('throttle:30,1')
                ->name('portal');
        });

        Route::prefix('paypal')->name('paypal.')->group(function () {
            Route::get('/status', [BillingPaypalController::class, 'status'])->name('status');
            Route::post('/checkout', [BillingPaypalController::class, 'checkout'])
                ->middleware('throttle:30,1')
                ->name('checkout');
            Route::get('/checkout/{planKey}', [BillingPaypalController::class, 'checkout'])
                ->middleware('throttle:30,1')
                ->name('checkout.get');
        });
    });

    // ─── User Profile ──────────────────────────────────────────────────
    Route::get('/user', fn () => response()->json([
        'success' => true,
        'data' => auth()->user(),
    ]))->name('user');
});
