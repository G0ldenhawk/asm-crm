<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Local, receipt-backed sync into the existing WhatsApp store. Never sends. */
final class AidosWhatsAppTranscript
{
    /** WAHA NOWEB sendText returns a native key, unlike serialized message reads. */
    public static function responseProviderId(mixed $payload): ?string
    {
        $id=data_get($payload,'id') ?? data_get($payload,'message.id');
        if (is_string($id) && preg_match('/\A[A-Za-z0-9_@.:-]{12,128}\z/',$id)) return $id;
        $id=data_get($payload,'key.id');
        return data_get($payload,'key.fromMe')===true && is_string($id) && preg_match('/\A[A-Fa-f0-9]{12,128}\z/',$id) ? $id : null;
    }

    public static function providerCore(string $id): string
    {
        // WAHA wraps the real native ID as fromMe_chatId_nativeId, including @lid.
        return preg_match('/(?:^|_)([A-Fa-f0-9]{12,128})\z/', $id, $m) ? $m[1] : $id;
    }

    /** Only a unique, sealed migrated receipt can stand in for an earlier native job. */
    public static function legacyMessage(object $campaign,string $provider): ?array
    {
        if(empty($campaign->legacy_row_sha256) || !is_string($campaign->legacy_history_json) || !is_string($campaign->legacy_history_sha256) || !hash_equals($campaign->legacy_history_sha256,hash('sha256',$campaign->legacy_history_json)))return null;
        try{$history=json_decode($campaign->legacy_history_json,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable $e){return null;}
        if(!is_array($history)||!array_is_list($history))return null;$core=self::providerCore($provider);
        $matches=array_values(array_filter($history,fn($h)=>is_array($h)&&is_string($h['provider_id']??null)&&self::providerCore($h['provider_id'])===$core));
        if(count($matches)!==1)return null;$h=$matches[0];
        if(!is_string($h['body']??null)||!is_string($h['body_sha256']??null)||!hash_equals($h['body_sha256'],hash('sha256',$h['body']))||!preg_match('/\A[a-f0-9]{64}\z/',(string)($h['evidence_sha256']??''))||!is_string($h['sent_at']??null))return null;
        if($core!==self::providerCore($campaign->source_provider_id) && (!is_string($h['source_receipt_id']??null)||self::providerCore($h['source_receipt_id'])!==self::providerCore($campaign->source_provider_id)))return null;
        return $h;
    }

    /** Current clock anchor from a confirmed native receipt or sealed import. */
    /** Read-only source proof for a non-legacy inbound-origin campaign. */
    public static function inboundCampaignSource(object $campaign): ?object
    {
        if (!empty($campaign->legacy_row_sha256)) return null;
        $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$campaign->conversation_id)
            ->where('direction','inbound')->where('provider_message_id',$campaign->source_provider_id)->lockForUpdate()->get();
        if ($rows->count()!==1) return null;
        $row=$rows->first();
        $in=DB::table('aidos_native_ingress')->where('message_id',$row->id)->where('lead_id',$campaign->lead_id)->where('conversation_id',$campaign->conversation_id)->lockForUpdate()->first();
        if (!$row->occurred_at || !$in || $in->state!=='processed' || $in->stop || !$in->processed_at || !is_string($in->processed_sha256) ||
            !hash_equals($campaign->source_sha256,hash('sha256',(string)$row->body)) || !hash_equals($campaign->source_sha256,(string)$in->body_sha256) || !hash_equals($campaign->source_sha256,$in->processed_sha256)) return null;
        try {
            $time=new \DateTimeImmutable($row->occurred_at,new \DateTimeZone(config('app.timezone','UTC')));
            $origin=new \DateTimeImmutable($campaign->greeting_at,new \DateTimeZone('UTC'));
            if ($time->getTimestamp()!==$origin->getTimestamp()) return null;
        } catch (\Throwable $e) { return null; }
        return $row;
    }

