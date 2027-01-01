<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Authenticated Aidos input; never sends, schedules, or infers a receipt. */
final class NativeFlowExternalOutbound
{
    public function begin(array $e): array
    {
        // Authenticated no-effect capability readback; never resolves a contact.
        if (count($e)===2 && ($e['action']??null)==='outbound_begin' && ($e['burst_capability_probe']??null)==='owner43351-source-fence-v1') return ['status'=>'ok','capability'=>'owner43351-source-fence-v1'];
        if (config('aidos_native_flow.staging',false)===true) throw new \DomainException('native_cutover_staging');
        if (($e['account']??null)!=='default' || !in_array($e['direction']??null,['investment','consulting'],true) || !is_string($e['phone']??null) || !preg_match('/\A7[0-9]{10}\z/',$e['phone']) || !is_string($e['body']??null) || trim($e['body'])==='' || strlen($e['body'])>4096 || !is_string($e['outbound_id']??null) || !preg_match('/\A(?:aidos|catchup):[a-f0-9]{32}\z/',$e['outbound_id'])) throw new \DomainException('invalid_outbound_input');
        $pipeline=$e['direction']==='investment'?4:2;
        $links=DB::table('aidos_sender_links as s')->join('leads as l','l.id','=','s.lead_id')->where('s.canonical_phone',$e['phone'])->where('s.inactive_by_adapter',0)->where('l.lead_pipeline_id',$pipeline)->whereNull('l.closed_at')->select('s.lead_id','s.person_id')->get();
        if ($links->isEmpty()) throw new \DomainException('lead_ambiguous');
        if ($links->map(fn($x)=>$x->lead_id.':'.$x->person_id)->unique()->count()!==1) {
            // Only the already source-bound client reply can disambiguate open leads.
            // The existing reservation below remains the authority for STOP and sends.
            $expected=$e['client_expected_source']??null;
            if (!is_array($expected) || !is_int($expected['message_id']??null) || !is_string($expected['message_sha256']??null)) throw new \DomainException('lead_ambiguous');
            $chatsForSource=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$e['phone'])->where('session_name',$e['account'])->get();
            if ($chatsForSource->count()!==1) throw new \DomainException('conversation_ambiguous');
            $boundChat=$chatsForSource->first();$msg=DB::table('owner_whatsapp_messages')->where('conversation_id',$boundChat->id)->where('id',$expected['message_id'])->first();
            if (!$msg || $msg->direction!=='inbound' || !is_string($msg->body) || !hash_equals(hash('sha256',$msg->body),$expected['message_sha256'])) throw new \DomainException('source_unconfirmed');
            $resolved=app(NativeFlowControlEvents::class)->lookup(['account'=>$e['account'],'phone'=>$e['phone'],'provider_id'=>$msg->provider_message_id]);
            $selected=(int)($resolved['reply_lead_id']??$resolved['lead_id']);
            if (($resolved['reply_direction']??$resolved['business_direction'])!==$e['direction']) throw new \DomainException('wrong_form_branch');
            $links=$links->filter(fn($x)=>(int)$x->lead_id===$selected && (int)$x->person_id===(int)$boundChat->person_id)->values();
            if ($links->map(fn($x)=>$x->lead_id.':'.$x->person_id)->unique()->count()!==1) throw new \DomainException('lead_ambiguous');
        }
        $link=$links->first();$chats=DB::table('owner_whatsapp_conversations')->where('lead_id',$link->lead_id)->where('person_id',$link->person_id)->where('canonical_phone',$e['phone'])->where('session_name',$e['account'])->get();
        // Two commercial leads may share one physical WhatsApp chat. Select the
        // other branch only from the exact, committed form behind the requested reply.
        $bound=$e['client_expected_source']??$e['owner_expected_source']??null;
        if ($chats->isEmpty() && is_array($bound) && is_int($bound['message_id']??null)) {
            $shared=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$e['phone'])->where('session_name',$e['account'])->get();
            if ($shared->count()===1 && (int)$shared[0]->person_id===(int)$link->person_id) {
                $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$shared[0]->id)->find($bound['message_id']);
                $form=$message ? NativeFlowControlEvents::explicitFormLead($shared[0],$message) : null;
                if (!$form && $message && isset($e['owner_expected_source']) && is_int($bound['owner_source_at']??null)) {
                    $control=DB::table('aidos_native_contact_controls')->where('lead_id',$shared[0]->lead_id)->first();
                    if ($control && NativeFlowControlEvents::reviewedFormReply($control,$message,$bound['owner_source_at'],$e['body'])) {
                        $form=NativeFlowControlEvents::reviewedContinuationForm($shared[0],$message,$bound['owner_source_at']);
                    }
                }
                if ($form && (int)$form->id===(int)$link->lead_id && !DB::table('aidos_native_contact_controls')->where('lead_id',$form->id)
                    ->where(fn($q)=>$q->where('stop_or_hold',true)->orWhere('ingress_pending',true)->orWhereNotNull('no_reply_source_id'))->exists()) {
                    $chats=$shared;
                }
            }
        }
        if ($chats->count()===1 && is_array($bound) && is_int($bound['message_id']??null) &&
            DB::table('aidos_sender_links')->where('canonical_phone',$e['phone'])->where('inactive_by_adapter',0)->where('lead_id','!=',$link->lead_id)->exists()) {
            $sourceMessage=DB::table('owner_whatsapp_messages')->where('conversation_id',$chats[0]->id)->find($bound['message_id']);
            $sourceLead=$sourceMessage ? NativeFlowControlEvents::explicitFormLead($chats[0],$sourceMessage) : null;
            if ($sourceLead && (int)$sourceLead->id!==(int)$link->lead_id) throw new \DomainException('wrong_form_branch');
        }
        if ($chats->count()!==1) throw new \DomainException('conversation_ambiguous');
        $chat=$chats->first();
        $expected=$e['owner_expected_source']??null;
        $clientExpected=$e['client_expected_source']??null;
        if ($clientExpected!==null) {
            if ($expected!==null || !str_starts_with($e['outbound_id'],'aidos:') || !is_array($clientExpected)
                || count($clientExpected)!==3 || array_diff(['message_id','message_sha256','revision'],array_keys($clientExpected))
                || !is_int($clientExpected['message_id']??null) || $clientExpected['message_id']<1
                || !is_int($clientExpected['revision']??null) || $clientExpected['revision']<0
                || !is_string($clientExpected['message_sha256']??null) || !preg_match('/\A[a-f0-9]{64}\z/',$clientExpected['message_sha256'])) throw new \DomainException('invalid_client_source');
        }
        $fields=['message_id','message_sha256','revision','owner_source_at'];
        if (is_array($expected) && array_key_exists('archived_after_outbound', $expected)) {
            if (isset($expected['first_contact_id']) || !is_string($expected['archived_after_outbound']) ||
                !preg_match('/\A[A-Fa-f0-9]{12,128}\z/', $expected['archived_after_outbound'])) throw new \DomainException('invalid_archive_receipt');
            $fields[] = 'archived_after_outbound';
        }
        if (is_array($expected) && array_key_exists('first_contact_id',$expected)) {
            $fields[]='first_contact_id';
            if (!is_int($expected['first_contact_id']) || $expected['first_contact_id']<1 || $e['direction']!=='investment' ||
                $e['body']!==NativeFlowSchedule::TEXTS['investment'][0]) throw new \DomainException('invalid_first_contact_catchup');
        }
        if (is_array($expected) && array_key_exists('voice_transcript_sha256', $expected)) {
            if ($e['direction'] !== (isset($expected['archived_after_outbound'])?'consulting':'investment') ||
                array_key_exists('first_contact_id', $expected) ||
                !is_string($expected['voice_transcript_sha256']) || !preg_match('/\A[a-f0-9]{64}\z/', $expected['voice_transcript_sha256'])) {
                throw new \DomainException('invalid_voice_source');
            }
            $fields[] = 'voice_transcript_sha256';
        }
        if ($expected!==null && (!is_array($expected) || array_diff($fields,array_keys($expected)) || count($expected)!==count($fields) ||
            !is_int($expected['owner_source_at']??null) || $expected['owner_source_at']<=0 || $expected['owner_source_at']>time()+5)) throw new \DomainException('invalid_owner_source');
        if (str_starts_with($e['outbound_id'],'catchup:')!==isset($expected['first_contact_id'])) {
            throw new \DomainException('owner_catchup_binding_required');
        }
        if ($expected!==null) $expected['confirmed_provider_outbounds']=$this->assertOwnerProviderFresh($chat,$expected,$e['body']);
        if ($expected!==null && !isset($expected['first_contact_id'],$expected['archived_after_outbound'],$expected['voice_transcript_sha256']) &&
            !array_key_exists('first_contact_id',$expected) && !array_key_exists('archived_after_outbound',$expected) && !array_key_exists('voice_transcript_sha256',$expected)) {
            $ownerReplyId='aidos:'.substr(hash('sha256',"inbound\0".$e['phone']."\0".$expected['message_id']),0,32);
            if (!hash_equals($ownerReplyId,$e['outbound_id'])) throw new \DomainException('owner_reply_event_identity_invalid');
            $expected['client_source_bound']=true;
        }
        if ($clientExpected!==null) {
            $expected=$clientExpected; $expected['confirmed_provider_outbounds']=[]; $expected['client_source_bound']=true;
            $expectedId='aidos:'.substr(hash('sha256',"inbound\0".$e['phone']."\0".$clientExpected['message_id']),0,32);
            if (!hash_equals($expectedId,$e['outbound_id'])) throw new \DomainException('client_event_identity_invalid');
        }
        if ((int)$chat->lead_id!==(int)$link->lead_id) {
            if (!is_array($expected)) throw new \DomainException('source_bound_branch_required');
            $expected['reply_lead_id']=(int)$link->lead_id;
        }
        if (!app(NativeFlowOutbound::class)->reserve((int)$chat->lead_id,(int)$chat->id,$e['outbound_id'],$e['body'],$expected)) throw new \DomainException('outbound_fenced');
        return ['status'=>'reserved'];
    }

    public function lookupFirstContact(array $event): array
    {
        $id=$event['first_contact_id']??null;$phone=$event['phone']??null;
        if (($event['account']??null)!=='default' || !is_int($id) || $id<1 ||
            !is_string($phone) || !preg_match('/\A7[0-9]{10}\z/',$phone)) throw new \DomainException('invalid_first_contact_lookup');
        return DB::transaction(function () use ($id,$phone) {
            $chat=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$phone)->where('session_name','default')->first();
            if (!$chat) throw new \DomainException('first_contact_chat_missing');
            return ['status'=>'ok']+self::firstContactSource($chat,$id);
        },3);
    }

    /** Verify the consented intake and sole confirmed outgoing; reused under the reservation's locks. */
    public static function firstContactSource(object $chat, int $id): array
    {
        if (@lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false ||
            config('aidos_native_flow.staging',false)===true || config('aidos_native_flow.enabled',false)!==true) {
            throw new \DomainException('first_contact_hold');
        }
        $lead=DB::table('leads')->where('id',$chat->lead_id)->lockForUpdate()->first();
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$chat->lead_id)->lockForUpdate()->first();
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$chat->canonical_phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $chats=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$chat->canonical_phone)->where('session_name','default')->lockForUpdate()->get();
        if (!$lead || $lead->closed_at!==null || (int)$lead->lead_pipeline_id!==4 ||
            (int)$lead->lead_pipeline_stage_id!==NativeFlowSchedule::PIPELINES['investment']['new'] ||
            (int)$lead->person_id!==(int)$chat->person_id || !$control || (int)$control->conversation_id!==(int)$chat->id ||
            $control->stop_or_hold || $control->ingress_pending || $control->no_reply_source_id!==null ||
            !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest) ||
            $links->count()!==1 || (int)$links->first()->lead_id!==(int)$lead->id ||
            (int)$links->first()->person_id!==(int)$chat->person_id ||
            $chats->count()!==1 || (int)$chats->first()->id!==(int)$chat->id ||
            DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->lockForUpdate()->exists()) {
            throw new \DomainException('first_contact_identity_or_hold');
        }
        $first=DB::table('aidos_native_first_contacts')->where('id',$id)->where('lead_id',$lead->id)->where('person_id',$chat->person_id)
            ->where('conversation_id',$chat->id)->where('phone',$chat->canonical_phone)->where('direction','investment')->lockForUpdate()->first();
        if (!$first || $first->state!=='awaiting_receipt' || !$first->provider_id ||
            !hash_equals($first->body_sha256,hash('sha256',$first->body)) ||
            !DB::table('aidos_intake_guards')->where('identity_hash',$first->intake_identity)->where('receipt_id',$first->intake_receipt)
                ->where('fingerprint',$first->intake_fingerprint)->where('lead_id',$lead->id)->where('person_id',$chat->person_id)->lockForUpdate()->exists() ||
            (int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0)!==(int)$first->manual_touch ||
            DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->exists() ||
            DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->lockForUpdate()->exists() ||
            DB::table('aidos_native_ingress')->where('conversation_id',$chat->id)->lockForUpdate()->exists()) {
            throw new \DomainException('first_contact_not_pending_catchup');
        }
        $attempts=DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->lockForUpdate()->limit(2)->get();
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->lockForUpdate()->limit(2)->get();
        if ($attempts->count()!==1 || $messages->count()!==1) throw new \DomainException('first_contact_timeline_changed');
        $a=$attempts->first();$m=$messages->first();$core=AidosWhatsAppTranscript::providerCore($first->provider_id);
        if ($a->event_id!=='first:'.$id || (int)$a->lead_id!==(int)$lead->id || $a->state!=='sent' || !$a->provider_id ||
            AidosWhatsAppTranscript::providerCore($a->provider_id)!==$core || !hash_equals($first->body_sha256,$a->body_sha256) ||
            $m->direction!=='outbound' || !in_array($m->delivery_status,['sent','delivered','read','played'],true) ||
            !$m->occurred_at || !hash_equals($first->body_sha256,hash('sha256',$m->body)) ||
            AidosWhatsAppTranscript::providerCore($m->provider_message_id)!==$core ||
            AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$first->provider_id,'outbound',$first->body)!==$m->provider_message_id) {
            throw new \DomainException('first_contact_receipt_unverified');
        }
        $when=\Carbon\Carbon::parse($m->occurred_at,config('app.timezone','Asia/Almaty'))->utc();
        if (NativeFlowSchedule::firstDue(\DateTimeImmutable::createFromInterface($when))>now('UTC')) throw new \DomainException('first_contact_catchup_not_due');
        return ['first_contact_id'=>$id,'lead_id'=>(int)$lead->id,'person_id'=>(int)$chat->person_id,'conversation_id'=>(int)$chat->id,
            'message_id'=>(int)$m->id,'message_sha256'=>$first->body_sha256,'provider_core'=>$core,'revision'=>(int)$control->revision,
            'intake_fingerprint'=>$first->intake_fingerprint,'received_at'=>$when->toIso8601String()];
    }

    /** One bounded authenticated observation immediately before native reservation. */
    private function assertOwnerProviderFresh(object $chat, array $expected, string $proposedBody): array
    {
        $catchup=isset($expected['first_contact_id']);
        $source=DB::table('owner_whatsapp_messages')->where('id',$expected['message_id']??null)->where('conversation_id',$chat->id)
            ->where('direction',$catchup?'outbound':'inbound')->first();
        if (!$source || !is_string($source->provider_message_id) || !is_string($chat->chat_id) || $chat->chat_id==='') throw new \DomainException('provider_source_unavailable');
        $hash=config('aidos_native_flow.account_identity_sha256');
        if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/',$hash)) throw new \DomainException('provider_identity_unavailable');
        $api=Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
        try {
            $session=$api->get('/api/sessions/default');$self=data_get($session->json(),'me.id');
            if (!$session->successful() || data_get($session->json(),'status')!=='WORKING' || !is_string($self) || !hash_equals($hash,hash('sha256',$self))) throw new \DomainException('provider_identity_changed');
            $response=$api->get('/api/default/chats/'.rawurlencode($chat->chat_id).'/messages',['limit'=>isset($expected['archived_after_outbound']) ? 50 : 5,'downloadMedia'=>'false']);$messages=$response->json();
            if (!$response->successful() || !is_array($messages) || !count($messages)) throw new \DomainException('provider_history_unavailable');
            foreach ($messages as $m) if (!is_array($m) || !is_int($m['timestamp']??null) || !is_bool($m['fromMe']??null) || !is_string($m['id']??null)) throw new \DomainException('provider_history_invalid');
            usort($messages,fn($a,$b)=>$b['timestamp']<=>$a['timestamp']);
            for ($i=1;$i<count($messages);$i++) if ($messages[$i-1]['timestamp']===$messages[$i]['timestamp']) throw new \DomainException('provider_order_ambiguous');
            if ($catchup) {
                $latest=$messages[0];
                if ($latest['fromMe']!==true || $latest['timestamp']>=$expected['owner_source_at'] ||
                    AidosWhatsAppTranscript::providerCore($latest['id'])!==AidosWhatsAppTranscript::providerCore($source->provider_message_id) ||
                    !in_array($latest['ack']??null,[1,2,3,4],true) || !is_string($latest['body']??null) ||
                    !hash_equals((string)$expected['message_sha256'],hash('sha256',$latest['body']))) {
                    throw new \DomainException('first_contact_provider_timeline_changed');
                }
                foreach ($messages as $m) if ($m['fromMe'] && is_string($m['body']??null) && trim($m['body'])===trim($proposedBody)) {
                    throw new \DomainException('provider_duplicate');
                }
                return [];
            }
            $anchorFound=false; $confirmed=[];
            foreach ($messages as $m) {
                $core=AidosWhatsAppTranscript::providerCore($m['id']);
                if ($core===AidosWhatsAppTranscript::providerCore($source->provider_message_id)) {
                    if (isset($expected['voice_transcript_sha256'])) {
                        // For a voice reply, the fresh provider anchor must be the
                        // same original audio, never a transcript or a newer item.
                        if ((isset($expected['archived_after_outbound'])
                            ? array_key_first($confirmed)!==$expected['archived_after_outbound']
                            : $m!==$messages[0]) || $m['fromMe'] !== false || $m['timestamp'] >= $expected['owner_source_at'] ||
                            !$source->occurred_at || $m['timestamp'] !== \Carbon\Carbon::parse($source->occurred_at, config('app.timezone'))->timestamp ||
                            \App\Http\Controllers\WhatsAppBridgeController::inboundDisplayBody($m) !== '<media:audio>' ||
                            !hash_equals($expected['message_sha256'], hash('sha256', '<media:audio>'))) {
                            throw new \DomainException('provider_voice_source_changed');
                        }
                    } elseif ($m['fromMe']!==false || !is_string($m['body']??null) || !hash_equals($expected['message_sha256'],hash('sha256',$m['body']))) {
                        throw new \DomainException('provider_source_changed');
                    }
                    $anchorFound=true; break;
                }
                if (isset($expected['archived_after_outbound']) && $source->occurred_at &&
                    $m['timestamp'] < \Carbon\Carbon::parse($source->occurred_at,config('app.timezone'))->timestamp) {
                    // The channel archive and CRM agree on the missing source. Join both
                    // timelines at the later confirmed outbound, not at an older inbound.
                    if ($this->archiveTimelineMatches($chat,$source,$expected,$confirmed)) {
                        $anchorFound=true;
                        break;
                    }
                }
                // A newer client reply invalidates the owner-authorized context.
                if ($m['fromMe']!==true) throw new \DomainException('newer_provider_inbound');
                if ($m['timestamp'] >= $expected['owner_source_at']) throw new \DomainException('outbound_after_owner_source');
                // Provider's own scoped history is the confirmation for messages
                // whose older host receipt has not yet reached the CRM.
                if (!in_array($m['ack']??null,[1,2,3,4],true) || !is_string($m['body']??null) || trim($m['body'])==='' || !preg_match('/\A[A-Fa-f0-9]{12,128}\z/',$core)) throw new \DomainException('provider_outbound_unconfirmed');
                if (hash_equals(hash('sha256',trim($proposedBody)),hash('sha256',trim($m['body'])))) throw new \DomainException('provider_duplicate');
                $matches=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->get()->filter(fn($r)=>AidosWhatsAppTranscript::providerCore($r->provider_message_id)===$core);
                if ($matches->count()>1 || ($matches->count()===1 && (!in_array($matches->first()->delivery_status,['submitted','sent','delivered','read','played'],true) || !hash_equals(hash('sha256',$matches->first()->body),hash('sha256',$m['body']))))) throw new \DomainException('provider_receipt_conflict');
                $confirmed[$core]=hash('sha256',$m['body']);
            }
            if (!$anchorFound && isset($expected['voice_transcript_sha256'])) throw new \DomainException('provider_voice_source_not_in_window');
            if (!$anchorFound && !$this->verifiedOwner43081Archive($chat,$source,$expected,$proposedBody,$confirmed)
                && !$this->verifiedOwner43081FormArchive($chat,$source,$expected,$proposedBody,$confirmed)) {
                throw new \DomainException('provider_source_not_in_window');
            }
            return $confirmed;
        } catch (\DomainException $error) { throw $error; }
        catch (\Throwable $error) { throw new \DomainException('provider_history_unavailable',0,$error); }
    }
    private function archiveTimelineMatches(object $chat, object $source, array $expected, array $confirmed): bool
    {
        if (!isset($confirmed[$expected['archived_after_outbound']]) ||
            !hash_equals($expected['message_sha256'],hash('sha256',(string)$source->body)) ||
            NativeFlowStop::matches((string)$source->body)) return false;
        $processed=DB::table('aidos_native_ingress')->where('conversation_id',$chat->id)
            ->where('lead_id',$chat->lead_id)->where('message_id',$source->id)->where('state','processed')
            ->where('stop',false)->whereNotNull('processed_at')->where('body_sha256',$expected['message_sha256'])
            ->where('processed_sha256',$expected['message_sha256'])->exists();
        if (!$processed) return false;
        $later=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','!=',$source->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$source->occurred_at)->orWhere('id','>',$source->id))
            ->orderByDesc('occurred_at')->orderByDesc('id')->get();
        $receipts=[];
        foreach ($later as $row) {
            if (!$row->occurred_at || $row->occurred_at <= $source->occurred_at || $row->direction!=='outbound' ||
                !in_array($row->delivery_status,['sent','delivered','read','played'],true) ||
                \Carbon\Carbon::parse($row->occurred_at,config('app.timezone'))->timestamp >= $expected['owner_source_at']) return false;
            $receipts[AidosWhatsAppTranscript::providerCore($row->provider_message_id)]=hash('sha256',(string)$row->body);
        }
        return array_key_first($receipts)===$expected['archived_after_outbound'] && $receipts===$confirmed;
    }

    /** One source-bound legacy repair. Full provider history remains mandatory for every other contact. */
    private function verifiedOwner43081Archive(
        object $chat, object $source, array $expected, string $body, array $confirmed
    ): bool {
        return false;
    }

    /** One source-bound legacy repair. Full provider history remains mandatory for every other contact. */
    private function verifiedOwner43081FormArchive(
        object $chat, object $source, array $expected, string $body, array $confirmed
    ): bool {
        return false;
    }

    public function finish(array $e): array
    {
        if (!is_string($e['outbound_id']??null) || !preg_match('/\A(?:aidos|catchup):[a-f0-9]{32}\z/',$e['outbound_id'])) throw new \DomainException('invalid_outbound_id');
        $provider=$e['provider_id']??null;if ($provider!==null && !is_string($provider)) throw new \DomainException('invalid_provider_id');
        if (!app(NativeFlowOutbound::class)->submitted($e['outbound_id'],$provider)) throw new \DomainException('attempt_state_changed');
        return ['status'=>'recorded'];
    }
}
