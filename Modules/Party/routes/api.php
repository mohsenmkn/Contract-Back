
<?php

use Illuminate\Support\Facades\Route;
use Modules\Party\App\Http\Controllers\PartyController;
use Modules\Party\App\Http\Controllers\ContractorAuthController;
use Modules\Party\App\Http\Controllers\ContractorDocumentController;

Route::prefix('v1/contractor-auth')->middleware('throttle:10,1')->group(function () {
    Route::post('send-otp', [ContractorAuthController::class, 'sendOtp']);
    Route::post('verify-otp', [ContractorAuthController::class, 'verifyOtp']);
});

Route::middleware(['auth:sanctum'])->prefix('v1')->group(function () {
    Route::get('contractor-documents/me', [ContractorDocumentController::class, 'status']);
    Route::post('contractor-documents/me', [ContractorDocumentController::class, 'upload']);
    Route::get('contractor-documents/contractors', [ContractorDocumentController::class, 'contractors']);
    Route::get('contractor-documents/contractors/{party}/{kind}', [ContractorDocumentController::class, 'showForContractor']);
    Route::post('contractor-documents/contractors/{party}', [ContractorDocumentController::class, 'uploadForContractor']);
    Route::apiResource('parties', PartyController::class);
});
