<?php

use App\Http\Controllers\Api\CrmMarketingController;
use App\Http\Controllers\Api\MessageApiController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.api'])
    ->prefix('v1')
    ->group(function () {
        Route::prefix('crm')->middleware('throttle:120,1')->group(function (): void {
            Route::get('accounts', [CrmMarketingController::class, 'accounts']);
            Route::get('templates', [CrmMarketingController::class, 'templates']);
            Route::get('templates/{id}', [CrmMarketingController::class, 'templates']);
            Route::get('consents', [CrmMarketingController::class, 'consent']);
            Route::post('consents/check', [CrmMarketingController::class, 'checkConsents']);
            Route::post('consents', [CrmMarketingController::class, 'storeConsent']);
            Route::post('opt-outs', [CrmMarketingController::class, 'optOut']);
            Route::post('campaigns', [CrmMarketingController::class, 'storeCampaign']);
            Route::get('campaigns/{id}', [CrmMarketingController::class, 'campaign']);
            Route::get('campaigns/{id}/recipients', [CrmMarketingController::class, 'recipients']);
        });
        Route::post('messages/send-text', [MessageApiController::class, 'sendText']);
        Route::post('messages/send-template', [MessageApiController::class, 'sendTemplate']);
    });
