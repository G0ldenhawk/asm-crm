<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Apply a confirmed campaign receipt once; never sends. */
final class NativeFlowApply
{
    public function apply(int $jobId): string
    {
        return $this->applyOutcome($jobId, false);
    }

    public function skipForMorningReply(int $jobId): string
    {
        return $this->skipOutcome($jobId,false);
    }

    public function skipConfirmedDuplicate(int $jobId): string
    {
        return $this->skipOutcome($jobId,true);
    }

    private function skipOutcome(int $jobId, bool $duplicate): string
    {
        $job=DB::table('aidos_native_jobs')->find($jobId,['kind','event_sha256']);
        if ($job && NativeFlowOwnerActions::isTerminalDuplicate($job)) {
            return PhoneIdentityCoordinator::run(fn()=>$this->applyOutcome($jobId,true,$duplicate),3);
        }
        return $this->applyOutcome($jobId,true,$duplicate);
    }

    private function applyOutcome(int $jobId, bool $skip, bool $duplicate=false): string
    {
        return DB::transaction(function () use ($jobId, $skip, $duplicate) {
            $job=DB::table('aidos_native_jobs')->where('id',$jobId)->lockForUpdate()->first();
            if (!$job || $job->kind!=='campaign' || $job->applied_at) return 'ineligible';
            if ($skip ? !in_array($job->state,['waiting','cancelled'],true)
                      : ($job->state!=='sent' || !$job->confirmed_at || !$job->provider_id)) return 'ineligible';
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
            $lead=DB::table('leads')->where('id',$job->lead_id)->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
            $stageOnly=NativeFlowOwnerActions::isTerminalDuplicate($job);
            $reviewedDaily=NativeFlowOwnerActions::isReviewedDaily($job);
            if (!$campaign || !$lead || !$control || $campaign->state!=='waiting' || $lead->closed_at!==null ||
                $control->stop_or_hold || $control->ingress_pending ||
                (int)$job->conversation_id!==(int)$campaign->conversation_id || (int)$control->conversation_id!==(int)$job->conversation_id ||
                (!$stageOnly && !$reviewedDaily && !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest))) return 'guarded';
            if (!NativeFlowSchedule::currentJob($campaign,$job)) return 'obsolete_generation';
            if ($reviewedDaily) {
                $chat=DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
                if (!$chat || !NativeFlowOwnerActions::reviewedDailyAllowed($job,$campaign,$lead,$chat,$control,false)) return 'reviewed_step_guarded';
            }
            if ($stageOnly) {
                if (!$skip || !($marker=NativeFlowOwnerActions::terminalDuplicateMarker($job)) ||
                    !NativeFlowOwnerActions::canApplyTerminalDuplicate($marker,$campaign,$job,$lead,$control)) return 'stage_only_guarded';
            } elseif ($skip) {
                $noSend573=NativeFlowOwnerActions::independent573StageOnly($job) && !$job->provider_id && !$job->confirmed_at &&
                    $job->due_at<=now('UTC')->format('Y-m-d H:i:s') && self::localDue($job)->format('Y-m-d')===now('Asia/Almaty')->format('Y-m-d') &&
                    !DB::table('aidos_native_outbound_attempts')->where('event_id','robot:'.$job->id)->lockForUpdate()->exists();
                // A similar or identical past message blocks sending, but cannot
                // cancel this step or advance the lead without an owner decision.
                if (!$noSend573 && ($duplicate || !$this->canSkip($job,$campaign,$lead,false))) return 'no_stage_skip';
            } else {
                try { $nativeId=AidosWhatsAppTranscript::existingProviderId((int)$job->conversation_id,$job->provider_id,'outbound',$job->body); }
                catch (\Throwable $e) { return 'receipt_identity_ambiguous'; }
                $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('provider_message_id',$nativeId)
                    ->where('direction','outbound')->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->first();
                if (!$message || !hash_equals($job->body_sha256,hash('sha256',$message->body))) return 'receipt_unverified';
                $anchor=AidosWhatsAppTranscript::campaignAnchorAt($campaign);
                if (!$anchor) return 'source_unverified';
                if (!NativeFlowSchedule::keepsEarlyDeadline($campaign) && !self::dailyStageJob($campaign,$job)
                    && DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('direction','inbound')
                    ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$anchor))->lockForUpdate()->exists()) {
                    DB::table('aidos_native_campaigns')->where('id',$campaign->id)->update(['state'=>'stopped','updated_at'=>now('UTC')]);
                    DB::table('aidos_native_jobs')->where('id',$jobId)->update(['applied_at'=>now('UTC'),'updated_at'=>now('UTC')]);
                    return 'client_replied';
                }
            }
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
            if ($touch!==(int)$campaign->manual_touch || (int)$lead->lead_pipeline_stage_id!==(int)$campaign->expected_stage) {
                DB::table('aidos_native_campaigns')->where('id',$campaign->id)->update(['state'=>'stopped','updated_at'=>now()]);
                DB::table('aidos_native_jobs')->where('id',$jobId)->update(['applied_at'=>now(),'updated_at'=>now()]);
                return 'manual_change';
            }
            $step=(int)$campaign->next_step; $map=NativeFlowSchedule::PIPELINES[$campaign->direction]??null;
            if (!$map || (!NativeFlowOwnerActions::isIndependentDaily($job) && !NativeFlowSchedule::validBody($campaign->direction,$step,$job->body))) return 'body_or_step_mismatch';
            $target=[null,null,$map['lost1'],$map['lost2'],$map['manual']][$step];
            $stageChanged = $target!==null && $target!==(int)$lead->lead_pipeline_stage_id;
            if ($stageChanged) {
                $mysql=DB::connection()->getDriverName()==='mysql';
                if ($mysql) DB::statement('SET @aidos_adapter_mutation = 1');
                try { app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads','lead_pipeline_stage_id'=>$target],$lead->id,['lead_pipeline_stage_id']); }
                finally { if ($mysql) DB::statement('SET @aidos_adapter_mutation = NULL'); }
                $read=DB::table('leads')->where('id',$lead->id)->first();
                if (!$read || (int)$read->lead_pipeline_stage_id!==$target || $read->closed_at!==null) throw new \RuntimeException('stage_not_applied');
                // Capture stage-update touches before arming the next job. The lead is still locked.
                $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
                DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('state','waiting')
                    ->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
            }
            if ($step===4 && NativeFlowStop::noCall((int)$lead->id,(int)$job->conversation_id)) {
                $activity=DB::table('activities')->insertGetId(['title'=>'Клиент просил не звонить — только переписка','type'=>'task','schedule_from'=>now(config('app.timezone','Asia/Almaty'))->format('Y-m-d H:i:s'),'schedule_to'=>null,'location'=>null,'is_done'=>0,'user_id'=>$lead->user_id,'created_at'=>now(),'updated_at'=>now()]);
                DB::table('lead_activities')->insert(['lead_id'=>$lead->id,'activity_id'=>$activity]);
                DB::table('person_activities')->insert(['person_id'=>$lead->person_id,'activity_id'=>$activity]);
            }
            $utc=new \DateTimeZone('UTC');
            $confirmed=new \DateTimeImmutable($skip ? $job->due_at : $job->confirmed_at,$utc); $scheduled=new \DateTimeImmutable($campaign->due_at,$utc);$greeting=new \DateTimeImmutable($campaign->greeting_at,$utc);
            // A deliberately postponed early reminder must not arm a day-step in the past.
            if ($step===1 && ($scheduled->setTimezone(new \DateTimeZone('Asia/Almaty'))->format('Y-m-d')>$greeting->setTimezone(new \DateTimeZone('Asia/Almaty'))->format('Y-m-d'))) $greeting=$scheduled;
            if ($target!==null) DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->where('stage_id','!=',$target)->where('state','waiting')->update(['state'=>'cancelled','reason'=>'Этап изменён','updated_at'=>now('UTC')]);
            $next=NativeFlowSchedule::nextDue($campaign->direction,$step,$confirmed,$scheduled,$greeting);$now=now('UTC');
            // An explicit 30/20 command does not also authorize the multi-day campaign.
            if ($step===1 && DB::table('aidos_native_control_receipts')
                ->whereIn('event_id',['consulting-short-campaign:'.$campaign->id,'aidos-short-campaign:'.$campaign->id])->where('lead_id',$campaign->lead_id)->exists()) $next=null;
            $values=['next_step'=>$step+1,'active_provider_id'=>$skip ? $campaign->active_provider_id : $job->provider_id,'state'=>$next?'waiting':'complete','expected_stage'=>$target??$campaign->expected_stage,'manual_touch'=>$touch,'updated_at'=>$now];
            if ($next) {
                $due=$next->setTimezone($utc)->format('Y-m-d H:i:s');
                $identity=NativeFlowSchedule::jobIdentity($campaign,$step+1);
                if ($step===0 && (NativeFlowSchedule::isFirstMessageCampaign($campaign) || NativeFlowSchedule::isChatStageCampaign($campaign))) {
                    // Keep the prebooked row and any later edit, but never send less than
                    // 20 minutes after the confirmed first send.
                    $planned=DB::table('aidos_native_jobs')->where('identity',$identity)
                        ->where('state','waiting')->lockForUpdate()->first();
                    if ($planned) {
                        $due=max($due,$planned->due_at);
                        DB::table('aidos_native_jobs')->where('id',$planned->id)
                            ->update(['due_at'=>$due,'retry_at'=>null,'updated_at'=>$now]);
                    }
                }
                $values['due_at']=$due;
                $body=NativeFlowSchedule::body($campaign->direction,$step+1,NativeFlowStop::noCall((int)$lead->id,(int)$job->conversation_id));
                DB::table('aidos_native_jobs')->insertOrIgnore(['lead_id'=>$lead->id,'conversation_id'=>$job->conversation_id,'identity'=>$identity,'event_sha256'=>NativeFlowSchedule::generation($campaign),'kind'=>'campaign','due_at'=>$due,'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>$now,'updated_at'=>$now]);
            }
            DB::table('aidos_native_campaigns')->where('id',$campaign->id)->update($values);
            $outcome = ['applied_at'=>$now,'updated_at'=>$now];
            if ($skip) $outcome['state']='cancelled';
            DB::table('aidos_native_jobs')->where('id',$jobId)->update($outcome);
            if ($reviewedDaily && $next) {
                $successorCampaign=(object)array_replace((array)$campaign,$values);
                $successor=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($successorCampaign,$step+1))->lockForUpdate()->first();
                if (!$successor) throw new \RuntimeException('reviewed_successor_missing');
                NativeFlowOwnerActions::recordReviewedDailySuccessor($campaign,$job,$successorCampaign,$successor,$control);
            }
            return $next?'advanced':'complete';
        },3);
    }

    public static function stageSkipCutoff(): ?string
    {
        $cutoff = config('aidos_native_flow.stage_skip_from');
        if (!is_string($cutoff) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $cutoff)) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cutoff, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $cutoff) return null;
        return $date->format('Y-m-d H:i:s');
    }

    public static function dailyStageJob(object $campaign, object $job): bool
    {
        $cutoff = self::stageSkipCutoff();
        $step = (int)$campaign->next_step;
        if (!$cutoff || !in_array($campaign->direction,['investment','consulting'],true) || $step < 2 || $step > 4 ||
            $campaign->legacy_row_sha256 || $campaign->created_at < $cutoff || $job->created_at < $cutoff ||
            $job->due_at !== $campaign->due_at) return false;
        return self::localDue($job)->format('H:i:s') === '11:00:00';
    }

    private static function localDue(object $job): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($job->due_at, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Asia/Almaty'));
    }

    public static function morningReply(object $job): ?bool
    {
        $due = self::localDue($job);
        $inbound = DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('direction','inbound');
        if ((clone $inbound)->whereNull('occurred_at')->lockForUpdate()->exists()) return null;
        return $inbound->whereNotNull('provider_message_id')->where('provider_message_id','!=','')
            ->where('occurred_at','>=',$due->setTime(0,0)->format('Y-m-d H:i:s'))
            ->where('occurred_at','<',$due->format('Y-m-d H:i:s'))->lockForUpdate()->exists();
    }

    private function canSkip(object $job, object $campaign, object $lead, bool $duplicate): bool
    {
        if (!self::dailyStageJob($campaign,$job) || (int)$lead->lead_pipeline_id !== ($campaign->direction==='investment'?4:2) ||
            $job->due_at > now('UTC')->format('Y-m-d H:i:s') || $job->provider_id || $job->confirmed_at ||
            self::localDue($job)->format('Y-m-d') !== now('Asia/Almaty')->format('Y-m-d') ||
            !AidosWhatsAppTranscript::campaignAnchorAt($campaign)) return false;

        $chat = DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
        if (!$chat || (int)$chat->lead_id !== (int)$lead->id || (int)$chat->person_id !== (int)$lead->person_id ||
            DB::table('aidos_native_outbound_attempts')->where('conversation_id',$job->conversation_id)
                ->where(fn($q)=>$q->where(fn($own)=>$own->where('event_id','robot:'.$job->id)->where('state','!=','verified_not_sent'))->orWhereIn('state',['sending','awaiting_receipt','uncertain']))
                ->lockForUpdate()->exists()) return false;

        if ($duplicate) {
            if ((DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->lockForUpdate()->exists() &&
                !NativeFlowOwnerActions::isIndependentDaily($job) &&
                !NativeFlowOwnerActions::independent573ForAttempt((int)$lead->id,(int)$chat->id,'robot:'.$job->id,$job->body))
                || DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists()) return false;
            return app(NativeFlowDispatcher::class)->coveredDailyStep($job);
        }
        return self::morningReply($job) === true;
    }
}
