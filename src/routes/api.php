<?php

use App\Http\Controllers\Api\NfseWebhookController;
use App\Http\Controllers\Api\OnlineDraftController;
use App\Http\Controllers\Api\PartnerFileController;
use App\Http\Controllers\Api\PartnerWebServiceController;
use App\Http\Controllers\Api\PortalWebhookController;
use App\Http\Controllers\Api\RecalculateChargeController;
use App\Http\Controllers\Api\SicrediWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('drafts/create', OnlineDraftController::class);
Route::post('nfse/webhook', NfseWebhookController::class);
Route::post('sicredi/webhook', SicrediWebhookController::class);
Route::post('integracao/webhook', PortalWebhookController::class);
// a intranet chama por GET (Http::get), como no legado
Route::match(['get', 'post'], 'cron/recalculaCobranca', RecalculateChargeController::class);

// web services dos parceiros (wsBeeLogistics, wsMcLogistics, wsPowerTrade do legado), com token no .env, e os arquivos dos links deles
Route::get('cron/wsBeeLogistics', [PartnerWebServiceController::class, 'beeLogistics']);
Route::get('cron/wsMcLogistics', [PartnerWebServiceController::class, 'mcLogistics']);
Route::get('cron/wsPowerTrade', [PartnerWebServiceController::class, 'powerTrade']);
Route::middleware('signed')->group(function () {
    Route::get('cron/getEmbarqueFile/{uid}', [PartnerFileController::class, 'bookingFile'])->name('partners.booking-file');
    Route::get('cron/getDebitNote/{uid}', [PartnerFileController::class, 'debitNote'])->name('partners.debit-note');
    Route::get('cron/getCreditNote/{uid}', [PartnerFileController::class, 'creditNote'])->name('partners.credit-note');
});
