<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('owner_whatsapp_manual_sends',function(Blueprint $t){
  $t->id(); $t->uuid('request_id')->unique(); $t->unsignedBigInteger('conversation_id')->index();
  $t->unsignedInteger('user_id'); $t->unsignedBigInteger('inbound_message_id')->default(0); $t->char('body_sha256',64); $t->text('body');
  $t->string('state',32); $t->string('provider_id',255)->nullable()->index(); $t->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('owner_whatsapp_manual_sends'); }
};
