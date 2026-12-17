<?php
namespace Tests\Feature;
use App\Models\Pembayaran;
use App\Services\EventPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
class TransferOnlineTest extends TestCase {
 use RefreshDatabase;
 public function test_internal_requires_key():void {$this->getJson('/api/v1/internal/transfer/'.Str::uuid())->assertUnauthorized();}
 public function test_bank_and_authoritative_amount_and_repeat():void {
  config(['transfer.key'=>str_repeat('k',64)]);$id=(string)Str::uuid();
  Http::fake(['*/internal/transfer/*'=>Http::response(['id'=>$id,'status'=>'menunggu_pembayaran','total'=>225000])]);
  $this->postJson('/api/v1/admin/rekening-bank',['nama_bank'=>'UJI','nomor_rekening'=>'0000000000','atas_nama'=>'SIMULASI','aktif'=>true])->assertCreated();$bank=DB::table('rekening_bank')->value('id');
  $url='/api/v1/internal/transfer/'.$id;$this->withHeader('X-Checkout-Key',str_repeat('k',64));
  $this->postJson($url,['rekening_id'=>$bank,'nominal'=>1])->assertUnprocessable();
  $this->postJson($url,['rekening_id'=>$bank])->assertCreated()->assertJsonPath('nominal',225000);
  $this->postJson($url,['rekening_id'=>$bank])->assertOk();$this->assertDatabaseCount('pembayaran',1);
 }
 public function test_online_confirmation_outbox():void {
  $p=Pembayaran::factory()->create(['nominal'=>225000,'rekening_snapshot'=>['id'=>(string)Str::uuid()]]);
  Http::fake(['*/pesanan/*'=>Http::response(['id'=>$p->pesanan_id,'dibuat_oleh'=>'toko-online','status'=>'menunggu_pembayaran','total'=>225000,'item'=>[['barang_id'=>(string)Str::uuid(),'jumlah'=>2]]])]);
  $this->mock(EventPublisher::class,fn($m)=>$m->shouldReceive('publish')->once()->andThrow(new \RuntimeException('uji broker offline')));
  $this->postJson('/api/v1/pembayaran/'.$p->id.'/konfirmasi',['nominal_diterima'=>225000])->assertOk();
  $this->assertDatabaseHas('pembayaran',['id'=>$p->id,'status'=>'dikonfirmasi']);$this->assertDatabaseHas('outbox_transfer',['terkirim_pada'=>null]);
 }

 public function test_cancel_refuses_confirmed():void {
  $p=Pembayaran::factory()->create(['status'=>'dikonfirmasi','dikonfirmasi_pada'=>now()]);Http::fake();$this->postJson('/api/v1/admin/transfer/'.$p->pesanan_id.'/batal',['dana_belum_masuk'=>true])->assertConflict();Http::assertNothingSent();
 }
 public function test_cancel_can_retry_release():void {
  config(['transfer.key'=>str_repeat('k',64)]);$p=Pembayaran::factory()->create();
  Http::fake(['*/internal/transfer/*/batal'=>Http::response(['status'=>'dibatalkan']),'*/internal/alokasi-online/*/lepas'=>Http::sequence()->push(['detail'=>'offline'],503)->push(['ok'=>true],200)]);
  $url='/api/v1/admin/transfer/'.$p->pesanan_id.'/batal';$this->postJson($url,['dana_belum_masuk'=>true])->assertStatus(503);$this->assertDatabaseHas('pembayaran',['id'=>$p->id,'status'=>'dibatalkan']);$this->postJson($url,['dana_belum_masuk'=>true])->assertOk();
 }
}
