<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Only the signed Aidos input that verified the actual owner source calls this. */
final class NativeFlowOwnerActions
{
    /** Serialize a deliberate CRM stage edit with the native sender and stop only superseded waiting work. */
    public function manualStage(int $leadId, callable $effect): mixed
    {
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($leadId,$effect) {
            $before=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
            if (!$before) throw new \DomainException('lead_missing');
            DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->lockForUpdate()->first();
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->lockForUpdate()->first();
            // Snapshot prior work so a newly created no-show invitation survives this transition.
            $priorJobs=DB::table('aidos_native_jobs')->where('lead_id',$leadId)->where('state','waiting')->lockForUpdate()->pluck('id')->all();
            $priorRobots=DB::table('aidos_robot_runs')->where('lead_id',$leadId)->where('state','waiting')->lockForUpdate()->pluck('id')->all();
            $priorAppointments=DB::table('aidos_native_appointments')->where('lead_id',$leadId)
                ->where('state','active')->lockForUpdate()->pluck('activity_id')->all();
            $result=$effect();
            $after=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
            if (!$after) throw new \DomainException('lead_missing');
            if ((int)$before->lead_pipeline_stage_id!==(int)$after->lead_pipeline_stage_id || (int)$before->lead_pipeline_id!==(int)$after->lead_pipeline_id || $before->closed_at!==$after->closed_at) {
                if ($campaign && $campaign->state==='waiting') DB::table('aidos_native_campaigns')->where('id',$campaign->id)->where('state','waiting')->update(['state'=>'stopped','updated_at'=>now('UTC')]);
                $appointments=app(NativeFlowAppointments::class);
                $scheduled=$appointments->isScheduledLead($after);
                if (!$scheduled) {
                    $activities=DB::table('aidos_manual_appointment_sync')->where('lead_id',$leadId)
                        ->where('state','!=','cancelled')->lockForUpdate()->pluck('activity_id')->all();
                    DB::table('aidos_manual_appointment_sync')->whereIn('activity_id',$activities)
                        ->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                    DB::table('aidos_native_calendar_edits')->whereIn('activity_id',$activities)
                        ->where('state','waiting')->update(['state'=>'superseded','updated_at'=>now('UTC')]);
                }
                $waiting=DB::table('aidos_native_jobs')->whereIn('id',$priorJobs)->where('state','waiting');
                if ($scheduled && (int)$before->lead_pipeline_id===(int)$after->lead_pipeline_id && $priorAppointments) {
                    $waiting->where(fn($q)=>$q->whereNull('activity_id')->orWhereNotIn('activity_id',$priorAppointments));
                } else {
                    foreach ($priorAppointments as $activityId) {
                        $appointments->cancel((int)$activityId);
                    }
                }
                $waiting->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                DB::table('aidos_robot_runs')->whereIn('id',$priorRobots)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Этап изменён','updated_at'=>now('UTC')]);
                if ($scheduled && config('aidos_native_flow.enabled',false) === true && config('aidos_native_flow.staging',false) !== true) {
                    $appointments->scheduleFromCrm($after);
                }
                if ($after->closed_at===null && in_array((int)$after->lead_pipeline_id,[2,4],true)) {
                    app(NativeFlowRegistration::class)->onChatStageEntry($after, now('UTC')->toDateTimeImmutable());
                    app(NativeStageRobots::class)->observe($leadId,true);
                }
            }
            return $result;
        },1),3);
    }

    public function apply(array $e): array
    {
        foreach (['event_id','action','account','lead_id','conversation_id','message_id','message_sha256','expected_revision','expected_touch','expected_stage','owner_actor','owner_message_id','owner_text_sha256','owner_session'] as $k) if (!array_key_exists($k,$e)) throw new \DomainException('missing_owner_source');
        if (!is_string($e['event_id']) || !preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/',$e['event_id']) || !in_array($e['action'],['appointment_agreed','owner_reschedule','due_edit','no_show'],true) ||
            $e['account']!=='default' || $e['owner_actor']!==Tenant::value('actor') || !in_array($e['owner_session'],[('agent:aidos-owner:telegram:direct:'.Tenant::value('actor')),('agent:orchestrator:telegram:direct:'.Tenant::value('actor'))],true) ||
            !is_string($e['owner_message_id']) || !preg_match('/\A[1-9][0-9]{0,19}\z/',$e['owner_message_id']) || !preg_match('/\A[a-f0-9]{64}\z/',(string)$e['owner_text_sha256']) || !preg_match('/\A[a-f0-9]{64}\z/',(string)$e['message_sha256'])) throw new \DomainException('invalid_owner_source');
        foreach (['lead_id','conversation_id','message_id','expected_revision','expected_touch','expected_stage'] as $k) if (!is_int($e[$k]) || $e[$k]<0) throw new \DomainException('invalid_binding');
        $stable=$e;unset($stable['expected_revision'],$stable['expected_touch'],$stable['expected_stage']);$fingerprint=hash('sha256',AidosWire::canonical((object)$stable));
        return DB::transaction(function () use($e,$fingerprint) {
            $prior=DB::table('aidos_native_owner_actions')->where('event_id',$e['event_id'])->lockForUpdate()->first();
            if ($prior) { if (!hash_equals($prior->fingerprint,$fingerprint)) throw new \DomainException('owner_event_conflict'); return json_decode($prior->result,true,32,JSON_THROW_ON_ERROR); }
            $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$e['conversation_id'])->where('lead_id',$e['lead_id'])->where('session_name',$e['account'])->lockForUpdate()->first();
            $source=DB::table('owner_whatsapp_messages')->where('id',$e['message_id'])->where('conversation_id',$e['conversation_id'])->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$e['lead_id'])->lockForUpdate()->first();
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$e['lead_id'])->orderByDesc('id')->lockForUpdate()->value('id')??0);
            if (!$lead || !$chat || !$source || !$control || $lead->closed_at!==null || (int)$lead->person_id!==(int)$chat->person_id || (int)$control->conversation_id!==$e['conversation_id'] ||
                (int)$control->revision!==$e['expected_revision'] || $touch!==$e['expected_touch'] || (int)$lead->lead_pipeline_stage_id!==$e['expected_stage'] || !hash_equals(hash('sha256',$source->body),$e['message_sha256'])) throw new \DomainException('owner_binding_changed');
            if (array_key_exists('expected_person_id',$e) || array_key_exists('expected_person_name',$e)) {
                if (!is_int($e['expected_person_id']??null) || !is_string($e['expected_person_name']??null) || (int)$lead->person_id!==$e['expected_person_id']) throw new \DomainException('person_binding_changed');
                $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
                if (!$person || !hash_equals((string)$person->name,$e['expected_person_name'])) throw new \DomainException('person_binding_changed');
                $matches=app(NativeFlowControlEvents::class)->lookupAppointmentName(['names'=>$e['expected_name_variants']??null])['matches'];
                if (count($matches)!==1 || (int)$matches[0]['person_id']!==(int)$lead->person_id || $matches[0]['phone']!=='+' . $chat->canonical_phone) throw new \DomainException('person_ambiguous_or_changed');
                $activity=$e['activity_id']??null; $revision=$e['appointment_revision']??null;
                if (!is_int($activity) || !is_int($revision)) throw new \DomainException('appointment_binding_changed');
                $active=DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->get();
                if ($active->count()!==1 || (int)$active[0]->activity_id!==$activity || (int)$active[0]->revision!==$revision) throw new \DomainException('appointment_binding_changed');
                if (app(NativeFlowAppointments::class)->boundConversation($active[0])!==(int)$chat->id) throw new \DomainException('appointment_conversation_ambiguous');
            }
            $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
            if ($e['action']==='due_edit') {
                $due=$this->exactTime($e['due_at']??null);
                if (!app(NativeFlowDueEdit::class)->byVerifiedOwner((int)$lead->id,$due,$now)) throw new \DomainException('due_edit_blocked');
                $result=['status'=>'due_updated'];
            } elseif ($e['action']==='no_show') {
                if (!is_int($e['activity_id']??null) || !app(NativeFlowAppointments::class)->markMissedByVerifiedOwner($e['activity_id'],(int)$chat->id,$now)) throw new \DomainException('no_show_blocked');
                $result=['status'=>'no_show_recorded'];
            } else {
                $ownerReschedule=$e['action']==='owner_reschedule';
                if (!$ownerReschedule && $source->direction!=='inbound') throw new \DomainException('client_agreement_source_required');
                if ($ownerReschedule && (!isset($active) || $active->count()!==1)) throw new \DomainException('appointment_binding_changed');
                $start=$this->exactTime($e['starts_at']??null);$type=$ownerReschedule?$active[0]->event_type:($e['event_type']??null);$location=$ownerReschedule?$active[0]->location:($e['location']??null);
                if ($start<=$now || !in_array($type,['call','meeting'],true) || ($location!==null && (!is_string($location)||strlen($location)>1000))) throw new \DomainException('exact_agreement_required');
                $direction=(int)$lead->lead_pipeline_id===4?'investment':((int)$lead->lead_pipeline_id===2?'consulting':'');$map=NativeFlowSchedule::PIPELINES[$direction]??null;
                $noShow=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','aidos_no_show')->lockForUpdate()->get();
                $rebooking=!$ownerReschedule && ($e['appointment_intent']??null)==='new' && $noShow->count()===1 && (int)$noShow[0]->id===(int)$lead->lead_pipeline_stage_id;
                if (!$map || (!$rebooking && !in_array((int)$lead->lead_pipeline_stage_id,[$map['new'],$map['chat'],$map['lost1'],$map['lost2'],$map['manual'],$map['meeting']],true))) throw new \DomainException('stage_excluded');
                $intent=$ownerReschedule?'reschedule':($e['appointment_intent']??null);
                if (!in_array($intent,['new','reschedule'],true)) throw new \DomainException('appointment_intent_required');
                $active=DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->get();
                if ($active->count()>1) throw new \DomainException('appointment_ambiguous');
                $activityId=$e['activity_id']??null;
                if ($intent==='new' && ($active->count()!==0 || $activityId!==null)) throw new \DomainException('appointment_binding_changed');
                if ($intent==='reschedule') {
                    $a=$active->first();$revision=$e['appointment_revision']??null;
                    if (!$a || !is_int($activityId) || !is_int($revision) || (int)$a->activity_id!==$activityId || (int)$a->revision!==$revision) throw new \DomainException('appointment_binding_changed');
                    if (app(NativeFlowAppointments::class)->boundConversation($a)!==(int)$chat->id) throw new \DomainException('appointment_conversation_ambiguous');
                }
                $local=$start->setTimezone(new \DateTimeZone(config('app.timezone','Asia/Almaty')))->format('Y-m-d H:i:s');
                if ($activityId===null) {
                    $activityId=DB::table('activities')->insertGetId(['title'=>$type==='call'?'Согласованный созвон':'Согласованная встреча','type'=>$type,'schedule_from'=>$local,'schedule_to'=>$start->modify('+1 hour')->setTimezone(new \DateTimeZone(config('app.timezone','Asia/Almaty')))->format('Y-m-d H:i:s'),'location'=>$location,'is_done'=>0,'user_id'=>$lead->user_id,'created_at'=>now(),'updated_at'=>now()]);
                    DB::table('lead_activities')->insert(['lead_id'=>$lead->id,'activity_id'=>$activityId]);DB::table('person_activities')->insert(['person_id'=>$lead->person_id,'activity_id'=>$activityId]);
                } elseif (!is_int($activityId) || !DB::table('lead_activities')->where('lead_id',$lead->id)->where('activity_id',$activityId)->exists()) throw new \DomainException('activity_unverified');
                else DB::table('activities')->where('id',$activityId)->update(['schedule_from'=>$local,'type'=>$type,'location'=>$location,'updated_at'=>now()]);
                if ((int)$lead->lead_pipeline_stage_id!==$map['meeting']) app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>$map['meeting']],$lead->id,['lead_pipeline_stage_id']);
                // Register the first calendar snapshot BEFORE agree creates reminder identities.
                // A later identical card save is now an idempotent no-op.
                if ($intent==='new' && auth()->guard('user')->check()) {
                    app(NativeFlowAppointments::class)->scheduleFromCrm(DB::table('leads')->find($lead->id), (int)$activityId);
                }
                $revision=app(NativeFlowAppointments::class)->agree((int)$lead->id,(int)$chat->id,(int)$activityId,$type,$start,$location,$fingerprint,$now);
                if ($rebooking) DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('kind','no_show')->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                $result=['status'=>$ownerReschedule?'owner_rescheduled':'appointment_agreed','activity_id'=>(int)$activityId,'revision'=>$revision];
            }
            DB::table('aidos_native_owner_actions')->insert(['event_id'=>$e['event_id'],'lead_id'=>$lead->id,'conversation_id'=>$chat->id,'source_message_id'=>$source->id,'owner_message_id'=>$e['owner_message_id'],'owner_text_sha256'=>$e['owner_text_sha256'],'action'=>$e['action'],'fingerprint'=>$fingerprint,'result'=>json_encode($result,JSON_THROW_ON_ERROR),'created_at'=>now('UTC')]);
            return $result;
        },1);
    }
    /**
     * Terminal duplicate recovery is an owner-authorized CRM stage operation,
     * not authority to contact a person. Only the privileged local admin
     * command, after verifying native Telegram history, calls this method.
     */
    private const TERMINAL_DUPLICATE_PREFIX = '43604ada';

    public function scheduleTerminalDuplicate(array $e): array
    {
        foreach (['lead_id','conversation_id','anchor_id','duplicate_id','manual_touch','control_revision'] as $key) {
            if (!is_int($e[$key]??null) || $e[$key]<0) throw new \DomainException('invalid_binding');
        }
        foreach (['owner_proof','phone_hash','anchor_sha256'] as $key) {
            if (!is_string($e[$key]??null) || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',$e[$key])) throw new \DomainException('invalid_proof');
        }
        if (config('aidos_native_flow.enabled')!==true || config('aidos_native_flow.staging')===true ||
            @lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false) throw new \DomainException('flow_paused');
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function() use($e) {
            $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$e['conversation_id'])->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$e['lead_id'])->lockForUpdate()->first();
            $direction=match ((int)($lead->lead_pipeline_id??0)) {2=>'consulting',4=>'investment',default=>null};
            $map=NativeFlowSchedule::PIPELINES[$direction]??null;
            if (!$lead || !$map || (int)$lead->lead_pipeline_stage_id!==$map['lost2'] ||
                !$chat || !hash_equals($e['phone_hash'],hash('sha256',(string)$chat->canonical_phone)) ||
                !$control || (int)$control->revision!==$e['control_revision']) throw new \DomainException('contact_or_stage_changed');
            $anchor=DB::table('owner_whatsapp_messages')->where('id',$e['anchor_id'])->where('conversation_id',$chat->id)->lockForUpdate()->first();
            $duplicate=DB::table('owner_whatsapp_messages')->where('id',$e['duplicate_id'])->where('conversation_id',$chat->id)->lockForUpdate()->first();
            $body=NativeFlowSchedule::body($direction,4,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
            if (!$anchor || !$anchor->occurred_at || !$duplicate || !hash_equals($e['anchor_sha256'],hash('sha256',(string)$anchor->body))) throw new \DomainException('receipt_changed');
            $at=\Carbon\CarbonImmutable::parse($anchor->occurred_at,config('app.timezone','Asia/Almaty'))->utc();
            $due=NativeFlowSchedule::nextDue($direction,3,$at,$at,$at)->setTimezone(new \DateTimeZone('UTC'));
            if ($due <= now('UTC') || !NativeFlowApply::stageSkipCutoff()) throw new \DomainException('deadline_missed_or_disabled');
            $generation=self::TERMINAL_DUPLICATE_PREFIX.substr(hash('sha256',implode(':',['owner-terminal-duplicate/1',
                $e['owner_proof'],$lead->id,$chat->id,$anchor->id,$duplicate->id,$due->format(DATE_ATOM)])),0,56);
            $marker='owner-terminal-duplicate:'.$generation;
            $prior=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
            if ($prior) {
                $job=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($prior,4))->first();
                if ($prior->source_event_sha256===$generation && $job && self::terminalDuplicateMarker($job)) return ['status'=>'existing','campaign_id'=>(int)$prior->id,'job_id'=>(int)$job->id,'due_at'=>$job->due_at,'mode'=>'stage_only'];
                throw new \DomainException('existing_campaign_preserved');
            }
            if (DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('kind','campaign')->lockForUpdate()->exists()) throw new \DomainException('historical_campaign_preserved');
            $now=now('UTC')->format('Y-m-d H:i:s');
            $values=['lead_id'=>(int)$lead->id,'conversation_id'=>(int)$chat->id,'direction'=>$direction,'source_provider_id'=>$anchor->provider_message_id,
                'source_sha256'=>$e['anchor_sha256'],'source_event_sha256'=>$generation,'greeting_at'=>$at->format('Y-m-d H:i:s'),
                'next_step'=>4,'due_at'=>$due->format('Y-m-d H:i:s'),'manual_touch'=>$e['manual_touch'],'expected_stage'=>$map['lost2'],
                'state'=>'waiting','created_at'=>$now,'updated_at'=>$now];
            $campaign=(object)$values;
            if (!self::terminalDuplicateEligible($campaign,$lead,$chat,$control,$anchor,$duplicate,$body)) throw new \DomainException('receipt_or_control_guard');
            $campaign->id=DB::table('aidos_native_campaigns')->insertGetId($values);
            $job=(object)['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>NativeFlowSchedule::jobIdentity($campaign,4),
                'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$campaign->due_at,'body'=>$body,'body_sha256'=>hash('sha256',$body),
                'state'=>'waiting','created_at'=>$now,'updated_at'=>$now];
            $job->id=DB::table('aidos_native_jobs')->insertGetId((array)$job);
            DB::table('aidos_native_control_receipts')->insert(['event_id'=>$marker,'fingerprint'=>self::terminalDuplicateFingerprint($campaign,$job,$anchor,$duplicate),
                'lead_id'=>$lead->id,'revision'=>$control->revision,'created_at'=>$now]);
            return ['status'=>'scheduled','campaign_id'=>$campaign->id,'job_id'=>$job->id,'due_at'=>$campaign->due_at,'mode'=>'stage_only'];
        },1),3);
    }

    /** A reserved generation is never eligible for transport, even without its receipt. */
    public static function isTerminalDuplicate(object $job): bool
    {
        return $job->kind==='campaign' && is_string($job->event_sha256??null) &&
            str_starts_with($job->event_sha256,self::TERMINAL_DUPLICATE_PREFIX);
    }

    /** Marker lookup never grants permission to dispatch. */
    public static function terminalDuplicateMarker(object $job): ?object
    {
        if (!self::isTerminalDuplicate($job)) return null;
        return DB::table('aidos_native_control_receipts')->where('event_id','owner-terminal-duplicate:'.$job->event_sha256)->lockForUpdate()->first();
    }

    private static function terminalDuplicateFingerprint(object $campaign, object $job, object $anchor, object $duplicate): string
    {
        return hash('sha256',AidosWire::canonical((object)[
            'identity'=>$job->identity,'lead'=>(int)$campaign->lead_id,'chat'=>(int)$campaign->conversation_id,
            'due'=>$job->due_at,'body'=>$job->body_sha256,'touch'=>(int)$campaign->manual_touch,
            'anchor'=>(int)$anchor->id,'anchor_provider'=>$anchor->provider_message_id,'anchor_hash'=>hash('sha256',$anchor->body),
            'duplicate'=>(int)$duplicate->id,'duplicate_provider'=>$duplicate->provider_message_id,
        ]));
    }

    public static function canApplyTerminalDuplicate(object $mark, object $campaign, object $job, object $lead, object $control): bool
    {
        if ((int)$campaign->next_step!==4 || (int)$mark->lead_id!==(int)$lead->id ||
            $mark->event_id!=='owner-terminal-duplicate:'.$campaign->source_event_sha256 || !NativeFlowSchedule::currentJob($campaign,$job) ||
            !NativeFlowApply::dailyStageJob($campaign,$job) || !hash_equals($job->body_sha256,hash('sha256',$job->body)) ||
            $job->provider_id || $job->confirmed_at || $job->due_at>now('UTC')->format('Y-m-d H:i:s') ||
            \Carbon\CarbonImmutable::parse($job->due_at,'UTC')->setTimezone('Asia/Almaty')->format('Y-m-d')!==now('Asia/Almaty')->format('Y-m-d')) return false;
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
        $anchor=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('provider_message_id',$campaign->source_provider_id)->lockForUpdate()->first();
        $matches=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('direction','outbound')
            ->whereIn('delivery_status',['delivered','read','played'])->where('body',$job->body)->lockForUpdate()->get();
        return $chat && $anchor && $matches->contains(fn($duplicate)=>
            hash_equals($mark->fingerprint,self::terminalDuplicateFingerprint($campaign,$job,$anchor,$duplicate)) &&
            self::terminalDuplicateEligible($campaign,$lead,$chat,$control,$anchor,$duplicate,$job->body,$job->id));
    }

    private static function terminalDuplicateEligible(object $campaign, object $lead, object $chat, object $control, object $anchor, object $duplicate, string $body, ?int $ownJob=null): bool
    {
        $map=NativeFlowSchedule::PIPELINES[$campaign->direction];
        $phone=(string)$chat->canonical_phone;
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
        if ($lead->closed_at!==null || (int)$lead->lead_pipeline_stage_id!==$map['lost2'] ||
            (int)$lead->lead_pipeline_id!==($campaign->direction==='investment'?4:2) ||
            $touch!==(int)$campaign->manual_touch || (int)$chat->lead_id!==(int)$lead->id ||
            (int)$chat->person_id!==(int)$lead->person_id || $chat->session_name!=='default' ||
            (int)$control->conversation_id!==(int)$chat->id || $control->stop_or_hold || $control->ingress_pending ||
            $control->no_reply_source_id!==null || $control->no_reply_owner_message_id!==null ||
            !preg_match('/\A7[0-9]{10}\z/',$phone) || PhoneIdentityCoordinator::matchingPersonIds($phone)!==[(int)$lead->person_id]) return false;
        if (!NativeFlowSchedule::validBody($campaign->direction,4,$body) || $duplicate->body!==$body ||
            !$anchor->occurred_at || !$duplicate->occurred_at || $duplicate->occurred_at>=$anchor->occurred_at ||
            $anchor->provider_message_id!==$campaign->source_provider_id || !hash_equals($campaign->source_sha256,hash('sha256',$anchor->body))) return false;
        foreach ([$anchor,$duplicate] as $receipt) {
            if ($receipt->direction!=='outbound' || !in_array($receipt->delivery_status,['delivered','read','played'],true) ||
                !preg_match('/\A[a-fA-F0-9]{12,128}\z/',AidosWhatsAppTranscript::providerCore($receipt->provider_message_id))) return false;
        }
        $attempts=DB::table('aidos_native_outbound_attempts')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)
            ->where('provider_id',AidosWhatsAppTranscript::providerCore($anchor->provider_message_id))->where('state','sent')->lockForUpdate()->get();
        if ($attempts->count()!==1 || !hash_equals($campaign->source_sha256,$attempts[0]->body_sha256)) return false;
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if ($links->isEmpty() || $links->contains(fn($l)=>(int)$l->lead_id!==(int)$lead->id || (int)$l->person_id!==(int)$lead->person_id)) return false;
        $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$phone)->where('session_name','default')->lockForUpdate()->pluck('id');
        if ($aliases->count()!==1 || (int)$aliases[0]!==(int)$chat->id) return false;
        if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists() ||
            DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists() ||
            DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists() ||
            DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->whereIn('state',['preparing','sending','submitted','uncertain'])->lockForUpdate()->exists() ||
            DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->where('stage_id',$lead->lead_pipeline_stage_id)->whereIn('state',['waiting','cancelled','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() ||
            DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->when($ownJob,fn($q)=>$q->where('id','!=',$ownJob))->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()) return false;
        return !DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','!=',$anchor->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$anchor->occurred_at))->lockForUpdate()->exists();
    }

    private const INDEPENDENT_DAILY_PREFIX = '897a12f4';
    private const REVIEWED_DAILY_PREFIX = '43604adc';


    /**
     * Enrol only the next reviewed day step, from an authenticated owner source.
     * No old job is reopened; a separate stopped campaign is not overwritten.
     */
    public static function verifyManualRecovery(array $payload, string $signature): bool
    {
        $proof = base64_decode($signature, true);
        return $proof !== false && strlen($proof) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($proof, "asm-owner-reviewed-manual/1\n".AidosWire::canonical(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false, 16, JSON_THROW_ON_ERROR)),
                hex2bin(Tenant::value('daily_key')));
    }

    public function scheduleReviewedDailyStep(array $e, string $signature): array
    {
        $proof=base64_decode($signature,true);
        $independent=array_key_exists('independent_followup',$e);
        $domain=$independent?'asm-owner-independent-daily/1':'asm-owner-reviewed-daily/1';
        // Bind nested proof keys; the older scalar-only envelope stays compatible.
        $wire=$independent?json_decode(json_encode($e,JSON_THROW_ON_ERROR),false,16,JSON_THROW_ON_ERROR):(object)$e;
        if ($proof===false || strlen($proof)!==SODIUM_CRYPTO_SIGN_BYTES ||
            !sodium_crypto_sign_verify_detached($proof,$domain."\n".AidosWire::canonical($wire),hex2bin(Tenant::value('daily_key'))))
            throw new \DomainException('owner_signature_invalid');
        foreach (['lead_id','conversation_id','anchor_id','owner_at','review_at','manual_touch','control_revision','old_campaign','step'] as $key) {
            if (!is_int($e[$key]??null) || $e[$key]<0) throw new \DomainException('invalid_binding');
        }
        foreach (['phone_hash','anchor_sha256'] as $key) {
            if (!is_string($e[$key]??null) || !preg_match('/\A[a-f0-9]{64}\z/',$e[$key])) throw new \DomainException('invalid_binding');
        }
        if (!is_bool($e['restore_chat']??null) || $e['review_at']<$e['owner_at'] || $e['review_at']>time())
            throw new \DomainException('invalid_owner_chronology');
        if (!is_int($e['owner_at']??null) || $e['owner_at']<1 || $e['owner_at']>time() ||
            !is_string($e['owner_proof']??null) || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',$e['owner_proof'])) throw new \DomainException('owner_proof_invalid');
        if (config('aidos_native_flow.enabled')!==true || config('aidos_native_flow.staging')===true ||
            @lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false) throw new \DomainException('flow_paused');
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($e) {
            $lead=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$e['conversation_id'])->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$e['lead_id'])->lockForUpdate()->first();
            $direction=match ((int)($lead->lead_pipeline_id??0)) {2=>'consulting',4=>'investment',default=>null};
            $map=NativeFlowSchedule::PIPELINES[$direction]??null;
            if (!$lead || !$map || !$chat || !$control || (int)$control->revision!==$e['control_revision'] ||
                !hash_equals($e['phone_hash'],hash('sha256',(string)$chat->canonical_phone)) ||
                PhoneIdentityCoordinator::matchingPersonIds($chat->canonical_phone)!==[(int)$lead->person_id]) throw new \DomainException('contact_binding_changed');
            $beforeStage=(int)$lead->lead_pipeline_stage_id;
            if ($e['restore_chat'] && $beforeStage!==$map['new']) throw new \DomainException('chat_stage_changed');
            $stage=$e['restore_chat']?$map['chat']:$beforeStage;
            $step=match($stage) {$map['chat']=>2,$map['lost1']=>3,$map['lost2']=>4,default=>null};
            if ($step!==$e['step'] || $direction!==($e['direction']??null)) throw new \DomainException('signed_step_changed');
            if (!$step) throw new \DomainException('stage_not_daily');
            $anchor=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id',$e['anchor_id'])->lockForUpdate()->first();
            if (!$anchor || !$anchor->occurred_at || !hash_equals($e['anchor_sha256'],hash('sha256',(string)$anchor->body))) throw new \DomainException('anchor_unverified');
            $at=\Carbon\CarbonImmutable::parse($anchor->occurred_at,config('app.timezone','Asia/Almaty'))->utc();
            if ($at->timestamp>$e['review_at']) throw new \DomainException('source_newer_than_review');
            $approved=new \DateTimeImmutable('@'.$e['owner_at']);
            $base=$approved>$at?$approved:$at;
            $today=$e['send_today']??false;
            if (!is_bool($today)) throw new \DomainException('invalid_day_override');
            if ($today) {
                $local=new \DateTimeZone('Asia/Almaty');
                $slot=now('Asia/Almaty')->setTime(11,0);
                $todayDate=$slot->format('Y-m-d');
                if (!in_array($step,[2,3,4],true) || (new \DateTimeImmutable('@'.$e['review_at']))->setTimezone($local)->format('Y-m-d')!==$todayDate ||
                    $at->setTimezone($local)->format('Y-m-d')>=$todayDate)
                    throw new \DomainException('same_day_source_not_eligible');
                // The real earlier steps predate today. Admit only today's
                // normal slot for catch-up, never advance a same-day receipt.
                $due=$slot->utc()->toDateTimeImmutable();
            } else {
                $due=NativeFlowSchedule::nextDue($direction,$step-1,$base,$base,$base)->setTimezone(new \DateTimeZone('UTC'));
            }
            if ((!$today && $due<=now('UTC')) || !NativeFlowApply::stageSkipCutoff()) throw new \DomainException('deadline_missed_or_disabled');
            $touch=DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->first();
            $ownerStamp=gmdate('Y-m-d H:i:s',$e['owner_at']);
            if ((int)($touch->id??0)!==$e['manual_touch'] ||
                ($touch && $touch->created_at>=$ownerStamp &&
                    !self::exactReconciliationTouch($e,$lead,$chat,$anchor,$touch,$ownerStamp)) ||
                DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->where('state','cancelled')->where('updated_at','>=',$ownerStamp)->lockForUpdate()->exists()) throw new \DomainException('owner_decision_newer');

            $independent=array_key_exists('independent_followup',$e);
            $review=null;
            if ($independent) {
                if ($direction!=='investment' || $step!==3 || $today || $e['restore_chat'] || $at>=$approved)
                    throw new \DomainException('independent_followup_scope');
                $review=self::sealIndependentFollowup($e['independent_followup'],$chat,$e['owner_at']);
            }
            $prefix=$independent?self::INDEPENDENT_DAILY_PREFIX:self::REVIEWED_DAILY_PREFIX;
            $generation=$prefix.substr(hash('sha256',implode(':',['owner-reviewed-daily/1',
                $e['owner_proof'],$lead->id,$chat->id,$anchor->id,$step,$due->format(DATE_ATOM)])),0,56);
            $body=$review ? json_decode($review,true,16,JSON_THROW_ON_ERROR)['body'] :
                NativeFlowSchedule::body($direction,$step,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
            $now=now('UTC')->format('Y-m-d H:i:s');
            $campaign=(object)['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'direction'=>$direction,'source_provider_id'=>$anchor->provider_message_id,
                'source_sha256'=>$e['anchor_sha256'],'source_event_sha256'=>$generation,'greeting_at'=>$at->format('Y-m-d H:i:s'),
                'next_step'=>$step,'due_at'=>$due->format('Y-m-d H:i:s'),'manual_touch'=>$e['manual_touch'],'expected_stage'=>$stage,'state'=>'waiting',
                'created_at'=>$now,'updated_at'=>$now,'legacy_row_sha256'=>null,'legacy_history_json'=>$review,
                'legacy_history_sha256'=>$review===null?null:hash('sha256',$review),'active_provider_id'=>null];
            $job=(object)['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'event_sha256'=>$generation,'kind'=>'campaign',
                'due_at'=>$campaign->due_at,'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>$now,'updated_at'=>$now];
            if (!self::reviewedDailyContact($campaign,$job,$lead,$chat,$control,$anchor))
                throw new \DomainException('contact_guarded');
            if (!self::reviewedDailyLiveSource($chat,$anchor)) throw new \DomainException('provider_anchor_changed_or_unavailable');
            if (DB::table('aidos_native_jobs')->where('lead_id',$lead->id)
                    ->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() ||
                DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists())
                throw new \DomainException('active_work_preserved');
            $prior=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
            if ($prior && ((int)$prior->id!==$e['old_campaign'] || $prior->state!=='stopped' || $prior->updated_at>=$ownerStamp))
                throw new \DomainException('existing_campaign_preserved');
            if (!$prior && $e['old_campaign']!==0) throw new \DomainException('retired_campaign_missing');
            $historical=DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('kind','campaign')->lockForUpdate()->get();
            if ((!$prior && $historical->isNotEmpty()) || $historical->contains(fn($j)=>!in_array($j->state,['cancelled','sent','expired_review'],true) ||
                ($j->state==='sent' && !$j->applied_at))) throw new \DomainException('historical_job_unresolved');
            // A fresh campaign has no prior planned-step exemptions.
            $campaign->id=0;
            $duplicateId=null;
            if (!app(NativeFlowDuplicateGuard::class)->clear($campaign,$job,$duplicateId) && ($independent || !$duplicateId))
                throw new \DomainException('repeat_or_history_unverified');
            if ($e['restore_chat']) {
                app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>$stage],$lead->id,['lead_pipeline_stage_id']);
                if ((int)DB::table('leads')->where('id',$lead->id)->value('lead_pipeline_stage_id')!==$stage)
                    throw new \RuntimeException('chat_stage_not_applied');
                $campaign->manual_touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
            }
            unset($campaign->id);
            if ($prior) {
                // Preserve the stopped generation in the CRM timeline and retain every old job.
                $activity=DB::table('activities')->insertGetId(['title'=>'Предыдущая остановленная цепочка сохранена',
                    'type'=>'system','additional'=>json_encode(['source'=>'verified_owner_review','prior_campaign'=>$prior],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    'is_done'=>1,'user_id'=>$lead->user_id,'created_at'=>now(),'updated_at'=>now()]);
                DB::table('lead_activities')->insert(['lead_id'=>$lead->id,'activity_id'=>$activity]);
                DB::table('person_activities')->insert(['person_id'=>$lead->person_id,'activity_id'=>$activity]);
                // Linking our own audit activity can trigger a manual-touch row.
                // Bind the new generation to the final touch under the same lead lock.
                $campaign->manual_touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
                DB::table('aidos_native_campaigns')->where('id',$prior->id)->where('state','stopped')->update((array)$campaign);
                $campaign->id=$prior->id;
            } else {
                $campaign->id=DB::table('aidos_native_campaigns')->insertGetId((array)$campaign);
            }
            $job->identity=NativeFlowSchedule::jobIdentity($campaign,$step);
            $job->id=DB::table('aidos_native_jobs')->insertGetId((array)$job);
            self::recordReviewedDailyMarker($campaign,$job,$control);
            return ['status'=>'scheduled','campaign_id'=>$campaign->id,'job_id'=>$job->id,'due_at'=>$job->due_at,'mode'=>'daily_chain','duplicate_preview'=>$duplicateId];
        },1),3);
    }

    private static function exactReconciliationTouch(array $e, object $lead, object $chat, object $anchor, object $touch, string $ownerStamp): bool
    {
        if (!is_int($e['audit_activity']??null) || $e['audit_activity']<1) return false;
        $rows=DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->where('created_at','>=',$ownerStamp)->lockForUpdate()->get();
        if ($rows->count()!==1 || (int)$rows[0]->id!==(int)$touch->id) return false;
        $note=DB::table('activities as a')->join('lead_activities as l','l.activity_id','=','a.id')
            ->where('a.id',$e['audit_activity'])->where('l.lead_id',$lead->id)->where('a.type','system')
            ->where('a.title','Подтверждена прежняя отправка WhatsApp (без повтора)')->lockForUpdate()->first(['a.created_at','a.additional']);
        if (!$note || \Carbon\CarbonImmutable::parse($note->created_at,config('app.timezone','Asia/Almaty'))->utc()->format('Y-m-d H:i:s')!==$touch->created_at)
            return false;
        $data=json_decode((string)$note->additional,true);
        $provider=AidosWhatsAppTranscript::providerCore($anchor->provider_message_id);
        if (($data['message']??null)!==(int)$anchor->id || ($data['provider']??null)!==$provider ||
            !is_int($data['attempt']??null) || ($data['receipt_ack']??0)<2 ||
            (!isset($data['source_block_preimages']['legacy_unknown_campaign']) ||
                !in_array(count($data['source_block_preimages']),[1,2],true) ||
                (count($data['source_block_preimages'])===2 && !isset($data['source_block_preimages']['legacy_unknown_send'])))) return false;
        return DB::table('aidos_native_outbound_attempts')->where('event_id','legacy-reconciled:'.$data['attempt'])
            ->where('lead_id',$lead->id)->where('conversation_id',$chat->id)->where('provider_id',$provider)->where('state','sent')
            ->where('body_sha256',hash('sha256',(string)$anchor->body))->lockForUpdate()->exists();
    }

    /**
     * Seal the old transport texts solely for anti-repeat checking, not as
     * delivery receipts. The complete inventory must match the imported fence.
     */
    private static function sealIndependentFollowup(mixed $review, object $chat, int $ownerAt): string
    {
        $body=$review['body']??null;
        $attempts=$review['attempts']??null;
        $fence=self::independentDailyFence($chat);
        if (!$fence || !is_string($body) || trim($body)!==$body || $body==='' || mb_strlen($body)>1000 ||
            !is_array($attempts) || !array_is_list($attempts) || !$attempts || count($attempts)>30)
            throw new \DomainException('independent_followup_proof');

        $entries=[];
        $texts=[];
        foreach ($attempts as $old) {
            $id=$old['id']??null;
            $text=$old['text']??null;
            $stamp=is_string($old['created_at']??null)?strtotime($old['created_at']):false;
            if (!is_int($id) || $id<1 || isset($entries[$id]) || !is_string($text) || trim($text)==='' ||
                ($old['status']??null)!=='error_after_attempt' ||
                ($old['hash']??null)!==hash('sha256',$chat->canonical_phone."\n".trim($text)) ||
                !$stamp || $stamp>=$ownerAt || $stamp>=strtotime($fence->created_at.' UTC'))
                throw new \DomainException('independent_followup_attempt');
            $entries[$id]=hash('sha256','transport:error_after_attempt:'.$id);
            $texts[]=$text;
        }
        sort($entries,SORT_STRING);
        if (!hash_equals($fence->source_sha256,hash('sha256',implode("\n",$entries))))
            throw new \DomainException('independent_followup_inventory');
        return json_encode(['fence'=>$fence,'body'=>$body,'prior_texts'=>$texts],JSON_THROW_ON_ERROR);
    }

    private static function independentDailyFence(object $chat): ?object
    {
        $fences=DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',(string)$chat->canonical_phone))
            ->lockForUpdate()->get(['id','reason','source_sha256','created_at','updated_at']);
        return $fences->count()===1 && $fences[0]->reason==='legacy_unknown_send'?$fences[0]:null;
    }

    public static function isIndependentDaily(object $job): bool
    {
        return $job->kind==='campaign' && str_starts_with((string)($job->event_sha256??''),self::INDEPENDENT_DAILY_PREFIX);
    }

    private static function independentDailyBody(object $campaign, object $job, object $chat, string $standard): ?string
    {
        $sealed=$campaign->legacy_history_json??null;
        if ($campaign->direction!=='investment' || $campaign->legacy_row_sha256 || !is_string($sealed) ||
            !hash_equals((string)$campaign->legacy_history_sha256,hash('sha256',$sealed))) return null;
        $review=json_decode($sealed,true,16);
        $fence=self::independentDailyFence($chat);
        if (!$fence || ($review['fence']??null)!==(array)$fence) return null;
        $body=match ((int)$campaign->next_step) {3=>$review['body'],4=>$standard,default=>null};
        if ($body===null || $job->body!==$body) return null;
        foreach ($review['prior_texts'] as $old) {
            if (NativeFlowDuplicateGuard::matchesPrior($old,$body)) return null;
        }
        return $body;
    }

    /** The transport reservation is for the exact newly claimed native job. */
    public static function independentDailyReservation(int $leadId, object $chat, object $control, string $event, string $body): bool
    {
        if (!preg_match('/\Arobot:([1-9][0-9]*)\z/',$event,$match)) return false;
        $job=DB::table('aidos_native_jobs')->where('id',(int)$match[1])->where('lead_id',$leadId)
            ->where('conversation_id',$chat->id)->where('state','sending')->lockForUpdate()->first();
        if (!$job || !self::isIndependentDaily($job) || $job->body!==$body) return false;
        $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
        $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->lockForUpdate()->first();
        return $lead && $campaign && self::reviewedDailyAllowed($job,$campaign,$lead,$chat,$control,false)
            && app(NativeFlowDuplicateGuard::class)->clear($campaign,$job);
    }

    public static function isReviewedDaily(object $job): bool
    {
        return self::isIndependentDaily($job) || ($job->kind==='campaign' && is_string($job->event_sha256??null) && str_starts_with($job->event_sha256,self::REVIEWED_DAILY_PREFIX));
    }

    public static function reviewedDailyAllowed(object $job, object $campaign, object $lead, object $chat, object $control, bool $beforeSend): bool
    {
        if (!self::isReviewedDaily($job) || !NativeFlowSchedule::currentJob($campaign,$job) ||
            !NativeFlowApply::dailyStageJob($campaign,$job) || $campaign->state!=='waiting' ||
            (int)$lead->lead_pipeline_stage_id!==(int)$campaign->expected_stage || !in_array((int)$campaign->next_step,[2,3,4],true)) return false;
        $marker=DB::table('aidos_native_control_receipts')->where('event_id','owner-reviewed-daily:'.$job->event_sha256.':'.$job->id)
            ->where('lead_id',$lead->id)->lockForUpdate()->first();
        $anchor=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('provider_message_id',$campaign->source_provider_id)->lockForUpdate()->first();
        if (!$marker || !$anchor || !hash_equals($marker->fingerprint,self::reviewedDailyFingerprint($campaign,$job,$anchor)) ||
            !self::reviewedDailyContact($campaign,$job,$lead,$chat,$control,$anchor)) return false;
        if (!$beforeSend) return true;
        $isSuccessor=DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('event_sha256',$job->event_sha256)
            ->whereNotNull('applied_at')->where('id','<',$job->id)->lockForUpdate()->exists();
        if (!$isSuccessor) return self::reviewedDailyLiveSource($chat,$anchor);
        $latest=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->orderByDesc('occurred_at')->orderByDesc('id')->lockForUpdate()->first();
        return $latest && self::reviewedDailyLiveSource($chat,$latest);
    }

    public static function recordReviewedDailySuccessor(object $previousCampaign, object $previousJob, object $campaign, object $job, object $control): void
    {
        $prior=DB::table('aidos_native_jobs')->where('id',$previousJob->id)->whereNotNull('applied_at')->lockForUpdate()->first();
        $anchor=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)
            ->where('provider_message_id',$previousCampaign->source_provider_id)->lockForUpdate()->first();
        $marker=DB::table('aidos_native_control_receipts')->where('event_id','owner-reviewed-daily:'.$previousJob->event_sha256.':'.$previousJob->id)
            ->where('lead_id',$campaign->lead_id)->lockForUpdate()->first();
        if (!$prior || !in_array($prior->state,['sent','cancelled'],true) || !$anchor || !$marker ||
            $previousCampaign->id!==$campaign->id || (int)$campaign->next_step!==(int)$previousCampaign->next_step+1 ||
            $prior->event_sha256!==$job->event_sha256 || !NativeFlowSchedule::currentJob($previousCampaign,$prior) ||
            !hash_equals($marker->fingerprint,self::reviewedDailyFingerprint($previousCampaign,$prior,$anchor)))
            throw new \RuntimeException('reviewed_previous_step_unproved');
        self::recordReviewedDailyMarker($campaign,$job,$control);
    }

    private static function recordReviewedDailyMarker(object $campaign, object $job, object $control): void
    {
        $anchor=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)
            ->where('provider_message_id',$campaign->source_provider_id)->lockForUpdate()->first();
        if (!$anchor || !self::isReviewedDaily($job) || !NativeFlowSchedule::currentJob($campaign,$job))
            throw new \RuntimeException('reviewed_successor_mismatch');
        DB::table('aidos_native_control_receipts')->insert(['event_id'=>'owner-reviewed-daily:'.$job->event_sha256.':'.$job->id,
            'fingerprint'=>self::reviewedDailyFingerprint($campaign,$job,$anchor),'lead_id'=>$campaign->lead_id,
            'revision'=>$control->revision,'created_at'=>now('UTC')]);
    }

    private static function reviewedDailyFingerprint(object $campaign, object $job, object $anchor): string
    {
        $fields=[
            'job_id'=>(int)$job->id,'identity'=>$job->identity,'lead'=>(int)$campaign->lead_id,'chat'=>(int)$campaign->conversation_id,
            'step'=>(int)$campaign->next_step,'direction'=>$campaign->direction,'due'=>$job->due_at,'body'=>$job->body_sha256,
            'touch'=>(int)$campaign->manual_touch,'anchor'=>(int)$anchor->id,'provider'=>$anchor->provider_message_id,
            'source'=>hash('sha256',(string)$anchor->body),
        ];
        if (self::isIndependentDaily($job)) $fields['independent_review']=$campaign->legacy_history_sha256;
        return hash('sha256',AidosWire::canonical((object)$fields));
    }

    private static function reviewedDailyContact(object $campaign, object $job, object $lead, object $chat, object $control, object $anchor): bool
    {
        $phone=(string)$chat->canonical_phone;
        $step=(int)$campaign->next_step;
        $body=NativeFlowSchedule::body($campaign->direction,$step,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
        $independent=self::isIndependentDaily($job);
        if ($independent) {
            $body=self::independentDailyBody($campaign,$job,$chat,$body);
            if ($body===null || DB::table('aidos_native_first_contacts')->where('phone',$phone)
                ->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()) return false;
        }
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
        if ($lead->closed_at!==null || (int)$lead->lead_pipeline_id!==($campaign->direction==='investment'?4:2) ||
            $touch!==(int)$campaign->manual_touch || (int)$chat->lead_id!==(int)$lead->id ||
            (int)$chat->person_id!==(int)$lead->person_id || $chat->session_name!=='default' ||
            (int)$control->conversation_id!==(int)$chat->id || $control->stop_or_hold || $control->ingress_pending ||
            $control->no_reply_source_id!==null || $control->no_reply_owner_message_id!==null ||
            !preg_match('/\A7[0-9]{10}\z/',$phone) || $job->body!==$body || !hash_equals($job->body_sha256,hash('sha256',$body)) ||
            $anchor->direction!=='outbound' || !in_array($anchor->delivery_status,['sent','delivered','read','played'],true) ||
            !$anchor->occurred_at || !hash_equals($campaign->source_sha256,hash('sha256',(string)$anchor->body))) return false;
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if ($links->isEmpty() || $links->contains(fn($l)=>(int)$l->lead_id!==(int)$lead->id || (int)$l->person_id!==(int)$lead->person_id)) return false;
        $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$phone)->where('session_name','default')->lockForUpdate()->pluck('id');
        if ($aliases->count()!==1 || (int)$aliases[0]!==(int)$chat->id) return false;
        $attempt=DB::table('aidos_native_outbound_attempts')->where('lead_id',$lead->id)->where('conversation_id',$chat->id)
            ->where('provider_id',AidosWhatsAppTranscript::providerCore($anchor->provider_message_id))->where('state','sent')->lockForUpdate()->first();
        if (!$attempt || !hash_equals($campaign->source_sha256,$attempt->body_sha256)) return false;
        return ($independent || !DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists() ||
            (isset($job->id) && self::independent573ForAttempt((int)$lead->id,(int)$chat->id,'robot:'.$job->id,$job->body))) &&
            !DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists() &&
            !DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists() &&
            self::reviewedManualReceiptsClear((int)$chat->id) &&
            !DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])
                ->when(isset($job->id),fn($q)=>$q->where('event_id','!=','robot:'.$job->id))->lockForUpdate()->exists();
    }

    /** A completed manual touch is not an unresolved send. Match its exact CRM receipt. */
    private static function reviewedManualReceiptsClear(int $conversationId): bool
    {
        $manual = DB::table('owner_whatsapp_manual_sends')->where('conversation_id', $conversationId)
            ->whereIn('state', ['preparing', 'sending', 'submitted', 'uncertain'])->lockForUpdate()->get();
        if ($manual->isEmpty()) return true;

        $outbound = DB::table('owner_whatsapp_messages')->where('conversation_id', $conversationId)
            ->where('direction', 'outbound')->whereIn('delivery_status', ['sent', 'delivered', 'read', 'played'])
            ->whereNotNull('occurred_at')->lockForUpdate()->get();
        foreach ($manual as $send) {
            if ($send->state !== 'submitted' || !is_string($send->provider_id) || !is_string($send->body_sha256)) return false;
            $core = AidosWhatsAppTranscript::providerCore($send->provider_id);
            if ($core === '') return false;

            $matches = $outbound->filter(fn($message) =>
                AidosWhatsAppTranscript::providerCore($message->provider_message_id) === $core &&
                hash_equals($send->body_sha256, hash('sha256', $message->body)));
            if ($matches->count() !== 1) return false;
        }
        return true;
    }

    private static function reviewedDailyLiveSource(object $chat, object $anchor): bool
    {
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','!=',$anchor->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$anchor->occurred_at))->lockForUpdate()->exists()) return false;
        try {
            $client=\Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))
                ->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(4);
            $response=$client->get('/api/default/chats/'.rawurlencode($chat->chat_id).'/messages',['limit'=>50,'downloadMedia'=>'false']);
            $rows=$response->json();
            if (!$response->successful() || !is_array($rows) || !array_is_list($rows) || !$rows) return false;
            $matches=collect($rows)->filter(fn($r)=>is_int($r['timestamp']??null));
            if ($matches->count()!==count($rows)) return false;
            $latest=$matches->where('timestamp',$matches->max('timestamp'));
            if ($latest->count()!==1) return false;
            $r=$latest->first();
            $fromMe=$anchor->direction==='outbound';
            if (($r['fromMe']??null)!==$fromMe || ($fromMe && (int)($r['ack']??0)<1)) return false;
            $occurred=\Carbon\CarbonImmutable::parse($anchor->occurred_at,config('app.timezone','Asia/Almaty'))->timestamp;
            return abs($r['timestamp']-$occurred)<=120 &&
                AidosWhatsAppTranscript::providerCore((string)($r['id']??''))===AidosWhatsAppTranscript::providerCore($anchor->provider_message_id) &&
                hash_equals(hash('sha256',(string)$anchor->body),hash('sha256',(string)($r['body']??'')));
        } catch (\Throwable $e) { return false; }
    }

    /** Owner-authorized first outreach ticket; not an intake or a client reply. */
    public function scheduleOwnerPn(array $e,string $signature): array
    {
        $payload=AidosWire::canonical((object)$e);
        $sig=base64_decode($signature,true);
        if ($sig===false || strlen($sig)!==SODIUM_CRYPTO_SIGN_BYTES ||
            !sodium_crypto_sign_verify_detached($sig,"asm-owner-pn-first/1\n".$payload,hex2bin(Tenant::value('daily_key'))))
            throw new \DomainException('owner_signature_invalid');
        if (!is_int($e['owner_at']??null) || time()<$e['owner_at'] || time()>=$e['owner_at']+3600 ||
            !is_int($e['lead_id']??null) || !is_int($e['person_id']??null) || !is_int($e['touch']??null) ||
            !preg_match('/\A7[0-9]{10}\z/',(string)($e['phone']??'')) || !is_string($e['body']??null) ||
            trim($e['body'])==='' || strlen($e['body'])>1000 || !preg_match('/\A[a-f0-9]{64}\z/',(string)($e['owner_proof']??'')))
            throw new \DomainException('owner_pn_scope_invalid');
        if (config('aidos_native_flow.enabled')!==true || config('aidos_native_flow.staging')===true ||
            @lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false)
            throw new \DomainException('native_flow_unavailable');
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function()use($e,$payload){
            $l=DB::table('leads')->where('id',$e['lead_id'])->lockForUpdate()->first();
            $hash=hash('sha256',$payload);
            $prior=DB::table('aidos_native_first_contacts')->where('lead_id',$e['lead_id'])->lockForUpdate()->first();
            if ($prior) {
                if ($prior->intake_fingerprint!==$hash || !self::isOwnerPn($prior)) throw new \DomainException('prior_first_contact_preserved');
                return ['id'=>(int)$prior->id,'status'=>$prior->state,'existing'=>true];
            }
            $phone=$e['phone'];
            $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$e['lead_id'])->lockForUpdate()->max('id')??0);
            if (!$l || (int)$l->person_id!==$e['person_id'] || $l->closed_at!==null || (int)$l->lead_pipeline_id!==2 ||
                (int)$l->lead_pipeline_stage_id!==7 || $touch!==$e['touch'] ||
                PhoneIdentityCoordinator::matchingPersonIds($phone)!==[$e['person_id']] ||
                (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists()) ||
                DB::table('aidos_native_contact_controls')->where('lead_id',$l->id)->lockForUpdate()->exists() ||
                ($links->isNotEmpty()) ||
                DB::table('aidos_native_campaigns')->where('lead_id',$l->id)->lockForUpdate()->exists() ||
                DB::table('owner_whatsapp_conversations')->where('session_name','default')
                  ->where(fn($q)=>$q->where('canonical_phone',$phone)->orWhere('chat_id',$phone.'@c.us'))->lockForUpdate()->exists())
                throw new \DomainException('owner_pn_identity_or_hold');
            $old=DB::table('owner_whatsapp_conversations')->where('person_id',$l->person_id)->where('session_name','default')->lockForUpdate()->pluck('id');
            $oldOut=DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$old)->where('direction','outbound')->lockForUpdate()->get();
            if ($oldOut->isNotEmpty())
                throw new \DomainException('existing_outbound_requires_review');
            $now=now('UTC');
            $chat=DB::table('owner_whatsapp_conversations')->insertGetId(['session_name'=>'default','chat_id'=>$phone.'@c.us','canonical_phone'=>$phone,
                'person_id'=>$l->person_id,'lead_id'=>$l->id,'owner_id'=>$l->user_id,'last_activity_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            DB::table('aidos_sender_links')->insert(['sender_hash'=>hash('sha256','+'.$phone),'canonical_phone'=>$phone,'lead_id'=>$l->id,
                'person_id'=>$l->person_id,'inactive_by_adapter'=>0,'lead_snapshot'=>hash('sha256',AidosWire::canonical((object)get_object_vars($l))),
                'created_at'=>now(),'updated_at'=>now()]);
            DB::table('aidos_native_contact_controls')->insert(['lead_id'=>$l->id,'conversation_id'=>$chat,'authority_digest'=>str_repeat('0',64),
                'stop_or_hold'=>false,'ingress_pending'=>false,'revision'=>0,'created_at'=>$now,'updated_at'=>$now]);
            $identity=hash('sha256','owner-pn-first:'.$hash);
            $receipt='owner-pn:'.$e['owner_at'].':'.substr($hash,0,32);
            $row=['lead_id'=>$l->id,'person_id'=>$l->person_id,'phone'=>$phone,'direction'=>'consulting','intake_identity'=>$identity,'intake_fingerprint'=>$hash,
                'intake_receipt'=>$receipt,'body'=>$e['body'],'body_sha256'=>hash('sha256',$e['body']),'manual_touch'=>$touch,'conversation_id'=>$chat,
                'state'=>'waiting','created_at'=>$now,'updated_at'=>$now];
            $row['id']=DB::table('aidos_native_first_contacts')->insertGetId($row);
            DB::table('aidos_native_control_receipts')->insert(['event_id'=>'owner-pn:'.$identity,'fingerprint'=>self::ownerPnProof((object)$row),
                'lead_id'=>$l->id,'revision'=>0,'created_at'=>$now]);
            return ['id'=>$row['id'],'status'=>'waiting','conversation'=>$chat];
        },1),3);
    }

    public static function isOwnerPn(object $row): bool
    {
        return is_string($row->intake_receipt??null) && str_starts_with($row->intake_receipt,'owner-pn:');
    }

    private static function ownerPnProof(object $row): string
    {
        return hash('sha256',AidosWire::canonical((object)['id'=>(int)$row->id,'lead'=>(int)$row->lead_id,'person'=>(int)$row->person_id,
            'chat'=>(int)$row->conversation_id,'phone'=>$row->phone,'body'=>$row->body_sha256,'touch'=>(int)$row->manual_touch,
            'proof'=>$row->intake_fingerprint,'issued'=>$row->intake_receipt]));
    }

    public static function ownerPnCurrent(object $row,bool $beforeSend): bool
    {
        if (!self::isOwnerPn($row) || !preg_match('/\Aowner-pn:(\d{10}):[a-f0-9]{32}\z/',$row->intake_receipt,$m) ||
            ($beforeSend && time()>=(int)$m[1]+3600) || !hash_equals($row->body_sha256,hash('sha256',$row->body))) return false;
        $marker=DB::table('aidos_native_control_receipts')->where('event_id','owner-pn:'.$row->intake_identity)->where('lead_id',$row->lead_id)->lockForUpdate()->first();
        $lead=DB::table('leads')->where('id',$row->lead_id)->lockForUpdate()->first();
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$row->lead_id)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$row->conversation_id)->lockForUpdate()->first();
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$row->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$row->lead_id)->lockForUpdate()->max('id')??0);
        if (!$marker || !hash_equals($marker->fingerprint,self::ownerPnProof($row)) || !$lead || $lead->closed_at!==null ||
            (int)$lead->person_id!==(int)$row->person_id || (int)$lead->lead_pipeline_id!==2 || (int)$lead->lead_pipeline_stage_id!==7 ||
            $touch!==(int)$row->manual_touch || !$chat || $chat->chat_id!==$row->phone.'@c.us' || $chat->canonical_phone!==$row->phone ||
            $chat->session_name!=='default' || (int)$chat->lead_id!==(int)$row->lead_id || (int)$chat->person_id!==(int)$row->person_id ||
            !$control || $control->stop_or_hold || $control->ingress_pending || $control->no_reply_source_id!==null ||
            $control->no_reply_owner_message_id!==null || (int)$control->conversation_id!==(int)$chat->id ||
            $links->count()!==1 || (int)$links[0]->lead_id!==(int)$row->lead_id || (int)$links[0]->person_id!==(int)$row->person_id)
            return false;
        if ((DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$row->phone))->lockForUpdate()->exists()
               && !self::independent573Ticket($row)) ||
            DB::table('aidos_native_ingress')->where('lead_id',$row->lead_id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists())
            return false;
        if (!$beforeSend) return true;
        $issued=(new \DateTimeImmutable('@'.(int)$m[1]))->setTimezone(new \DateTimeZone(config('app.timezone','Asia/Almaty')))->format('Y-m-d H:i:s');
        $related=DB::table('owner_whatsapp_conversations')->where('person_id',$row->person_id)->where('session_name','default')->pluck('id');
        if (DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$related)->where('occurred_at','>=',$issued)->lockForUpdate()->exists()) return false;
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->lockForUpdate()->exists()) return false;
        try {
            $api=\Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))
                ->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5);
            $map=$api->get('/api/default/lids/pn/'.rawurlencode($row->phone));
            $exists=$api->get('/api/contacts/check-exists',['phone'=>$row->phone,'session'=>'default']);
            if (!$map->successful() || $map->json('pn')!==$chat->chat_id || !$exists->successful() ||
                $exists->json('numberExists')!==true || $exists->json('chatId')!==$chat->chat_id) return false;
            $addresses=[$chat->chat_id];
            $lid=$map->json('lid');
            if ($lid!==null) {
                if (!is_string($lid) || !preg_match('/\A[0-9]+@lid\z/',$lid)) return false;
                $addresses[]=$lid;
            }
            foreach ($addresses as $a) {
                $fresh=$api->get('/api/default/chats/'.rawurlencode($a).'/messages',['limit'=>50,'downloadMedia'=>'false']);
                if (!$fresh->successful() || $fresh->json()!==[]) return false;
            }
            return true;
        } catch (\Throwable $e) {return false;}
    }

    public static function completeOwnerPn(object $row,object $msg,object $attempt): string
    {
        if ($attempt->state!=='sent' || !self::isOwnerPn($row)) return 'awaiting_receipt';
        if (!self::ownerPnCurrent($row,false) || DB::table('aidos_native_campaigns')->where('lead_id',$row->lead_id)->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_messages')->where('conversation_id',$row->conversation_id)->where('id','!=',$msg->id)
                ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$msg->occurred_at))->lockForUpdate()->exists()) {
            DB::table('aidos_native_first_contacts')->where('id',$row->id)->update(['state'=>'sent','updated_at'=>now('UTC')]);
            return 'sent_no_enrollment_context_changed';
        }
        $at=\Carbon\CarbonImmutable::parse($msg->occurred_at,config('app.timezone','Asia/Almaty'))->utc();
        $due=NativeFlowSchedule::nextDue('consulting',1,$at,$at,$at)->setTimezone(new \DateTimeZone('UTC'));
        if ($due<=now('UTC')) return 'receipt_late_review';
        app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>8],$row->lead_id,['lead_pipeline_stage_id']);
        if ((int)DB::table('leads')->where('id',$row->lead_id)->value('lead_pipeline_stage_id')!==8) throw new \RuntimeException('owner_pn_stage_not_applied');
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$row->lead_id)->lockForUpdate()->max('id')??0);
        $generation=self::REVIEWED_DAILY_PREFIX.substr(hash('sha256','pn-receipt:'.$row->intake_identity.':'.$msg->provider_message_id),0,56);
        $stamp=now('UTC')->format('Y-m-d H:i:s');
        $c=(object)['lead_id'=>$row->lead_id,'conversation_id'=>$row->conversation_id,'direction'=>'consulting','source_provider_id'=>$msg->provider_message_id,
            'source_sha256'=>$row->body_sha256,'source_event_sha256'=>$generation,'greeting_at'=>$at->format('Y-m-d H:i:s'),'next_step'=>2,
            'due_at'=>$due->format('Y-m-d H:i:s'),'manual_touch'=>$touch,'expected_stage'=>8,'state'=>'waiting','created_at'=>$stamp,'updated_at'=>$stamp];
        $c->id=DB::table('aidos_native_campaigns')->insertGetId((array)$c);
        $body=NativeFlowSchedule::body('consulting',2,NativeFlowStop::noCall((int)$row->lead_id,(int)$row->conversation_id));
        $j=(object)['lead_id'=>$row->lead_id,'conversation_id'=>$row->conversation_id,'identity'=>NativeFlowSchedule::jobIdentity($c,2),
            'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$c->due_at,'body'=>$body,'body_sha256'=>hash('sha256',$body),
            'state'=>'waiting','created_at'=>$stamp,'updated_at'=>$stamp];
        $j->id=DB::table('aidos_native_jobs')->insertGetId((array)$j);
        $ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$row->lead_id)->first();
        self::recordReviewedDailyMarker($c,$j,$ctrl);
        DB::table('aidos_native_first_contacts')->where('id',$row->id)->update(['state'=>'sent','updated_at'=>now('UTC')]);
        return 'sent_and_enrolled';
    }

    private static function only573Fence(string $phone): bool
    {
        return false;
    }

    private static function independent573Ticket(object $row): bool
    {
        return false;
    }

    /** Narrow allowance; historical attempt and phone fence are never modified. */
    public static function independent573ForAttempt(int $lead,int $chat,string $event,string $body): bool
    {
        return false;
    }

    public static function independent573StageOnly(object $job): bool
    {
        return false;
    }

    private function exactTime(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)\z/',$value)) throw new \DomainException('exact_time_required');
        return new \DateTimeImmutable($value);
    }
}
