<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** One-time source-equivalent import. Caller must hold legacy and native fences. */
final class NativeFlowCutover
{
    /** Stage every attested unresolved legacy contact before either sender can own it. */
    public function stageLegacyPhoneBlocks(array $blocks): int
    {
        if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)!==true) throw new \DomainException('cutover_not_fenced');
        return DB::transaction(function () use($blocks) {
            $seen=[];
            foreach ($blocks as $b) {
                if (!is_array($b) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($b['phone_sha256']??'')) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($b['source_sha256']??'')) || !in_array($b['reason']??null,['legacy_unknown_send','legacy_unknown_campaign','legacy_explicit_hold','legacy_client_stop'],true) || !is_int($b['unresolved_count']??null) || $b['unresolved_count']<1 || isset($seen[$b['phone_sha256'].':'.$b['reason']])) throw new \DomainException('invalid_unknown_block');
                $seen[$b['phone_sha256'].':'.$b['reason']]=true;
                $old=DB::table('aidos_native_phone_blocks')->where('phone_sha256',$b['phone_sha256'])->where('reason',$b['reason'])->lockForUpdate()->first();
                if (!$old) DB::table('aidos_native_phone_blocks')->insert(['phone_sha256'=>$b['phone_sha256'],'reason'=>$b['reason'],'source_sha256'=>$b['source_sha256'],'created_at'=>now(),'updated_at'=>now()]);
                elseif (!hash_equals($old->source_sha256,$b['source_sha256'])) throw new \DomainException('unknown_block_changed_review');
            }
            return count($seen);
        },1);
    }

    /** Exact receipt-backed legacy evidence; never invent or replay a message. */
    private function historyProof(array $e, string $provider, string $bodyHash, bool $prior=false): bool
    {
        $matches=[];
        foreach (($e['legacy_history']??[]) as $h) {
            if (!is_array($h) || !is_string($h['provider_id']??null) || AidosWhatsAppTranscript::providerCore($h['provider_id'])!==AidosWhatsAppTranscript::providerCore($provider)) continue;
            if (!is_string($h['body']??null) || !hash_equals($bodyHash,hash('sha256',$h['body'])) || !hash_equals($bodyHash,(string)($h['body_sha256']??'')) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($h['evidence_sha256']??''))) return false;
            if ($prior && ($h['source_receipt_id']??null)!==$e['source_provider_id']) return false;
            $matches[]=$h;
        }
        return count($matches)===1;
    }

    /** Resolve a missing native chat only through the existing provider identity checks. */
    private function createVerifiedChat(array $e, object $lead, object $link): object
    {
        $phone=$e['phone'];$expected=config('aidos_native_flow.account_identity_sha256');
        if (!is_string($expected) || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',$expected)) throw new \DomainException('provider_identity_unverified');
        if (!$this->historyProof($e,$e['source_provider_id'],$e['source_sha256']) || ($e['step']>0 && !$this->historyProof($e,$e['active_provider_id'],$e['active_body_sha256'],true))) throw new \DomainException('legacy_receipt_unverified');
        $people=PhoneIdentityCoordinator::matchingPersonIds($phone);
        if ($people!==[(int)$lead->person_id]) throw new \DomainException('identity_guarded');
        $api=\Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
        $session=$api->get('/api/sessions/default');$self=(string)data_get($session->json(),'me.id','');
        if (!$session->successful() || data_get($session->json(),'status')!=='WORKING' || $self==='' || !hash_equals($expected,hash('sha256',$self))) throw new \DomainException('provider_identity_unverified');
        $found=$api->get('/api/contacts/check-exists',['phone'=>$phone,'session'=>'default']);$mapping=$api->get('/api/default/lids/pn/'.rawurlencode($phone));
        if (!$found->successful() || ($found->json()['numberExists']??false)!==true || ($found->json()['chatId']??null)!==$phone.'@c.us' || !$mapping->successful() || ($mapping->json()['pn']??null)!==$phone.'@c.us') throw new \DomainException('provider_mapping_unverified');
        $lid=$mapping->json()['lid']??null;if ($lid!==null && (!is_string($lid) || !preg_match('/\A[0-9]+@lid\z/',$lid))) throw new \DomainException('provider_mapping_unverified');
        $aliases=[$phone.'@c.us',$phone.'@s.whatsapp.net'];if($lid!==null)$aliases[]=$lid;
        if (DB::table('owner_whatsapp_conversations')->where('session_name','default')->whereIn('chat_id',$aliases)->lockForUpdate()->exists()) throw new \DomainException('existing_chat_needs_reconciliation');
        if (DB::table('owner_whatsapp_conversations as c')->leftJoin('persons as p','p.id','=','c.person_id')->where('c.session_name','default')->where('c.chat_id','like','%@lid')->where(fn($q)=>$q->whereNull('p.contact_numbers')->orWhere('p.contact_numbers','[]'))->lockForUpdate()->exists()) throw new \DomainException('unidentified_lid_needs_reconciliation');
        $stamp=now();$id=DB::table('owner_whatsapp_conversations')->insertGetId(['session_name'=>'default','chat_id'=>$phone.'@c.us','canonical_phone'=>$phone,'person_id'=>$lead->person_id,'lead_id'=>$lead->id,'owner_id'=>$lead->user_id,'last_activity_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
        return DB::table('owner_whatsapp_conversations')->where('id',$id)->first();
    }

    /** One fenced transaction seeds native authority and imports one source-bound owner. */
    public function stageControlAndImport(array $e, \DateTimeImmutable $now): string
    {
        if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)!==true) return 'cutover_not_fenced';
        if (($e['legacy_holds_clear']??null)!==true || ($e['legacy_named_exception_clear']??null)!==true) return 'legacy_control_held';
        foreach (['lead_id','phone','source_provider_id','source_sha256','legacy_row_sha256','legacy_history_asof','manual_touch','legacy_history','step','active_provider_id','active_body_sha256'] as $key) if (!array_key_exists($key,$e)) return 'control_evidence_missing';
        if (!is_int($e['lead_id']) || !is_int($e['manual_touch']) || !preg_match('/\A7[0-9]{10}\z/',(string)$e['phone']) || !preg_match('/\A[a-f0-9]{64}\z/',(string)$e['legacy_row_sha256']) || !preg_match('/(?:Z|[+-]\d\d:\d\d)\z/',(string)$e['legacy_history_asof'])) return 'control_evidence_invalid';
        try { $asof=new \DateTimeImmutable($e['legacy_history_asof']); } catch (\Throwable $x) { return 'control_evidence_invalid'; }
        if ($asof<$now->modify('-5 minutes') || $asof>$now->modify('+2 minutes')) return 'legacy_history_stale';
        try {
            return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($e,$now) {
                $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
                $links=DB::table('aidos_sender_links')->where('lead_id',$e['lead_id'])->where('canonical_phone',$e['phone'])->where('inactive_by_adapter',0)->lockForUpdate()->get();
                $chats=DB::table('owner_whatsapp_conversations')->where('lead_id',$e['lead_id'])->where('canonical_phone',$e['phone'])->where('session_name','default')->lockForUpdate()->get();
                if (!$lead || $lead->closed_at!==null || $links->isEmpty() || $links->pluck('person_id')->unique()->count()!==1 || (int)$links->first()->person_id!==(int)$lead->person_id || $chats->count()>1) throw new \DomainException('identity_guarded');
                if (!in_array($e['direction']??null,['investment','consulting'],true) || (int)$lead->lead_pipeline_id!==($e['direction']==='investment'?4:2)) throw new \DomainException('identity_guarded');
                if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$e['phone']))->lockForUpdate()->exists()) throw new \DomainException('legacy_phone_blocked');
                $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$e['phone'])->select('id');
                if (DB::table('aidos_native_outbound_attempts')->whereIn('conversation_id',$aliases)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()) throw new \DomainException('native_outbound_unknown');
                $link=$links->first();$chat=$chats->first() ?: $this->createVerifiedChat($e,$lead,$link);
                if ((int)$lead->person_id!==(int)$chat->person_id) throw new \DomainException('identity_guarded');
                $placeholder=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
                if ($placeholder && ((int)$placeholder->conversation_id!==(int)$chat->id || $placeholder->authority_digest!==str_repeat('0',64))) throw new \DomainException('existing_control_review');
                $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
                if ($touch!==$e['manual_touch']) throw new \DomainException('manual_or_stage_changed');
                if (!$this->historyProof($e,$e['source_provider_id'],$e['source_sha256'])) throw new \DomainException('source_unverified');
                $preserveIngress=($e['preserve_native_ingress']??false)===true;
                if (!$preserveIngress && DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists()) throw new \DomainException('native_ingress_held');
                foreach (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')->lockForUpdate()->get() as $input) {
                    $media=!is_string($input->body) || trim($input->body)==='' || (bool)preg_match('/\A(?:\[audio\]|<media:[^>]+>|\[image\]|\[video\])\z/i',trim($input->body));
                    if ($media || NativeFlowStop::matches($input->body)) {
                        if (!$preserveIngress) throw new \DomainException('native_inbound_review');
                        // Copy the guard, not permission to send: unresolved native media
                        // and STOP remain durable inputs against the imported campaign.
                        app(NativeFlowIngress::class)->record((int)$chat->id,$input->provider_message_id,!$media);
                    }
                }
                $pending=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('state','pending')->exists();
                $stopped=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('stop',true)->exists();
                $placeholder=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
                $digest=hash('sha256',$e['legacy_row_sha256'].':'.$e['source_sha256'].':'.$e['legacy_history_asof'].':'.$e['phone']);
                if ($placeholder) DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->update(['stop_or_hold'=>$stopped,'ingress_pending'=>$pending,'authority_digest'=>$digest,'revision'=>(int)$placeholder->revision+1,'updated_at'=>now('UTC')]);
                else DB::table('aidos_native_contact_controls')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'stop_or_hold'=>$stopped,'ingress_pending'=>$pending,'authority_digest'=>$digest,'revision'=>0,'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
                $result=$this->importWaiting($e,$now);
                if ($result!=='imported') throw new \DomainException($result);
                return $result;
            },1),3);
        } catch (\DomainException $x) { return $x->getMessage(); }
    }

    public function importWaiting(array $e, \DateTimeImmutable $now): string
    {
        if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)!==true) return 'cutover_not_fenced';
        foreach (['direction','lead_id','phone','source_provider_id','source_sha256','source_event_sha256','active_provider_id','active_body_sha256','legacy_row_sha256','step','due_at','greeting_at','manual_touch','legacy_history','legacy_history_asof'] as $key) if (!array_key_exists($key,$e)) throw new \DomainException('missing_legacy_evidence');
        $map=NativeFlowSchedule::PIPELINES[$e['direction']]??null;
        if (!$map || !is_int($e['lead_id']) || !is_int($e['step']) || $e['step']<0 || $e['step']>4 || !is_int($e['manual_touch']) || !preg_match('/\A7[0-9]{10}\z/',(string)$e['phone'])) throw new \DomainException('invalid_legacy_identity');
        foreach (['source_sha256','source_event_sha256','legacy_row_sha256'] as $key) if (!preg_match('/\A[a-f0-9]{64}\z/',(string)$e[$key])) throw new \DomainException('invalid_legacy_hash');
        $due=new \DateTimeImmutable($e['due_at']);$greeting=new \DateTimeImmutable($e['greeting_at']);
        if (!is_array($e['legacy_history']) || !array_is_list($e['legacy_history']) || count($e['legacy_history'])>500 || !is_string($e['legacy_history_asof']) || !preg_match('/(?:Z|[+-]\d\d:\d\d)\z/',$e['legacy_history_asof'])) throw new \DomainException('legacy_history_invalid');
        $asof=new \DateTimeImmutable($e['legacy_history_asof']);
        if ($asof>$now->modify('+2 minutes') || $asof<$now->modify('-5 minutes')) return 'legacy_history_stale';
        $ids=[];
        foreach ($e['legacy_history'] as $h) {
            if (!is_array($h) || !is_string($h['body']??null) || trim($h['body'])==='' || strlen($h['body'])>48000 || !preg_match('/\A[A-Fa-f0-9]{12,128}\z/',(string)($h['provider_id']??'')) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($h['body_sha256']??'')) || !hash_equals($h['body_sha256'],hash('sha256',$h['body'])) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($h['evidence_sha256']??'')) || !is_string($h['sent_at']??null) || !preg_match('/(?:Z|[+-]\d\d:\d\d)\z/',$h['sent_at']) || (!is_null($h['source_receipt_id']??null) && ($h['source_receipt_id']!==$e['source_provider_id'])) || isset($ids[$h['provider_id']])) throw new \DomainException('legacy_history_invalid');
            $sent=new \DateTimeImmutable($h['sent_at']);
            // Source identity outlives the duplicate window; only that exact verified
            // receipt/body may be older, never arbitrary historical sends.
            $sourceReceipt=$h['provider_id']===$e['source_provider_id'] && hash_equals($e['source_sha256'],$h['body_sha256']);
            if (($sent<$asof->modify('-77 hours') && !$sourceReceipt) || $sent>$asof->modify('+2 minutes')) throw new \DomainException('legacy_history_time_invalid');$ids[$h['provider_id']]=true;
        }
        $history=json_encode($e['legacy_history'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $expired=$due<=$now;
        if ($expired && ($e['preserve_expired_due']??false)!==true) return 'past_due_review';
        if ($expired) return 'past_due';
        $identity='legacy:'.$e['direction'].':'.$e['lead_id'];
        return DB::transaction(function () use($e,$map,$due,$greeting,$identity,$history,$expired) {
            $prior=DB::table('aidos_native_cutover_receipts')->where('identity',$identity)->lockForUpdate()->first();
            if ($prior) { if (!hash_equals($prior->legacy_row_sha256,$e['legacy_row_sha256'])) throw new \DomainException('legacy_row_changed');return 'existing'; }
            $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $links=DB::table('aidos_sender_links')->where('lead_id',$e['lead_id'])->where('canonical_phone',$e['phone'])->where('inactive_by_adapter',0)->lockForUpdate()->get();
            $chats=DB::table('owner_whatsapp_conversations')->where('lead_id',$e['lead_id'])->where('canonical_phone',$e['phone'])->where('session_name','default')->lockForUpdate()->get();
            if (!$lead || $lead->closed_at!==null || (int)$lead->lead_pipeline_id!==($e['direction']==='investment'?4:2) || $links->isEmpty() || $links->pluck('person_id')->unique()->count()!==1 || $chats->count()!==1) return 'identity_guarded';
            $chat=$chats->first();$link=$links->first();
            if ((int)$chat->person_id!==(int)$lead->person_id || (int)$link->person_id!==(int)$lead->person_id) return 'identity_guarded';
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->lockForUpdate()->first();
            if (!$control || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)) return 'controls_unproven';
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
            $expected=[$map['chat'],$map['chat'],$map['chat'],$map['lost1'],$map['lost2']][$e['step']];
            if ($touch!==$e['manual_touch'] || (int)$lead->lead_pipeline_stage_id!==$expected) return 'manual_or_stage_changed';
            if (!$this->historyProof($e,$e['source_provider_id'],$e['source_sha256'])) return 'source_unverified';
            if ($e['step']>0 && !$this->historyProof($e,(string)$e['active_provider_id'],(string)$e['active_body_sha256'],true)) return 'prior_receipt_unverified';
            $sourceId=$e['source_provider_id'];
            if (DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->exists()) return 'native_owner_exists';
            $utc=new \DateTimeZone('UTC');$stamp=$due->setTimezone($utc)->format('Y-m-d H:i:s');$now=now('UTC');
            $id=DB::table('aidos_native_campaigns')->insertGetId(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'direction'=>$e['direction'],'source_provider_id'=>$sourceId,'source_sha256'=>$e['source_sha256'],'source_event_sha256'=>$e['source_event_sha256'],'legacy_row_sha256'=>$e['legacy_row_sha256'],'legacy_history_json'=>$history,'legacy_history_sha256'=>hash('sha256',$history),'greeting_at'=>$greeting->setTimezone($utc)->format('Y-m-d H:i:s'),'next_step'=>$e['step'],'due_at'=>$stamp,'manual_touch'=>$touch,'expected_stage'=>$expected,'active_provider_id'=>$e['active_provider_id'],'state'=>$expired?'expired_review':'waiting','created_at'=>$now,'updated_at'=>$now]);
            $body=NativeFlowSchedule::TEXTS[$e['direction']][$e['step']];
            DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>'campaign:'.$id.':'.$e['step'],'kind'=>'campaign','due_at'=>$stamp,'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>$expired?'expired_review':'waiting','created_at'=>$now,'updated_at'=>$now]);
            DB::table('aidos_native_cutover_receipts')->insert(['identity'=>$identity,'legacy_row_sha256'=>$e['legacy_row_sha256'],'lead_id'=>$lead->id,'result'=>'imported','created_at'=>$now]);
            return 'imported';
        },1);
    }
    /** Verify the exact staged source, timing and canonical history; no mutation. */
    public function verifyImported(array $rows): int
    {
        $staging=config('aidos_native_flow.enabled',false)!==true && config('aidos_native_flow.staging',false)===true;
        $held=config('aidos_native_flow.enabled',false)===true && config('aidos_native_flow.staging',false)!==true && @lstat(config_path('.aidos-native-cutover-hold'))!==false;
        if ((!$staging && !$held) || !array_is_list($rows)) throw new \DomainException('cutover_not_fenced');
        foreach ($rows as $e) {
            $identity='legacy:'.$e['direction'].':'.$e['lead_id'];
            $receipt=DB::table('aidos_native_cutover_receipts')->where('identity',$identity)->first();
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$e['lead_id'])->first();
            $history=json_encode($e['legacy_history'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $due=(new \DateTimeImmutable($e['due_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $expectedState=($e['preserve_expired_due']??false)===true?'expired_review':'waiting';
            if (!$receipt || $receipt->result!=='imported' || !hash_equals($receipt->legacy_row_sha256,$e['legacy_row_sha256']) || !$campaign || $campaign->state!==$expectedState ||
                $campaign->direction!==$e['direction'] || $campaign->source_provider_id!==$e['source_provider_id'] || $campaign->active_provider_id!==$e['active_provider_id'] ||
                !hash_equals($campaign->source_sha256,$e['source_sha256']) || !hash_equals($campaign->legacy_row_sha256,$e['legacy_row_sha256']) ||
                !hash_equals($campaign->legacy_history_sha256,hash('sha256',$history)) || $campaign->legacy_history_json!==$history || (int)$campaign->next_step!==$e['step'] ||
                (int)$campaign->manual_touch!==$e['manual_touch'] || $campaign->due_at!==$due) throw new \DomainException('staged_parity_failed');
            $jobs=DB::table('aidos_native_jobs')->where('identity','campaign:'.$campaign->id.':'.$e['step'])->where('state',$expectedState)->where('due_at',$due)->count();
            if ($jobs!==1) throw new \DomainException('staged_job_parity_failed');
        }
        return count($rows);
    }

    /** Seal only the exact parity-verified inventory while the native robot is disabled. */
    public function seal(array $input): array
    {
        if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)!==true || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)($input['coverage_sha256']??'')) || !is_array($input['rows']??null) || !is_array($input['blocks']??null)) throw new \DomainException('cutover_not_fenced');
        return DB::transaction(function() use ($input) {
            $count=$this->verifyImported($input['rows']);
            foreach ($input['blocks'] as $b) {
                $row=DB::table('aidos_native_phone_blocks')->where('phone_sha256',$b['phone_sha256']??'')->where('reason',$b['reason']??'')->lockForUpdate()->first();
                if (!$row || !hash_equals($row->source_sha256,(string)($b['source_sha256']??''))) throw new \DomainException('block_parity_failed');
            }
            foreach (['investment','consulting'] as $direction) {
                $prior=DB::table('aidos_native_cutover_state')->where('direction',$direction)->lockForUpdate()->first();
                if ($prior && !hash_equals($prior->coverage_sha256,$input['coverage_sha256'])) throw new \DomainException('cutover_already_sealed');
                DB::table('aidos_native_cutover_state')->updateOrInsert(['direction'=>$direction],['phase'=>'active','coverage_sha256'=>$input['coverage_sha256'],'completed_at'=>now('UTC')]);
            }
            return ['status'=>'sealed','count'=>$count,'coverage_sha256'=>$input['coverage_sha256']];
        },1);
    }

    private function sourceBody(int $conversationId,string $provider): string
    {
        $core=AidosWhatsAppTranscript::providerCore($provider);
        $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->where('direction','outbound')->where(function($q)use($core){$q->where('provider_message_id',$core)->orWhere('provider_message_id','like','%_'.$core);})->get()->filter(fn($r)=>AidosWhatsAppTranscript::providerCore($r->provider_message_id)===$core);
        if ($rows->count()!==1) throw new \DomainException('source_ambiguous');return $rows->first()->body;
    }
}
