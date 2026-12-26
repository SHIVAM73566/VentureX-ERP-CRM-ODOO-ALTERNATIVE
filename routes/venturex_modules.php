<?php

use App\Http\Controllers\Billing\PlgBillingController;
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
        Route::post('trial/activate', [PlgBillingController::class, 'activateTrial'])->name('trial.activate');
        Route::post('trial/extend', [PlgBillingController::class, 'extendTrial'])->name('trial.extend');
        Route::post('plan', [PlgBillingController::class, 'activatePlan'])->name('plan.activate');
        Route::post('referrals', [PlgBillingController::class, 'recordReferral'])->name('referrals.store');
        Route::post('templates', [PlgBillingController::class, 'createTemplate'])->name('templates.store');
        Route::post('vendor-invites', [PlgBillingController::class, 'inviteVendor'])->name('vendor-invites.store');
    });
});
