<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Exact agreed appointments only. The caller must authenticate agreement evidence. */
final class NativeFlowAppointments
{
    public function agree(int $leadId, int $conversationId, int $activityId, string $type, \DateTimeImmutable $starts, ?string $location, string $agreementDigest, \DateTimeImmutable $now, bool $crmMove = false, bool $allowMissed = false): int
    {
        if ($leadId<1 || $conversationId<1 || $activityId<1 || !in_array($type,['call','meeting'],true) || !preg_match('/\A[a-f0-9]{64}\z/',$agreementDigest) || $starts <= $now) throw new \InvalidArgumentException('exact_future_agreement_required');
        return DB::transaction(function () use ($leadId,$conversationId,$activityId,$type,$starts,$location,$agreementDigest,$now,$crmMove,$allowMissed) {
            $activity=DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $linked=DB::table('lead_activities')->where('lead_id',$leadId)->where('activity_id',$activityId)->exists();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->where('lead_id',$leadId)->lockForUpdate()->first();
            if (!$activity || !$linked || !$chat) throw new \DomainException('activity_identity_unverified');
            $appointment=DB::table('aidos_native_appointments')->where('activity_id',$activityId)->lockForUpdate()->first();
            $stamp=$starts->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $location=trim((string)$location) ?: null;
            if ($appointment && ((int)$appointment->lead_id!==$leadId || ($appointment->state!=='active' && !(($crmMove || $allowMissed) && $appointment->state==='missed')))) throw new \DomainException('appointment_not_active');
            $changed=$appointment && ($appointment->state==='missed' || $appointment->starts_at!==$stamp || $appointment->event_type!==$type || $appointment->location!==$location);
            $revision=$appointment ? (int)$appointment->revision+($changed?1:0) : 1;
            if ($changed) DB::table('aidos_native_jobs')->where('activity_id',$activityId)->whereIn('kind',['meeting_24h','meeting_2h','no_show'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now()]);
            $values=['lead_id'=>$leadId,'activity_id'=>$activityId,'revision'=>$revision,'event_type'=>$type,'starts_at'=>$stamp,'timezone'=>$starts->getTimezone()->getName(),'location'=>$location,'agreement_sha256'=>$agreementDigest,'state'=>'active','updated_at'=>now()];
            if ($appointment) DB::table('aidos_native_appointments')->where('id',$appointment->id)->update($values);
            else { $values['created_at']=now(); DB::table('aidos_native_appointments')->insert($values); }
            // An agreed meeting replaces the pre-meeting sales chain, never coexists with it.
            DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->where('state','waiting')->update(['state'=>'stopped','updated_at'=>now('UTC')]);
            DB::table('aidos_native_jobs')->where('lead_id',$leadId)->whereIn('kind',['campaign','no_show'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
            $stage=DB::table('leads')->where('id',$leadId)->value('lead_pipeline_stage_id');
            DB::table('aidos_robot_runs')->where('lead_id',$leadId)->where('state','waiting')->where(function($q) use($stage,$activityId,$revision) {$q->where('stage_id','!=',$stage)->orWhere(fn($q)=>$q->where('activity_id',$activityId)->where('appointment_revision','!=',$revision));})->update(['state'=>'cancelled','reason'=>'Встреча согласована или перенесена','updated_at'=>now('UTC')]);
            foreach (NativeFlowSchedule::appointmentDeadlines($starts,$now) as $window=>$due) {
                $body=$crmMove ? NativeFlowSchedule::movedAppointmentText($window,$type,$starts,$location)
                    : NativeFlowSchedule::appointmentText($window,$type,$starts,$location);
                DB::table('aidos_native_jobs')->insertOrIgnore(['lead_id'=>$leadId,'conversation_id'=>$conversationId,'identity'=>"appointment:{$activityId}:{$revision}:{$window}",'kind'=>$window==='24h'?'meeting_24h':'meeting_2h','activity_id'=>$activityId,'appointment_revision'=>$revision,'event_sha256'=>$agreementDigest,'due_at'=>$due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>now(),'updated_at'=>now()]);
            }
            return $revision;
        },3);
    }

    public function isScheduledLead(object $lead): bool
    {
        $direction=match ((int)$lead->lead_pipeline_id) { 4=>'investment', 2=>'consulting', default=>null };
        return $direction!==null && $lead->closed_at===null
            && (int)$lead->lead_pipeline_stage_id===NativeFlowSchedule::PIPELINES[$direction]['meeting'];
    }

    /** Called inside an authorized CRM stage or activity save with the lead row locked. */
    public function scheduleFromCrm(object $lead, ?int $savedActivityId = null): void
    {
        if (!$this->isScheduledLead($lead)) return;
        $actor=auth()->guard('user')->user();
        if (!$actor || !$actor->hasPermission('leads.edit')) return;
        $zone=new \DateTimeZone(config('app.timezone','Asia/Almaty'));
        $activities=DB::table('activities as a')->whereIn('a.id',DB::table('lead_activities')
            ->select('activity_id')->where('lead_id',$lead->id))
            ->whereIn('a.type',['meeting','call'])->where('a.is_done',false)
            ->where('a.schedule_from','>',now('UTC')->setTimezone($zone)->format('Y-m-d H:i:s'))
            ->orderBy('a.id')->limit(2)->lockForUpdate()->get();
        if ($activities->count()>1) {
            // A second slot makes the intended meeting ambiguous. Do not let
            // an already queued or in-flight reminder outlive that decision.
            $tracked=DB::table('aidos_manual_appointment_sync')->where('lead_id',$lead->id)
                ->whereIn('state',['waiting','calendar_confirmed','applied','failed'])->lockForUpdate()->pluck('activity_id')->all();
            $active=DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->pluck('activity_id')->all();
            foreach (array_unique(array_merge($tracked,$active)) as $id) {
                $old=DB::table('activities')->where('id',$id)->lockForUpdate()->first();
                if (!$old) continue;
                app(ManualAppointmentDebounce::class)->record($lead,$old,(int)$actor->id);
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$id)->update(['state'=>'failed','failure_code'=>'ambiguous_slots','updated_at'=>now('UTC')]);
                DB::table('aidos_native_jobs')->where('activity_id',$id)->whereIn('kind',['meeting_24h','meeting_2h','no_show'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                DB::table('aidos_robot_runs')->where('activity_id',$id)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Несколько встреч','updated_at'=>now('UTC')]);
            }
            return;
        }
        if ($activities->count()!==1) return;
        $activity=$activities->first();
        if (($savedActivityId!==null && (int)$activity->id!==$savedActivityId)
            || DB::table('lead_activities')->where('activity_id',$activity->id)->limit(2)
                ->lockForUpdate()->pluck('lead_id')->map(fn($id)=>(int)$id)->all()!==[(int)$lead->id]) return;
        app(ManualAppointmentDebounce::class)->record($lead,$activity,(int)$actor->id);
    }

    /** Complete the latest confirmed manual revision without granting contact authority. */
    public function reconcileManualCalendar(int $activityId, int $revision): string
    {
        $hint=DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->first();
        if (!$hint) return 'missing';
        return DB::transaction(function() use($activityId,$revision,$hint) {
            $lead=DB::table('leads')->where('id',$hint->lead_id)->lockForUpdate()->first();
            $activity=DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $sync=DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->lockForUpdate()->first();
            $receipt=DB::table('aidos_manual_calendar_attempts')->where('activity_id',$activityId)
                ->where('revision',$revision)->where('state','confirmed')->whereNotNull('calendar_event_id')->lockForUpdate()->first();
            if (!$sync || (int)$sync->revision!==$revision || $sync->state!=='calendar_confirmed') return 'stale';
            if (!$lead || !$activity || !$receipt || !$this->isScheduledLead($lead) || $activity->is_done
                || $activity->schedule_from!==$receipt->schedule_from || $activity->schedule_to!==$receipt->schedule_to) {
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->where('revision',$revision)
                    ->update(['state'=>'failed','failure_code'=>'reconcile_state_changed','updated_at'=>now('UTC')]);
                return 'blocked';
            }
            $links=DB::table('lead_activities')->where('activity_id',$activityId)->lockForUpdate()->pluck('lead_id')->map(fn($id)=>(int)$id)->all();
            $starts=$this->crmTime($activity->schedule_from);$now=now('UTC')->toDateTimeImmutable();
            if ($links!==[(int)$lead->id] || !$starts || $starts<=$now || !in_array($activity->type,['meeting','call'],true)) {
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->where('revision',$revision)
                    ->update(['state'=>'failed','failure_code'=>'reconcile_identity_changed','updated_at'=>now('UTC')]);return 'blocked';
            }
            $existing=DB::table('aidos_native_appointments')->where('activity_id',$activityId)->lockForUpdate()->first();
            if ($existing && ((int)$existing->lead_id!==(int)$lead->id || !in_array($existing->state,['active','missed'],true))) {
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->update(['state'=>'failed','failure_code'=>'appointment_cancelled','updated_at'=>now('UTC')]);return 'blocked';
            }
            $chat=$this->crmConversation($lead);
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
            $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
            $numbers=json_decode((string)($person->contact_numbers??''),true);$phones=[];
            foreach (is_array($numbers)?$numbers:[] as $entry) {
                $phone=PhoneIdentityCoordinator::canonical(is_array($entry)?($entry['value']??null):null);
                if ($phone!==null) $phones[$phone]=true;
            }
            $sameContact=$chat && isset($phones[(string)$chat->canonical_phone]) && (count($phones)===1 || $this->explicitCallPhone($lead,$activity)===$chat->canonical_phone);
            $bound=!$existing || ($sameContact && $this->boundConversation($existing)===(int)$chat->id);
            $status=$control && ($control->stop_or_hold || $control->ingress_pending) ? 'contact_held' : 'no_verified_contact';
            if ($sameContact && $bound && $control && !$control->stop_or_hold && !$control->ingress_pending) {
                $digest=$existing ? $existing->agreement_sha256 : $this->crmAgreementDigest((int)$lead->id,$activityId,(int)$chat->id);
                // Calendar confirmation is not a move. Only moveFromCrm records a move and uses its template.
                $appointmentRevision=$this->agree((int)$lead->id,(int)$chat->id,$activityId,$activity->type,$starts,$activity->location,$digest,$now,allowMissed:true);
                $pending=DB::table('aidos_native_jobs')->where('activity_id',$activityId)->where('appointment_revision',$appointmentRevision)
                    ->whereIn('kind',['meeting_24h','meeting_2h'])->where('state','waiting')->count();
                $status=$pending ? 'scheduled' : 'no_future_windows';
            } elseif ($existing) {
                // Keep an existing appointment accurate without creating contact authority.
                $stamp=$starts->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $changed=$existing->starts_at!==$stamp || $existing->event_type!==$activity->type || $existing->location!==$activity->location || $existing->state!=='active';
                DB::table('aidos_native_appointments')->where('id',$existing->id)->update(['starts_at'=>$stamp,'event_type'=>$activity->type,'location'=>$activity->location,'state'=>'active','revision'=>(int)$existing->revision+($changed?1:0),'updated_at'=>now('UTC')]);
                if ($control && ($control->stop_or_hold || $control->ingress_pending)) $status='contact_held';
            }
            DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->where('revision',$revision)
                ->update(['state'=>'applied','reminder_status'=>$status,'failure_code'=>null,'updated_at'=>now('UTC')]);
            return $status;
        },1);
    }

    // A multi-number contact requires an explicit call number AND the same verified lead chat.
    public function explicitCallPhone(object $lead, object $activity): ?string
    {
        if (($activity->type??null)!=='call' || preg_match_all('/[+]7[0-9]{10}(?![0-9])/',(string)($activity->title??''),$matches)!==1) return null;
        $chat=$this->crmConversation($lead);
        $phone=substr($matches[0][0],1);
        if (!$chat || $chat->canonical_phone!==$phone) return null;
        return !DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->where('person_id','!=',$lead->person_id)->lockForUpdate()->first() ? $phone : null;
    }

    private function crmConversation(object $lead): ?object
    {
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
        if (!$control || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)) return null;
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$control->conversation_id)
            ->where('lead_id',$lead->id)->where('person_id',$lead->person_id)->where('session_name','default')
            ->lockForUpdate()->first();
        if (!$chat || !$chat->canonical_phone) return null;
        $phones=DB::table('aidos_sender_links')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)
            ->where('inactive_by_adapter',0)->lockForUpdate()->pluck('canonical_phone')->unique()->values();
        return $phones->all()===[$chat->canonical_phone] ? $chat : null;
    }

