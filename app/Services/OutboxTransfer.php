<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class OutboxTransfer {
 public function kirim(EventPublisher $publisher,?string $id=null):int {
  $ids=DB::table('outbox_transfer')->whereNull('terkirim_pada')->when($id,fn($q)=>$q->where('id',$id))->orderBy('created_at')->limit(100)->pluck('id');$n=0;
  foreach($ids as $event){$n+=DB::transaction(function()use($event,$publisher){$row=DB::table('outbox_transfer')->where('id',$event)->lockForUpdate()->first();if(!$row||$row->terkirim_pada)return 0;$publisher->publish('pembayaran.dikonfirmasi',json_decode($row->payload,true,512,JSON_THROW_ON_ERROR));DB::table('outbox_transfer')->where('id',$event)->update(['terkirim_pada'=>now(),'updated_at'=>now()]);return 1;});}
  return $n;
 }
}
