<?php

use App\Http\Controllers\FreightInvoiceController;
use Illuminate\Support\Facades\Route;

// Route::get('/', function () {
//     return view('welcome');
// });

// link público do e-mail que pede a freight invoice ao agente de origem (confirmacao/home/invoice do legado)
Route::middleware('throttle:30,1')->controller(FreightInvoiceController::class)->group(function () {
    Route::get('freight-invoice/{token}', 'show')->name('freight-invoice.show');
    Route::post('freight-invoice/{token}', 'store')->name('freight-invoice.store');
});
