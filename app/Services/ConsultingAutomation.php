<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
/** Local automation adapter; not exposed via the intake/webhook controller. */
final class ConsultingAutomation
{
    private function cutoff(): \DateTimeImmutable {
        $v=config('aidos_native_flow.consulting_policy_from');
        if (!is_string($v) || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/',$v)) throw new \DomainException('disabled');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$v,new \DateTimeZone('UTC'));
        if (!$d || $d->format('Y-m-d\TH:i:s\Z')!==$v) throw new \DomainException('disabled');
        return $d;
    }
    /** Query linked lead/person activities once, even when linked through both. */
    private static function linkedActivities(int $leadId,int $personId) {
        return DB::table('activities as a')->where(function($q)use($leadId,$personId){
            $q->whereExists(fn($x)=>$x->selectRaw('1')->from('lead_activities as l')->whereColumn('l.activity_id','a.id')->where('l.lead_id',$leadId))
              ->orWhereExists(fn($x)=>$x->selectRaw('1')->from('person_activities as p')->whereColumn('p.activity_id','a.id')->where('p.person_id',$personId));
        });
    }
    private static function canonical(mixed $v): string {
        $sort=function (&$x) use (&$sort) {if (!is_array($x))return; if(!array_is_list($x))ksort($x,SORT_STRING);foreach($x as &$item)$sort($item);};$sort($v);
        return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
    private function snapshot(int $id): array {
        $f=DB::table('aidos_native_first_contacts')->where('id',$id)->where('direction','consulting')->where('state','sent')->lockForUpdate()->first();
        if (!$f || !$f->conversation_id || !$f->provider_id)throw new \DomainException('first_contact_unavailable');
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',$f->intake_identity)->where('fingerprint',$f->intake_fingerprint)->where('receipt_id',$f->intake_receipt)->where('lead_id',$f->lead_id)->where('person_id',$f->person_id)->lockForUpdate()->first();
        if (!$guard)throw new \DomainException('intake_unverified');
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$f->conversation_id)->where('lead_id',$f->lead_id)->where('person_id',$f->person_id)->where('canonical_phone',$f->phone)->where('session_name','default')->lockForUpdate()->first();
        $lead=DB::table('leads')->where('id',$f->lead_id)->where('person_id',$f->person_id)->where('lead_pipeline_id',2)->whereIn('lead_pipeline_stage_id',[7,8])->whereNull('closed_at')->lockForUpdate()->first();
        $ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$f->lead_id)->where('conversation_id',$f->conversation_id)->lockForUpdate()->first();
        if (!$chat || !$lead || !$ctrl || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$ctrl->authority_digest))throw new \DomainException('control_guard');
        if(!DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first(['id']))throw new \DomainException('person_missing');
        $unprocessed=DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists();
        if(DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->whereIn('state',['preparing','sending','submitted','uncertain'])->lockForUpdate()->exists())throw new \DomainException('manual_send_guard');
        $links=DB::table('aidos_sender_links')->where('lead_id',$f->lead_id)->where('person_id',$f->person_id)->where('canonical_phone',$f->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $allLinks=DB::table('aidos_sender_links')->where('canonical_phone',$f->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $identityLinks=DB::table('aidos_sender_links')->where('inactive_by_adapter',0)->where(fn($q)=>$q->where('lead_id',$f->lead_id)->orWhere('person_id',$f->person_id))->lockForUpdate()->get();
        if ($links->isEmpty() || $allLinks->count()!==$links->count() || $identityLinks->count()!==$links->count() || DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$f->phone))->lockForUpdate()->exists())throw new \DomainException('identity_guard');
        foreach([$allLinks,$identityLinks] as $group)foreach($group as $link)if((int)$link->lead_id!==(int)$f->lead_id || (int)$link->person_id!==(int)$f->person_id || $link->canonical_phone!==$f->phone)throw new \DomainException('identity_guard');
        $core=AidosWhatsAppTranscript::providerCore($f->provider_id);$native=AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$f->provider_id,'outbound',$f->body);
        $m=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('provider_message_id',$native)->where('direction','outbound')->whereIn('delivery_status',['delivered','read','played'])->lockForUpdate()->first();
        $a=DB::table('aidos_native_outbound_attempts')->where('event_id','first:'.$f->id)->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('state','sent')->lockForUpdate()->first();
        if (!$m || !$a || !$m->occurred_at || AidosWhatsAppTranscript::providerCore($a->provider_id)!==$core || !hash_equals($f->body_sha256,hash('sha256',$f->body)) || !hash_equals($f->body_sha256,hash('sha256',$m->body)) || !hash_equals($f->body_sha256,$a->body_sha256))throw new \DomainException('receipt_guard');
        $zone=new \DateTimeZone(config('app.timezone','Asia/Almaty'));$origin=DB::table('aidos_native_first_message_origins')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('message_id',$m->id)->where('provider_id',$m->provider_message_id)->where('source_side','outbound')->whereIn('state',['observed','pending'])->lockForUpdate()->first();
        if (!$origin || !$origin->source_at || $origin->body_sha256!==$f->body_sha256) throw new \DomainException('origin_unconfirmed');
        $at=new \DateTimeImmutable($origin->source_at,new \DateTimeZone('UTC'));
        if ($at<$this->cutoff() || $at>new \DateTimeImmutable('now',new \DateTimeZone('UTC')) || $at->modify('+28 minutes')<=new \DateTimeImmutable('now',new \DateTimeZone('UTC')))throw new \DomainException('expired');
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->orderBy('id')->lockForUpdate()->get();
        if ($messages->count()>50 || (int)$messages->last()->id!==(int)$m->id)throw new \DomainException('messages_changed');
        $in=[];foreach($messages as $x){if (!in_array($x->direction,['inbound','outbound'],true))throw new \DomainException('unknown_message');if ($x->direction==='outbound' && (int)$x->id!==(int)$m->id)throw new \DomainException('prior_outbound_needs_review');if ($x->direction!=='inbound')continue;
            $ing=DB::table('aidos_native_ingress')->where('message_id',$x->id)->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('state','processed')->where('stop',0)->lockForUpdate()->first();
            if (!$ing || !$ing->processed_at || !hash_equals((string)$ing->body_sha256,hash('sha256',$x->body)) || !is_string($x->body) || trim($x->body)==='' || !$x->occurred_at)throw new \DomainException('inbound_unverified');
            $t=(new \DateTimeImmutable($x->occurred_at,$zone))->setTimezone(new \DateTimeZone('UTC'));if($t>$at)throw new \DomainException('new_inbound');
            $in[]=['id'=>(int)$x->id,'body'=>$x->body,'occurred_at'=>$t->format('Y-m-d\TH:i:s\Z')];
        }
        $notes=self::linkedActivities((int)$lead->id,(int)$lead->person_id)->where('a.type','note')->select('a.id','a.additional')->lockForUpdate()->get();
        $quizzes=[];foreach($notes as $note){
            if(!is_string($note->additional) || strlen($note->additional)>32000)continue;$q=json_decode($note->additional);
            if(!is_object($q) || ($q->source??null)!=='consulting_quiz_form' || ($q->channel??null)!=='website' || ($q->phone??null)!==$f->phone || ($q->consent??null)!==true || ($q->consent_version??null)!=='consulting-contact-v1' || !is_string($q->event_id??null) || !is_string($q->received_at??null) || !is_string($q->submitted_name??null) || !is_string($q->content_sha256??null) || !is_object($q->answers??null) || !is_object($q->attribution??null))continue;
            $identity=(object)['source'=>'consulting_quiz_form','channel'=>'website','account'=>Tenant::value('consulting'),'provider_event_id'=>$q->event_id];
            $content=(object)['phone'=>$q->phone,'name'=>$q->submitted_name,'answers'=>$q->answers,'attribution'=>$q->attribution];
            $payload=(object)['phone'=>$q->phone,'name'=>$q->submitted_name,'answers'=>$q->answers,'attribution'=>$q->attribution,'received_at'=>$q->received_at,'content_sha256'=>$q->content_sha256,'consent'=>true,'consent_version'=>$q->consent_version];
            if(!hash_equals((string)$f->intake_identity,hash('sha256',AidosWire::canonical($identity))) || !hash_equals($q->content_sha256,hash('sha256',AidosWire::canonical($content))) || !hash_equals((string)$f->intake_fingerprint,hash('sha256',AidosWire::canonical($payload))))continue;
            $quizzes[]=['activity_id'=>(int)$note->id,'client_reported_answers'=>json_decode(json_encode($q->answers,JSON_THROW_ON_ERROR),true,32,JSON_THROW_ON_ERROR)];
        }
        if(count($quizzes)!==1)throw new \DomainException('quiz_context_ambiguous');
        $activities=self::linkedActivities((int)$lead->id,(int)$lead->person_id)->orderBy('a.id')->limit(101)->lockForUpdate()->get(['a.*']);
        if($activities->count()>100)throw new \DomainException('crm_context_too_large');
        $activityContext=$activities->map(fn($a)=>['id'=>(int)$a->id,'type'=>$a->type??null,'title'=>$a->title??null,'comment'=>$a->comment??null,'additional'=>$a->additional??null,'is_done'=>$a->is_done??null,'user_id'=>$a->user_id??null,'created_at'=>$a->created_at??null,'updated_at'=>$a->updated_at??null])->all();
        $crmContext=['lead'=>['stage_id'=>(int)$lead->lead_pipeline_stage_id,'title'=>$lead->title??null,'description'=>$lead->description??null,'status'=>$lead->status??null,'user_id'=>$lead->user_id??null,'updated_at'=>$lead->updated_at??null],'activities'=>$activityContext];
        if(strlen(self::canonical($crmContext))>30000)throw new \DomainException('crm_context_too_large');
        $authority='verified_inbound';
        if (!$in) {
            // Form-only is valid only for the exact initial, cutover-provisioned
            // control. Absence of a client message alone is not send authority.
            $cut=DB::table('aidos_native_cutover_state')->where('direction','consulting')->where('phase','active')->whereNotNull('completed_at')->lockForUpdate()->first();
            if ((int)$ctrl->revision!==0 || $ctrl->no_reply_source_id!==null || $ctrl->no_reply_owner_message_id!==null || !$cut || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$cut->coverage_sha256) || !hash_equals((string)$ctrl->authority_digest,hash('sha256',$cut->coverage_sha256.':'.$f->intake_identity.':'.$f->phone)))throw new \DomainException('fresh_form_authority_unverified');
            $authority='verified_fresh_form';
        }
        $appointment=DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists() || self::linkedActivities((int)$lead->id,(int)$lead->person_id)->whereIn('a.type',['call','meeting'])->where('a.is_done',0)->lockForUpdate()->exists();
        if (DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists())throw new \DomainException('attempt_guard');
        if ((int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0)!==(int)$f->manual_touch)throw new \DomainException('manual_touch');
        return ['lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'first_contact_id'=>(int)$f->id,'intake_identity'=>$f->intake_identity,'direction'=>'consulting','phone'=>$f->phone,'quiz'=>$quizzes[0],'crm_context'=>$crmContext,'receipt_provider_id'=>$core,'receipt_delivery_status'=>$m->delivery_status,'receipt_body'=>$m->body,'receipt_sha256'=>hash('sha256',$m->body),'receipt_at'=>$at->format('Y-m-d\TH:i:s\Z'),'receipt_message_id'=>(int)$m->id,'inbound'=>$in,'authority_kind'=>$authority,'control_revision'=>(int)$ctrl->revision,'stop_or_hold'=>(bool)$ctrl->stop_or_hold || $ctrl->no_reply_source_id!==null || $ctrl->no_reply_owner_message_id!==null,'ingress_pending'=>(bool)$ctrl->ingress_pending || $unprocessed,'active_appointment'=>$appointment,'other_unresolved'=>false,'latest_message_id'=>(int)$messages->last()->id];
    }
    /** Only exact locally known outbox receipts can be looked up; no CRM enumeration. */
    public function source(array $e): array {
        $fields=['action','after','intake_identity','intake_fingerprint','intake_receipt'];
        if(array_diff($fields,array_keys($e)) || array_diff(array_keys($e),$fields) || $e['action']!=='consulting_policy_source' || $e['after']!==$this->cutoff()->format('Y-m-d\TH:i:s\Z'))throw new \DomainException('invalid_request');
        foreach(['intake_identity','intake_fingerprint'] as $key)if(!is_string($e[$key]) || !preg_match('/\A[a-f0-9]{64}\z/',$e[$key]))throw new \DomainException('invalid_source');
        if(!is_string($e['intake_receipt']) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/',$e['intake_receipt']))throw new \DomainException('invalid_receipt');
        $f=DB::table('aidos_native_first_contacts')->where('direction','consulting')->where('state','sent')->where('intake_identity',$e['intake_identity'])->where('intake_fingerprint',$e['intake_fingerprint'])->where('intake_receipt',$e['intake_receipt'])->where('created_at','>=',$this->cutoff()->format('Y-m-d H:i:s'))->first();
        if(!$f || (config('aidos_native_flow.decision_from') && $f->created_at >= config('aidos_native_flow.decision_from')))return ['status'=>'empty'];
        try {$s=DB::transaction(fn()=>$this->snapshot((int)$f->id),1);if(DB::table('aidos_native_campaigns')->where('lead_id',$s['lead_id'])->exists())return ['status'=>'empty'];return ['status'=>'ok','source'=>$s];}catch(\DomainException $x){return ['status'=>'empty'];}
    }

    /** Execute exactly one Aidos scheduling command on the unchanged snapshot. */
    public function execute(array $command): array
    {
        if (($command['action'] ?? null) !== 'schedule_consulting_30_20'
            || !is_int($command['first_contact_id'] ?? null)
            || !is_string($command['snapshot_sha256'] ?? null)) throw new \DomainException('invalid_command');
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($command) {
            if (file_exists(config_path('.aidos-native-cutover-hold')) || config('aidos_native_flow.staging') || !config('aidos_native_flow.enabled')) {
                return ['status'=>'paused'];
            }
            $key='consulting-short:'.$command['first_contact_id'];
            $fingerprint=hash('sha256',self::canonical($command));
            $prior=DB::table('aidos_native_control_receipts')->where('event_id',$key)->lockForUpdate()->first();
            if ($prior) return ['status'=>hash_equals($prior->fingerprint,$fingerprint)?'already_registered':'context_changed'];
            $source=$this->snapshot($command['first_contact_id']);
            if ($source['stop_or_hold'] || $source['ingress_pending'] || $source['active_appointment']) return ['status'=>'paused'];
            if (!hash_equals(hash('sha256',self::canonical($source)),$command['snapshot_sha256'])) return ['status'=>'context_changed'];
            $status=app(NativeFlowRegistration::class)->scheduleConsultingFirstContact($command);
            if ($status==='registered') {
                $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$source['lead_id'])->lockForUpdate()->first();
                if (!$campaign) throw new \RuntimeException('missing campaign');
                foreach ([$key,'consulting-short-campaign:'.$campaign->id] as $eventId) {
                    DB::table('aidos_native_control_receipts')->insert(['event_id'=>$eventId,'fingerprint'=>$fingerprint,
                        'lead_id'=>$source['lead_id'],'revision'=>$source['control_revision'],'created_at'=>now('UTC')]);
                }
            }
            return ['status'=>$status];
        }));
    }

    public static function prospective(object $lead): bool {
        $cut=config('aidos_native_flow.decision_from');
        if (!$cut) return false;
        $local=(new \DateTimeImmutable($cut,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(config('app.timezone','UTC')))->format('Y-m-d H:i:s');
        if (($lead->created_at??'') >= $local) return true;
        return DB::table('aidos_intake_guards')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)->whereNotNull('receipt_id')->where('created_at','>=',$local)->exists();
    }

    /** Select prospective timed origins. Never infer a new origin from a recent reply. */
    public function decisionCandidates(): array {
        $cut=config('aidos_native_flow.decision_from');
        if (!$cut || file_exists(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))) return [];
        return DB::table('aidos_native_first_message_origins as o')->where('o.state','pending')
            ->where('o.source_at','>=',max($cut,now('UTC')->subMinutes(30)->format('Y-m-d H:i:s')))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('aidos_native_campaigns as c')->whereColumn('c.lead_id','o.lead_id'))
            ->orderBy('o.source_at')->pluck('o.id')->map(fn($id)=>(int)$id)->all();
    }

    private function originContext(int $id): ?array {
        $cut=config('aidos_native_flow.decision_from');
        if (!$cut || file_exists(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold'))) || !config('aidos_native_flow.enabled') || config('aidos_native_flow.staging')) return null;
        $o=DB::table('aidos_native_first_message_origins')->where('id',$id)->where('state','pending')->where('source_at','>=',$cut)->lockForUpdate()->first();
        if (!$o || DB::table('aidos_native_campaigns')->where('lead_id',$o->lead_id)->lockForUpdate()->exists()) return null;
        $at=new \DateTimeImmutable($o->source_at,new \DateTimeZone('UTC'));
        if ($at>now('UTC')->toDateTimeImmutable() || NativeFlowSchedule::firstDue($at)<=now('UTC')->toDateTimeImmutable()) return null;
        $l=DB::table('leads')->where('id',$o->lead_id)->whereNull('closed_at')->lockForUpdate()->first();
        if (!$l) return null;
        $direction=match ((int)$l->lead_pipeline_id) {2=>'consulting',4=>'investment',default=>null};
        if (!$direction) return null;
        $map=NativeFlowSchedule::PIPELINES[$direction];
        if (!in_array((int)$l->lead_pipeline_stage_id,[$map['new'],$map['chat']],true)) return null;
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$o->conversation_id)->where('lead_id',$l->id)->where('person_id',$l->person_id)->where('session_name','default')->lockForUpdate()->first();
        if (!$chat || !preg_match('/^7[0-9]{10}$/D',$chat->canonical_phone)) return null;
        if (!self::prospective($l)) return null;
        $c=DB::table('aidos_native_contact_controls')->where('lead_id',$l->id)->where('conversation_id',$chat->id)->lockForUpdate()->first();
        if (!$c || $c->stop_or_hold || $c->ingress_pending || $c->no_reply_source_id || $c->no_reply_owner_message_id ||
            !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$c->authority_digest)) return null;
        if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->lockForUpdate()->exists() ||
            DB::table('aidos_native_ingress')->where('lead_id',$l->id)->where(fn($q)=>$q->where('stop',1)->orWhere('state','pending'))->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->whereIn('state',['preparing','sending','submitted','uncertain'])->lockForUpdate()->exists() ||
            DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()) return null;
        $links=DB::table('aidos_sender_links')->where('inactive_by_adapter',0)->where(fn($q)=>$q->where('canonical_phone',$chat->canonical_phone)->orWhere('person_id',$l->person_id)->orWhere('lead_id',$l->id))->lockForUpdate()->get();
        if ($links->isEmpty() || ($direction==='investment' && $links->count()!==1)) return null;
        foreach ($links as $link) if ((int)$link->lead_id!==(int)$l->id || (int)$link->person_id!==(int)$l->person_id || $link->canonical_phone!==$chat->canonical_phone) return null;
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->orderBy('occurred_at')->orderBy('id')->limit(51)->lockForUpdate()->get(['id','direction','body','provider_message_id','delivery_status','occurred_at']);
        $first=$messages->first();
        if (!$first || $messages->count()>50 || (int)$first->id!==(int)$o->message_id || $first->provider_message_id!==$o->provider_id || $first->direction!==$o->source_side || !hash_equals($o->body_sha256,hash('sha256',(string)$first->body))) return null;
        foreach ($messages as $m) if (!$m->occurred_at || !in_array($m->delivery_status,$m->direction==='inbound'?['received']:['sent','delivered','read','played'],true)) return null;
        foreach ($messages as $m) {
            if ($m->direction!=='inbound') continue;
            $digest=hash('sha256',(string)$m->body);
            if (!DB::table('aidos_native_ingress')->where('conversation_id',$chat->id)->where('lead_id',$l->id)
                ->where('message_id',$m->id)->where('state','processed')->where('stop',0)
                ->where('body_sha256',$digest)->where('processed_sha256',$digest)->whereNotNull('processed_at')->lockForUpdate()->exists()) return null;
        }
        $notes=self::linkedActivities($l->id,$l->person_id)->orderBy('a.id')->limit(101)->lockForUpdate()->get(['a.id','a.type','a.title','a.comment','a.additional','a.is_done','a.updated_at']);
        if ($notes->count()>100) return null;
        $appointment=DB::table('aidos_native_appointments')->where('lead_id',$l->id)->where('state','active')->lockForUpdate()->exists() || $notes->contains(fn($n)=>in_array($n->type,['call','meeting'],true) && !$n->is_done);
        $s=['origin_id'=>$id,'lead_id'=>(int)$l->id,'direction'=>$direction,'stage'=>(int)$l->lead_pipeline_stage_id,'lead_title'=>$l->title??null,'description'=>$l->description??null,'phone'=>$chat->canonical_phone,'conversation_id'=>(int)$chat->id,'message_id'=>(int)$first->id,'revision'=>(int)$c->revision,'active_appointment'=>$appointment,'first_at'=>$at->format(DATE_ATOM),'receipt_at'=>(new \DateTimeImmutable($messages->last()->occurred_at,new \DateTimeZone(config('app.timezone','UTC'))))->format(DATE_ATOM),'first_reminder'=>NativeFlowSchedule::TEXTS[$direction][0],'messages'=>$messages->all(),'activities'=>$notes->all()];
        if (strlen(self::canonical($s))>64000) return null;
        return $s;
    }

    public function decisionSource(array $input): array {
        if (!is_int($input['origin_id']??null)) return [];
        return DB::transaction(function()use($input){
            $s=$this->originContext($input['origin_id']);
            return $s ? ['source'=>$s,'fingerprint'=>hash('sha256',self::canonical($s))] : [];
        });
    }

    public function decisionApply(array $input): array {
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function()use($input){
            $id=$input['origin_id']??null;$fingerprint=$input['fingerprint']??null;
            if (!is_int($id) || !is_string($fingerprint)) return ['status'=>'invalid'];
            $key='aidos-short-origin:'.$id;
            $prior=DB::table('aidos_native_control_receipts')->where('event_id',$key)->lockForUpdate()->first();
            if ($prior) return ['status'=>hash_equals($prior->fingerprint,$fingerprint)?'already_registered':'context_changed'];
            $s=$this->originContext($id);
            if (!$s || $s['active_appointment'] || !hash_equals(hash('sha256',self::canonical($s)),$fingerprint)) return ['status'=>'context_changed'];
            $m=$s['messages'][0];
            $e=['account'=>'default','phone'=>$s['phone'],'business_direction'=>$s['direction'],'direction'=>$m->direction,'delivery_status'=>$m->direction==='inbound'?'received':'confirmed','body'=>$m->body,'provider_message_id'=>$m->provider_message_id,'occurred_at'=>$s['first_at']];
            $result=app(NativeFlowRegistration::class)->scheduleFromAidos($e,$s['conversation_id'],$s['message_id'],$m->direction);
            if ($result==='registered') {
                $cid=DB::table('aidos_native_campaigns')->where('lead_id',$s['lead_id'])->value('id');
                foreach ([$key,'aidos-short-campaign:'.$cid] as $k) DB::table('aidos_native_control_receipts')->insert(['event_id'=>$k,'fingerprint'=>$fingerprint,'lead_id'=>$s['lead_id'],'revision'=>$s['revision'],'created_at'=>now('UTC')]);
            }
            return ['status'=>$result];
        }));
    }
}
