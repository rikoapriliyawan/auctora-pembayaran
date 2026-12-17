<?php
namespace App\Http\Controllers;
use App\Models\Pembayaran;
use App\Support\Problem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
class TransferController extends Controller {
 private function internal(Request $r):bool {$key=config('transfer.key');return is_string($key)&&strlen($key)>=32&&hash_equals($key,(string)$r->header('X-Checkout-Key'));}
 private function denied(Request $r){return Problem::buat($r,'unauthorized','Unauthorized',401,'Akses internal diperlukan.');}
 public function bank(){return response()->json(['data'=>DB::table('rekening_bank')->where('aktif',true)->orderBy('nama_bank')->get(['id','nama_bank','nomor_rekening','atas_nama'])]);}
 public function admin(){return response()->json(['data'=>DB::table('rekening_bank')->orderBy('nama_bank')->get()]);}
 public function simpan(Request $r,?string $id=null){
  $d=$r->validate(['nama_bank'=>'required|string|max:60','nomor_rekening'=>'required|regex:/^[0-9]{5,40}$/','atas_nama'=>'required|string|max:100','aktif'=>'required|boolean']);
  if($id){if(!DB::table('rekening_bank')->where('id',$id)->exists())return Problem::tidakDitemukan($r,'Rekening tidak ditemukan','Rekening tidak ditemukan.');DB::table('rekening_bank')->where('id',$id)->update($d+['updated_at'=>now()]);}
  else DB::table('rekening_bank')->insert($d+['id'=>(string)Str::uuid(),'created_at'=>now(),'updated_at'=>now()]);
  return response()->json(['ok'=>true],$id?200:201);
 }
 public function nonaktif(Request $r,string $id){if(!DB::table('rekening_bank')->where('id',$id)->update(['aktif'=>false,'updated_at'=>now()]))return Problem::tidakDitemukan($r,'Rekening tidak ditemukan','Rekening tidak ditemukan.');return response()->json(['ok'=>true]);}
 private function pesanan(Request $r,string $id):array {
  try{$res=Http::acceptJson()->withHeaders(['X-Checkout-Key'=>config('transfer.key')])->timeout(8)->get(rtrim(config('services.pesanan.url'),'/').'/internal/transfer/'.$id);return [$res->status(),$res->json()??[]];}catch(\Illuminate\Http\Client\ConnectionException $e){return [503,[]];}
 }
 private function bentuk(Pembayaran $p):array{return ['id'=>$p->id,'pesanan_id'=>$p->pesanan_id,'nominal'=>$p->nominal,'status'=>$p->status,'rekening'=>$p->rekening_snapshot];}
 public function lihat(Request $r,string $id){
  if(!$this->internal($r))return $this->denied($r);
  [$status,$p]=$this->pesanan($r,$id);if($status!==200)return Problem::buat($r,'pesanan-gagal','Pesanan tidak tersedia',$status===404?404:503,'Pesanan tidak dapat dimuat.');
  $b=Pembayaran::where('pesanan_id',$id)->first();return response()->json(['pesanan'=>$p,'pembayaran'=>$b?$this->bentuk($b):null]);
 }
 public function pelanggan(Request $r,string $id){if(!$this->internal($r))return $this->denied($r);return $this->daftar($r,$id);}
 public function pemilik(Request $r,string $id){return $this->daftar($r,$id);}
 private function daftar(Request $r,string $id){
  $d=$r->validate(['rekening_id'=>'required|uuid','nominal'=>'prohibited']);
  return DB::transaction(function()use($r,$id,$d){
   DB::select('select pg_advisory_xact_lock(hashtext(?))',[$id]);
   [$status,$p]=$this->pesanan($r,$id);if($status!==200)return Problem::buat($r,'pesanan-gagal','Pesanan tidak tersedia',$status===404?404:503,'Pesanan tidak dapat dimuat.');
   if(($p['status']??null)!=='menunggu_pembayaran')return Problem::konflik($r,'pesanan-tidak-aktif','Pesanan tidak aktif','Pesanan bukan dalam status menunggu pembayaran.');
   $nominal=(int)($p['total']??0);if($nominal<1)return Problem::konflik($r,'nominal-invalid','Nominal tidak valid','Total pesanan tidak valid.');
   $lama=Pembayaran::where('pesanan_id',$id)->first();
   if($lama){if(($lama->rekening_snapshot['id']??null)!==$d['rekening_id'])return Problem::konflik($r,'rekening-terkunci','Rekening terkunci','Instruksi transfer sudah dibuat. Gunakan rekening sebelumnya.');return response()->json($this->bentuk($lama));}
   $bank=DB::table('rekening_bank')->where('id',$d['rekening_id'])->where('aktif',true)->lockForUpdate()->first();
   if(!$bank)return Problem::konflik($r,'rekening-nonaktif','Rekening tidak tersedia','Pilih rekening aktif.');
   $b=Pembayaran::create(['pesanan_id'=>$id,'nominal'=>$nominal,'metode'=>'transfer_bank','status'=>'menunggu_konfirmasi','rekening_snapshot'=>['id'=>$bank->id,'nama_bank'=>$bank->nama_bank,'nomor_rekening'=>$bank->nomor_rekening,'atas_nama'=>$bank->atas_nama]]);
   return response()->json($this->bentuk($b),201);
  });
 }