    /** Provider-observed timestamp plus trusted origin, never receipt time. */
    public static function firstMessageSourceAt(object $campaign): ?string
    {
        if (!NativeFlowSchedule::isFirstMessageCampaign($campaign)) return null;
        $origin=DB::table('aidos_native_first_message_origins')->where('lead_id',$campaign->lead_id)->where('conversation_id',$campaign->conversation_id)
            ->where('provider_id',$campaign->source_provider_id)->whereIn('state',['pending','registered'])->lockForUpdate()->first();
        if (!$origin || !$origin->source_at || $origin->source_at!==$campaign->greeting_at || !hash_equals($campaign->source_sha256,$origin->body_sha256)) return null;
        $message=DB::table('owner_whatsapp_messages')->where('id',$origin->message_id)->where('conversation_id',$campaign->conversation_id)
            ->where('provider_message_id',$campaign->source_provider_id)->where('direction',$origin->source_side)->lockForUpdate()->first();
        if (!$message || !hash_equals($campaign->source_sha256,hash('sha256',(string)$message->body))) return null;
        if ($origin->source_side==='inbound' && !self::inboundCampaignSource($campaign)) return null;
        if ($origin->source_side==='outbound' && !in_array($message->delivery_status,['sent','delivered','read','played'],true)) return null;
        return (new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s');
    }

    public static function campaignAnchorAt(object $campaign): ?string
    {
        if (!$campaign->active_provider_id && NativeFlowSchedule::isChatStageCampaign($campaign)) {
            return (new \DateTimeImmutable($campaign->greeting_at,new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone(config('app.timezone','Asia/Almaty')))->format('Y-m-d H:i:s');
        }
        if (!$campaign->active_provider_id && NativeFlowSchedule::isFirstMessageCampaign($campaign)) return self::firstMessageSourceAt($campaign);
        $provider=$campaign->active_provider_id ?: $campaign->source_provider_id;
        $core=self::providerCore($provider);
        $digest=$campaign->source_sha256;
        if ($campaign->active_provider_id) {
            // A skipped daily reminder has no receipt. Keep the latest confirmed source across consecutive skips.
            $prior=null;
            for ($step=(int)$campaign->next_step-1;$step>=0;--$step) {
                $row=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($campaign,$step))->lockForUpdate()->first();
                if ($row && $row->state==='cancelled' && $row->applied_at && !$row->provider_id) continue;
                $prior=$row;
                break;
            }
            if ($prior && $prior->state==='sent' && $prior->provider_id && self::providerCore($prior->provider_id)===$core && NativeFlowSchedule::validBody($campaign->direction,$step,$prior->body) && hash_equals($prior->body_sha256,hash('sha256',$prior->body))) $digest=$prior->body_sha256;
            elseif ($sealed=self::legacyMessage($campaign,$campaign->active_provider_id)) $digest=$sealed['body_sha256'];
            else return null;
        }
        $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$campaign->conversation_id)->where('direction','outbound')
            ->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->get()
            ->filter(fn($m)=>self::providerCore($m->provider_message_id)===$core);
        if ($rows->count()===1) {
            $row=$rows->first();return $row->occurred_at && hash_equals($digest,hash('sha256',$row->body)) ? $row->occurred_at : null;
        }
        if ($rows->count()===0 && !$campaign->active_provider_id && ($in=self::inboundCampaignSource($campaign))) return $in->occurred_at;
        if ($rows->count()!==0 || empty($campaign->legacy_row_sha256) || !is_string($campaign->legacy_history_json) ||
            !is_string($campaign->legacy_history_sha256) || !hash_equals($campaign->legacy_history_sha256,hash('sha256',$campaign->legacy_history_json))) return null;
        try {
            $history=json_decode($campaign->legacy_history_json,true,32,JSON_THROW_ON_ERROR);
            if (!is_array($history)) return null;
            $matches=array_values(array_filter($history,fn($h)=>is_array($h) && is_string($h['provider_id']??null) && self::providerCore($h['provider_id'])===$core));
            if (count($matches)!==1) return null;$h=$matches[0];
            if (!is_string($h['body']??null) || !hash_equals($digest,hash('sha256',$h['body'])) || !hash_equals($digest,(string)($h['body_sha256']??'')) ||
                !preg_match('/\A[a-f0-9]{64}\z/',(string)($h['evidence_sha256']??'')) || !is_string($h['sent_at']??null)) return null;
            return (new \DateTimeImmutable($h['sent_at']))->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) { return null; }
    }

