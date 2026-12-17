<?php
namespace App\Console\Commands;
use App\Services\EventPublisher;
use App\Services\OutboxTransfer;
use Illuminate\Console\Command;
class KirimOutboxTransfer extends Command {
 protected $signature='pembayaran:kirim-outbox';
 protected $description='Kirim ulang event transfer online yang belum terkirim';
 public function handle(OutboxTransfer $outbox,EventPublisher $publisher):int {try{$this->info('Event dikirim: '.$outbox->kirim($publisher));return self::SUCCESS;}catch(\Throwable $e){report($e);$this->error('Pengiriman gagal; outbox tetap tersedia.');return self::FAILURE;}}
}
