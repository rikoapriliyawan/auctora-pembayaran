<?php

use App\Http\Controllers\PembayaranController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::middleware('jwt:operator,pemilik')->group(function () {
        Route::post('/pembayaran', [PembayaranController::class, 'store']);
        Route::get('/pembayaran/{id}', [PembayaranController::class, 'show'])->whereUuid('id');
    });

    Route::middleware('jwt:pemilik')->group(function () {
        Route::get('/pembayaran', [PembayaranController::class, 'index']);
        Route::post('/pembayaran/{id}/konfirmasi', [PembayaranController::class, 'konfirmasi'])->whereUuid('id');
    });
});
require __DIR__.'/transfer.php';