    private function crmAgreementDigest(int $leadId, int $activityId, int $conversationId): string
    {
        // CRM provenance is distinct from signed WhatsApp/Telegram evidence.
        return hash('sha256',"crm-appointment:v1:{$leadId}:{$activityId}:{$conversationId}");
    }

    /** Bind later revisions to the original signed receipt or the explicit CRM agreement. */
    public function boundConversation(object $appointment): ?int
    {
        $proofs=DB::table('aidos_native_owner_actions')->where('lead_id',$appointment->lead_id)->whereIn('action',['appointment_agreed','owner_reschedule'])->where('fingerprint',$appointment->agreement_sha256)->lockForUpdate()->get();
        if ($proofs->isEmpty()) {
            $lead=DB::table('leads')->where('id',$appointment->lead_id)->lockForUpdate()->first();
            $chat=$lead ? $this->crmConversation($lead) : null;
            if (!$chat) return null;
            $digest=$this->crmAgreementDigest((int)$lead->id,(int)$appointment->activity_id,(int)$chat->id);
            return hash_equals($digest,$appointment->agreement_sha256) ? (int)$chat->id : null;
        }
        if ($proofs->count()!==1) return null;
        $proof=$proofs->first();$bound=json_decode($proof->result,true);
        if (!is_array($bound) || (int)($bound['activity_id']??0)!==(int)$appointment->activity_id || (int)($bound['revision']??0)<1 || (int)$bound['revision']>(int)$appointment->revision) return null;
        return (int)$proof->conversation_id;
    }

