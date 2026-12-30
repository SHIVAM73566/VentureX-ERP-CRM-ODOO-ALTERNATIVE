<?php

use App\Http\Controllers\Billing\PaypalController;
use App\Http\Controllers\Billing\PlgBillingController;
use App\Http\Controllers\Billing\StripePaymentController;
use App\Http\Controllers\Warehouse\WarehouseWorkflowController;
use App\Http\Controllers\Workspace\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| VentureX v2.7.1: Bitrix24 Workspace, Warehouse ERP & PLG Billing routes
|--------------------------------------------------------------------------
| Additive route groups only. Existing ERP/CRM routes remain untouched.
*/

Route::post('/billing/razorpay/webhook', [PlgBillingController::class, 'razorpayWebhook'])
    ->middleware('throttle:60,1')
    ->name('billing.razorpay.webhook');

// PayPal calls this endpoint server-to-server. CSRF is exempt by design;
// authenticity comes from PayPal's IPN postback verification and HMAC-signed
// custom payload, never from a browser token.
Route::post('/billing/paypal/ipn', [PaypalController::class, 'ipn'])
    ->middleware('throttle:60,1')
    ->name('billing.paypal.ipn');

Route::middleware(['auth', 'two_factor'])->group(function () {
    // Phase 2: 7 unified Bitrix24-equivalent workspace modules
    Route::prefix('workspace')->name('workspace.')->group(function () {
        Route::get('/', [WorkspaceController::class, 'index'])->name('index');
        Route::post('/', [WorkspaceController::class, 'store'])->name('store');
    });

    // Phase 4: 5 warehouse workflows from SKILL.md
    Route::prefix('warehouse')->name('warehouse.')->group(function () {
        Route::get('/', [WarehouseWorkflowController::class, 'index'])->name('workflows');
        Route::post('/', [WarehouseWorkflowController::class, 'store'])->name('store');
    });

    // Phase 3: micro-trial, flat-rate plans, rebates & PLG
    Route::prefix('billing')->name('billing.')->group(function () {
        Route::get('growth', [PlgBillingController::class, 'index'])->name('growth');
        Route::post('pay/{planKey}', [PlgBillingController::class, 'pay'])
            ->middleware('throttle:30,1')
            ->name('pay');
        Route::get('paypal/checkout/{planKey}', [PaypalController::class, 'checkout'])
            ->middleware('throttle:30,1')
            ->name('paypal.checkout');
        Route::get('paypal/return', [PaypalController::class, 'returned'])->name('paypal.return');
        Route::get('paypal/cancel', [PaypalController::class, 'cancelled'])->name('paypal.cancel');
        // Dedicated Stripe endpoints: hosted checkout, verified return,
        // safe cancel and self-service Billing Portal.
        Route::get('stripe/checkout/{planKey}', [StripePaymentController::class, 'checkout'])
            ->middleware('throttle:30,1')
            ->name('stripe.checkout');
        Route::get('stripe/success', [StripePaymentController::class, 'success'])
            ->middleware('throttle:30,1')
            ->name('stripe.success');
        Route::get('stripe/cancel', [StripePaymentController::class, 'cancel'])->name('stripe.cancel');
        Route::post('stripe/portal', [StripePaymentController::class, 'portal'])
            ->middleware('throttle:30,1')
            ->name('stripe.portal');
        Route::post('trial/activate', [PlgBillingController::class, 'activateTrial'])->name('trial.activate');
        Route::post('trial/extend', [PlgBillingController::class, 'extendTrial'])->name('trial.extend');
        Route::post('plan', [PlgBillingController::class, 'activatePlan'])->name('plan.activate');
        Route::post('referrals', [PlgBillingController::class, 'recordReferral'])->name('referrals.store');
        Route::post('templates', [PlgBillingController::class, 'createTemplate'])->name('templates.store');
        Route::post('vendor-invites', [PlgBillingController::class, 'inviteVendor'])->name('vendor-invites.store');
    });
});
