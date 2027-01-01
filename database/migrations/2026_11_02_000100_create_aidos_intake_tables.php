<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('aidos_intake_guards', function (Blueprint $t) {
            $t->char('identity_hash',64)->primary(); $t->char('fingerprint',64); $t->unsignedBigInteger('fence_until')->default(0);
            $t->uuid('receipt_id')->nullable()->unique(); $t->unsignedInteger('person_id')->nullable(); $t->unsignedInteger('lead_id')->nullable(); $t->timestamps();
        });
        Schema::create('aidos_sender_links', function (Blueprint $t) {
            $t->char('sender_hash',64)->primary(); $t->string('canonical_phone', 15)->nullable(); $t->unsignedInteger('person_id')->nullable(); $t->unsignedInteger('lead_id')->nullable();
            $t->boolean('inactive_by_adapter')->default(false); $t->char('lead_snapshot',64)->nullable(); $t->timestamps();
        });
        Schema::create('aidos_pipeline_map', function (Blueprint $t) {
            $t->string('direction',24)->primary(); $t->unsignedInteger('pipeline_id'); $t->unsignedInteger('new_stage_id'); $t->unsignedInteger('inactive_stage_id');
        });
    }
    public function down(): void { throw new \RuntimeException('Explicit reviewed rollback required'); }
};