    /** Authorized UI changes retain an existing agreement; deletion/completion cancels it. */
    public function manualActivityChange(int $activityId, callable $effect): mixed
    {
        return DB::transaction(function () use ($activityId,$effect) {
            $appointment=DB::table('aidos_native_appointments')->where('activity_id',$activityId)->lockForUpdate()->first();
            $syncHint=DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->first();
            if ((!$appointment || !in_array($appointment->state,['active','missed'],true)) && !$syncHint) return $effect();
            $leadId=(int)($syncHint->lead_id??$appointment->lead_id);
            if ($appointment && (int)$appointment->lead_id!==$leadId) throw new \DomainException('activity_binding_changed');
            $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
            DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->lockForUpdate()->first();
            DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->lockForUpdate()->first();
            $before=DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $result=$effect();
            $after=DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $links=DB::table('lead_activities')->where('activity_id',$activityId)->lockForUpdate()->pluck('lead_id')->map(fn ($id)=>(int)$id)->all();
            if (!$after || $after->is_done || $links!==[$leadId] || !in_array($after->type,['call','meeting'],true)) {
                $this->cancel($activityId,true);
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->where('lead_id',$leadId)
                    ->where('state','!=','cancelled')->update(['state'=>'cancelled','reminder_status'=>$after && $after->is_done?'completed':'cancelled','failure_code'=>null,'updated_at'=>now('UTC')]);
                DB::table('aidos_native_calendar_edits')->where('activity_id',$activityId)->where('state','waiting')->update(['state'=>'superseded','updated_at'=>now('UTC')]);
                DB::table('aidos_native_jobs')->where('activity_id',$activityId)->whereIn('kind',['meeting_24h','meeting_2h','no_show'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                DB::table('aidos_robot_runs')->where('activity_id',$activityId)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Встреча завершена или отменена','updated_at'=>now('UTC')]);
                return $result;
            }
            if ($appointment && !in_array($appointment->state,['active','missed'],true)) return $result;
            $relevantChange=$before && $after && ($before->schedule_from!==$after->schedule_from
                || $before->schedule_to!==$after->schedule_to || $before->type!==$after->type
                || $before->location!==$after->location || (int)$before->is_done!==(int)$after->is_done);
            if ($relevantChange && $after && !$after->is_done && $lead && $this->isScheduledLead($lead)
                && $links===[$leadId]
                && ($actor=auth()->guard('user')->user()) && $actor->hasPermission('leads.edit')
                && ($actor->view_permission==='global' || in_array((int)$lead->user_id,array_map('intval',bouncer()->getAuthorizedUserIds()??[]),true))
                && config('aidos_native_flow.enabled',false)===true && config('aidos_native_flow.staging',false)!==true) {
                app(ManualAppointmentDebounce::class)->record($lead,$after,(int)$actor->id);
                return $result;
            }
            if (!$appointment) return $result;

            if (!$before || $before->schedule_from!==$after->schedule_from
                || $before->type!==$after->type || $before->location!==$after->location
                || (int)$before->is_done!==(int)$after->is_done) {
                // Keep the existing active-only path for non-slot changes.
                if ($appointment->state==='active') {
                    $conversation=$this->boundConversation($appointment);
                    $control=DB::table('aidos_native_contact_controls')->where('lead_id',$appointment->lead_id)->first();
                    $starts=$this->crmTime($after->schedule_from);
                    $now=now('UTC')->toDateTimeImmutable();
                    if ($starts && $starts>$now && in_array($after->type,['call','meeting'],true)
                        && $lead && $this->isScheduledLead($lead) && $conversation && $control
                        && (int)$control->conversation_id===$conversation) {
                        $this->agree((int)$lead->id,$conversation,$activityId,$after->type,$starts,
                            $after->location,$appointment->agreement_sha256,$now);
                    } else $this->cancel($activityId);
                }
            } elseif ($actor=auth()->guard('user')->user()) {
                if ($before && ($before->schedule_to??null)!==($after->schedule_to??null) && $appointment->state==='active'
                    && config('aidos_native_flow.enabled',false)===true && config('aidos_native_flow.staging',false)!==true) {
                    $this->queueCalendarMove($appointment,$after,(int)$actor->id,(string)$before->schedule_from);
                }
            }
            return $result;
        },1);
    }

    private function crmTime(?string $value): ?\DateTimeImmutable
    {
        if ($value===null) return null;
        $time=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new \DateTimeZone(config('app.timezone','Asia/Almaty')));
        return $time && $time->format('Y-m-d H:i:s')===$value ? $time : null;
    }

    /** Use only from a verified CRM edit, under locks; never reopens a cancelled activity. */
    public function moveFromCrm(object $appointment, ?object $lead, object $activity, int $actorId): bool
    {
        $now=now('UTC')->toDateTimeImmutable();
        $start=$this->crmTime($activity->schedule_from);
        $end=$this->crmTime($activity->schedule_to);
        $utc=new \DateTimeZone('UTC');
        $previous=new \DateTimeImmutable($appointment->starts_at,$utc);
        $direction=match ((int)($lead->lead_pipeline_id??0)) { 2=>'consulting',4=>'investment',default=>null };
        if (!$lead || $lead->closed_at!==null || !$direction || !$start || !$end || $start<=$now
            || $end<=$start || $end->getTimestamp()-$start->getTimestamp()>86400 || $start==$previous
            || $activity->is_done || !in_array($activity->type,['call','meeting'],true)
            || !in_array($appointment->state,['active','missed'],true) || $actorId<1
            || (int)$activity->id!==(int)$appointment->activity_id || (int)$lead->id!==(int)$appointment->lead_id) return false;

        $links=DB::table('lead_activities')->where('activity_id',$activity->id)->lockForUpdate()
            ->pluck('lead_id')->map(fn($id)=>(int)$id)->all();
        if ($links!==[(int)$lead->id]) return false;
        $chatId=$this->boundConversation($appointment);
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$chatId)->where('lead_id',$lead->id)
            ->where('person_id',$lead->person_id)->where('session_name','default')->lockForUpdate()->first();
        if (!$chat || !$control || (int)$control->conversation_id!==$chatId
            || !preg_match('/\A7[0-9]{10}\z/',(string)$chat->canonical_phone)) return false;
        $phones=DB::table('aidos_sender_links')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)
            ->where('inactive_by_adapter',0)->lockForUpdate()->pluck('canonical_phone')->unique()->values()->all();
        if ($phones!==[$chat->canonical_phone]) return false;

