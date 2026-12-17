<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use PhpAmqpLib\Connection\AMQPStreamConnection;
class SinkronPesananTransfer extends Command {
 protected $signature='pembayaran:sinkron-pesanan';
 protected $description='Proses event RabbitMQ untuk status Pesanan, maksimal 100 pesan per pemanggilan';
 public function handle():int {
  $cfg=config('services.rabbitmq');$key=config('transfer.key');if(!is_string($key)||strlen($key)<32){$this->error('Kunci internal belum tersedia.');return self::FAILURE;}
  $conn=new AMQPStreamConnection($cfg['host'],$cfg['port'],$cfg['user'],$cfg['password']);$ch=$conn->channel();$queue='pesanan.pembayaran_dikonfirmasi';
  try{$ch->exchange_declare($cfg['exchange'],'topic',false,true,false);$ch->queue_declare($queue,false,true,false,false);$ch->queue_bind($queue,$cfg['exchange'],'pembayaran.dikonfirmasi');
   $n=0;while($n<100&&($m=$ch->basic_get($queue,false))){try{$e=json_decode($m->getBody(),true,512,JSON_THROW_ON_ERROR);if(($e['data']['sumber']??null)==='toko-online'){
     Http::acceptJson()->withHeaders(['X-Checkout-Key'=>$key])->timeout(8)->post(rtrim(config('services.pesanan.url'),'/').'/internal/transfer-event',$e)->throw();
    }$m->ack();$n++;}catch(\Throwable $e){$m->nack(false,true);report($e);$this->error('Sinkronisasi gagal. Pesan dikembalikan ke antrean.');return self::FAILURE;}}
   $this->info('Pesan diproses: '.$n);return self::SUCCESS;
  }finally{$ch->close();$conn->close();}
 }
}
