<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_whatsapp_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_name', 80)->unique();
            $table->string('status', 40)->default('STOPPED');
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();
        });

        Schema::create('owner_whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('session_name', 80);
            $table->string('chat_id', 190);
            $table->unsignedInteger('person_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->unique(['session_name', 'chat_id'], 'owner_wa_session_chat_unique');
            $table->foreign('person_id')->references('id')->on('persons')->nullOnDelete();
            $table->foreign('lead_id')->references('id')->on('leads')->nullOnDelete();
        });

        Schema::create('owner_whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id');
            $table->string('provider_message_id', 255)->unique();
            $table->enum('direction', ['inbound', 'outbound']);
            $table->longText('body');
            $table->string('delivery_status', 40)->default('received');
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->foreign('conversation_id')->references('id')->on('owner_whatsapp_conversations')->cascadeOnDelete();
            $table->index(['conversation_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_whatsapp_messages');
        Schema::dropIfExists('owner_whatsapp_conversations');
        Schema::dropIfExists('owner_whatsapp_sessions');
    }
};