        $map=NativeFlowSchedule::PIPELINES[$direction];
        if ((int)$lead->lead_pipeline_stage_id!==$map['meeting']) {
            $missedStage=(int)DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$lead->lead_pipeline_id)
                ->where('code','aidos_no_show')->value('id');
            $allowed=[$map['new'],$map['chat'],$map['lost1'],$map['lost2'],$map['manual'],$missedStage];
            if ($appointment->state!=='missed' || !in_array((int)$lead->lead_pipeline_stage_id,$allowed,true)
                || DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists()) return false;
            app(\Webkul\Lead\Repositories\LeadRepository::class)->update(
                ['entity_type'=>'leads','lead_pipeline_stage_id'=>$map['meeting']],$lead->id,['lead_pipeline_stage_id']);
        }
        $revision=$this->agree((int)$lead->id,$chatId,(int)$activity->id,$activity->type,$start,
            $activity->location,$appointment->agreement_sha256,$now,true);
        $appointment->revision=$revision;
        $this->queueCalendarMove($appointment,$activity,$actorId,$previous->setTimezone($start->getTimezone())->format('Y-m-d H:i:s'));
        // A zero-digest contact gets only per-job authority, never a contact-wide grant.
        if (!$control->stop_or_hold && !$control->ingress_pending && $control->authority_digest===str_repeat('0',64)) {
            foreach (DB::table('aidos_native_jobs')->where('activity_id',$activity->id)
                ->where('appointment_revision',$revision)->whereIn('kind',['meeting_24h','meeting_2h'])
                ->where('state','waiting')->get() as $job) {
                $key=NativeFlowDispatcher::appointmentAuthorityKey($job,(int)$control->revision);
                DB::table('aidos_native_control_receipts')->insertOrIgnore([
                    'event_id'=>'crm-move-authority:'.$key,'fingerprint'=>$key,'lead_id'=>$lead->id,
                    'revision'=>$control->revision,'created_at'=>now('UTC')]);
            }
        }
        return true;
    }

    private function queueCalendarMove(object $appointment, object $activity, int $actorId, string $previous): void
    {
        $from=$this->crmTime($activity->schedule_from);
        $to=$this->crmTime($activity->schedule_to);
        if (!$from || !$to || $from<=now('UTC') || $to<=$from || $to->getTimestamp()-$from->getTimestamp()>86400) return;

        // The activity row is locked by the caller; a newer edit supersedes only
        // work that never attempted Google. A claimed edit must be reconciled.
        DB::table('aidos_native_calendar_edits')->where('activity_id',$activity->id)
            ->where('state','waiting')->update(['state'=>'superseded','updated_at'=>now('UTC')]);
        DB::table('aidos_native_calendar_edits')->insert([
            'activity_id'=>$activity->id,'lead_id'=>$appointment->lead_id,'actor_user_id'=>$actorId,
            'appointment_revision'=>$appointment->revision,'previous_start'=>$previous,
            'schedule_from'=>$activity->schedule_from,'schedule_to'=>$activity->schedule_to,
            'state'=>'waiting','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
    }

    /** Resolve a manual CRM stage drag only when one active appointment and chat exist. */
    public function markUniqueMissedByUser(int $leadId, \DateTimeImmutable $now): bool
    {
        $appointments=DB::table('aidos_native_appointments')->where('lead_id',$leadId)->where('state','active')->lockForUpdate()->get();
        $chats=DB::table('owner_whatsapp_conversations')->where('lead_id',$leadId)->where('session_name','default')->lockForUpdate()->get();
        if ($appointments->count()!==1 || $chats->count()!==1) return false;
        return $this->markMissedByUser((int)$appointments->first()->activity_id,(int)$chats->first()->id,$now);
    }

    /** Authenticated UI entry only; no scheduler or elapsed-time inference calls this. */
    public function markMissedByUser(int $activityId, int $conversationId, \DateTimeImmutable $now): bool
    {
        $user=auth()->guard('user')->user();
        if (!$user || !$user->hasPermission('leads.edit')) throw new \DomainException('authenticated_edit_required');
        return $this->markMissed($activityId,$conversationId,$now,$user);
    }
    /** Only a previously authenticated owner-input controller may call this. */
    public function markMissedByVerifiedOwner(int $activityId, int $conversationId, \DateTimeImmutable $now): bool
    {
        return $this->markMissed($activityId,$conversationId,$now,(object)['id'=>(int)Tenant::value('actor'),'view_permission'=>'global']);
    }
    private function markMissed(int $activityId, int $conversationId, \DateTimeImmutable $now, object $user): bool
    {
        return DB::transaction(function () use ($activityId,$conversationId,$now,$user) {
            $a=DB::table('aidos_native_appointments')->where('activity_id',$activityId)->lockForUpdate()->first();
            if (!$a || $a->state!=='active') return false;
            $lead=DB::table('leads')->where('id',$a->lead_id)->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->where('lead_id',$a->lead_id)->lockForUpdate()->first();
            if (!$lead || !$chat || $lead->closed_at!==null || new \DateTimeImmutable($a->starts_at,new \DateTimeZone('UTC')) > $now) return false;
            if ($user->view_permission!=='global') {
                $allowed=bouncer()->getAuthorizedUserIds();
                if (!is_array($allowed) || !in_array((int)$lead->user_id,array_map('intval',$allowed),true)) return false;
            }
            $pipeline=NativeFlowSchedule::PIPELINES[(int)$lead->lead_pipeline_id===4?'investment':((int)$lead->lead_pipeline_id===2?'consulting':'')]??null;
            if (!$pipeline || (int)$lead->lead_pipeline_stage_id!==$pipeline['meeting']) return false;
            $missed=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','aidos_no_show')->lockForUpdate()->get();
            if ($missed->count()!==1) return false;
            $transition=hash('sha256',implode(':',[$a->id,$a->revision,$lead->id,$pipeline['meeting'],$missed[0]->id,$user->id,$now->format('c')]));
            // Use the canonical repository; its manual-change trigger is intentional.
            app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>(int)$missed[0]->id],$lead->id,['lead_pipeline_stage_id']);
            DB::table('aidos_native_no_shows')->insert(['appointment_id'=>$a->id,'lead_id'=>$lead->id,'actor_user_id'=>$user->id,'transition_sha256'=>$transition,'occurred_at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
            DB::table('aidos_native_appointments')->where('id',$a->id)->update(['state'=>'missed','updated_at'=>now()]);
            DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Отмечена неявка','updated_at'=>now('UTC')]);
            DB::table('aidos_native_jobs')->where('activity_id',$activityId)->whereIn('kind',['meeting_24h','meeting_2h'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now()]);
            $starts=new \DateTimeImmutable($a->starts_at,new \DateTimeZone('UTC'));
            $body=NativeFlowSchedule::appointmentText('no_show',$a->event_type,$starts,$a->location);
            DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$conversationId,'identity'=>'missed:'.$a->id.':'.$a->revision,'kind'=>'no_show','activity_id'=>$activityId,'appointment_revision'=>$a->revision,'event_sha256'=>$transition,'due_at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>now(),'updated_at'=>now()]);
            return true;
        },3);
    }

    public function cancel(int $activityId, bool $manual = false): void
    {
        DB::transaction(function () use ($activityId,$manual) {
            $a=DB::table('aidos_native_appointments')->where('activity_id',$activityId)->lockForUpdate()->first();
            if (!$a || ($a->state!=='active' && !($manual && $a->state==='missed'))) return;
            DB::table('aidos_native_appointments')->where('id',$a->id)->update(['state'=>'cancelled','revision'=>$a->revision+1,'updated_at'=>now()]);
            DB::table('aidos_robot_runs')->where('activity_id',$activityId)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Встреча отменена','updated_at'=>now('UTC')]);
            DB::table('aidos_native_jobs')->where('activity_id',$activityId)->whereIn('kind',['meeting_24h','meeting_2h','no_show'])->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now()]);
        },3);
    }
}



