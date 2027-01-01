<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Native authoritative control inputs; caller must authenticate the exact envelope. */
final class NativeFlowControlEvents
{
    /** Bounded full-token name lookup only among current active CRM appointments. */
    public function lookupAppointmentName(array $e): array
    {
        $names=$e['names']??null;
        if (!is_array($names) || !array_is_list($names) || count($names)<1 || count($names)>3) throw new \DomainException('invalid_names');
        foreach ($names as $name) if (!is_string($name) || !preg_match('/\A[а-яa-z-]{2,50}\z/u',$name)) throw new \DomainException('invalid_name');
        $rows=DB::table('aidos_native_appointments as a')->join('leads as l','l.id','=','a.lead_id')->join('persons as p','p.id','=','l.person_id')
            ->where('a.state','active')->whereNull('l.closed_at')->whereIn('l.lead_pipeline_id',[2,4])
            ->select('a.activity_id','a.revision','l.id as lead_id','p.id as person_id','p.name')->limit(1001)->lockForUpdate()->get();
        if ($rows->count()>1000) throw new \DomainException('name_scope_too_large');
        $matches=[];
        foreach ($rows as $row) {
            $tokens=preg_split('/[^\p{L}-]+/u',str_replace('ё','е',mb_strtolower((string)$row->name,'UTF-8')),-1,PREG_SPLIT_NO_EMPTY);
            if (!array_intersect($names,$tokens)) continue;
            $links=DB::table('aidos_sender_links')->where('lead_id',$row->lead_id)->where('person_id',$row->person_id)->where('inactive_by_adapter',0)->get();
            $phones=$links->pluck('canonical_phone')->unique()->values();
            if ($phones->count()!==1 || !preg_match('/\A7[0-9]{10}\z/',(string)$phones[0])) return ['status'=>'ok','matches'=>[]];
            $chats=DB::table('owner_whatsapp_conversations')->where('lead_id',$row->lead_id)->where('person_id',$row->person_id)->where('session_name','default')->where('canonical_phone',$phones[0])->get();
            if ($chats->count()!==1) return ['status'=>'ok','matches'=>[]];
            $matches[]=['phone'=>'+'.$phones[0],'person_id'=>(int)$row->person_id,'person_name'=>(string)$row->name,'activity_id'=>(int)$row->activity_id,'revision'=>(int)$row->revision];
            if (count($matches)>1) break;
        }
        return ['status'=>'ok','matches'=>$matches];
    }

    /** A form code is a lookup key, not proof. Match the committed intake to the same person and phone. */
    public static function explicitFormLead(object $chat, object $message): ?object
    {
        if ($message->direction!=='inbound') return null;
        $count=preg_match_all('/^Код заявки:[ \t]*((cq|iq)_[A-Za-z0-9_-]{20,80})[ \t]*\r?$/mu',(string)$message->body,$codes,PREG_SET_ORDER);
        if (!$count) return null;
        if ($count!==1) throw new \DomainException('multiple_website_form_codes');
        $match=$codes[0];
        $consulting=$match[2]==='cq';
        $origin=$consulting?'consulting_quiz_form':'investor_quiz_form';
        $account=$consulting?Tenant::value('consulting'):Tenant::value('investment');
        $identity=(object)['source'=>$origin,'channel'=>'website','account'=>$account,'provider_event_id'=>$match[1]];
        $sender=(object)['source'=>$origin,'channel'=>'website','account'=>$account,'phone'=>$chat->canonical_phone];
        $lead=DB::table('aidos_intake_guards as g')->join('leads as l','l.id','=','g.lead_id')
            ->join('aidos_sender_links as s','s.lead_id','=','l.id')
            ->where('g.identity_hash',hash('sha256',AidosWire::canonical($identity)))->whereNotNull('g.receipt_id')
            ->where('g.person_id',$chat->person_id)->where('l.person_id',$chat->person_id)
            ->where('l.lead_pipeline_id',$consulting?2:4)->whereNull('l.closed_at')
            ->where('s.person_id',$chat->person_id)->where('s.canonical_phone',$chat->canonical_phone)
            ->where('s.sender_hash',hash('sha256',AidosWire::canonical($sender)))->where('s.inactive_by_adapter',0)
            ->select('l.id','l.lead_pipeline_id')->first();
        if (!$lead) throw new \DomainException('website_form_identity_unconfirmed');
        return $lead;
    }