 public function batal(Request $r,string $id){
  $r->validate(['dana_belum_masuk'=>'required|accepted']);
  return DB::transaction(function()use($r,$id){
   DB::select('select pg_advisory_xact_lock(hashtext(?))',[$id]);
   $b=Pembayaran::where('pesanan_id',$id)->lockForUpdate()->first();
   if($b&&$b->status==='dikonfirmasi')return Problem::konflik($r,'sudah-dibayar','Pesanan dibayar','Pesanan dibayar tidak dapat dibatalkan melalui alur ini.');
   if($b&&!in_array($b->status,['menunggu_konfirmasi','dibatalkan'],true))return Problem::konflik($r,'status-invalid','Status tidak valid','Status pembayaran tidak dapat dibatalkan.');
   $key=config('transfer.key');if(!is_string($key)||strlen($key)<32)return Problem::buat($r,'key-invalid','Konfigurasi belum lengkap',503,'Kunci internal belum tersedia.');
   try{$res=Http::acceptJson()->withHeaders(['X-Checkout-Key'=>$key])->timeout(10)->post(rtrim(config('services.pesanan.url'),'/').'/internal/transfer/'.$id.'/batal');}catch(\Illuminate\Http\Client\ConnectionException $e){return Problem::buat($r,'batal-belum-pasti','Pembatalan belum pasti',503,'Ulangi pembatalan pesanan yang sama.');}
   if(!$res->successful())return Problem::buat($r,'batal-gagal','Pembatalan gagal',in_array($res->status(),[404,409])?$res->status():503,$res->json('detail')??'Pesanan belum dapat dibatalkan.');
   if($b&&$b->status!=='dibatalkan')$b->update(['status'=>'dibatalkan']);
   try{$stok=Http::acceptJson()->withHeaders(['X-Checkout-Key'=>$key])->timeout(10)->post(rtrim(config('transfer.stok_url'),'/').'/internal/alokasi-online/'.$id.'/lepas');}catch(\Illuminate\Http\Client\ConnectionException $e){return Problem::buat($r,'stok-belum-pasti','Pesanan dibatalkan',503,'Pengembalian stok belum pasti. Ulangi pembatalan pesanan yang sama.');}
   if(!$stok->successful())return Problem::buat($r,'stok-belum-kembali','Pesanan dibatalkan',503,'Stok belum dapat dikembalikan. Ulangi pembatalan setelah masalah Stok diperbaiki.');
   return response()->json(['status'=>'dibatalkan','stok_dikembalikan'=>true]);
  });
 }
}