/** Candidate only. All methods run inside the caller's lead/activity transaction. */
final class ManualAppointmentDebounce
{
    /** Caller must hold the same lead lock used by record() until dispatch completes. */
    public function blocksReminder(int $activityId, ?string $kind = null): bool
    {
        $sync = DB::table('aidos_manual_appointment_sync')->where('activity_id', $activityId)
            ->lockForUpdate()->first();
        if ($sync && $sync->state==='cancelled' && $kind==='no_show') return false;
        return $sync !== null && $sync->state !== 'applied';
    }

    /**
     * Records a relevant authorized CRM save. The caller must lock the lead and
     * activity, and call only when the appointment-relevant state changed.
     * Nothing here gives permission to message a contact or to write Calendar.
     */
    public function record(object $lead, object $activity, int $actorId): int
    {
        if ($actorId < 1 || (int)$lead->id < 1 || (int)$activity->id < 1) {
            throw new \InvalidArgumentException('invalid_identity');
        }
        $now = now('UTC');
        $snapshot = [
            'lead_id' => (int)$lead->id,
            'pipeline_id' => (int)$lead->lead_pipeline_id,
            'stage_id' => (int)$lead->lead_pipeline_stage_id,
            'closed_at' => $lead->closed_at,
            'person_id' => (int)$lead->person_id,
            'activity_id' => (int)$activity->id,
            'type' => $activity->type,
            'start' => $activity->schedule_from,
            'end' => $activity->schedule_to,
            'location' => $activity->location,
            'done' => (bool)$activity->is_done,
        ];
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $fingerprint = hash('sha256', $encoded);
        $table = DB::table('aidos_manual_appointment_sync');
        $table->insertOrIgnore([
            'activity_id' => (int)$activity->id, 'lead_id' => (int)$lead->id,
            'revision' => 0, 'desired_sha256' => str_repeat('0', 64),
            'desired_json' => '{}', 'actor_user_id' => $actorId,
            'state' => 'waiting', 'not_before' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $current = DB::table('aidos_manual_appointment_sync')->where('activity_id', $activity->id)->lockForUpdate()->first();
        if ((int)$current->lead_id !== (int)$lead->id) throw new \DomainException('activity_binding_changed');
        if (hash_equals($current->desired_sha256, $fingerprint)) return (int)$current->revision;
        $revision = (int)$current->revision + 1;
        DB::table('aidos_manual_appointment_sync')->where('activity_id', $activity->id)->update([
            'revision' => $revision, 'desired_sha256' => $fingerprint, 'desired_json' => $encoded,
            'actor_user_id' => $actorId, 'state' => 'waiting',
            'not_before' => $now->copy()->addSeconds(30)->ceilSecond(), 'updated_at' => $now,
        ]);
        // Waiting old calendar edits cannot race the debounce. Claimed writes
        // are retained for readback; their write gate also checks this state.
        DB::table('aidos_native_calendar_edits')->where('activity_id', $activity->id)
            ->where('state', 'waiting')->update(['state' => 'superseded', 'updated_at' => $now]);
        DB::table('aidos_robot_runs')->where('activity_id', $activity->id)->where('state', 'waiting')
            ->update(['state' => 'cancelled', 'reason' => 'Встреча изменена', 'updated_at' => $now]);
        // Waiting only: never replay or misrepresent already claimed/uncertain effects.
        DB::table('aidos_native_jobs')->where('activity_id', $activity->id)
            ->whereIn('kind', ['meeting_24h', 'meeting_2h', 'no_show'])
            ->where('state', 'waiting')->update(['state' => 'cancelled', 'updated_at' => $now]);
        return $revision;
    }
}


/** Candidate: durable claim and locked, single-attempt Calendar boundary. */
final class ManualCalendarSync
{
    /** Claim commits before any external call; old uncertain claims block new writes. */
    public function claim(int $activityId): ?object
    {
        $hint=DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->first();
        if (!$hint) return null;
        return DB::transaction(function() use($hint,$activityId) {
            $lead=DB::table('leads')->where('id',$hint->lead_id)->lockForUpdate()->first();
            $activity=DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $sync=DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->lockForUpdate()->first();
            if (!$lead || !$activity || !$sync || $sync->state!=='waiting' || $sync->not_before>now('UTC')->format('Y-m-d H:i:s')) return null;
            if (DB::table('aidos_manual_calendar_attempts')->where('activity_id',$activityId)->whereIn('state',['claimed','attempting','uncertain'])->lockForUpdate()->exists()) return null;
            if (!$this->valid($lead,$activity,$sync)) {
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->update(['state'=>'failed','updated_at'=>now('UTC')]);return null;
            }
            $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
            $identity=$person?$this->identity($person,$lead,$activity):null;
            if (!$identity) {DB::table('aidos_manual_appointment_sync')->where('activity_id',$activityId)->update(['state'=>'failed','failure_code'=>'person_metadata_ambiguous','updated_at'=>now('UTC')]);return null;}
            $id=DB::table('aidos_manual_calendar_attempts')->insertGetId(['activity_id'=>$activityId,'lead_id'=>$lead->id,'revision'=>$sync->revision,'schedule_from'=>$activity->schedule_from,'schedule_to'=>$activity->schedule_to,'calendar_summary'=>$identity['summary'],'state'=>'claimed','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
            return DB::table('aidos_manual_calendar_attempts')->where('id',$id)->first();
        },1);
    }

    /**
     * The callback does I/O while lead, person, activity and attempt rows stay
     * locked. A crash after the callback leaves the committed claim unresolved;
     * only readback, never another write, may resolve that attempt.
     */
    public function apply(int $attemptId, callable $effect): array
    {
        $hint=DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->first();
        if (!$hint) return ['status'=>'missing'];
        // Commit the irreversible attempt marker before releasing control to I/O.
        // Even a crash before the network call must be reconciled, not replayed.
        if (!DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->where('state','claimed')
            ->update(['state'=>'attempting','updated_at'=>now('UTC')])) return ['status'=>'readback_required'];
        return DB::transaction(function() use($hint,$attemptId,$effect) {
            $lead=DB::table('leads')->where('id',$hint->lead_id)->lockForUpdate()->first();
            $activity=DB::table('activities')->where('id',$hint->activity_id)->lockForUpdate()->first();
            $person=$lead ? DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first() : null;
            $sync=DB::table('aidos_manual_appointment_sync')->where('activity_id',$hint->activity_id)->lockForUpdate()->first();
            $attempt=DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->lockForUpdate()->first();
            if (!$attempt || $attempt->state!=='attempting') return ['status'=>'stale'];
            if (!$lead || !$activity || !$person || !$sync || $sync->state!=='waiting'
                || (int)$sync->revision!==(int)$attempt->revision || !$this->valid($lead,$activity,$sync)) {
                DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'superseded','updated_at'=>now('UTC')]);
                return ['status'=>'stale'];
            }
            $identity=$this->identity($person,$lead,$activity);
            if (!$identity || !hash_equals($attempt->calendar_summary,$identity['summary'])) {
                DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'failed','failure_code'=>'person_metadata_changed','updated_at'=>now('UTC')]);
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activity->id)->update(['state'=>'failed','failure_code'=>'person_metadata_changed','updated_at'=>now('UTC')]);return ['status'=>'failed'];
            }
            $bound=DB::table('aidos_native_calendar_edits')->where('activity_id',$activity->id)->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
            $manualBound=DB::table('aidos_manual_calendar_attempts')->where('activity_id',$activity->id)
                ->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
            if ($manualBound && (!$bound || $manualBound->updated_at >= $bound->updated_at)) $bound=$manualBound;
            $appointment=DB::table('aidos_native_appointments')->where('activity_id',$activity->id)->first();
            // A signed first agreement is not a Calendar write. No retry or move qualifies.
            $firstOwnerSlot = !$bound && $appointment && $appointment->state==='active'
                && (int)$appointment->revision===1 && (int)$sync->revision===1
                && $appointment->event_type===$activity->type
                && $appointment->starts_at===(new \DateTimeImmutable($activity->schedule_from,new \DateTimeZone(config('app.timezone','Asia/Almaty'))))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
                && !DB::table('aidos_manual_calendar_attempts')->where('activity_id',$activity->id)->where('id','!=',$attemptId)->exists()
                && !DB::table('aidos_native_calendar_edits')->where('activity_id',$activity->id)->exists()
                && DB::table('aidos_native_owner_actions')->where('lead_id',$lead->id)->where('action','appointment_agreed')->where('fingerprint',$appointment->agreement_sha256)->exists()
                && app(NativeFlowAppointments::class)->boundConversation($appointment)!==null;
            $gate=['activity_id'=>(int)$activity->id,'revision'=>(int)$sync->revision,'start'=>$activity->schedule_from,'end'=>$activity->schedule_to,'summary'=>$identity['summary'],
                'bound_event_id'=>$bound?->calendar_event_id,'baseline_start'=>$bound?->schedule_from,'baseline_end'=>$bound?->schedule_to,'baseline_summary'=>$bound?->calendar_summary ?? $identity['summary'],
                'first_owner_slot'=>$firstOwnerSlot,'has_prior_appointment'=>(bool)$appointment,'phone'=>$identity['phone'],
                'service'=>(int)$lead->lead_pipeline_id===2?'consulting':'investment',
                'prior_start_utc'=>$appointment?->starts_at];
            $result=$effect($gate);
            $eventId=is_array($result)?($result['event_id']??null):null;
            if (is_string($eventId) && preg_match('/\\A[A-Za-z0-9_-]{5,255}\\z/',$eventId)) {
                DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'confirmed','calendar_event_id'=>$eventId,'updated_at'=>now('UTC')]);
                // Do not release reminder veto until reminder reconciliation is complete.
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activity->id)->update(['state'=>'calendar_confirmed','updated_at'=>now('UTC')]);
                return ['status'=>'calendar_confirmed','event_id'=>$eventId];
            }
            if (is_array($result) && ($result['not_attempted']??false)===true) {
                DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'failed','failure_code'=>'no_external_write','updated_at'=>now('UTC')]);
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$activity->id)->update(['state'=>'failed','failure_code'=>'calendar_preflight','updated_at'=>now('UTC')]);
                return ['status'=>'failed'];
            }
            DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'uncertain','failure_code'=>'readback_required','retry_at'=>now('UTC')->addMinutes(3),'updated_at'=>now('UTC')]);
            return ['status'=>'uncertain'];
        },1);
    }

    /** Readback only: never issues or authorizes a repeated Calendar write. */
    public function readback(int $attemptId, callable $read): array
    {
        $hint=DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->first();
        if (!$hint) return ['status'=>'missing'];
        return DB::transaction(function() use($hint,$attemptId,$read) {
            DB::table('leads')->where('id',$hint->lead_id)->lockForUpdate()->first();
            $sync=DB::table('aidos_manual_appointment_sync')->where('activity_id',$hint->activity_id)->lockForUpdate()->first();
            $attempt=DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->lockForUpdate()->first();
            if (!$attempt || !in_array($attempt->state,['attempting','uncertain'],true)) return ['status'=>'stale'];
            $prior=DB::table('aidos_manual_calendar_attempts')->where('activity_id',$attempt->activity_id)->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
            $old=DB::table('aidos_native_calendar_edits')->where('activity_id',$attempt->activity_id)->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
            if ($prior && (!$old || $prior->updated_at >= $old->updated_at)) $old=$prior;
            $appointment=DB::table('aidos_native_appointments')->where('activity_id',$attempt->activity_id)->first();
            $phone=null;$service=null;
            if (preg_match('/ — \+([0-9]{8,15}) — (Консалтинг|Инвестиции)\z/u',$attempt->calendar_summary,$match)) {
                $phone=$match[1];$service=$match[2]==='Консалтинг'?'consulting':'investment';
            }
            $reply=$read(['activity_id'=>(int)$attempt->activity_id,'start'=>$attempt->schedule_from,'end'=>$attempt->schedule_to,
                'summary'=>$attempt->calendar_summary,'bound_event_id'=>$old?->calendar_event_id,'has_prior_appointment'=>(bool)$appointment,
                'prior_start_utc'=>$appointment?->starts_at,'phone'=>$phone,'service'=>$service]);
            $eventId=is_array($reply)?($reply['event_id']??null):null;
            if (!is_string($eventId) || !preg_match('/\\A[A-Za-z0-9_-]{5,255}\\z/',$eventId)) {
                DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['retry_at'=>now('UTC')->addMinutes(3),'updated_at'=>now('UTC')]);
                return ['status'=>'readback_required'];
            }
            DB::table('aidos_manual_calendar_attempts')->where('id',$attemptId)->update(['state'=>'confirmed','calendar_event_id'=>$eventId,'failure_code'=>null,'updated_at'=>now('UTC')]);
            if ($sync && (int)$sync->revision===(int)$attempt->revision && $sync->state==='waiting') {
                DB::table('aidos_manual_appointment_sync')->where('activity_id',$attempt->activity_id)->update(['state'=>'calendar_confirmed','updated_at'=>now('UTC')]);
            }
            return ['status'=>'confirmed','event_id'=>$eventId];
        },1);
    }

    private function identity(object $person, object $lead, object $activity): ?array
    {
        $numbers=json_decode((string)$person->contact_numbers,true);$phones=[];
        foreach (is_array($numbers)?$numbers:[] as $entry) {
            $raw=is_array($entry)&&is_string($entry['value']??null)?trim($entry['value']):'';
            $phone=PhoneIdentityCoordinator::canonical($raw);
            $international=str_starts_with($raw,'+') || str_starts_with(preg_replace('/\\D+/','',$raw),'00');
            if ($phone!==null && (preg_match('/\\A7[0-9]{10}\\z/',$phone) || ($phone[0]!=='7' && $international))) $phones[$phone]=true;
        }
        if (count($phones)>1) {
            $chosen=app(NativeFlowAppointments::class)->explicitCallPhone($lead,$activity);
            if (!$chosen || !isset($phones[$chosen])) return null;
            $phones=[$chosen=>true];
        }
        $phones=array_keys($phones);$name=trim((string)$person->name);
        if (count($phones)!==1 || $name==='' || mb_strlen($name)>200) return null;
        $direction=(int)$lead->lead_pipeline_id===2?'Консалтинг':'Инвестиции';
        return ['phone'=>(string)$phones[0],'summary'=>($activity->type==='call'?'Созвон':'Встреча').' — '.$name.' — +'.$phones[0].' — '.$direction];
    }

    private function valid(object $lead, object $activity, object $sync): bool
    {
        if ((int)$lead->id!==(int)$sync->lead_id || !app(NativeFlowAppointments::class)->isScheduledLead($lead)
            || $activity->is_done || !in_array($activity->type,['meeting','call'],true)) return false;
        // A cancelled appointment is never re-opened by a stale queued edit.
        // This check precedes any Calendar effect, not only reminder reconciliation.
        $prior=DB::table('aidos_native_appointments')->where('activity_id',$activity->id)->lockForUpdate()->first();
        if ($prior && ((int)$prior->lead_id!==(int)$lead->id || !in_array($prior->state,['active','missed'],true))) return false;
        $links=DB::table('lead_activities')->where('activity_id',$activity->id)->lockForUpdate()->pluck('lead_id')->map(fn($n)=>(int)$n)->all();
        if ($links!==[(int)$lead->id]) return false;
        $localNow=now('UTC')->setTimezone(new \DateTimeZone(config('app.timezone','Asia/Almaty')))->format('Y-m-d H:i:s');
        $slots=DB::table('activities as a')->whereIn('a.id',DB::table('lead_activities')->select('activity_id')->where('lead_id',$lead->id))
            ->whereIn('a.type',['meeting','call'])->where('a.is_done',false)->where('a.schedule_from','>',$localNow)
            ->orderBy('a.id')->limit(2)->lockForUpdate()->pluck('a.id')->map(fn($id)=>(int)$id)->all();
        if ($slots!==[(int)$activity->id]) return false;
        $desired=json_decode($sync->desired_json,true);
        if (!is_array($desired) || !hash_equals($sync->desired_sha256,hash('sha256',$sync->desired_json))) return false;
        foreach (['lead_id'=>(int)$lead->id,'pipeline_id'=>(int)$lead->lead_pipeline_id,'stage_id'=>(int)$lead->lead_pipeline_stage_id,'person_id'=>(int)$lead->person_id,'activity_id'=>(int)$activity->id,'type'=>$activity->type,'start'=>$activity->schedule_from,'end'=>$activity->schedule_to,'location'=>$activity->location,'done'=>(bool)$activity->is_done,'closed_at'=>$lead->closed_at] as $k=>$v)
            if (!array_key_exists($k,$desired) || $desired[$k]!==$v) return false;
        $zone=new \DateTimeZone(config('app.timezone','Asia/Almaty'));
        $start=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$activity->schedule_from,$zone);
        $end=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$activity->schedule_to,$zone);
        return $start && $end && $start->format('Y-m-d H:i:s')===$activity->schedule_from && $end->format('Y-m-d H:i:s')===$activity->schedule_to
            && $start>now('UTC')->toDateTimeImmutable() && $end>$start && $end->getTimestamp()-$start->getTimestamp()<=86400;
    }
}
