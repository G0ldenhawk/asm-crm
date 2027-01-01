<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Bounded native scheduler pass; disabled until cutover authorization. */
final class NativeFlowTick
{
    public function run(): array
    {
        if (@lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false) return ['status'=>'cutover_hold'];
        if (config('aidos_native_flow.staging',false)===true) return ['status'=>'staging'];
        if (config('aidos_native_flow.enabled',false)!==true) return ['status'=>'disabled'];
        $ledger=app(NativeFlowLedger::class);$apply=app(NativeFlowApply::class);$dispatcher=app(NativeFlowDispatcher::class);$first=app(NativeFlowFirstContact::class);
        $counts=['confirmed'=>0,'applied'=>0,'submitted'=>0];
        // Recover only new first contacts with an independently verified provider timestamp.
        foreach (DB::table('aidos_native_first_message_origins')->where('state','awaiting_timestamp')->where('source_side','outbound')->where('created_at','>=',Tenant::value('cutover'))->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',now('UTC')))->orderBy('retry_at')->orderBy('id')->limit(2)->pluck('id') as $id) {
            try { app(NativeFirstMessageOrigin::class)->refreshConfirmedFirstTimestamp((int)$id); } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::error('native first-message timestamp check failed',['exception'=>get_class($e)]); }
            DB::table('aidos_native_first_message_origins')->where('id',$id)->where('state','awaiting_timestamp')->update(['retry_at'=>now('UTC')->addMinutes(2),'updated_at'=>now('UTC')]);
        }
        // The existing minute tick retries only authenticated, prospective sources.
        $originClock=now('UTC');
        foreach (DB::table('aidos_native_first_message_origins')->where('state','pending')
            ->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',$originClock->format('Y-m-d H:i:s')))
            ->orderBy('retry_at')->orderBy('id')->limit(20)->pluck('id') as $originId) {
            try { app(NativeFirstMessageOrigin::class)->reconcile((int)$originId); }
            catch (\Throwable $e) { \Illuminate\Support\Facades\Log::error('native first-message reconcile failed',['exception'=>get_class($e)]); }
            DB::table('aidos_native_first_message_origins')->where('id',$originId)->where('state','pending')
                ->update(['retry_at'=>$originClock->copy()->addMinute()->format('Y-m-d H:i:s'),'updated_at'=>$originClock]);
        }
        // Recover only exact provider evidence; never repeat the earlier send.
        $receiptClock = now('UTC');
        foreach (DB::table('aidos_native_jobs')->whereIn('kind', ['meeting_24h', 'meeting_2h', 'campaign'])
            ->where('state', 'uncertain')->whereNull('provider_id')
            ->where('updated_at', '>=', $receiptClock->copy()->subDay())
            ->where(fn($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', $receiptClock))
            ->orderBy('retry_at')->orderBy('id')->limit(2)->pluck('id') as $jobId) {
            if (!$dispatcher->recoverMissingReminderReceipt((int)$jobId)) {
                DB::table('aidos_native_jobs')->where('id', $jobId)->where('state', 'uncertain')->whereNull('provider_id')
                    ->update(['retry_at' => $receiptClock->copy()->addMinutes(5)]);
            }
        }
        foreach (DB::table('aidos_native_first_contacts')->where('state', 'uncertain')->whereNull('provider_id')
            ->where('created_at', '>=', $receiptClock->copy()->subDay())
            ->where(fn($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', $receiptClock))
            ->orderBy('retry_at')->orderBy('id')->limit(2)->pluck('id') as $firstId) {
            if (!$first->recoverMissingFirstReceipt((int)$firstId)) {
                DB::table('aidos_native_first_contacts')->where('id', $firstId)->where('state', 'uncertain')->whereNull('provider_id')
                    ->update(['retry_at' => $receiptClock->copy()->addMinutes(5)]);
            }
        }
        foreach (DB::table('aidos_native_outbound_attempts')->whereIn('state',['awaiting_receipt','uncertain'])->whereNotNull('provider_id')->orderBy('id')->limit(20)->get() as $attempt) {
            if (!app(NativeFlowOutbound::class)->confirm((int)$attempt->conversation_id,$attempt->provider_id)) app(NativeFlowOutbound::class)->refreshReceipt((int)$attempt->id);
        }
        // Reconcile time-sensitive first contacts before historical receipts,
        // which may legitimately remain unresolved and otherwise fill every batch.
        $freshSince = now('UTC')->subMinutes(30)->format('Y-m-d H:i:s');
        $firstReceipts = DB::table('aidos_native_first_contacts')->where('state', 'awaiting_receipt')
            ->orderByRaw('CASE WHEN created_at >= ? THEN 0 ELSE 1 END', [$freshSince])
            ->orderBy('id')->limit(20)->pluck('id');
        foreach ($firstReceipts as $id) $first->reconcile((int) $id);
        $clock=now('UTC');
        foreach (DB::table('aidos_native_first_contacts')->where('state','waiting')->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',$clock->format('Y-m-d H:i:s')))->orderBy('retry_at')->orderBy('id')->limit(20)->get() as $row) {
            $status=$first->dispatch((int)$row->id);
            if ($status==='guarded') DB::table('aidos_native_first_contacts')->where('id',$row->id)->where('state','waiting')->update(['retry_at'=>$clock->copy()->addMinutes(5)->format('Y-m-d H:i:s'),'updated_at'=>$clock]);
        }
        foreach (DB::table('aidos_native_jobs')->where('state','awaiting_receipt')->whereNotNull('provider_id')->orderBy('id')->limit(20)->get() as $job) {
            try {
                $nativeId=AidosWhatsAppTranscript::existingProviderId((int)$job->conversation_id,$job->provider_id,'outbound',$job->body);
                $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('provider_message_id',$nativeId)->whereIn('delivery_status',['sent','delivered','read','played'])->first();
                if ($message && $ledger->confirm((int)$job->id,$nativeId,$message->body,\Carbon\Carbon::parse($message->occurred_at,config('app.timezone','Asia/Almaty'))->utc()->format('Y-m-d H:i:s'))) {
                    app(NativeFlowOutbound::class)->confirm((int)$job->conversation_id,$nativeId);$counts['confirmed']++;
                }
            } catch (\Throwable $e) { /* Keep ambiguous provider identity pending. */ }
        }
        foreach (DB::table('aidos_native_jobs')->where('kind','campaign')->where('state','sent')->whereNull('applied_at')->orderBy('id')->limit(20)->get() as $job) {
            if (in_array($apply->apply((int)$job->id),['advanced','complete','manual_change'],true)) $counts['applied']++;
        }
        $now=now('UTC');
        $skipFrom=NativeFlowApply::stageSkipCutoff();
        if ($skipFrom!==null) {
            $local=now('Asia/Almaty');
            $due=$local->copy()->setTime(11,0)->utc()->format('Y-m-d H:i:s');
            foreach (DB::table('aidos_native_jobs as job')
                ->join('aidos_native_campaigns as campaign','campaign.lead_id','=','job.lead_id')
                ->whereIn('campaign.direction',['investment','consulting'])->where('campaign.state','waiting')
                ->whereBetween('campaign.next_step',[2,4])->where('campaign.created_at','>=',$skipFrom)
                ->where('job.kind','campaign')->whereIn('job.state',['waiting','cancelled'])
                ->where('job.created_at','>=',$skipFrom)->where('job.due_at',$due)
                ->where('job.due_at','<=',$now->format('Y-m-d H:i:s'))->whereNull('job.applied_at')
                ->whereExists(fn($q)=>$q->selectRaw('1')->from('owner_whatsapp_messages as message')
                    ->whereColumn('message.conversation_id','job.conversation_id')->where('message.direction','inbound')
                    ->whereNotNull('message.provider_message_id')->where('message.provider_message_id','!=','')
                    ->where('message.occurred_at','>=',$local->copy()->startOfDay()->format('Y-m-d H:i:s'))
                    ->where('message.occurred_at','<',$local->copy()->setTime(11,0)->format('Y-m-d H:i:s')))
                ->orderBy('job.id')->limit(20)->pluck('job.id') as $id) {
                if (in_array($apply->skipForMorningReply((int)$id),['advanced','complete'],true)) $counts['applied']++;
            }
        }
        foreach (DB::table('aidos_native_jobs')->where('state','waiting')->where('due_at','<=',$now->format('Y-m-d H:i:s'))
            // A prebooked second slot is visible, not dispatchable before step zero is applied.
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('aidos_native_campaigns as predecessor')
                ->whereColumn('predecessor.lead_id','aidos_native_jobs.lead_id')
                ->whereColumn('predecessor.conversation_id','aidos_native_jobs.conversation_id')
                ->whereColumn('predecessor.source_event_sha256','aidos_native_jobs.event_sha256')
                ->where('predecessor.state','waiting')->where('predecessor.next_step',0)
                ->where('aidos_native_jobs.kind','campaign')->where('aidos_native_jobs.identity','like','campaign:%:1'))
            ->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',$now->format('Y-m-d H:i:s')))
            ->orderBy('retry_at')->orderBy('due_at')->orderBy('id')->limit(20)->get() as $job) {
            $outcome=$dispatcher->dispatch((int)$job->id);
            if ($outcome==='awaiting_receipt') $counts['submitted']++;
            elseif ($outcome==='guarded' && !$this->retireIfObsolete((int)$job->id)) {
                if ($job->kind==='campaign' && in_array($apply->skipConfirmedDuplicate((int)$job->id),['advanced','complete'],true)) {
                    $counts['applied']++;
                    continue;
                }
                // Due is the owner's immutable deadline, not a retry clock.
                DB::table('aidos_native_jobs')->where('id',$job->id)->where('state','waiting')
                    ->update(['retry_at'=>$now->copy()->addMinutes(5)->format('Y-m-d H:i:s'),'updated_at'=>$now]);
            }
        }
        foreach (DB::table('aidos_native_jobs')->where('kind','no_show')->where('identity','like','missed-followup:%')
            ->where('state','sent')->whereNull('applied_at')->orderBy('id')->limit(20)->pluck('id') as $id) {
            if ($this->applyNoShowFollowup((int)$id)) $counts['applied']++;
        }
        $counts['robots']=app(NativeStageRobots::class)->run();
        return ['status'=>'ok']+$counts;
    }

    /**
     * Select one existing intake before any queue claim. Caller must authenticate
     * the owner instruction; this method does not replace dispatch's live fences.
     */
    public function runFirstContact(int $contactId, int $leadId, string $receipt, bool $inspectOnly): string
    {
        if (@lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false
            || config('aidos_native_flow.enabled', false) !== true
            || config('aidos_native_flow.staging', false) === true) {
            return 'paused';
        }

        $now = now('UTC')->format('Y-m-d H:i:s');
        $matches = DB::table('aidos_native_first_contacts')
            ->where('id', $contactId)
            ->where('lead_id', $leadId)
            ->where('intake_receipt', $receipt)
            ->where('state', 'waiting')
            ->whereNull('provider_id')
            ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', $now))
            ->exists();

        if (!$matches) {
            return 'not_eligible';
        }
        if ($inspectOnly) {
            return 'selected';
        }

        return app(NativeFlowFirstContact::class)->dispatch($contactId, $leadId, $receipt);
    }

    /** Signed, source-pinned recovery of a single pre-existing first contact. */
    public function ownerInitialContact(array $event, bool $execute): array
    {
        throw new \DomainException('private_override_disabled');
    }

    /** Move only after the dependent reminder has its own verified receipt. */
    private function applyNoShowFollowup(int $id): bool
    {
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function() use($id) {
            $job=DB::table('aidos_native_jobs')->where('id',$id)->where('kind','no_show')
                ->where('identity','like','missed-followup:%')->where('state','sent')->whereNull('applied_at')->lockForUpdate()->first();
            if (!$job) return false;
            $lead=DB::table('leads')->where('id',$job->lead_id)->lockForUpdate()->first();
            $map=$lead ? NativeFlowSchedule::PIPELINES[match((int)$lead->lead_pipeline_id){2=>'consulting',4=>'investment',default=>''}] ?? null : null;
            if (!$lead || !$map || $lead->closed_at!==null || !NativeFlowDispatcher::confirmedJobMessage($job)) return false;
            $status=DB::table('lead_pipeline_stages')->where('id',$lead->lead_pipeline_stage_id)->value('code');
            if ($status==='aidos_no_show' && NativeFlowDispatcher::noShowFollowupReceipt($job)) {
                // A same-stage manual edit after scheduling is still authoritative.
                $unchanged=$job->created_at && !DB::table('aidos_manual_touches')->where('lead_id',$lead->id)
                    ->where('created_at','>=',$job->created_at)->lockForUpdate()->exists();
                $mysql=DB::connection()->getDriverName()==='mysql';
                if ($mysql) DB::statement('SET @aidos_adapter_mutation = 1');
                try {
                    app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type'=>'leads',
                        'lead_pipeline_stage_id'=>$map['lost1']],$lead->id,['lead_pipeline_stage_id']);
                } finally {
                    if ($mysql) DB::statement('SET @aidos_adapter_mutation = NULL');
                }
                if ((int)DB::table('leads')->where('id',$lead->id)->value('lead_pipeline_stage_id')!==$map['lost1']) {
                    throw new \RuntimeException('no_show_followup_stage_not_applied');
                }
                // Only a confirmed no-show follow-up can seed its next ordinary
                // daily step. Never replace a stopped campaign or bypass authority.
                $this->continueNoShowAfterReceipt($job,$lead,$map,(bool)$unchanged);
            }
            DB::table('aidos_native_jobs')->where('id',$id)->update(['applied_at'=>now('UTC'),'updated_at'=>now('UTC')]);
            return true;
        },1),1);
    }

    /** Caller holds phone identity + transaction and has just applied the native stage transition. */
    private function continueNoShowAfterReceipt(object $job, object $lead, array $map, bool $unchanged): bool
    {
        $direction=match((int)$lead->lead_pipeline_id) {2=>'consulting',4=>'investment',default=>null};
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
        if (!$unchanged || !$direction || !$control || !$chat || $lead->closed_at!==null ||
            (int)$chat->lead_id!==(int)$lead->id || (int)$chat->person_id!==(int)$lead->person_id ||
            (int)$control->conversation_id!==(int)$chat->id || $control->stop_or_hold || $control->ingress_pending ||
            $control->no_reply_source_id!==null || ($control->no_reply_owner_message_id??null)!==null ||
            !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)) return false;
        $receipt=NativeFlowDispatcher::confirmedJobMessage($job);
        if (!$receipt || !NativeFlowDispatcher::noShowFollowupReceipt($job) || !$job->confirmed_at ||
            (int)DB::table('leads')->where('id',$lead->id)->value('lead_pipeline_stage_id')!==$map['lost1']) return false;
        $phone=(string)$chat->canonical_phone;
        if (!preg_match('/\A7[0-9]{10}\z/',$phone) || DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists()) return false;
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if ($links->isEmpty() || $links->contains(fn($x)=>(int)$x->lead_id!==(int)$lead->id || (int)$x->person_id!==(int)$lead->person_id)) return false;
        if (DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->exists() ||
            DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('kind','campaign')->lockForUpdate()->exists() ||
            DB::table('aidos_robot_runs')->where('lead_id',$lead->id)->where('stage_id',$map['lost1'])->where('state','cancelled')->lockForUpdate()->exists() ||
            DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists() ||
            DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where(fn($q)=>$q->where('state','pending')->orWhere('stop',true))->lockForUpdate()->exists() ||
            DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() ||
            DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('id','!=',$job->id)->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('id','!=',$receipt->id)->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$receipt->occurred_at))->lockForUpdate()->exists()) return false;
        $now=now('UTC');$confirmed=new \DateTimeImmutable($job->confirmed_at,new \DateTimeZone('UTC'));
        $due=NativeFlowSchedule::nextDue($direction,2,$confirmed,$confirmed,$confirmed)->setTimezone(new \DateTimeZone('UTC'));
        if ($due <= $now->toDateTimeImmutable()) return false; // Never replay an expired stage.
        $time=\Carbon\CarbonImmutable::parse($receipt->occurred_at,config('app.timezone','Asia/Almaty'))->utc()->format('Y-m-d H:i:s');
        $source=hash('sha256',$job->body);if (!hash_equals((string)$job->body_sha256,$source) || !NativeFlowSchedule::validBody($direction,2,$job->body)) return false;
        $generation=hash('sha256',implode(':',['no-show-followup-v1',$job->id,$job->event_sha256,$receipt->provider_message_id,$source]));
        $touch=(int)DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id');
        $id=DB::table('aidos_native_campaigns')->insertGetId(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'direction'=>$direction,'source_provider_id'=>$receipt->provider_message_id,'source_sha256'=>$source,'source_event_sha256'=>$generation,'greeting_at'=>$time,'next_step'=>3,'due_at'=>$due->format('Y-m-d H:i:s'),'manual_touch'=>$touch,'expected_stage'=>$map['lost1'],'state'=>'waiting','created_at'=>$now,'updated_at'=>$now]);
        $campaign=(object)['id'=>$id,'legacy_row_sha256'=>null,'source_event_sha256'=>$generation];
        // Receipt-only history binds the existing delivered step to the normal
        // duplicate guard; it is already applied and can never dispatch.
        DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>NativeFlowSchedule::jobIdentity($campaign,2),'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$job->due_at,'body'=>$job->body,'body_sha256'=>$source,'state'=>'sent','provider_id'=>$receipt->provider_message_id,'confirmed_at'=>$job->confirmed_at,'applied_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
        $body=NativeFlowSchedule::body($direction,3,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
        DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>NativeFlowSchedule::jobIdentity($campaign,3),'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$due->format('Y-m-d H:i:s'),'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>$now,'updated_at'=>$now]);
        return true;
    }

    private function retireIfObsolete(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $job=DB::table('aidos_native_jobs')->where('id',$id)->lockForUpdate()->first();
            if (!$job || $job->state!=='waiting') return false;
            $lead=DB::table('leads')->where('id',$job->lead_id)->lockForUpdate()->first();
            if (!$lead) return false; // Unknown identity is held, not guessed obsolete.
            $obsolete=false;
            if ($job->kind==='campaign') {
                $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
                if (!$campaign) return false;
                $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
                $obsolete=$campaign->state!=='waiting' || $lead->closed_at!==null || (int)$campaign->expected_stage!==(int)$lead->lead_pipeline_stage_id || $touch!==(int)$campaign->manual_touch;
                if (!$obsolete && (NativeFlowOwnerActions::isTerminalDuplicate($job) || NativeFlowOwnerActions::isReviewedDaily($job))) {
                    $dueDay=\Carbon\CarbonImmutable::parse($job->due_at,'UTC')->setTimezone('Asia/Almaty')->format('Y-m-d');
                    $obsolete=$dueDay<now('Asia/Almaty')->format('Y-m-d');
                }
                if ($obsolete && $campaign->state==='waiting') DB::table('aidos_native_campaigns')->where('id',$campaign->id)->update(['state'=>'stopped','updated_at'=>now('UTC')]);
            } else {
                $appointment=DB::table('aidos_native_appointments')->where('activity_id',$job->activity_id)->where('lead_id',$lead->id)->lockForUpdate()->first();
                if (!$appointment) return false;
                $direction=(int)$lead->lead_pipeline_id===4?'investment':((int)$lead->lead_pipeline_id===2?'consulting':'');
                $map=NativeFlowSchedule::PIPELINES[$direction]??null;
                if (!$map) return false;
                $stage=$job->kind==='no_show' ? DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','aidos_no_show')->value('id') : $map['meeting'];
                if (!$stage) return false;
                $obsolete=(int)$appointment->revision!==(int)$job->appointment_revision || $lead->closed_at!==null || (int)$lead->lead_pipeline_stage_id!==(int)$stage || ($job->kind==='no_show' ? $appointment->state!=='missed' : $appointment->state!=='active');
            }
            if ($obsolete) DB::table('aidos_native_jobs')->where('id',$id)->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
            return $obsolete;
        },3);
    }
}
