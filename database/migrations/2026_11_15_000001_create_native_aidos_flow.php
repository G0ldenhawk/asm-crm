<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Preflight both topologies before any DDL (MySQL DDL implicitly commits).
        foreach ([2,4] as $pipeline) {
            $stages=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$pipeline)->get();
            if ($stages->contains(fn($s)=>$s->name==='Не пришёл' || $s->code==='aidos_no_show')) throw new \RuntimeException('no_show_stage_exists_review');
            $code=$pipeline===2?'consulting_meeting_scheduled':'investment_meeting_scheduled';
            if ($stages->where('code',$code)->count()!==1) throw new \RuntimeException('appointment_stage_missing_or_ambiguous');
        }
        Schema::create('aidos_native_cutover_state', function (Blueprint $t) {
            $t->string('direction',16)->primary(); $t->enum('phase',['staged','active']);
            $t->char('coverage_sha256',64); $t->timestamp('completed_at')->nullable();
        });
        Schema::create('aidos_native_phone_blocks', function (Blueprint $t) {
            $t->id(); $t->char('phone_sha256',64)->index(); $t->string('reason',64); $t->char('source_sha256',64); $t->timestamps(); $t->unique(['phone_sha256','reason']);
        });
        Schema::create('aidos_native_first_contacts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('lead_id')->unique(); $t->unsignedBigInteger('person_id');
            $t->string('phone',15); $t->enum('direction',['investment','consulting']);
            $t->char('intake_identity',64)->unique(); $t->char('intake_fingerprint',64); $t->string('intake_receipt',64);
            $t->text('body'); $t->char('body_sha256',64); $t->unsignedBigInteger('manual_touch');
            $t->unsignedBigInteger('conversation_id')->nullable(); $t->string('provider_id',128)->nullable()->unique();
            $t->enum('state',['waiting','sending','awaiting_receipt','uncertain','sent','guarded'])->index(); $t->timestamp('retry_at')->nullable()->index(); $t->timestamps();
        });
        Schema::create('aidos_native_campaigns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->unique();
            $t->unsignedBigInteger('conversation_id');
            $t->enum('direction', ['investment','consulting']);
            $t->string('source_provider_id', 128)->unique();
            $t->char('source_sha256', 64);
            $t->char('legacy_row_sha256',64)->nullable();
            $t->longText('legacy_history_json')->nullable(); $t->char('legacy_history_sha256',64)->nullable();
            $t->char('source_event_sha256',64)->nullable();
            $t->timestamp('greeting_at');
            $t->unsignedTinyInteger('next_step')->default(0);
            $t->timestamp('due_at')->index();
            $t->unsignedBigInteger('manual_touch');
            $t->unsignedBigInteger('expected_stage');
            $t->enum('state', ['waiting','sending','awaiting_receipt','uncertain','stopped','complete','expired_review'])->index();
            $t->string('active_provider_id',128)->nullable();
            $t->timestamps();
        });
        // Cutover must populate from canonical STOP/HOLD/owner authorities. Missing is blocked.
        Schema::create('aidos_native_contact_controls', function (Blueprint $t) {
            $t->unsignedBigInteger('lead_id')->primary();
            $t->unsignedBigInteger('conversation_id')->nullable();
            $t->boolean('stop_or_hold')->default(true);
            $t->boolean('ingress_pending')->default(true);
            $t->string('no_reply_source_id',128)->nullable(); $t->string('no_reply_owner_message_id',32)->nullable();
            $t->char('authority_digest',64);
            $t->unsignedBigInteger('revision')->default(0);
            $t->timestamps();
        });
        Schema::create('aidos_native_ingress', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('message_id')->unique();
            $t->char('body_sha256',64);
            $t->char('processed_sha256',64)->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->enum('state',['pending','processed']);
            $t->boolean('stop')->default(false);
            $t->timestamps();
        });
        Schema::create('aidos_native_control_receipts', function (Blueprint $t) {
            $t->string('event_id',128)->primary(); $t->char('fingerprint',64); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('revision'); $t->timestamp('created_at');
        });
        Schema::create('aidos_native_outbound_attempts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('lead_id')->index(); $t->unsignedBigInteger('conversation_id')->index();
            $t->string('event_id',128)->unique(); $t->char('body_sha256',64); $t->string('provider_id',128)->nullable()->unique();
            $t->enum('state',['sending','awaiting_receipt','uncertain','sent','verified_not_sent'])->index(); $t->timestamps();
        });
        Schema::create('aidos_native_appointments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('activity_id')->unique();
            $t->unsignedInteger('revision')->default(1);
            $t->enum('event_type',['call','meeting']);
            $t->timestamp('starts_at');
            $t->string('timezone',64);
            $t->text('location')->nullable();
            $t->char('agreement_sha256',64);
            $t->enum('state',['active','cancelled','missed']);
            $t->timestamps();
        });
        Schema::create('aidos_native_cutover_receipts', function (Blueprint $t) {
            $t->string('identity',128)->primary(); $t->char('legacy_row_sha256',64); $t->unsignedBigInteger('lead_id');
            $t->string('result',32); $t->timestamp('created_at');
        });
        Schema::create('aidos_native_owner_actions', function (Blueprint $t) {
            $t->string('event_id',128)->primary(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('source_message_id'); $t->string('owner_message_id',32); $t->char('owner_text_sha256',64);
            $t->string('action',32); $t->char('fingerprint',64); $t->json('result'); $t->timestamp('created_at');
        });
        Schema::create('aidos_native_no_shows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('appointment_id')->unique();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('actor_user_id');
            $t->char('transition_sha256',64);
            $t->timestamp('occurred_at');
        });
        Schema::create('aidos_native_due_edits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->unsignedBigInteger('actor_user_id');
            $t->timestamp('old_due_at');
            $t->timestamp('new_due_at');
            $t->timestamp('created_at');
        });
        Schema::create('aidos_native_jobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('conversation_id');
            $t->string('identity',191)->unique();
            $t->enum('kind',['campaign','meeting_24h','meeting_2h','no_show']);
            $t->unsignedBigInteger('activity_id')->nullable()->index();
            $t->unsignedInteger('appointment_revision')->nullable();
            $t->char('event_sha256',64)->nullable();
            $t->timestamp('due_at')->index();
            $t->timestamp('retry_at')->nullable()->index();
            $t->longText('body');
            $t->char('body_sha256',64);
            $t->enum('state',['waiting','sending','awaiting_receipt','sent','uncertain','cancelled','expired_review'])->index();
            $t->string('provider_id',128)->nullable()->unique();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
        });
        // New stages only: no existing lead or qualification is moved.
        DB::transaction(function () {
            foreach ([2,4] as $pipeline) {
                $stages=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$pipeline)->lockForUpdate()->get();
                if ($stages->contains(fn($s)=>$s->name==='Не пришёл' || $s->code==='aidos_no_show')) throw new \RuntimeException('no_show_stage_exists_review');
                $expected=$pipeline===2?'consulting_meeting_scheduled':'investment_meeting_scheduled';
                $meetings=$stages->where('code',$expected);
                if ($meetings->count()!==1) throw new \RuntimeException('appointment_stage_missing_or_ambiguous');
                $meeting=$meetings->first();
                if (!$meeting) throw new \RuntimeException('appointment_stage_missing');
                $order=(int)$meeting->sort_order+1;
                DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$pipeline)->where('sort_order','>=',$order)->increment('sort_order');
                DB::table('lead_pipeline_stages')->insert(['lead_pipeline_id'=>$pipeline,'name'=>'Не пришёл','code'=>'aidos_no_show','probability'=>0,'sort_order'=>$order]);
            }
        });
    }
    public function down(): void
    {
        // An irreversible deletion is deliberately not automated.
        throw new \RuntimeException('manual_reconciliation_required');
    }
};