    public static function existingProviderId(int $conversation, string $id, string $direction, string $body): string
    {
        $core = self::providerCore($id);
        $session = DB::table('owner_whatsapp_conversations')->where('id',$conversation)->value('session_name');
        $collisions = DB::table('owner_whatsapp_messages as m')->join('owner_whatsapp_conversations as c','c.id','=','m.conversation_id')
            ->where('c.session_name',$session)->where('m.conversation_id','<>',$conversation)
            ->where(function($q) use($core){$q->where('m.provider_message_id',$core)->orWhere('m.provider_message_id','like','%_'.$core);})
            ->get(['m.provider_message_id']);
        if ($collisions->contains(fn($r)=>self::providerCore($r->provider_message_id)===$core)) throw new \DomainException('provider_conversation_conflict');
        $matches = DB::table('owner_whatsapp_messages')->where('conversation_id', $conversation)
            ->where(function ($q) use ($core) { $q->where('provider_message_id', $core)->orWhere('provider_message_id', 'like', '%_'.$core); })
            ->get()->filter(fn ($r) => self::providerCore($r->provider_message_id) === $core);
        if ($matches->count() > 1) throw new \DomainException('ambiguous_existing_message');
        if ($row = $matches->first()) {
            if ($row->direction !== $direction || !hash_equals(hash('sha256', $row->body), hash('sha256', $body))) {
                throw new \DomainException('message_identity_conflict');
            }
            return $row->provider_message_id;
        }
        return $id;
    }

