<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('aidos_stage_robots',function(Blueprint $t){$t->id();$t->unsignedInteger('stage_id')->index();$t->string('name',120);$t->boolean('enabled')->default(false);$t->unsignedInteger('revision')->default(1);$t->unsignedInteger('priority')->default(10);$t->json('definition');$t->unsignedInteger('created_by');$t->timestamp('enabled_at')->nullable();$t->timestamps();});
        Schema::create('aidos_robot_contacts',function(Blueprint $t){$t->unsignedInteger('lead_id')->primary();$t->unsignedInteger('stage_id');$t->unsignedInteger('epoch')->default(1);$t->unsignedBigInteger('stage_marker')->default(0);$t->timestamp('entered_at');$t->unsignedBigInteger('inbound_id')->default(0);$t->string('appointment_key')->nullable();$t->timestamps();});
        Schema::create('aidos_robot_runs',function(Blueprint $t){$t->id();$t->unsignedBigInteger('robot_id')->index();$t->unsignedInteger('robot_revision');$t->unsignedInteger('lead_id')->index();$t->unsignedInteger('stage_id');$t->unsignedInteger('stage_epoch');$t->string('event_key',160);$t->string('identity',64)->unique();$t->unsignedBigInteger('conversation_id')->nullable();$t->unsignedBigInteger('inbound_id')->default(0);$t->unsignedBigInteger('manual_touch')->default(0);$t->unsignedBigInteger('activity_id')->nullable();$t->unsignedInteger('appointment_revision')->nullable();$t->timestamp('due_at')->index();$t->timestamp('retry_at')->nullable();$t->string('state',30)->default('waiting')->index();$t->string('reason',180)->nullable();$t->json('payload');$t->string('provider_id',128)->nullable();$t->timestamps();});
    }
    public function down(): void {Schema::dropIfExists('aidos_robot_runs');Schema::dropIfExists('aidos_robot_contacts');Schema::dropIfExists('aidos_stage_robots');}
};
