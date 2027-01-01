<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('aidos_native_first_message_origins', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('message_id')->unique();
            $t->string('provider_id',255);
            $t->enum('source_side',['inbound','outbound']);
            $t->timestamp('source_at')->nullable();
            $t->char('body_sha256',64);
            $t->enum('state',['observed','awaiting_timestamp','pending','registered','expired','conflict'])->index();
            $t->timestamp('retry_at')->nullable()->index();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        // This migration records provider evidence; never discard it on rollback.
        throw new \LogicException('first-message origin evidence is retained');
    }
};
