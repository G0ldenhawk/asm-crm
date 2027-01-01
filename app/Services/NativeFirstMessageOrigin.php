<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Prospective, provider-timestamped first message; HOLD never becomes authority. */
final class NativeFirstMessageOrigin
{
    public function capture(int $leadId, int $chatId, int $messageId, string $side, ?int $providerEpoch, bool $confirmed=false): void
    {
        if (!in_array($side,['inbound','outbound'],true) || ($side==='inbound' && ($providerEpoch===null || !$confirmed))) return;
        if ($providerEpoch!==null && ($providerEpoch<1 || $providerEpoch>time()+120)) return;
        $at=$providerEpoch===null?null:(new \DateTimeImmutable('@'.$providerEpoch))->setTimezone(new \DateTimeZone('UTC'));
        $cut=config('aidos_native_flow.first_message_from');
        if (!is_string($cut)) return;
        $tooOld=$at && ($at<new \DateTimeImmutable($cut) || NativeFlowSchedule::firstDue($at)<=now('UTC')->toDateTimeImmutable());
        $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$chatId)->where('lead_id',$leadId)->lockForUpdate()->first();
        $message=DB::table('owner_whatsapp_messages')->where('id',$messageId)->where('conversation_id',$chatId)->where('direction',$side)->lockForUpdate()->first();
        if (!$lead || !in_array((int)$lead->lead_pipeline_id,[2,4],true) || !$chat || !$message || (int)$lead->person_id!==(int)$chat->person_id || !$message->occurred_at) return;
        $recorded=(new \DateTimeImmutable($message->occurred_at,new \DateTimeZone(config('app.timezone','UTC'))))->getTimestamp();
        // An outbound transcript may have stored receipt time; require close
        // identity-bound agreement, but retain the authenticated message time.
        if ($providerEpoch!==null && abs($recorded-$providerEpoch)>($side==='outbound'?120:0)) return;
        if ($confirmed && $side==='outbound' && !in_array($message->delivery_status,['sent','delivered','read','played'],true)) return;
        if ($side==='inbound' && !DB::table('aidos_native_ingress')->where('message_id',$messageId)->where('lead_id',$leadId)->where('conversation_id',$chatId)->exists()) return;
        $localAt=$at?$at->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s'):$message->occurred_at;
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chatId)->where('id','!=',$messageId)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','<=',$localAt))->lockForUpdate()->exists()) return;
        $existing=DB::table('aidos_native_first_message_origins')->where('message_id',$messageId)->lockForUpdate()->first();
        $digest=hash('sha256',(string)$message->body);
        if ($existing) {
            if ((int)$existing->lead_id!==$leadId || (int)$existing->conversation_id!==$chatId || $existing->provider_id!==$message->provider_message_id ||
                $existing->source_side!==$side || !hash_equals($existing->body_sha256,$digest)) return;
            if ($at && $existing->source_at && $existing->source_at!==$at->format('Y-m-d H:i:s')) {
                DB::table('aidos_native_first_message_origins')->where('id',$existing->id)->whereIn('state',['observed','pending','awaiting_timestamp','registered'])
                    ->update(['state'=>'conflict','updated_at'=>now('UTC')]);return;
            }
            if ($tooOld && $existing->state==='awaiting_timestamp') {
                DB::table('aidos_native_first_message_origins')->where('id',$existing->id)->where('state','awaiting_timestamp')
                    ->update(['state'=>'expired','source_at'=>$at->format('Y-m-d H:i:s'),'updated_at'=>now('UTC')]);return;
            }
            if ($side==='outbound' && $existing->state==='observed' && $confirmed)
                DB::table('aidos_native_first_message_origins')->where('id',$existing->id)->where('state','observed')->update(['state'=>'pending','updated_at'=>now('UTC')]);
            elseif ($side==='outbound' && $existing->state==='awaiting_timestamp' && $at)
                DB::table('aidos_native_first_message_origins')->where('id',$existing->id)->where('state','awaiting_timestamp')->update(['state'=>'pending','source_at'=>$at->format('Y-m-d H:i:s'),'updated_at'=>now('UTC')]);
            return;
        }
        if ($tooOld) return;
        if (DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->lockForUpdate()->exists()) return;
        $state=$side==='inbound'?'pending':($confirmed?'awaiting_timestamp':'observed');
        DB::table('aidos_native_first_message_origins')->insertOrIgnore(['lead_id'=>$leadId,'conversation_id'=>$chatId,'message_id'=>$messageId,
            'provider_id'=>$message->provider_message_id,'source_side'=>$side,'source_at'=>$at?$at->format('Y-m-d H:i:s'):null,
            'body_sha256'=>$digest,'state'=>$state,'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
    }

    /** Fetch provider time only for a new, already-confirmed first-contact receipt. */
    public function refreshConfirmedFirstTimestamp(int $originId): bool
    {
        // Set to the release time during installation; never revisits older origins.
        $cutover=Tenant::value('cutover');
        $o=DB::table('aidos_native_first_message_origins')->where('id',$originId)->where('state','awaiting_timestamp')->where('source_side','outbound')->where('created_at','>=',$cutover)->first();
        if (!$o) return false;
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$o->conversation_id)->where('lead_id',$o->lead_id)->where('session_name','default')->first();
        $first=DB::table('aidos_native_first_contacts')->where('lead_id',$o->lead_id)->where('conversation_id',$o->conversation_id)->whereIn('state',['awaiting_receipt','sent'])->get();
        if (!$chat || $first->count()!==1 || (int)$first[0]->person_id!==(int)$chat->person_id || $first[0]->phone!==$chat->canonical_phone || !hash_equals((string)$first[0]->body_sha256,(string)$o->body_sha256)) return false;
        $f=$first[0]; $attempt=DB::table('aidos_native_outbound_attempts')->where('event_id','first:'.$f->id)->where('lead_id',$o->lead_id)->where('conversation_id',$o->conversation_id)->where('state','sent')->first();
        if (!$attempt || !$attempt->provider_id || !hash_equals((string)$attempt->body_sha256,(string)$o->body_sha256)) return false;
        $core=AidosWhatsAppTranscript::providerCore($attempt->provider_id);
        if (!$core || AidosWhatsAppTranscript::providerCore((string)$o->provider_id)!==$core || AidosWhatsAppTranscript::providerCore((string)$f->provider_id)!==$core) return false;
        $id='true_'.$chat->chat_id.'_'.$core;
        try {
            $r=\Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5)->get('/api/'.rawurlencode($chat->session_name).'/chats/'.rawurlencode($chat->chat_id).'/messages/'.rawurlencode($id),['downloadMedia'=>'false']); $m=$r->json();
            if (!$r->successful() || !is_array($m) || ($m['fromMe']??null)!==true || !is_string($m['id']??null) || AidosWhatsAppTranscript::providerCore($m['id'])!==$core || !is_string($m['body']??null) || !hash_equals($o->body_sha256,hash('sha256',$m['body'])) || !in_array($m['ack']??null,[1,2,3,4],true) || !is_int($m['timestamp']??null)) return false;
            $when=\Carbon\Carbon::createFromTimestampUTC($m['timestamp']);
            if ($when->lt(\Carbon\Carbon::parse($attempt->created_at,'UTC')->subSeconds(120)) || $when->gt(now('UTC')->addSeconds(120)) || NativeFlowSchedule::firstDue($when->toDateTimeImmutable())<=now('UTC')->toDateTimeImmutable()) return false;
            return DB::transaction(function() use($o,$chat,$f,$attempt,$m) {
                $cur=DB::table('aidos_native_first_message_origins')->where('id',$o->id)->where('state','awaiting_timestamp')->lockForUpdate()->first();
                $a=DB::table('aidos_native_outbound_attempts')->where('id',$attempt->id)->where('state','sent')->lockForUpdate()->first();
                $c=DB::table('owner_whatsapp_conversations')->where('id',$chat->id)->where('lead_id',$o->lead_id)->where('person_id',$f->person_id)->where('chat_id',$chat->chat_id)->lockForUpdate()->first();
                $fc=DB::table('aidos_native_first_contacts')->where('id',$f->id)->where('lead_id',$o->lead_id)->where('conversation_id',$chat->id)->whereIn('state',['awaiting_receipt','sent'])->lockForUpdate()->first();
                if (!$cur || !$a || !$c || !$fc || $a->provider_id!==$attempt->provider_id || $cur->provider_id!==$o->provider_id || !hash_equals($cur->body_sha256,$o->body_sha256) || !hash_equals($fc->body_sha256,$o->body_sha256)) return false;
                $this->capture((int)$o->lead_id,(int)$o->conversation_id,(int)$o->message_id,'outbound',$m['timestamp'],true);
                return DB::table('aidos_native_first_message_origins')->where('id',$o->id)->where('state','pending')->whereNotNull('source_at')->exists();
            },1);
        } catch (\Throwable $e) { return false; }
    }

    /** Retry only a prospective origin; never extends or replays its first slot. */
    public function reconcile(int $originId): string
    {
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($originId) {
            $origin=DB::table('aidos_native_first_message_origins')->where('id',$originId)->lockForUpdate()->first();
            if (!$origin || $origin->state!=='pending') return 'ineligible';
            $existing=DB::table('aidos_native_campaigns')->where('lead_id',$origin->lead_id)->lockForUpdate()->first();
            if ($existing && (int)$existing->conversation_id===(int)$origin->conversation_id && $existing->source_provider_id===$origin->provider_id &&
                $existing->greeting_at===$origin->source_at && hash_equals($existing->source_sha256,$origin->body_sha256)) {
                DB::table('aidos_native_first_message_origins')->where('id',$originId)->where('state','pending')->update(['state'=>'registered','updated_at'=>now('UTC')]);return 'already_registered';
            }
            $at=new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC'));
            if (NativeFlowSchedule::firstDue($at)<=now('UTC')->toDateTimeImmutable()) {
                DB::table('aidos_native_first_message_origins')->where('id',$originId)->where('state','pending')->update(['state'=>'expired','updated_at'=>now('UTC')]);return 'expired';
            }
            $lead=DB::table('leads')->where('id',$origin->lead_id)->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$origin->conversation_id)->where('lead_id',$origin->lead_id)->lockForUpdate()->first();
            $message=DB::table('owner_whatsapp_messages')->where('id',$origin->message_id)->where('conversation_id',$origin->conversation_id)->lockForUpdate()->first();
            if (!$lead || !$chat || !$message || $message->direction!==$origin->source_side || $message->provider_message_id!==$origin->provider_id ||
                !hash_equals($origin->body_sha256,hash('sha256',(string)$message->body))) return 'held';
            $pipeline=(int)$lead->lead_pipeline_id===2?'consulting':((int)$lead->lead_pipeline_id===4?'investment':'');
            if (!$pipeline) return 'held';
            $event=['account'=>$chat->session_name,'phone'=>$chat->canonical_phone,'business_direction'=>$pipeline,'direction'=>$origin->source_side,
                'provider_message_id'=>$origin->provider_id,'occurred_at'=>$at->format('Y-m-d\TH:i:s\Z'),'body'=>$message->body,
                'delivery_status'=>$origin->source_side==='inbound'?'received':'confirmed'];
            $registration=app(NativeFlowRegistration::class);
            $result=$origin->source_side==='inbound'?$registration->afterConfirmedInbound($event,(int)$chat->id,(int)$message->id):$registration->afterConfirmedOutbound($event,(int)$chat->id,(int)$message->id);
            if (in_array($result,['registered','already_registered','eligibility_existing'],true)) {
                $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
                if ($campaign && (int)$campaign->conversation_id===(int)$chat->id && $campaign->source_provider_id===$origin->provider_id && $campaign->greeting_at===$origin->source_at)
                    DB::table('aidos_native_first_message_origins')->where('id',$originId)->where('state','pending')->update(['state'=>'registered','updated_at'=>now('UTC')]);
            }
            return $result;
        },1),1);
    }
}
