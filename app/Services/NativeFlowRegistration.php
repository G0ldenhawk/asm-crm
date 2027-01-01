<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Called only from the trusted, receipt-validated Aidos transcript consumer. */
final class NativeFlowRegistration
{
    /** Verify the late local witness against native independently committed ingress. */
    private function witness(array $event, object $chat, object $msg, bool $current = true): bool
    {
        $w=$event['eligibility_witness']??null;
        $fields=['version','inbound_processed_sha256','provider_message_id','account','phone','body_sha256','outbound_occurred_at','inbound_event_id','inbound_fingerprint','inbound_occurred_at'];
        if (!is_array($w) || array_diff($fields,array_keys($w)) || array_diff(array_keys($w),$fields) || $w['version']!==1) return false;
        foreach (array_diff($fields,['version']) as $key) if (!is_string($w[$key]) || $w[$key]==='') return false;
        foreach (['inbound_processed_sha256','body_sha256','inbound_fingerprint'] as $key) if (!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',$w[$key])) return false;
        if ($w['account']!==$chat->session_name || $w['account']!==($event['account']??null) ||
            $w['phone']!==$chat->canonical_phone || $w['phone']!==($event['phone']??null) ||
            $w['provider_message_id']!==$event['provider_message_id'] ||
            !hash_equals($w['body_sha256'],hash('sha256',$msg->body)) ||
            $w['outbound_occurred_at']!==$event['occurred_at'] || !str_contains($msg->body,'?')) return false;
        $prefix='whatsapp:'.$w['account'].':'.$w['phone'].':';
        if (!str_starts_with($w['inbound_event_id'],$prefix)) return false;
        $core=AidosWhatsAppTranscript::providerCore(substr($w['inbound_event_id'],strlen($prefix)));
        $in=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')
            ->lockForUpdate()->get()->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===$core);
        if ($in->count()!==1) return false;
        $in=$in->first();
        $ingress=DB::table('aidos_native_ingress')->where('message_id',$in->id)->where('lead_id',$chat->lead_id)->where('conversation_id',$chat->id)->lockForUpdate()->first();
        if (!$ingress || $ingress->state!=='processed' || $ingress->stop || !$ingress->processed_at ||
            !hash_equals($ingress->body_sha256,hash('sha256',$in->body)) ||
            !is_string($ingress->processed_sha256) || !hash_equals($ingress->processed_sha256,$w['inbound_processed_sha256'])) return false;
        try {
            $zone=new \DateTimeZone(config('app.timezone','UTC'));
            $nativeIn=new \DateTimeImmutable($in->occurred_at,$zone);
            $proofIn=new \DateTimeImmutable($w['inbound_occurred_at']);
            $out=new \DateTimeImmutable($msg->occurred_at,$zone);
            if (!preg_match('/(?:Z|[+-]\d\d:\d\d)\z/',$w['inbound_occurred_at']) || abs($proofIn->getTimestamp()-$nativeIn->getTimestamp())>120 || $nativeIn >= $out) return false;
        } catch (\Throwable $e) { return false; }
        if (!$current) return true;
        // A late witness is eligible only for the latest actual question and inbound.
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')->where('id','!=',$in->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$in->occurred_at))->lockForUpdate()->exists()) return false;
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->where('id','!=',$msg->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$msg->occurred_at))->lockForUpdate()->exists()) return false;
        return true;
    }

    public function afterConfirmedOutbound(array $event, int $conversationId, int $messageId): string
    {
        return $this->registerFirstMessage($event, $conversationId, $messageId, 'outbound');
    }

    /** Called only by authenticated WAHA ingress with the provider's timestamp. */
    public function afterConfirmedInbound(array $event, int $conversationId, int $messageId): string
    {
        return $this->registerFirstMessage($event, $conversationId, $messageId, 'inbound');
    }

    /** The caller owns the locked stage transition; this never sends a message. */
    public function onChatStageEntry(object $lead, \DateTimeImmutable $enteredAt): void
    {
        if (config('aidos_native_flow.enabled') !== true || config('aidos_native_flow.staging') === true
            || @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false) return;
        $leadId = (int) $lead->id;
        $direction = match ((int) $lead->lead_pipeline_id) {4 => 'investment', 2 => 'consulting', default => null};
        if (!$direction || $lead->closed_at !== null || (int) $lead->lead_pipeline_stage_id !== NativeFlowSchedule::PIPELINES[$direction]['chat']) return;
        if (DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->lockForUpdate()->exists()
            || DB::table('aidos_native_jobs')->where('lead_id',$leadId)->where('kind','campaign')->lockForUpdate()->exists()) return;
        $control = DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->lockForUpdate()->first();
        if (!$control || !$control->conversation_id || $control->stop_or_hold || $control->no_reply_source_id
            || ($control->no_reply_owner_message_id ?? null) || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/', (string) $control->authority_digest)) return;
        $chat = DB::table('owner_whatsapp_conversations')->where('id',$control->conversation_id)
            ->where('lead_id',$leadId)->where('person_id',$lead->person_id)->where('session_name','default')->lockForUpdate()->first();
        if (!$chat || !preg_match('/\A7[0-9]{10}\z/',(string) $chat->canonical_phone)
            || DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->lockForUpdate()->exists()) return;
        $links = DB::table('aidos_sender_links')->where('canonical_phone',$chat->canonical_phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if ($links->isEmpty() || $links->contains(fn($link)=>(int) $link->lead_id !== $leadId || (int) $link->person_id !== (int) $lead->person_id)) return;

        $chatId = (int) $chat->id;
        $utc = new \DateTimeZone('UTC');
        $anchor = $enteredAt->setTimezone($utc)->format('Y-m-d H:i:s');
        $due = NativeFlowSchedule::firstDue($enteredAt);
        $stamp = $due->setTimezone($utc)->format('Y-m-d H:i:s');
        $digest = NativeFlowSchedule::stageEntryHash($leadId,$chatId,$anchor);
        $touch = (int) (DB::table('aidos_manual_touches')->where('lead_id',$leadId)->orderByDesc('id')->lockForUpdate()->value('id') ?? 0);
        $now = now('UTC');
        $campaign = DB::table('aidos_native_campaigns')->insertGetId([
            'lead_id'=>$leadId, 'conversation_id'=>$chatId, 'direction'=>$direction,
            'source_provider_id'=>'chat-stage:'.$digest, 'source_sha256'=>$digest, 'source_event_sha256'=>$digest,
            'greeting_at'=>$anchor, 'next_step'=>0, 'due_at'=>$stamp, 'manual_touch'=>$touch,
            'expected_stage'=>$lead->lead_pipeline_stage_id, 'state'=>'waiting', 'created_at'=>$now, 'updated_at'=>$now,
        ]);
        $second = NativeFlowSchedule::nextDue($direction,0,$due,$due,$enteredAt);
        foreach ([$stamp,$second->setTimezone($utc)->format('Y-m-d H:i:s')] as $step=>$deadline) {
            $body = NativeFlowSchedule::body($direction,$step,NativeFlowStop::noCall($leadId,$chatId));
            DB::table('aidos_native_jobs')->insert([
                'lead_id'=>$leadId, 'conversation_id'=>$chatId, 'identity'=>'campaign:'.$campaign.':g:'.$digest.':'.$step,
                'event_sha256'=>$digest, 'kind'=>'campaign', 'due_at'=>$deadline, 'body'=>$body,
                'body_sha256'=>hash('sha256',$body), 'state'=>'waiting', 'created_at'=>$now, 'updated_at'=>$now,
            ]);
        }
    }

    /** Internal command consumer only. Never populate this argument from a receipt. */
    public function scheduleConsultingFirstContact(array $command): string
    {
        if (($command['action'] ?? null) !== 'schedule_consulting_30_20') return 'unknown_action';
        foreach (['lead_id','conversation_id','message_id','first_contact_id'] as $key) {
            if (!is_int($command[$key] ?? null) || $command[$key] < 1) return 'invalid_identity';
        }
        if (!is_int($command['expected_revision'] ?? null) || !is_string($command['provider_id'] ?? null)
            || !is_string($command['due_at'] ?? null)) return 'invalid_command';
        return DB::transaction(function () use ($command) {
            $chat = $command['conversation_id'];
            $id = $command['message_id'];
            $ctrl = DB::table('aidos_native_contact_controls')->where('lead_id',$command['lead_id'])
                ->where('conversation_id',$chat)->lockForUpdate()->first();
            $first = DB::table('aidos_native_first_contacts')->where('id',$command['first_contact_id'])
                ->where('lead_id',$command['lead_id'])->where('conversation_id',$chat)
                ->where('direction','consulting')->where('state','sent')->lockForUpdate()->first();
            $origin = DB::table('aidos_native_first_message_origins')->where('lead_id',$command['lead_id'])
                ->where('conversation_id',$chat)->where('message_id',$id)->where('source_side','outbound')
                ->whereNotNull('source_at')->lockForUpdate()->first();
            $message = DB::table('owner_whatsapp_messages')->where('id',$id)->where('conversation_id',$chat)->lockForUpdate()->first();
            if (!$ctrl || $ctrl->stop_or_hold || $ctrl->ingress_pending || (int)$ctrl->revision !== $command['expected_revision']
                || !$first || !$origin || !$message || $origin->provider_id !== $message->provider_message_id
                || AidosWhatsAppTranscript::providerCore($origin->provider_id) !== $command['provider_id']
                || AidosWhatsAppTranscript::providerCore((string)$first->provider_id) !== $command['provider_id']
                || (int)DB::table('owner_whatsapp_messages')->where('conversation_id',$chat)->max('id') !== $id) return 'source_changed';
            $at = new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC'));
            if (NativeFlowSchedule::firstDue($at) != new \DateTimeImmutable($command['due_at'])) return 'due_changed';
            $event = ['direction'=>'outbound','delivery_status'=>'confirmed','business_direction'=>'consulting',
                'provider_message_id'=>$message->provider_message_id,'body'=>$message->body,'occurred_at'=>$at->format(DATE_ATOM)];
            return $this->registerFirstMessage($event,$chat,$id,'outbound',$command['first_contact_id']);
        });
    }

    /** Called by the local decision consumer, not the WhatsApp event handler. */
    public function scheduleFromAidos(array $event, int $chat, int $message, string $side): string
    {
        return $this->registerFirstMessage($event, $chat, $message, $side, null, true);
    }

    private function registerFirstMessage(array $event, int $conversationId, int $messageId, string $sourceDirection, ?int $commandFirstId = null, bool $fromAidos = false): string
    {
        if (config('aidos_native_flow.enabled',false)!==true) return 'disabled';
        if (($event['direction']??null)!==$sourceDirection || ($event['delivery_status']??null)!==($sourceDirection==='inbound'?'received':'confirmed')) return 'not_greeting';
        $direction=$event['business_direction']??''; $map=NativeFlowSchedule::PIPELINES[$direction]??null;
        if (!$map) return 'not_target';
        $instant=new \DateTimeImmutable($event['occurred_at']);
        $cutover=config('aidos_native_flow.cutover_at');
        if (!is_string($cutover) || $instant < new \DateTimeImmutable($cutover)) return 'before_cutover';
        return DB::transaction(function () use ($event,$conversationId,$messageId,$direction,$map,$instant,$sourceDirection,$commandFirstId,$fromAidos) {
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->lockForUpdate()->first();
            if (!$chat || !$chat->lead_id) return 'identity_unverified';
            $lead=DB::table('leads')->where('id',$chat->lead_id)->lockForUpdate()->first();
            $msg=DB::table('owner_whatsapp_messages')->where('id',$messageId)->where('conversation_id',$conversationId)->lockForUpdate()->first();
            $ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$chat->lead_id)->lockForUpdate()->first();
            if (!$lead || !$msg || !$ctrl || $lead->closed_at!==null || (int)$lead->person_id!==(int)$chat->person_id ||
                !in_array((int)$lead->lead_pipeline_id,[$direction==='investment'?4:2],true) ||
                !in_array((int)$lead->lead_pipeline_stage_id,[$map['new'],$map['chat']],true) ||
                $ctrl->stop_or_hold || $ctrl->ingress_pending || (int)$ctrl->conversation_id!==$conversationId ||
                !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$ctrl->authority_digest) || $msg->direction!==$sourceDirection ||
                !in_array($msg->delivery_status,$sourceDirection==='inbound'?['received']:['sent','delivered','read','played'],true) ||
                AidosWhatsAppTranscript::providerCore($msg->provider_message_id)!==AidosWhatsAppTranscript::providerCore($event['provider_message_id']) ||
                !hash_equals(hash('sha256',$msg->body),hash('sha256',$event['body']))) return 'guarded';
            if (!$msg->occurred_at || abs((new \DateTimeImmutable($msg->occurred_at,new \DateTimeZone(config('app.timezone','UTC'))))->getTimestamp()-$instant->getTimestamp())>($sourceDirection==='inbound'?0:120)) return 'source_time_conflict';
            if ($sourceDirection==='inbound') {
                $in=DB::table('aidos_native_ingress')->where('message_id',$messageId)->where('lead_id',$lead->id)->where('conversation_id',$conversationId)->lockForUpdate()->first();
                if (!$in || $in->state!=='processed' || $in->stop || !$in->processed_at || !is_string($in->processed_sha256) || !hash_equals(hash('sha256',$msg->body),$in->body_sha256) || !hash_equals($in->body_sha256,$in->processed_sha256)) return 'source_unverified';
            }
            if ($sourceDirection==='outbound') app(NativeFirstMessageOrigin::class)->capture((int)$lead->id,$conversationId,$messageId,'outbound',null,true);
            // A one-off historical touch is never a new 30/20 campaign anchor.
            if (DB::table('aidos_native_outbound_attempts')->where('conversation_id',$conversationId)
                ->where('lead_id',$lead->id)->where('event_id','like','catchup:%')
                ->where('body_sha256',hash('sha256',$msg->body))
                ->whereIn('state',['sending','awaiting_receipt','uncertain','sent'])->lockForUpdate()->exists()) return 'owner_catchup_no_campaign';
            // CRM enrolls an eligible first message itself. Manual decisions are not prerequisites.
            if ($ctrl->no_reply_source_id || ($ctrl->no_reply_owner_message_id ?? null)) return 'guarded';
            if (!$fromAidos && $direction==='consulting' && $sourceDirection==='outbound') {
                $first=DB::table('aidos_native_first_contacts')->where('lead_id',$lead->id)->where('direction','consulting')->lockForUpdate()->first();
                if($first && (!is_string($first->body_sha256)||!preg_match('/\A[a-f0-9]{64}\z/',$first->body_sha256)))return 'consulting_policy_unavailable';
                $sameFirst=$first && (($first->provider_id && AidosWhatsAppTranscript::providerCore((string)$first->provider_id)===AidosWhatsAppTranscript::providerCore((string)$msg->provider_message_id)) || hash_equals((string)$first->body_sha256,hash('sha256',(string)$msg->body)));
                if ($sameFirst) {
                    $from=config('aidos_native_flow.consulting_policy_from');
                    $cutoff=is_string($from) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$from,new \DateTimeZone('UTC')) : false;
                    if (!$cutoff || $cutoff->format('Y-m-d\TH:i:s\Z')!==$from || !$first->created_at) return 'consulting_policy_unavailable';
                    try {$created=new \DateTimeImmutable($first->created_at,new \DateTimeZone('UTC'));}catch(\Throwable $e){return 'consulting_policy_unavailable';}
                    if ($created < $cutoff) {
                        // Historical first greetings cannot seed or reanchor a chain.
                        // Existing campaigns are observed only; never mutated here.
                        $old=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
                        if(!$old)return 'historical_first_contact_no_enrollment';
                        if($old->source_provider_id===$msg->provider_message_id && array_key_exists('eligibility_witness',$event))return $this->witness($event,$chat,$msg,false)?'eligibility_existing':'eligibility_unverified';
                        return 'already_registered';
                    }

                }
            }
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
            $witness=array_key_exists('eligibility_witness',$event);
            $same=$campaign && $campaign->source_provider_id===$msg->provider_message_id;
            if ($witness && !$this->witness($event,$chat,$msg,!$same)) return 'eligibility_unverified';
            if ($same) return $witness?'eligibility_existing':'already_registered';
            // Existing origins are immutable even when a later message carries a witness.
            if ($campaign) return $witness?'reanchor_guarded':'already_registered';
            $origin=DB::table('aidos_native_first_message_origins')->where('lead_id',$lead->id)->where('message_id',$messageId)->lockForUpdate()->first();
            if (!$origin || (int)$origin->conversation_id!==$conversationId || (int)$origin->message_id!==$messageId ||
                $origin->provider_id!==$msg->provider_message_id || $origin->source_side!==$sourceDirection ||
                !$origin->source_at || abs((new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC')))->getTimestamp()-$instant->getTimestamp())>($sourceDirection==='inbound'?0:120) ||
                !hash_equals($origin->body_sha256,hash('sha256',$msg->body)) || $origin->state!=='pending') return 'first_message_unproven';
            $instant=new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC'));
            $automaticFrom=config('aidos_native_flow.automatic_from');
            if (!$fromAidos && $commandFirstId===null && (!$automaticFrom || $instant < new \DateTimeImmutable($automaticFrom))) return 'before_automatic_enrollment';
            // A delayed webhook is not authority to replay an already missed first slot.
            if (NativeFlowSchedule::firstDue($instant) <= now('UTC')->toDateTimeImmutable()) return 'missed_first_slot';
            // Unknown timestamps, ties, and a known earlier message are not proof
            // that this source is the first actual message.
            if (DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists()) return 'active_appointment';
            $sourceLocal=$instant->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s');
            if (DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->where('id','!=',$messageId)
                ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','<=',$sourceLocal))->lockForUpdate()->exists()) return 'not_first_message';
            $links=DB::table('aidos_sender_links')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)->where('inactive_by_adapter',0)->lockForUpdate()->get();
            if ($direction==='consulting') {
                // Multiple active aliases are valid only for one exact lead/person/phone.
                $all=DB::table('aidos_sender_links')->where('canonical_phone',$chat->canonical_phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
                $identity=DB::table('aidos_sender_links')->where('inactive_by_adapter',0)->where(fn($q)=>$q->where('lead_id',$lead->id)->orWhere('person_id',$lead->person_id))->lockForUpdate()->get();
                if ($links->isEmpty() || $all->count()!==$links->count() || $identity->count()!==$links->count()) return 'identity_unverified';
                foreach([$all,$identity] as $group)foreach($group as $link)if((int)$link->lead_id!==(int)$lead->id || (int)$link->person_id!==(int)$lead->person_id || $link->canonical_phone!==$chat->canonical_phone)return 'identity_unverified';
            } elseif ($links->count()!==1 || $chat->canonical_phone!==$links[0]->canonical_phone) return 'identity_unverified';
            $enteredAt=$instant;
            if ((int)$lead->lead_pipeline_stage_id===$map['new']) {
                $mysql=DB::connection()->getDriverName()==='mysql';
                if ($mysql) DB::statement('SET @aidos_adapter_mutation = 1');
                try { app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>$map['chat']],$lead->id,['lead_pipeline_stage_id']); }
                finally { if ($mysql) DB::statement('SET @aidos_adapter_mutation = NULL'); }
                $enteredAt=now('UTC')->toDateTimeImmutable();
            }
            // Registration's repository can create stage activity/EAV rows whose triggers
            // append touches; capture them after the locked native transition.
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
            $utc=new \DateTimeZone('UTC');$greeting=$instant->setTimezone($utc)->format('Y-m-d H:i:s');$due=NativeFlowSchedule::firstDue($enteredAt)->setTimezone($utc)->format('Y-m-d H:i:s');$now=now('UTC');
            $sourceHash=hash('sha256',$msg->body);
            $generation=NativeFlowSchedule::firstMessageGeneration((int)$lead->id,$conversationId,$msg->provider_message_id,$sourceHash,$greeting);
            $id=DB::table('aidos_native_campaigns')->insertGetId(['lead_id'=>$lead->id,'conversation_id'=>$conversationId,'direction'=>$direction,'source_provider_id'=>$msg->provider_message_id,'source_sha256'=>$sourceHash,'source_event_sha256'=>$generation,'greeting_at'=>$greeting,'next_step'=>0,'due_at'=>$due,'manual_touch'=>$touch,'expected_stage'=>$map['chat'],'state'=>'waiting','created_at'=>$now,'updated_at'=>$now]);
            $firstDue=new \DateTimeImmutable($due,$utc);
            $secondDue=NativeFlowSchedule::nextDue($direction,0,$firstDue,$firstDue,$instant);
            foreach ([$due,$secondDue->setTimezone($utc)->format('Y-m-d H:i:s')] as $step=>$deadline) {
                $body=NativeFlowSchedule::TEXTS[$direction][$step];
                DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$conversationId,'identity'=>'campaign:'.$id.':g:'.$generation.':'.$step,'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$deadline,'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>$now,'updated_at'=>$now]);
            }
            if (DB::table('aidos_native_first_message_origins')->where('id',$origin->id)->where('state','pending')->update(['state'=>'registered','updated_at'=>$now])!==1) throw new \RuntimeException('origin_claim_lost');
            return $witness?'eligibility_accepted':'registered';
        },1);
    }
}
