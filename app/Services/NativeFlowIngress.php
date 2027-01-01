<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Native authenticated WAHA ingress; typed text never waits on an LLM. */
final class NativeFlowIngress
{
    /** Installed WAHA NOWEB payload has no `type`: trust explicit text fields only. */
    public static function isPlainText(array $payload): bool
    {
        $body=$payload['body']??null;
        if (($payload['hasMedia']??null)!==false || !is_string($body) || trim($body)==='' || mb_strlen($body)>20000) return false;
        $kind=strtolower((string)($payload['type']??data_get($payload,'_data.type','')));
        if (in_array($kind,['chat','text'],true)) return true;
        foreach (['_data.message.conversation','_data.message.extendedTextMessage.text','_data.message.ephemeralMessage.message.conversation','_data.message.ephemeralMessage.message.extendedTextMessage.text'] as $path) {
            $text=data_get($payload,$path);if (is_string($text) && hash_equals($body,$text)) return true;
        }
        return false;
    }

    /** True only for a proved later inbound; null is ambiguous and must block sends. */
    public static function afterAnchor(object $campaign, object $message): ?bool
    {
        $anchor=AidosWhatsAppTranscript::campaignAnchorAt($campaign);
        if (!$anchor || !$message->occurred_at) return null;
        if ($message->occurred_at > $anchor) return true;
        if ($message->occurred_at < $anchor) return false;
        if (!$campaign->active_provider_id && $message->provider_message_id===$campaign->source_provider_id &&
            hash_equals($campaign->source_sha256,hash('sha256',(string)$message->body))) return false;
        // Same-second historical/triggering input: order only by unique native
        // receipt row, never infer order from webhook arrival or a sealed import.
        $provider=$campaign->active_provider_id ?: $campaign->source_provider_id;
        $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$campaign->conversation_id)
            ->where('direction','outbound')->where('occurred_at',$anchor)
            ->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->get()
            ->filter(fn($row)=>AidosWhatsAppTranscript::providerCore($row->provider_message_id)===AidosWhatsAppTranscript::providerCore($provider));
        return $rows->count()===1 && (int)$message->id<(int)$rows->first()->id ? false : null;
    }

    /** Webhook resolves provider-proven PN/LID aliases to this controlled chat. */
    public static function inboundAfterAnchor(object $campaign, object $chat): ?bool
    {
        if (!AidosWhatsAppTranscript::campaignAnchorAt($campaign)) return null;
        $ambiguous=false;
        foreach (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')->lockForUpdate()->get() as $message) {
            $after=self::afterAnchor($campaign,$message);
            if ($after===true) return true;
            if ($after===null) $ambiguous=true;
        }
        return $ambiguous ? null : false;
    }

    public function record(int $conversationId, string $providerId, bool $plainText, bool $createdFreshCanonicalPerson=false, ?int $providerEpoch=null): void
    {
        if (config('aidos_native_flow.enabled',false)!==true && config('aidos_native_flow.staging',false)!==true) return;
        DB::transaction(function () use ($conversationId,$providerId,$plainText,$createdFreshCanonicalPerson,$providerEpoch) {
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->lockForUpdate()->first();
            $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->where('provider_message_id',$providerId)->where('direction','inbound')->lockForUpdate()->first();
            if (!$chat || !$chat->lead_id || !$message) throw new \DomainException('ingress_identity_unverified');
            $lead=DB::table('leads')->where('id',$chat->lead_id)->lockForUpdate()->first();
            if (!$lead || !in_array((int)$lead->lead_pipeline_id,[2,4],true)) return;
            $body=(string)$message->body;
            $plainText=$plainText && trim($body)!=='' && !preg_match('/\A(?:\[audio\]|<media:[^>]+>|\[image\]|\[video\])\z/i',trim($body));
            $stop=$plainText && NativeFlowStop::matches($body);
            $new=DB::table('aidos_native_ingress')->insertOrIgnore(['lead_id'=>$lead->id,'conversation_id'=>$conversationId,'message_id'=>$message->id,'body_sha256'=>hash('sha256',$body),'processed_sha256'=>$plainText?hash('sha256',$body):null,'processed_at'=>$plainText?now('UTC'):null,'state'=>$plainText?'processed':'pending','stop'=>$stop,'created_at'=>now(),'updated_at'=>now()]);
            if (!$new) return;
            if (config('aidos_native_flow.enabled',false)===true && $providerEpoch!==null)
                app(NativeFirstMessageOrigin::class)->capture((int)$lead->id,$conversationId,(int)$message->id,'inbound',$providerEpoch,true);
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
            if ($campaign && (int)$campaign->conversation_id===$conversationId) {
                // Do not cancel for the original input or a delayed replay.
                // Ambiguous timing remains held by the pre-send safety guard.
                $job=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($campaign,(int)$campaign->next_step))
                    ->where('state','waiting')->lockForUpdate()->first();
                if ($job && ($stop || !NativeFlowSchedule::keepsEarlyDeadline($campaign))
                    && !NativeFlowApply::dailyStageJob($campaign,$job) && self::afterAnchor($campaign,$message)===true) {
                    DB::table('aidos_native_jobs')->where('id',$job->id)->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                }
            }
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
            if (!$control) {
                // Missing cutover authority never becomes a guessed all-clear.
                DB::table('aidos_native_contact_controls')->insert(['lead_id'=>$lead->id,'conversation_id'=>$conversationId,'stop_or_hold'=>true,'ingress_pending'=>true,'authority_digest'=>str_repeat('0',64),'created_at'=>now(),'updated_at'=>now()]);
                // Preserve provenance only; this receipt grants no authority and does not release HOLD.
                if ((int)$lead->lead_pipeline_id===2) {
                    $proof=(object)['schema'=>'technical-ingress-placeholder/1','lead_id'=>(int)$lead->id,'conversation_id'=>$conversationId,'message_id'=>(int)$message->id,'body_sha256'=>hash('sha256',$body),'plain_text'=>$plainText,'stop'=>$stop];
                    $fingerprint=hash('sha256',AidosWire::canonical($proof));
                    DB::table('aidos_native_control_receipts')->insert(['event_id'=>'technical-placeholder:'.hash('sha256',$lead->id.':'.$conversationId.':'.$message->id),'fingerprint'=>$fingerprint,'lead_id'=>$lead->id,'revision'=>0,'created_at'=>now('UTC')]);
                    if ($createdFreshCanonicalPerson && $chat->session_name==='default' && (int)$chat->person_id===(int)$lead->person_id && preg_match('/\A7[0-9]{10}\z/',(string)$chat->canonical_phone)===1) {
                        $fresh=(object)['schema'=>'webhook-new-person/1','lead_id'=>(int)$lead->id,'person_id'=>(int)$chat->person_id,'conversation_id'=>$conversationId,'message_id'=>(int)$message->id,'phone_sha256'=>hash('sha256',$chat->canonical_phone)];
                        DB::table('aidos_native_control_receipts')->insert(['event_id'=>'new-person:'.hash('sha256',$lead->id.':'.$conversationId.':'.$message->id),'fingerprint'=>hash('sha256',AidosWire::canonical($fresh)),'lead_id'=>$lead->id,'revision'=>0,'created_at'=>now('UTC')]);
                    }
                }
            } elseif ($control->conversation_id===null && (int)$lead->lead_pipeline_id===2) {
                // Form-first: bind only one still-waiting, source-receipted first contact.
                // Any newly arrived input remains pending until separately reviewed.
                $first=DB::table('aidos_native_first_contacts')->where('lead_id',$lead->id)->where('direction','consulting')->where('state','waiting')->whereNull('conversation_id')->lockForUpdate()->first();
                $chats=DB::table('owner_whatsapp_conversations')->where('person_id',$chat->person_id)->where('session_name','default')->lockForUpdate()->get();
                $guard=$first ? DB::table('aidos_intake_guards')->where('identity_hash',$first->intake_identity)->lockForUpdate()->first() : null;
                if (!$first || !$guard || $chats->count()!==1 || (int)$chats[0]->id!==$conversationId || (int)$first->person_id!==(int)$chat->person_id || (int)$chat->lead_id!==(int)$lead->id || $chat->canonical_phone!==$first->phone || (int)$guard->lead_id!==(int)$lead->id || (int)$guard->person_id!==(int)$chat->person_id || $guard->receipt_id!==$first->intake_receipt || !hash_equals($guard->fingerprint,$first->intake_fingerprint)) { self::fenceConflict($lead,$chat,$message,$stop); return; }
                if (DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->count()!==1 || DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->exists() || DB::table('aidos_native_outbound_attempts')->where('lead_id',$lead->id)->lockForUpdate()->exists() || DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$conversationId)->lockForUpdate()->exists()) { self::fenceConflict($lead,$chat,$message,$stop); return; }
                $proof=(object)['schema'=>'technical-ingress-placeholder/1','lead_id'=>(int)$lead->id,'conversation_id'=>$conversationId,'message_id'=>(int)$message->id,'body_sha256'=>hash('sha256',$body),'plain_text'=>$plainText,'stop'=>$stop];
                DB::table('aidos_native_control_receipts')->insert(['event_id'=>'technical-placeholder:'.hash('sha256',$lead->id.':'.$conversationId.':'.$message->id),'fingerprint'=>hash('sha256',AidosWire::canonical($proof)),'lead_id'=>$lead->id,'revision'=>0,'created_at'=>now('UTC')]);
                // Keep this new input genuinely pending; later unrelated ingress must not clear it.
                DB::table('aidos_native_ingress')->where('message_id',$message->id)->where('lead_id',$lead->id)->update(['state'=>'pending','processed_sha256'=>null,'processed_at'=>null,'updated_at'=>now()]);
                $values=['conversation_id'=>$conversationId,'ingress_pending'=>true,'revision'=>(int)$control->revision+1,'updated_at'=>now()];
                if ($stop) $values['stop_or_hold']=true;
                DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->whereNull('conversation_id')->update($values);
                DB::table('aidos_native_first_contacts')->where('id',$first->id)->where('state','waiting')->whereNull('conversation_id')->update(['conversation_id'=>$conversationId,'updated_at'=>now('UTC')]);
            } elseif ((int)$control->conversation_id===$conversationId) {
                $pending=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('state','pending')->exists();
                $values=['ingress_pending'=>$pending,'revision'=>(int)$control->revision+1,'updated_at'=>now()]; if ($stop) $values['stop_or_hold']=true;
                DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->update($values);
            } elseif ((int)$lead->lead_pipeline_id===2) { self::fenceConflict($lead,$chat,$message,$stop); return; }
            else throw new \DomainException('ingress_conversation_changed');
            if ($plainText && !$stop && $providerEpoch !== null && $providerEpoch > 0 && $providerEpoch <= time()+120) {
                $event=['account'=>$chat->session_name,'phone'=>$chat->canonical_phone,
                    'business_direction'=>(int)$lead->lead_pipeline_id===2?'consulting':'investment',
                    'direction'=>'inbound','provider_message_id'=>$providerId,
                    'occurred_at'=>(new \DateTimeImmutable('@'.$providerEpoch))->format('Y-m-d\TH:i:s\Z'),
                    'body'=>$body,'delivery_status'=>'received'];
                app(NativeFlowRegistration::class)->afterConfirmedInbound($event,$conversationId,(int)$message->id);
            }
        },3);
    }
    /** Persist conflicting input before fencing; never turn ambiguity into a send. */
    private static function fenceConflict(object $lead, object $chat, object $message, bool $stop): void
    {
        DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->update(['stop_or_hold'=>true,'ingress_pending'=>true,'revision'=>DB::raw('revision + 1'),'updated_at'=>now('UTC')]);
        if ($stop && preg_match('/\A7[0-9]{10}\z/',(string)$chat->canonical_phone)) {
            $source=hash('sha256',AidosWire::canonical((object)['schema'=>'ingress-conflict-stop/1','lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'message_id'=>(int)$message->id,'body_sha256'=>hash('sha256',(string)$message->body)]));
            DB::table('aidos_native_phone_blocks')->insertOrIgnore(['phone_sha256'=>hash('sha256',$chat->canonical_phone),'reason'=>'ingress_conflict_stop','source_sha256'=>$source,'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
        }
    }

}