    /** Bootstrap only a verified investment first-contact; never create people or leads. */
    private function createVerifiedInvestmentChat(array $event, int $personId, string $stamp): object
    {
        if ($event['direction'] !== 'outbound' || $event['business_direction'] !== 'investment') throw new \DomainException('awaiting_unique_existing_conversation');
        $links = DB::table('aidos_sender_links as s')->join('leads as l','l.id','=','s.lead_id')
            ->where('s.canonical_phone',$event['phone'])->where('s.person_id',$personId)
            ->where('l.person_id',$personId)->where('l.lead_pipeline_id',4)->whereNull('l.closed_at')
            ->where('s.inactive_by_adapter',0)->select('l.id','l.user_id')->lockForUpdate()->get();
        $leadIds = $links->pluck('id')->unique()->values();
        if ($leadIds->count() !== 1) throw new \DomainException('investment_lead_not_unique');
        $client = \Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))
            ->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
        $response = $client->get('/api/contacts/check-exists',['phone'=>$event['phone'],'session'=>$event['account']]);
        if (!$response->successful()) throw new \DomainException('provider_lookup_unavailable');
        $found = $response->json(); $chatId = $found['chatId'] ?? null;
        if (($found['numberExists']??false)!==true || !is_string($chatId) || $chatId!==$event['phone'].'@c.us') throw new \DomainException('provider_chat_unverified');
        $mapped = $client->get('/api/'.rawurlencode($event['account']).'/lids/pn/'.rawurlencode($event['phone']));
        if (!$mapped->successful() || ($mapped->json()['pn']??null)!==$chatId) throw new \DomainException('provider_mapping_unavailable');
        $lid = $mapped->json()['lid']??null;
        if ($lid!==null && (!is_string($lid) || !preg_match('/\A[0-9]+@lid\z/',$lid))) throw new \DomainException('provider_mapping_invalid');
        $aliases=[$chatId,$event['phone'].'@s.whatsapp.net']; if($lid!==null)$aliases[]=$lid;
        if (DB::table('owner_whatsapp_conversations')->where('session_name',$event['account'])->whereIn('chat_id',$aliases)->lockForUpdate()->exists()) throw new \DomainException('existing_chat_needs_reconciliation');
        // A prior unidentified LID could represent this person; never create a parallel chat while unresolved.
        if (DB::table('owner_whatsapp_conversations as c')->leftJoin('persons as p','p.id','=','c.person_id')
            ->where('c.session_name',$event['account'])->where('c.chat_id','like','%@lid')
            ->where(function($q){$q->whereNull('p.contact_numbers')->orWhere('p.contact_numbers','[]');})->exists()) throw new \DomainException('unidentified_lid_needs_reconciliation');
        $lead=$links->first();
        $id=DB::table('owner_whatsapp_conversations')->insertGetId(['session_name'=>$event['account'],'chat_id'=>$chatId,'canonical_phone'=>$event['phone'],'person_id'=>$personId,'lead_id'=>$lead->id,'owner_id'=>$lead->user_id,'last_activity_at'=>$stamp,'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('owner_whatsapp_conversations')->where('id',$id)->first();
    }

    /** Keep two real chats distinct when one person owns two verified phone numbers. */
    public static function conversationForPhone($chats, string $phone, string $account): ?object
    {
        if ($chats->count() <= 1) return $chats->first();
        // Set only by verified native contact creation or the owner-approved identity merge.
        $bound=$chats->filter(fn($chat)=>(string)($chat->canonical_phone??'')===$phone);
        if ($bound->count()===1) return $bound->first();
        if ($bound->count()>1) throw new \DomainException('ambiguous_phone_chat');
        $client = \Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))
            ->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
        $response=$client->get('/api/contacts/check-exists',['phone'=>$phone,'session'=>$account]);
        if (!$response->successful() || ($response->json()['numberExists']??null)!==true
            || ($response->json()['chatId']??null)!==$phone.'@c.us') throw new \DomainException('provider_chat_unverified');
        $mapping=$client->get('/api/'.rawurlencode($account).'/lids/pn/'.rawurlencode($phone));
        if (!$mapping->successful() || ($mapping->json()['pn']??null)!==$phone.'@c.us') throw new \DomainException('provider_mapping_unavailable');
        $aliases=[$phone.'@c.us',$phone.'@s.whatsapp.net'];$lid=$mapping->json()['lid']??null;
        if ($lid!==null) {
            if (!is_string($lid) || !preg_match('/\A[0-9]+@lid\z/',$lid)) throw new \DomainException('provider_mapping_invalid');
            $aliases[]=$lid;
        }
        $matches=$chats->filter(fn($chat)=>in_array($chat->chat_id,$aliases,true));
        if ($matches->count()!==1) throw new \DomainException('awaiting_unique_existing_conversation');
        return $matches->first();
    }

    public function apply(array $event): array
    {
        $fields = ['account','phone','business_direction','direction','provider_message_id','occurred_at','body','delivery_status'];
        if (array_diff($fields, array_keys($event)) || array_diff(array_keys($event), array_merge($fields,['eligibility_witness']))) throw new \DomainException('invalid_fields');
        if (array_key_exists('eligibility_witness',$event) && (!is_array($event['eligibility_witness']) || ($event['direction']??null)!=='outbound')) throw new \DomainException('invalid_witness');
        foreach ($fields as $field) if (!is_string($event[$field]) || trim($event[$field]) === '') throw new \DomainException('invalid_value');
        if ($event['account'] !== (string)getenv('AIDOS_ASM_ACCOUNT') || !preg_match('/\A[1-9][0-9]{7,14}\z/', $event['phone'])
            || !in_array($event['business_direction'], ['consulting','investment','sites24'], true)
            || !in_array($event['direction'], ['inbound','outbound'], true)
            || $event['delivery_status'] !== ($event['direction'] === 'inbound' ? 'received' : 'confirmed')
            || !preg_match('/\A[A-Fa-f0-9]{12,128}\z/', $event['provider_message_id']) || strlen($event['body']) > 48000) throw new \DomainException('invalid_source');
        if (!preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)\z/', $event['occurred_at'])) throw new \DomainException('invalid_time');
        $when = new \DateTimeImmutable($event['occurred_at']);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) throw new \DomainException('invalid_time');
        if ($when->getTimestamp() > time()+120) throw new \DomainException('future_source');
        // Existing WAHA uses app-local naive SQL DATETIME (Asia/Almaty), not UTC.
        $stamp = $when->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s');
        return PhoneIdentityCoordinator::run(function () use ($event, $stamp) {
            return DB::transaction(function () use ($event, $stamp) {
                $people = PhoneIdentityCoordinator::matchingPersonIds($event['phone']);
                if (count($people) !== 1) throw new \DomainException('unresolved_or_ambiguous_person');
                // Never choose a latest chat, rewrite its owner/lead, or create a parallel @lid chat.
                $chats = DB::table('owner_whatsapp_conversations')->where('person_id', $people[0])->where('session_name', $event['account'])->lockForUpdate()->get();
                $chat = $chats->isEmpty() ? $this->createVerifiedInvestmentChat($event,(int)$people[0],$stamp)
                    : self::conversationForPhone($chats,$event['phone'],$event['account']);
                $id = self::existingProviderId((int)$chat->id, $event['provider_message_id'], $event['direction'], $event['body']);
                if ($existing = DB::table('owner_whatsapp_messages')->where('provider_message_id', $id)->first()) {
                    if ((int)$existing->conversation_id !== (int)$chat->id) throw new \DomainException('provider_scope_conflict');
                    $existingTime = new \DateTimeImmutable($existing->occurred_at, new \DateTimeZone(config('app.timezone','UTC')));
                    $sourceTime = new \DateTimeImmutable($stamp, new \DateTimeZone(config('app.timezone','UTC')));
                    // Native receipt-confirmation can lag WAHA provider emission; a
                    // different day/time is not silently accepted as the same event.
                    if (abs($existingTime->getTimestamp()-$sourceTime->getTimestamp())>120) throw new \DomainException('source_time_conflict');
                    if (config('aidos_native_flow.enabled',false) === true && $event['direction']==='outbound') {
                        // This local consumer receives only source-ledger-confirmed Aidos receipts.
                        if ($existing->delivery_status==='submitted') DB::table('owner_whatsapp_messages')->where('id',$existing->id)->where('delivery_status','submitted')->update(['delivery_status'=>'sent','updated_at'=>now()]);
                        if ($chat->lead_id) app(NativeFirstMessageOrigin::class)->capture((int)$chat->lead_id,(int)$chat->id,(int)$existing->id,'outbound',null,true);
                        $eligibility=app(\App\Services\NativeFlowRegistration::class)->afterConfirmedOutbound($event,(int)$chat->id,(int)$existing->id);
                    }
                    if (isset($event['eligibility_witness']) && !in_array($eligibility??null,['eligibility_accepted','eligibility_existing'],true)) throw new \DomainException('eligibility_not_committed');
                    return (isset($event['eligibility_witness'])?['eligibility_status'=>$eligibility==='eligibility_existing'?'existing':'accepted']:[]) + ['status'=>'existing','provider_message_id'=>$event['provider_message_id'],'conversation_id'=>(int)$chat->id,'message_id'=>(int)$existing->id];
                }
                // Real inbound/media remains owned by the existing WAHA webhook.
                // A native ASR transcript is not a replacement provider text body.
                if ($event['direction'] === 'inbound') throw new \DomainException('awaiting_waha_inbound');
                $message = DB::table('owner_whatsapp_messages')->insertGetId([
                    'conversation_id'=>$chat->id, 'provider_message_id'=>$id, 'direction'=>$event['direction'], 'body'=>$event['body'],
                    'delivery_status'=>$event['direction'] === 'inbound' ? 'received' : 'sent',
                    'occurred_at'=>$stamp, 'created_at'=>now(), 'updated_at'=>now(),
                ]);
                if (!$chat->last_activity_at || $stamp > $chat->last_activity_at) DB::table('owner_whatsapp_conversations')->where('id', $chat->id)->update(['last_activity_at'=>$stamp,'updated_at'=>now()]);
                if (config('aidos_native_flow.enabled',false) === true && $event['direction']==='outbound') {
                    if ($chat->lead_id) app(NativeFirstMessageOrigin::class)->capture((int)$chat->lead_id,(int)$chat->id,(int)$message,'outbound',null,true);
                    $eligibility=app(\App\Services\NativeFlowRegistration::class)->afterConfirmedOutbound($event,(int)$chat->id,(int)$message);
                }
                if (isset($event['eligibility_witness']) && !in_array($eligibility??null,['eligibility_accepted','eligibility_existing'],true)) throw new \DomainException('eligibility_not_committed');
                return (isset($event['eligibility_witness'])?['eligibility_status'=>$eligibility==='eligibility_existing'?'existing':'accepted']:[]) + ['status'=>'stored','provider_message_id'=>$event['provider_message_id'],'conversation_id'=>(int)$chat->id,'message_id'=>$message];
            }, 3);
        }, 3);
    }
}
