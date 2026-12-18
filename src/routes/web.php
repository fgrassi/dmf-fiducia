<?php

use App\Http\Controllers\FreightInvoiceController;
use Illuminate\Support\Facades\Route;

// Route::get('/', function () {
//     return view('welcome');
// });

// renova a sessão (30 minutos de inatividade) enquanto a tela está em uso; o contador do cabeçalho chama esta rota
Route::middleware('auth')->get('session/keep-alive', fn () => response()->json(['timeout' => (int) config('session.lifetime') * 60]))->name('session.keep-alive');

// link público do e-mail que pede a freight invoice ao agente de origem (confirmacao/home/invoice do legado)
Route::middleware('throttle:30,1')->controller(FreightInvoiceController::class)->group(function () {
    Route::get('freight-invoice/{token}', 'show')->name('freight-invoice.show');
    Route::post('freight-invoice/{token}', 'store')->name('freight-invoice.store');
});
