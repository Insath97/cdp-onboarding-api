<?php

use App\Http\Controllers\Giam\OnboardingIntegrationController;
use App\Http\Controllers\Giam\OnboardingSsoController;
use App\Http\Middleware\VerifyGiamIntegrationAuth;
use Illuminate\Support\Facades\Route;

Route::prefix('giam/integration')
    ->middleware(VerifyGiamIntegrationAuth::class)
    ->controller(OnboardingIntegrationController::class)
    ->group(function () {
        Route::get('access-definition', 'accessDefinition');
        Route::match(['get', 'post'], 'health-check', 'health');
        Route::post('users', 'upsert');
        Route::put('users/{giamUserId}', 'upsert');
        Route::patch('users/{giamUserId}/access', 'access');
        Route::delete('users/{giamUserId}/access', 'revoke');
        Route::delete('users/{giamUserId}', 'revoke');
        Route::post('users/{giamUserId}/status', 'status');
        Route::put('users/{giamUserId}/credential', 'credential');
    });

Route::post('v1/sso/exchange', [OnboardingSsoController::class, 'exchange'])->middleware('throttle:20,1');
