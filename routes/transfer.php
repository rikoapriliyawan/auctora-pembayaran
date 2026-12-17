<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TransferController as C;
Route::prefix('v1')->group(function(){
 Route::get('/rekening-bank',[C::class,'bank'])->middleware('throttle:60,1');
 Route::get('/internal/transfer/{id}',[C::class,'lihat'])->whereUuid('id')->middleware('throttle:60,1');
 Route::post('/internal/transfer/{id}',[C::class,'pelanggan'])->whereUuid('id')->middleware('throttle:30,1');
 Route::middleware('jwt:pemilik')->group(function(){
  Route::get('/admin/rekening-bank',[C::class,'admin']);
  Route::post('/admin/rekening-bank',[C::class,'simpan']);
  Route::patch('/admin/rekening-bank/{id}',[C::class,'simpan'])->whereUuid('id');
  Route::delete('/admin/rekening-bank/{id}',[C::class,'nonaktif'])->whereUuid('id');
  Route::post('/admin/transfer/{id}',[C::class,'pemilik'])->whereUuid('id');
  Route::post('/admin/transfer/{id}/batal',[C::class,'batal'])->whereUuid('id');
 });
});