    /** Resolve one authenticated source without inventing CRM identifiers. */
    public function lookup(array $e): array
    {
        if (($e['account']??null)!=='default' || !is_string($e['phone']??null) || !preg_match('/\A7[0-9]{10}\z/',$e['phone']) || !is_string($e['provider_id']??null) || !preg_match('/\A[A-Za-z0-9_@.:-]{8,255}\z/',$e['provider_id'])) throw new \DomainException('invalid_lookup');
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$e['phone'])->where('inactive_by_adapter',0)->get();
        $people=$links->pluck('person_id')->map(fn($id)=>(int)$id)->unique()->values();
        if ($people->count()!==1) throw new \DomainException('identity_ambiguous');
        $chats=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$e['phone'])->where('session_name',$e['account'])->get();
        if ($chats->count()!==1 || (int)$chats[0]->person_id!==$people[0]) throw new \DomainException('conversation_ambiguous');
        $chat=$chats->first();
        // A person-only link is not a second commercial lead. All links already had to identify the same person.
        $leadIds=$links->whereNotNull('lead_id')->pluck('lead_id')->unique()->values();
        // The chat's existing binding selects the lead; every linked lead must belong
        // to the same verified person. Multiple historical leads are not ambiguity.
        if (DB::table('leads')->where('person_id',$people[0])->whereIn('id',$leadIds)->count() !== $leadIds->count()) throw new \DomainException('identity_ambiguous');
        $link=$links->first(fn($link)=>(int)$link->lead_id===(int)$chat->lead_id);
        if (!$link) throw new \DomainException('conversation_ambiguous');$core=AidosWhatsAppTranscript::providerCore($e['provider_id']);
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where(function($q)use($core){$q->where('provider_message_id',$core)->orWhere('provider_message_id','like','%_'.$core);})->get()->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===$core);
        if ($messages->count()!==1) throw new \DomainException('message_ambiguous');
        $message=$messages->first();$control=DB::table('aidos_native_contact_controls')->where('lead_id',$link->lead_id)->where('conversation_id',$chat->id)->first();
        if (!$control) throw new \DomainException('control_unavailable');
        $lead=DB::table('leads')->where('id',$link->lead_id)->first();
        if (!$lead) throw new \DomainException('lead_missing');
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$link->lead_id)->orderByDesc('id')->value('id')??0);
        $result=['status'=>'ok','lead_id'=>(int)$link->lead_id,'conversation_id'=>(int)$chat->id,'message_id'=>(int)$message->id,'message_sha256'=>hash('sha256',$message->body),'revision'=>(int)$control->revision,'stage'=>(int)$lead->lead_pipeline_stage_id,'touch'=>$touch,'business_direction'=>((int)$lead->lead_pipeline_id===4?'investment':((int)$lead->lead_pipeline_id===2?'consulting':'unrelated'))];
        if ($leadIds->count()>1 && ($form=self::explicitFormLead($chat,$message))) {
            $result['reply_lead_id']=(int)$form->id;
            $result['reply_direction']=(int)$form->lead_pipeline_id===2?'consulting':'investment';
        }
        if ($message->direction==='inbound' && $message->body==='<media:audio>') {
            $ingress=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)
                ->where('conversation_id',$chat->id)->where('message_id',$message->id)->first();
            if ($ingress && preg_match('/\A[a-f0-9]{64}\z/',(string)$ingress->processed_sha256)
                && self::verifiedVoiceIngress($ingress,$message,$ingress->processed_sha256))
                $result['voice_transcript_sha256']=$ingress->processed_sha256;
        }
        if ($message->direction==='inbound') $result['inbound_suffix_sha256']=$this->inboundSuffixHashes((int)$chat->id,$message);
        if (($e['appointment_binding']??false)===true) {
            if ($message->direction!=='inbound') throw new \DomainException('client_proposal_required');
            $active=DB::table('aidos_native_appointments')->where('lead_id',$link->lead_id)->where('state','active')->get();
            if ($active->count()>1) throw new \DomainException('appointment_ambiguous');
            $result['appointment']=null;
            if ($active->count()===1) {
                $a=$active->first();
                if (app(NativeFlowAppointments::class)->boundConversation($a)!==(int)$chat->id || !DB::table('lead_activities')->where('lead_id',$link->lead_id)->where('activity_id',$a->activity_id)->exists()) throw new \DomainException('appointment_conversation_ambiguous');
                $result['appointment']=['activity_id'=>(int)$a->activity_id,'revision'=>(int)$a->revision,'starts_at'=>$a->starts_at,'event_type'=>$a->event_type,'location'=>$a->location];
            }
        }
        return $result;
    }

    /** One authenticated consulting continuation in a dual-funnel conversation. */
    public static function reviewedContinuationForm(object $chat, object $msg, int $ownerAt): ?object
    {
        return self::legacyReviewedContinuationForm($chat,$msg,$ownerAt) ?? self::verifiedInvitation($chat,$msg);
    }
    private static function verifiedInvitation(object $chat, object $source): ?object
    {
        if ($source->direction !== 'inbound' || (int)$source->conversation_id !== (int)$chat->id ||
            !preg_match('/\A(?:любой(?: день)?|любое время|в любое время|когда угодно)[.! ]*\z/iu', trim($source->body))) return null;
        $history = DB::table('owner_whatsapp_messages')->where('conversation_id', $chat->id)
            ->where('id','<',$source->id)->orderByDesc('id')->limit(2)->get();
        if ($history->count() !== 2) return null;
        [$invitation, $previous] = $history->all();
        if ($invitation->direction !== 'outbound' || $previous->direction !== 'inbound' ||
            !$previous->occurred_at || $previous->occurred_at >= $invitation->occurred_at ||
            $invitation->occurred_at >= $source->occurred_at ||
            !in_array($invitation->delivery_status,['sent','delivered','read','played'],true) ||
            !preg_match('/(?:какой|какое|когда).{0,70}(?:день|дату|время).{0,70}(?:удоб|подход)/isu',$invitation->body)) return null;
        $ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$chat->lead_id)->where('conversation_id',$chat->id)->first();
        if (!$ctrl || !$ctrl->ingress_pending || $ctrl->stop_or_hold || $ctrl->no_reply_source_id !== null) return null;
        $pending=DB::table('aidos_native_ingress')->where('lead_id',$chat->lead_id)
            ->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->get();
        if ($pending->count()!==1 || $pending[0]->stop || (int)$pending[0]->conversation_id!==(int)$chat->id ||
            (int)$pending[0]->message_id >= (int)$previous->id || $pending[0]->body_sha256!==hash('sha256','')) return null;
        $core=AidosWhatsAppTranscript::providerCore($invitation->provider_message_id);
        $bodyHash=hash('sha256',$invitation->body);
        if (!$core || DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)
            ->where('lead_id',$chat->lead_id)->where('state','sent')->where('provider_id',$core)->where('body_sha256',$bodyHash)->count()!==1) return null;
        $rev=(int)$ctrl->revision-1;
        $prefix=implode(':',['owner-form-review',$chat->lead_id,$rev,$chat->id,$pending[0]->message_id,$previous->id]).':';
        $receipts=DB::table('aidos_native_control_receipts')->where('lead_id',$chat->lead_id)->where('revision',$rev)
            ->where('fingerprint',$bodyHash)->where('event_id','like',$prefix.'%')->get();
        if ($receipts->count()!==1) return null;
        $suffix=substr($receipts[0]->event_id,strlen($prefix));
        if (!preg_match('/\A([1-9][0-9]{9}):([a-f0-9]{64})\z/',$suffix,$m) || !hash_equals($m[2],hash('sha256',$previous->body))) return null;
        $form=self::explicitFormLead($chat,$previous) ?? self::legacyReviewedContinuationForm($chat,$previous,(int)$m[1]);
        if (!$form || (int)$form->lead_pipeline_id!==2) return null;
        return $form;
    }

    private static function legacyReviewedContinuationForm(object $chat, object $msg, int $ownerAt): ?object
    {
        return null;
    }

    /** One reviewed owner reply to a newer verified form; never release the underlying contact hold. */
    public static function reviewedFormReply(object $ctrl, object $message, int $ownerAt, ?string $reply = null): bool
    {
        if ($ownerAt <= 0 || $ownerAt > time() || time() - $ownerAt >= 3600 ||
            $ctrl->stop_or_hold || !$ctrl->ingress_pending || $ctrl->no_reply_source_id !== null ||
            (int)$ctrl->conversation_id !== (int)$message->conversation_id || $message->direction !== 'inbound' ||
            !$message->occurred_at) return false;
        $chat = DB::table('owner_whatsapp_conversations')->where('id',$ctrl->conversation_id)->lockForUpdate()->first();
        if (!$chat || !(self::explicitFormLead($chat,$message) ?? self::reviewedContinuationForm($chat,$message,$ownerAt))) return false;
        $unresolved = DB::table('aidos_native_ingress')->where('lead_id',$ctrl->lead_id)
            ->where(fn($q) => $q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->get();
        if ($unresolved->count() !== 1) return false;
        $pending = $unresolved->first();
        if ($pending->state !== 'pending' || $pending->stop || (int)$pending->conversation_id !== (int)$chat->id ||
            $pending->body_sha256 !== hash('sha256','') || (int)$pending->message_id >= (int)$message->id) return false;
        $old = DB::table('owner_whatsapp_messages')->where('id',$pending->message_id)->where('conversation_id',$chat->id)->lockForUpdate()->first();
        if (!$old || $old->direction !== 'inbound' || $old->body !== '' || !$old->occurred_at || $old->occurred_at >= $message->occurred_at) return false;
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','!=',$message->id)
            ->where(fn($q) => $q->where('id','>',$message->id)->orWhere('occurred_at','>=',$message->occurred_at)->orWhereNull('occurred_at'))->lockForUpdate()->exists()) return false;
        $key = implode(':',['owner-form-review',$ctrl->lead_id,$ctrl->revision,$chat->id,$old->id,$message->id,$ownerAt,hash('sha256',$message->body)]);
        $review = DB::table('aidos_native_control_receipts')->where('event_id',$key)->where('lead_id',$ctrl->lead_id)
            ->where('revision',$ctrl->revision)->lockForUpdate()->first();
        if (!$review || ($reply !== null && !hash_equals($review->fingerprint,hash('sha256',$reply)))) return false;
        $anchorUtc = \Carbon\Carbon::parse($message->occurred_at,config('app.timezone'))->utc()->toDateTimeString();
        return !DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)
            ->where('created_at','>=',$anchorUtc)->lockForUpdate()->exists();
    }

    /** Read an exact in-scope inbound and its real conversation history; no mutation or sender authority. */
    public function knownInboundRoute(array $e): array
    {
        return $this->readInboundRoute($e, false);
    }

    /** Owner drafts can use confirmed conversation history up to the source instruction. */
    public function ownerDraftContext(array $e): array
    {
        return $this->readInboundRoute($e, true);
    }

    private function readInboundRoute(array $e, bool $ownerDraft): array
    {
        $fields = ['action', 'account', 'phone', 'provider_id', 'body_sha256'];
        if ($ownerDraft) {
            $fields[] = 'owner_source_at';
        }
        $voiceDigest = $e['voice_transcript_sha256'] ?? null;
        if (array_key_exists('voice_transcript_sha256', $e)) {
            if (!is_string($voiceDigest) || !preg_match('/\A[a-f0-9]{64}\z/', $voiceDigest)) {
                throw new \DomainException('invalid_voice_transcript_proof');
            }
            $fields[] = 'voice_transcript_sha256';
        }
        $questionHint=$e['question_hint']??null;
        if (array_key_exists('question_hint',$e)) {
            if ($ownerDraft || !is_string($questionHint) || $questionHint==='' || strlen($questionHint)>10000) throw new \DomainException('invalid_question_hint');
            $fields[]='question_hint';
        }
        $voiceFollowup = $e['voice_followup'] ?? false;
        if (array_key_exists('voice_followup', $e)) {
            if ($voiceFollowup !== true || !$ownerDraft || $voiceDigest === null) throw new \DomainException('invalid_voice_followup');
            $fields[] = 'voice_followup';
        }
        $action = $ownerDraft ? 'owner_draft_context' : 'known_inbound_route';
        if (array_diff($fields, array_keys($e)) || array_diff(array_keys($e), $fields)
            || $e['action'] !== $action || !preg_match('/\A[a-f0-9]{64}\z/', (string)$e['body_sha256'])) {
            throw new \DomainException('route_invalid');
        }
        $cutoff = $e['owner_source_at'] ?? null;
        if ($ownerDraft && (!is_int($cutoff) || $cutoff <= 0 || $cutoff > time())) {
            throw new \DomainException('owner_draft_source_invalid');
        }
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function() use ($e, $cutoff, $voiceDigest, $voiceFollowup, $questionHint) {
            $source=$this->lookup(['account'=>$e['account'],'phone'=>$e['phone'],'provider_id'=>$e['provider_id']]);
            if(!in_array($source['business_direction'],['investment','consulting'],true)||!isset($source['inbound_suffix_sha256'])||!hash_equals($source['message_sha256'],$e['body_sha256']))throw new \DomainException('route_source_invalid');
            if ($questionHint!==null) {
                $hintHash=hash('sha256',$questionHint);
                if (!hash_equals($source['message_sha256'],$hintHash) && !in_array($hintHash,$source['inbound_suffix_sha256'],true) && !($voiceDigest!==null && hash_equals($voiceDigest,$hintHash))) throw new \DomainException('question_hint_unverified');
            }
            $lead=DB::table('leads')->where('id',$source['lead_id'])->lockForUpdate()->first();$ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$source['lead_id'])->lockForUpdate()->first();$m=DB::table('owner_whatsapp_messages')->where('id',$source['message_id'])->where('conversation_id',$source['conversation_id'])->lockForUpdate()->first();
            if ($voiceDigest !== null && (($cutoff !== null && $source['business_direction'] !== ($voiceFollowup?'consulting':'investment')) ||
                isset($source['reply_lead_id']) || !$ctrl || $ctrl->no_reply_source_id !== null)) {
                throw new \DomainException('voice_route_unavailable');
            }
            $reviewed = $voiceDigest === null && $cutoff !== null && $ctrl && $m && self::reviewedFormReply($ctrl,$m,$cutoff);
            if ($reviewed && !isset($source['reply_lead_id'])) {
                $chat=DB::table('owner_whatsapp_conversations')->where('id',$source['conversation_id'])->lockForUpdate()->first();
                if ($chat && ($continuation=self::reviewedContinuationForm($chat,$m,$cutoff))) {
                    $source['reply_lead_id']=(int)$continuation->id;
                    $source['reply_direction']='consulting';
                }
            }
            if(!$lead||$lead->closed_at!==null||!$ctrl||$ctrl->stop_or_hold||($ctrl->ingress_pending&&!$reviewed)||!$m||$m->direction!=='inbound'||!$m->occurred_at)throw new \DomainException('route_held');
            if(PhoneIdentityCoordinator::matchingPersonIds($e['phone'])!==[(int)$lead->person_id])throw new \DomainException('route_person_ambiguous');
            $ingress=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('conversation_id',$source['conversation_id'])->where('message_id',$m->id)->lockForUpdate()->first();
            $verifiedIngress = $voiceDigest !== null
                ? self::verifiedVoiceIngress($ingress, $m, $voiceDigest)
                : $ingress && $ingress->state==='processed' && !$ingress->stop && $ingress->processed_at &&
                    hash_equals((string)$ingress->body_sha256,hash('sha256',$m->body)) &&
                    hash_equals((string)$ingress->processed_sha256,hash('sha256',$m->body));
            if(!$verifiedIngress||(!$reviewed&&DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists())||DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$e['phone']))->lockForUpdate()->exists())throw new \DomainException('route_ingress_unverified');
            $later=DB::table('owner_whatsapp_messages')->where('conversation_id',$source['conversation_id'])->where('id','!=',$m->id)->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$m->occurred_at))->lockForUpdate()->get();
            if ($cutoff !== null) {
                $timezone = config('app.timezone', 'UTC');
                if (($voiceDigest !== null && ($voiceFollowup ? $later->isEmpty() : $later->isNotEmpty())) || \Carbon\Carbon::parse($m->occurred_at, $timezone)->timestamp >= $cutoff
                    || $later->contains(fn($row) => !$row->occurred_at || $row->occurred_at === $m->occurred_at
                        || $row->direction !== 'outbound'
                        || !in_array($row->delivery_status, ['sent', 'delivered', 'read', 'played'], true)
                        || \Carbon\Carbon::parse($row->occurred_at, $timezone)->timestamp >= $cutoff)) {
                    throw new \DomainException('owner_draft_context_changed');
                }
            } else {
                if($later->contains(fn($x)=>!$x->occurred_at||$x->direction!=='inbound'||$x->occurred_at===$m->occurred_at))throw new \DomainException('route_superseded_or_ambiguous');
            }
            if ($cutoff !== null && (DB::table('aidos_native_outbound_attempts')->where('conversation_id',$source['conversation_id'])->where('state','sending')->lockForUpdate()->exists() || DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$source['conversation_id'])->whereIn('state',['preparing','sending'])->lockForUpdate()->exists())) throw new \DomainException('route_send_uncertain');
            if(strlen($m->body)>10000)throw new \DomainException('route_source_too_large_for_bounded_history');
            $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$source['conversation_id'])->orderByDesc('occurred_at')->orderByDesc('id')->limit(16)->lockForUpdate()->get();$history=[];
            foreach($rows->reverse() as $row){
                if(!is_string($row->body)||trim($row->body)===''||!$row->occurred_at)continue;
                if(!in_array($row->direction,['inbound','outbound'],true))continue;
                $when=\Carbon\Carbon::parse($row->occurred_at,config('app.timezone','UTC'))->utc()->toIso8601String();
                $body=(int)$row->id===(int)$m->id?$row->body:mb_strcut($row->body,0,512,'UTF-8');
                $history[]=['id'=>(int)$row->id,'direction'=>$row->direction,'provider_core'=>AidosWhatsAppTranscript::providerCore($row->provider_message_id),'body'=>$body,'body_sha256'=>hash('sha256',$body),'truncated'=>strlen($body)<strlen($row->body),'occurred_at'=>$when,'delivery_status'=>$row->delivery_status];
            }
            // A client turn cannot span an outbound, even when both turns are still queued.
            $previousOutbound = DB::table('owner_whatsapp_messages')
                ->where('conversation_id', $source['conversation_id'])->where('direction', 'outbound')
                ->where('occurred_at', '<', $m->occurred_at)->orderByDesc('occurred_at')->orderByDesc('id')->value('id');
            $result=['status'=>'ok','previous_outbound_id'=>(int) $previousOutbound,'business_direction'=>$source['reply_direction']??$source['business_direction'],'lead_id'=>$source['reply_lead_id']??$source['lead_id'],'conversation_id'=>$source['conversation_id'],'message_id'=>$source['message_id'],'message_sha256'=>$source['message_sha256'],'revision'=>$source['revision'],'history'=>$history,'latest'=>$cutoff !== null || $later->isEmpty()];
            if ($cutoff===null) $result['crm_context']=$this->inboundCrmContext($source,$e['phone'],$questionHint??(string)$m->body);
            return $result;
        },1),1);
    }

    /** Read only the already authenticated same-person CRM scope; never grants send authority. */
    private function inboundCrmContext(array $source, string $phone, string $question): array
    {
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$source['conversation_id'])->lockForUpdate()->first();
        if (!$chat || !$chat->person_id || (string)$chat->canonical_phone!==$phone) throw new \DomainException('crm_context_identity');
        $personId=(int)$chat->person_id;
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('person_id',$personId)
            ->where('inactive_by_adapter',0)->whereNotNull('lead_id')->lockForUpdate()->get();
        $allLeadIds=$links->pluck('lead_id')->map(fn($x)=>(int)$x)->unique()->values()->all();
        $selected=(int)($source['reply_lead_id']??$source['lead_id']);
        if (!$allLeadIds || !in_array($selected,$allLeadIds,true)) throw new \DomainException('crm_context_scope');
        $query=DB::table('leads')->where('person_id',$personId)->whereIn('id',$allLeadIds)->whereIn('lead_pipeline_id',[2,4]);
        $totalLeads=(clone $query)->count();
        $selectedLead=(clone $query)->where('id',$selected)->first();
        if (!$selectedLead) throw new \DomainException('crm_context_scope');
        // Bound the response, keeping the source and recent leads from each funnel.
        $leads=collect([$selectedLead]);
        foreach ([2,4] as $direction) foreach ((clone $query)->where('lead_pipeline_id',$direction)->orderByDesc('id')->limit(4)->get() as $lead) {
            if (!$leads->contains(fn($x)=>(int)$x->id===(int)$lead->id)) $leads->push($lead);
        }
        $leadIds=$leads->pluck('id')->map(fn($x)=>(int)$x)->all();
        $stageIds=$leads->pluck('lead_pipeline_stage_id')->unique()->all();
        $stages=DB::table('lead_pipeline_stages')->whereIn('id',$stageIds)->get()->keyBy('id');
        $leadContext=[];$leadTextTruncated=false;
        foreach($leads as $lead){
            if (strlen((string)$lead->title)>2000 || strlen((string)$lead->description)>4000) $leadTextTruncated=true;
            $stage=$stages->get($lead->lead_pipeline_stage_id);
            if (!$stage || (int)$stage->lead_pipeline_id!==(int)$lead->lead_pipeline_id) throw new \DomainException('crm_context_stage_invalid');
            $leadContext[]=['id'=>(int)$lead->id,'direction'=>(int)$lead->lead_pipeline_id===2?'consulting':'investment',
                'stage_id'=>(int)$stage->id,'stage_code'=>$stage->code,'stage_name'=>$stage->name,
                'title'=>mb_strcut((string)$lead->title,0,2000,'UTF-8'),'description'=>mb_strcut((string)$lead->description,0,4000,'UTF-8'),'status'=>$lead->status,'closed_at'=>$lead->closed_at,'updated_at'=>$lead->updated_at];
        }
        $history=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id);
        $historyTotal=(clone $history)->count();
        $recent=(clone $history)->orderByDesc('occurred_at')->orderByDesc('id')->limit(45)->get();
        $oldest=(clone $history)->orderBy('occurred_at')->orderBy('id')->limit(5)->get();
        preg_match_all('/[\p{L}\p{N}]{4,}/u',mb_strtolower($question,'UTF-8'),$found);
        $terms=array_values(array_unique($found[0]??[]));usort($terms,fn($a,$b)=>mb_strlen($b)-mb_strlen($a));$terms=array_slice($terms,0,5);
        $relevant=collect();
        foreach ($terms as $term) $relevant=$relevant->concat((clone $history)->where('body','like','%'.$term.'%')->orderByDesc('occurred_at')->orderByDesc('id')->limit(4)->get());
        $relevantIds=$relevant->pluck('id')->map(fn($x)=>(int)$x)->all();
        $rows=$recent->concat($relevant)->concat($oldest)->unique('id')->sortByDesc(fn($r)=>$r->occurred_at.'-'.str_pad((string)$r->id,20,'0',STR_PAD_LEFT))->values();
        $cores=$rows->where('direction','outbound')->pluck('provider_message_id')->filter()->map(fn($x)=>AidosWhatsAppTranscript::providerCore($x))->unique()->values()->all();
        $receipts=function($table)use($chat,$cores){
            if (!$cores) return collect();
            return DB::table($table)->where('conversation_id',$chat->id)->where(function($q)use($cores){foreach($cores as $core){$q->orWhere('provider_id',$core)->orWhere('provider_id','like','%\_'.$core);}})->get();
        };
        $manual=$receipts('owner_whatsapp_manual_sends');
        $userIds=$manual->pluck('user_id')->filter()->unique()->all();
        $users=DB::table('users')->whereIn('id',$userIds)->get(['id','name'])->keyBy('id');
        $messages=[];$bodyBytes=['recent'=>0,'relevant'=>0];$bodyTruncated=false;
        foreach($rows as $row){
            if (!in_array($row->direction,['inbound','outbound'],true) || !is_string($row->body) || !$row->occurred_at) {if ((int)$row->id===(int)$source['message_id']) throw new \DomainException('crm_context_source_invalid');$bodyTruncated=true;continue;}
            $core=is_string($row->provider_message_id)?AidosWhatsAppTranscript::providerCore($row->provider_message_id):'';$digest=hash('sha256',$row->body);
            $author=$row->direction==='inbound'?'client':'unknown_outbound';$authorName=null;
            if ($row->direction==='outbound' && $core!=='') {
                $matches=$manual->filter(fn($x)=>AidosWhatsAppTranscript::providerCore($x->provider_id)===$core && hash_equals((string)$x->body_sha256,$digest));
                if ($matches->count()===1) {$x=$matches->first();$author='crm_manual_user';$authorName=$users->get($x->user_id)?->name;}
            }
            $body=$row->body;$cut=false; if ((int)$row->id!==(int)$source['message_id'] && strlen($body)>8000) {$body=mb_strcut($body,0,8000,'UTF-8');$bodyTruncated=true;$cut=true;}
            $group=in_array((int)$row->id,$relevantIds,true)?'relevant':'recent';$budget=$group==='relevant'?40000:70000;
            if ((int)$row->id!==(int)$source['message_id'] && $bodyBytes[$group]+strlen($body)>$budget) {$bodyTruncated=true;continue;} $bodyBytes[$group]+=strlen($body);
            $messages[]=['id'=>(int)$row->id,'direction'=>$row->direction,'author'=>$author,'author_name'=>$authorName,
                'body'=>$body,'body_truncated'=>$cut,'delivery_status'=>$row->delivery_status,'occurred_at'=>\Carbon\Carbon::parse($row->occurred_at,config('app.timezone','UTC'))->utc()->toIso8601String()];
        }
        usort($messages,fn($a,$b)=>[$a['occurred_at'],$a['id']]<=>[$b['occurred_at'],$b['id']]);
        $activityQuery=DB::table('activities as a')->where(function($q)use($leadIds,$personId){
            $q->whereExists(fn($x)=>$x->selectRaw('1')->from('lead_activities as l')->whereColumn('l.activity_id','a.id')->whereIn('l.lead_id',$leadIds))
              ->orWhereExists(fn($x)=>$x->selectRaw('1')->from('person_activities as p')->whereColumn('p.activity_id','a.id')->where('p.person_id',$personId));
        });
        $activityTotal=(clone $activityQuery)->count();
        $futureCount=(clone $activityQuery)->whereIn('a.type',['call','meeting'])->where('a.is_done',0)->where('a.schedule_from','>=',now(config('app.timezone','Asia/Almaty'))->format('Y-m-d H:i:s'))->count();
        $activities=(clone $activityQuery)->orderByDesc('a.id')->limit(60)->get(['a.*'])
           ->concat((clone $activityQuery)->whereIn('a.type',['call','meeting'])->where('a.is_done',0)->where('a.schedule_from','>=',now(config('app.timezone','Asia/Almaty'))->format('Y-m-d H:i:s'))->orderBy('a.schedule_from')->limit(60)->get(['a.*']))
           ->unique('id')->sortByDesc('id')->values();
        $activityIds=$activities->pluck('id')->all();
        $leadLinks=DB::table('lead_activities')->whereIn('activity_id',$activityIds)->whereIn('lead_id',$leadIds)->get()->groupBy('activity_id');
        $personLinks=DB::table('person_activities')->whereIn('activity_id',$activityIds)->where('person_id',$personId)->pluck('activity_id')->map(fn($x)=>(int)$x)->all();
        $natives=DB::table('aidos_native_appointments')->whereIn('activity_id',$activityIds)->whereIn('lead_id',$leadIds)->lockForUpdate()->get()->keyBy('activity_id');
        $syncs=DB::table('aidos_manual_appointment_sync')->whereIn('activity_id',$activityIds)->whereIn('lead_id',$leadIds)->lockForUpdate()->get()->keyBy('activity_id');
        $activityUsers=DB::table('users')->whereIn('id',$activities->pluck('user_id')->filter()->unique()->all())->get(['id','name'])->keyBy('id');
        $records=[];$selected=(int)($source['reply_lead_id']??$source['lead_id']);$byLead=[];$uncertainByLead=[];$activityBytes=0;$activityTextTruncated=false;
        $zone=new \DateTimeZone(config('app.timezone','Asia/Almaty'));$now=now('UTC')->toDateTimeImmutable();
        foreach($activities as $a){
            $aid=(int)$a->id;$related=($leadLinks->get($aid)??collect())->pluck('lead_id')->map(fn($x)=>(int)$x)->sort()->values()->all();
            $native=$natives->get($aid);$sync=$syncs->get($aid);$state=null;$slot=null;
            $syncValid=false; if ($sync && is_string($sync->desired_json) && hash_equals((string)$sync->desired_sha256,hash('sha256',$sync->desired_json))) {
                $desired=json_decode($sync->desired_json,true);$syncLead=$leads->firstWhere('id',(int)$sync->lead_id);
                $syncValid=is_array($desired) && $syncLead && in_array((int)$sync->lead_id,$related,true)
                    && (int)($desired['activity_id']??0)===$aid && (int)($desired['lead_id']??0)===(int)$sync->lead_id
                    && (int)($desired['person_id']??0)===$personId && (int)($desired['pipeline_id']??0)===(int)$syncLead->lead_pipeline_id
                    && (int)($desired['stage_id']??0)===(int)$syncLead->lead_pipeline_stage_id && ($desired['closed_at']??null)===$syncLead->closed_at
                    && ($desired['type']??null)===$a->type && ($desired['start']??null)===$a->schedule_from && ($desired['end']??null)===$a->schedule_to && empty($desired['done']);
            }
            if(in_array($a->type,['call','meeting'],true)){
                if ($a->schedule_from) {try {$slot=new \DateTimeImmutable($a->schedule_from,$zone);}catch(\Throwable $e){throw new \DomainException('crm_context_time_invalid');}}
                $leadFor=count($related)===1?$leads->firstWhere('id',$related[0]):null;
                $stage=$leadFor?NativeFlowSchedule::PIPELINES[(int)$leadFor->lead_pipeline_id===2?'consulting':'investment']['meeting']:null;
                $selectedLinked=$leadFor!==null;$isMeetingStage=$leadFor && (int)$leadFor->lead_pipeline_stage_id===$stage && $leadFor->closed_at===null;
                if ($a->is_done) $state='completed';
                elseif (($native && $native->state==='cancelled') || ($sync && $sync->state==='cancelled')) $state='cancelled';
                elseif ($native && $native->state==='missed') $state='missed';
                elseif (!$slot || !$selectedLinked || !$isMeetingStage) $state='unconfirmed_activity';
                elseif ($slot<=$now) $state='elapsed';
                elseif ($sync && !$syncValid) $state='needs_review';
                elseif ($sync && in_array($sync->state,['waiting','calendar_confirmed'],true)) $state='scheduled_pending_sync';
                elseif ($sync && $sync->state==='applied') $state='scheduled';
                elseif ($sync && $sync->state==='failed') $state='needs_review';
                elseif ($native && $native->state==='active') {
                    $stored=new \DateTimeImmutable($native->starts_at,new \DateTimeZone('UTC'));
                    $state=$stored->getTimestamp()===$slot->getTimestamp()?'scheduled':'needs_review';
                } else $state='unconfirmed_activity';
                if ($selectedLinked && in_array($state,['scheduled','scheduled_pending_sync'],true)) $byLead[(int)$leadFor->id][]=['activity_id'=>$aid,'state'=>$state,'starts_at'=>$slot->format(DATE_ATOM),'timezone'=>$zone->getName(),'type'=>$a->type];
                if ($selectedLinked && $state==='needs_review') $uncertainByLead[(int)$leadFor->id]=true;
            }
            $title=mb_strcut((string)$a->title,0,1000,'UTF-8');$comment=mb_strcut((string)$a->comment,0,3000,'UTF-8');
            if (strlen((string)$a->title)>strlen($title) || strlen((string)$a->comment)>strlen($comment)) $activityTextTruncated=true;
            if ($activityBytes+strlen($title)+strlen($comment)>50000) {$title='';$comment='';$activityTextTruncated=true;} else $activityBytes+=strlen($title)+strlen($comment);
            $records[]=['id'=>$aid,'type'=>$a->type,'title'=>$title,'comment'=>$comment,'lead_ids'=>$related,
                'person_linked'=>in_array($aid,$personLinks,true),'author_name'=>$activityUsers->get($a->user_id)?->name,
                'created_at'=>$a->created_at,'updated_at'=>$a->updated_at,'appointment_state'=>$state,
                'starts_at'=>$slot?$slot->format(DATE_ATOM):null,'timezone'=>$slot?$zone->getName():null,
                'native_revision'=>$native?(int)$native->revision:null,'sync_state'=>$sync?->state];
        }
        if ($futureCount>60) foreach($leadIds as $lid)$uncertainByLead[$lid]=true;
        usort($records,fn($a,$b)=>$a['id']<=>$b['id']);
        $appointmentsByLead=[];foreach($leadIds as $lid){$candidates=$byLead[$lid]??[];$appointmentsByLead[$lid]=isset($uncertainByLead[$lid])?['state'=>'needs_review']:(count($candidates)>1?['state'=>'ambiguous']:(count($candidates)===1?$candidates[0]:['state'=>'none']));}
        $current=$appointmentsByLead[$selected];
        $context=['version'=>1,'selected_lead_id'=>$selected,'leads'=>$leadContext,'messages'=>$messages,'activities'=>$records,'current_appointment'=>$current,'appointments_by_lead'=>$appointmentsByLead,
            'limits'=>['history_total'=>$historyTotal,'history_selected'=>count($messages),'history_complete'=>count($messages)===$historyTotal && !$bodyTruncated,'history_selection'=>'recent_oldest_question_terms','activities_total'=>$activityTotal,'activities_selected'=>count($records),'activities_complete'=>count($records)===$activityTotal && !$activityTextTruncated,'leads_total'=>$totalLeads,'leads_selected'=>count($leadContext),'leads_complete'=>count($leadContext)===$totalLeads && !$leadTextTruncated]];
        if (strlen(json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))>450000) throw new \DomainException('crm_context_too_large');
        return $context;
    }

    /** A voice marker is provider evidence, not the transcript. Both digests must match. */
    public static function verifiedVoiceIngress(?object $ingress, object $message, string $transcriptDigest): bool
    {
        return $ingress && $message->body === '<media:audio>' && $ingress->state === 'processed' &&
            !$ingress->stop && $ingress->processed_at &&
            hash_equals((string)$ingress->body_sha256, hash('sha256', $message->body)) &&
            hash_equals((string)$ingress->processed_sha256, $transcriptDigest) &&
            !hash_equals((string)$ingress->body_sha256, $transcriptDigest);
    }

    /** Hash exact contiguous same-chat inbound suffixes ending at the bound provider event. */
    private function inboundSuffixHashes(int $conversationId, object $anchor): array
    {
        if (!$anchor->occurred_at) return [];
        $history=DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId);
        if ((clone $history)->whereNull('occurred_at')->exists()) return [];
        $anchorAt=\Carbon\Carbon::parse($anchor->occurred_at,config('app.timezone','UTC'));
        // Provider chronology is authoritative; storage IDs can lag the webhook.
        $rows=$history->where('occurred_at','<=',$anchor->occurred_at)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(11)->get();
        $timestampCounts=$rows->countBy('occurred_at');
        $parts=[];$hashes=[];
        foreach ($rows as $row) {
            if (!$parts && (int)$row->id!==(int)$anchor->id) return [];
            if ($timestampCounts->get($row->occurred_at)>1 || $row->direction!=='inbound' || !is_string($row->body) || trim($row->body)==='') break;
            $stamp=\Carbon\Carbon::parse($row->occurred_at,config('app.timezone','UTC'));
            if (abs($anchorAt->diffInSeconds($stamp))>120 || count($parts)>=10) break;

            $parts[]=trim($row->body);
            $hashes[]=hash('sha256',implode("\n",array_reverse($parts)));
        }
        return $hashes;
    }

    /** Authenticated host supplies an independently verified owner-command receipt. Never sends or registers a campaign. */
    public function bootstrapOwnerInboundAuthority(array $e): array
    {
        $required=['action','account','phone','inbound_provider','outbound_provider','release_session','release_message_id','owner_command_id','owner_source_sha256','command_proof_sha256'];
        if(array_diff($required,array_keys($e))||array_diff(array_keys($e),$required)||$e['action']!=='owner_inbound_authority'||$e['account']!=='default'||!preg_match('/\A7[0-9]{10}\z/',(string)$e['phone'])||!preg_match('/\A[A-Za-z0-9_@.:-]{8,255}\z/',(string)$e['inbound_provider'])||!preg_match('/\A[A-Fa-f0-9]{12,128}\z/',(string)$e['outbound_provider'])||!in_array($e['release_session'],[('agent:aidos-owner:telegram:direct:'.Tenant::value('actor')),('agent:orchestrator:telegram:direct:'.Tenant::value('actor'))],true)||!preg_match('/\A[1-9][0-9]{0,19}\z/',(string)$e['release_message_id'])||!preg_match('/\Aoc-[a-f0-9]{64}\z/',(string)$e['owner_command_id'])||!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$e['owner_source_sha256'])||!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$e['command_proof_sha256']))throw new \DomainException('authority_input_invalid');
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function()use($e){
            $phone=$e['phone'];$people=PhoneIdentityCoordinator::matchingPersonIds($phone);
            if(count($people)!==1)throw new \DomainException('authority_person_ambiguous');
            $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
            if($links->count()!==1||(int)$links[0]->person_id!==$people[0])throw new \DomainException('authority_link_ambiguous');
            $link=$links[0];$lead=DB::table('leads')->where('id',$link->lead_id)->lockForUpdate()->first();
            $chats=DB::table('owner_whatsapp_conversations')->where('session_name','default')->where('canonical_phone',$phone)->lockForUpdate()->get();
            if(!$lead||$lead->closed_at!==null||(int)$lead->person_id!==$people[0]||(int)$lead->lead_pipeline_id!==4||$chats->count()!==1||(int)$chats[0]->person_id!==$people[0]||(int)$chats[0]->lead_id!==(int)$lead->id)throw new \DomainException('authority_chat_ambiguous');
            $chat=$chats[0];$ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
            if(!$ctrl||(int)$ctrl->conversation_id!==(int)$chat->id||$ctrl->stop_or_hold||$ctrl->ingress_pending||$ctrl->no_reply_source_id!==null)throw new \DomainException('authority_held');
            $inputs=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')->lockForUpdate()->get()->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===AidosWhatsAppTranscript::providerCore($e['inbound_provider']));
            $outputs=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->lockForUpdate()->get()->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===$e['outbound_provider']);
            if($inputs->count()!==1||$outputs->count()!==1)throw new \DomainException('authority_message_ambiguous');
            $in=$inputs->first();$out=$outputs->first();
            if(!in_array($out->delivery_status,['sent','delivered','read','played'],true)||!$in->occurred_at||!$out->occurred_at||$in->occurred_at>=$out->occurred_at)throw new \DomainException('authority_receipt_invalid');
            if(DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','>',$out->id)->lockForUpdate()->exists())throw new \DomainException('authority_newer_message');
            $ingress=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('message_id',$in->id)->lockForUpdate()->first();
            if(!$ingress||$ingress->state!=='processed'||$ingress->stop||!$ingress->processed_at||!hash_equals($ingress->body_sha256,hash('sha256',$in->body))||!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$ingress->processed_sha256)||DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists())throw new \DomainException('authority_ingress_held');
            if(DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists())throw new \DomainException('authority_phone_blocked');
            $identity=(object)['source'=>'aidos_native_inbound','channel'=>'whatsapp','account'=>'default','provider_event_id'=>AidosWhatsAppTranscript::providerCore($e['inbound_provider'])];
            $guard=DB::table('aidos_intake_guards')->where('identity_hash',hash('sha256',AidosWire::canonical($identity)))->where('lead_id',$lead->id)->where('person_id',$people[0])->whereNotNull('receipt_id')->lockForUpdate()->first();
            if(!$guard)throw new \DomainException('authority_intake_missing');
            $attempts=DB::table('aidos_native_outbound_attempts')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('provider_id',$e['outbound_provider'])->where('state','sent')->lockForUpdate()->get();
            if($attempts->count()!==1||!hash_equals($attempts[0]->body_sha256,hash('sha256',$out->body)))throw new \DomainException('authority_attempt_missing');
            if(DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()||DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->whereIn('state',['preparing','sending','uncertain'])->lockForUpdate()->exists())throw new \DomainException('authority_unknown_send');
            $sourceEvent='whatsapp:default:'.$phone.':'.AidosWhatsAppTranscript::providerCore($e['inbound_provider']);
            $processedId='processed:'.hash('sha256',$sourceEvent);
            $processed=['event_id'=>$processedId,'action'=>'ingress_processed','account'=>'default','lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'message_id'=>(int)$in->id,'message_sha256'=>hash('sha256',$in->body),'processing_status'=>'verified','processed_text'=>$in->body];
            $pr=DB::table('aidos_native_control_receipts')->where('event_id',$processedId)->where('lead_id',$lead->id)->lockForUpdate()->first();
            if(!$pr||!hash_equals($ingress->processed_sha256,hash('sha256',$in->body))||!hash_equals($pr->fingerprint,hash('sha256',AidosWire::canonical((object)$processed))))throw new \DomainException('authority_processed_receipt_unverified');
            $rid='owner:'.hash('sha256',implode("\0",[$e['release_session'],$e['release_message_id'],'release',$sourceEvent]));
            $release=['event_id'=>$rid,'action'=>'release','account'=>'default','lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'message_id'=>(int)$in->id,'message_sha256'=>hash('sha256',$in->body),'owner_actor'=>Tenant::value('actor'),'owner_message_id'=>$e['release_message_id']];
            $r=DB::table('aidos_native_control_receipts')->where('event_id',$rid)->where('lead_id',$lead->id)->lockForUpdate()->first();
            if(!$r||!hash_equals($r->fingerprint,hash('sha256',AidosWire::canonical((object)$release)))||!in_array((int)$ctrl->revision,[(int)$r->revision,(int)$r->revision+1],true)||(int)$pr->revision>=(int)$r->revision)throw new \DomainException('authority_release_unverified');
            $cut=DB::table('aidos_native_cutover_state')->where('direction','investment')->where('phase','active')->whereNotNull('completed_at')->lockForUpdate()->first();
            if(!$cut||!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$cut->coverage_sha256))throw new \DomainException('authority_cutover_unverified');
            $proof=['schema'=>'owner-inbound-authority/1','lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'person_id'=>(int)$lead->person_id,'identity_hash'=>$guard->identity_hash,'intake_fingerprint'=>$guard->fingerprint,'intake_receipt'=>$guard->receipt_id,'ingress_body_sha256'=>$ingress->body_sha256,'ingress_processed_sha256'=>$ingress->processed_sha256,'release_event'=>$rid,'release_fingerprint'=>$r->fingerprint,'release_revision'=>(int)$r->revision,'outbound_provider'=>$e['outbound_provider'],'outbound_body_sha256'=>$attempts[0]->body_sha256,'owner_command_id'=>$e['owner_command_id'],'owner_source_sha256'=>$e['owner_source_sha256'],'command_proof_sha256'=>$e['command_proof_sha256'],'coverage_sha256'=>$cut->coverage_sha256];
            $digest=hash('sha256',AidosWire::canonical((object)$proof));$eventId='authority:'.$digest;
            if($ctrl->authority_digest!==str_repeat('0',64)){
                $old=DB::table('aidos_native_control_receipts')->where('event_id',$eventId)->where('lead_id',$lead->id)->where('fingerprint',$digest)->first();
                if($old && (int)$ctrl->revision===(int)$r->revision+1 && hash_equals($ctrl->authority_digest,$digest))return ['status'=>'existing','revision'=>(int)$ctrl->revision];
                throw new \DomainException('authority_already_provisioned');
            }
            if((int)$ctrl->revision!==(int)$r->revision)throw new \DomainException('authority_revision_changed');
            DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->update(['authority_digest'=>$digest,'revision'=>(int)$ctrl->revision+1,'updated_at'=>now('UTC')]);
            DB::table('aidos_native_control_receipts')->insert(['event_id'=>$eventId,'fingerprint'=>$digest,'lead_id'=>$lead->id,'revision'=>(int)$ctrl->revision+1,'created_at'=>now('UTC')]);
            return ['status'=>'applied','revision'=>(int)$ctrl->revision+1];
        },1),1);
    }

    public function apply(array $e): array
    {
        $required=['event_id','action','account','lead_id','conversation_id','message_id','message_sha256','expected_revision'];
        foreach ($required as $field) if (!array_key_exists($field,$e)) throw new \DomainException('missing_field');
        if (!is_string($e['event_id']) || !preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/',$e['event_id']) ||
            !in_array($e['action'],['ingress_processed','hold','release','no_reply','clear_no_reply'],true) ||
            $e['account']!=='default' || !is_int($e['lead_id']) || !is_int($e['conversation_id']) || !is_int($e['message_id']) ||
            !is_int($e['expected_revision']) || !preg_match('/\A[a-f0-9]{64}\z/',(string)$e['message_sha256'])) throw new \DomainException('invalid_event');
        // Revision is an optimistic precondition, not part of event identity.
        $identity=$e;unset($identity['expected_revision']);
        $fingerprint=hash('sha256',AidosWire::canonical((object)$identity));
        return DB::transaction(function () use ($e,$fingerprint) {
            $prior=DB::table('aidos_native_control_receipts')->where('event_id',$e['event_id'])->lockForUpdate()->first();
            if ($prior) {
                if (!hash_equals($prior->fingerprint,$fingerprint)) throw new \DomainException('event_identity_conflict');
                return ['status'=>'existing','revision'=>(int)$prior->revision];
            }
            $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$e['conversation_id'])->where('lead_id',$e['lead_id'])->where('session_name',$e['account'])->lockForUpdate()->first();
            $message=DB::table('owner_whatsapp_messages')->where('id',$e['message_id'])->where('conversation_id',$e['conversation_id'])->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$e['lead_id'])->lockForUpdate()->first();
            if (!$lead || !$chat || !$message || !$control || (int)$lead->person_id!==(int)$chat->person_id ||
                (int)$control->conversation_id!==$e['conversation_id'] || (int)$control->revision!==$e['expected_revision'] ||
                !hash_equals(hash('sha256',$message->body),$e['message_sha256'])) throw new \DomainException('identity_or_revision_changed');
            $update=['revision'=>(int)$control->revision+1,'updated_at'=>now()];
            if ($e['action']==='ingress_processed') {
                if ($message->direction!=='inbound') throw new \DomainException('inbound_required');
                $input=DB::table('aidos_native_ingress')->where('message_id',$message->id)->where('lead_id',$lead->id)->lockForUpdate()->first();
                if (!$input || !hash_equals($input->body_sha256,$e['message_sha256'])) throw new \DomainException('ingress_unverified');
                $text=$e['processed_text']??null;
                if (($e['processing_status']??null)!=='verified' || !is_string($text) || trim($text)==='' || strlen($text)>48000) throw new \DomainException('verified_processing_required');
                $stop=NativeFlowStop::matches($text);
                DB::table('aidos_native_ingress')->where('id',$input->id)->where('state','pending')->update(['state'=>'processed','processed_sha256'=>hash('sha256',$text),'processed_at'=>now('UTC'),'stop'=>$stop || (bool)$input->stop,'updated_at'=>now()]);
                if ($stop) $update['stop_or_hold']=true;
                $update['ingress_pending']=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('state','pending')->exists();
            } else {
                if (($e['owner_actor']??null)!==Tenant::value('actor') || empty($e['owner_message_id'])) throw new \DomainException('owner_control_unverified');
                if (in_array($e['action'],['no_reply','clear_no_reply'],true)) {
                    $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('state','waiting')->lockForUpdate()->first();
                    if (!$campaign) throw new \DomainException('campaign_unavailable');
                    $update['no_reply_source_id']=$e['action']==='no_reply'?$campaign->source_provider_id:null;
                    $update['no_reply_owner_message_id']=$e['action']==='no_reply'?(string)$e['owner_message_id']:null;
                } else {
                    $update['stop_or_hold']=$e['action']==='hold' || DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('stop',true)->exists();
                    if ($e['action']==='release' && preg_match('/\A7[0-9]{10}\z/',(string)$chat->canonical_phone)) DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->where('reason','legacy_explicit_hold')->delete();
                }
            }
            DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->update($update);
            DB::table('aidos_native_control_receipts')->insert(['event_id'=>$e['event_id'],'fingerprint'=>$fingerprint,'lead_id'=>$lead->id,'revision'=>$update['revision'],'created_at'=>now()]);
            return ['status'=>'applied','revision'=>$update['revision']];
        },3);
    }
}
