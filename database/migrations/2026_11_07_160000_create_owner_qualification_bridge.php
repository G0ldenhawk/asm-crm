<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  if(!Schema::hasTable('asm_owner_qualification_settings')){
   Schema::create('asm_owner_qualification_settings',function(Blueprint $t){$t->unsignedInteger('id')->primary();$t->unsignedBigInteger('activated_at');});
   DB::table('asm_owner_qualification_settings')->insert(['id'=>1,'activated_at'=>time()]);
  }
  if(!Schema::hasTable('asm_owner_qualification_current'))Schema::create('asm_owner_qualification_current',function(Blueprint $t){
   $t->unsignedBigInteger('lead_id')->primary();$t->string('direction',24);$t->char('phone_sha256',64);$t->string('qualification',20);$t->unsignedInteger('revision');$t->unsignedBigInteger('updated_at');
  });
  if(!Schema::hasTable('asm_owner_qualification_decisions'))Schema::create('asm_owner_qualification_decisions',function(Blueprint $t){
   $t->bigIncrements('id');$t->string('command_id',96)->unique();$t->char('request_fingerprint',64);$t->unsignedBigInteger('lead_id')->index();$t->string('direction',24);$t->char('phone_sha256',64);$t->string('qualification',20);$t->unsignedInteger('revision');$t->boolean('changed');$t->string('actor',24);$t->string('source_chat',64);$t->string('source_message_id',24);$t->unsignedBigInteger('source_time');$t->unsignedBigInteger('observed_at');
  });
  if(!Schema::hasTable('asm_owner_qualification_events'))Schema::create('asm_owner_qualification_events',function(Blueprint $t){
   $t->string('event_id',96)->primary();$t->unsignedBigInteger('decision_id')->unique();$t->unsignedBigInteger('lead_id')->index();$t->string('direction',24);$t->string('dataset_id',32);$t->char('phone_sha256',64);$t->unsignedInteger('revision');$t->string('event_name',40);$t->unsignedBigInteger('event_time');$t->string('state',24)->index();$t->unsignedInteger('attempts')->default(0);$t->text('payload');$t->char('claim_hash',64)->nullable();$t->text('receipt')->nullable();$t->string('reason',100)->nullable();$t->unsignedBigInteger('updated_at');
  });
  if(!Schema::hasTable('asm_owner_qualification_guards'))Schema::create('asm_owner_qualification_guards',function(Blueprint $t){
   $t->string('dataset_id',32);$t->string('direction',24);$t->char('phone_sha256',64);$t->string('event_id',96);$t->string('state',24);$t->unsignedBigInteger('updated_at');$t->primary(['dataset_id','direction','phone_sha256']);
  });
 }
 public function down():void {throw new RuntimeException('Owner approval required before any restore/removal');}
};
