<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('rekening_bank',function(Blueprint $t){$t->uuid('id')->primary();$t->string('nama_bank',60);$t->string('nomor_rekening',40);$t->string('atas_nama',100);$t->boolean('aktif')->default(true);$t->timestamps();});
  Schema::table('pembayaran',function(Blueprint $t){$t->unsignedBigInteger('nominal')->change();$t->json('rekening_snapshot')->nullable();});
  Schema::create('outbox_transfer',function(Blueprint $t){$t->uuid('id')->primary();$t->json('payload');$t->timestamp('terkirim_pada')->nullable();$t->timestamps();});
 }
 public function down():void {Schema::dropIfExists('outbox_transfer');Schema::table('pembayaran',fn(Blueprint $t)=>$t->dropColumn('rekening_snapshot'));Schema::dropIfExists('rekening_bank');}
};
