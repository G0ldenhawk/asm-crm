<?php
namespace App\Services;

require_once __DIR__.'/NativeFlowAppointments.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Native single-attempt sender. Disabled until source/hold cutover is proven. */
final class NativeFlowDispatcher
{
    public function dispatch(int $jobId): string
    {
        if (@lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false) return 'disabled';
        if (config('aidos_native_flow.enabled', false) !== true || config('aidos_native_flow.staging',false)===true) return 'disabled';
        $clock=now('UTC')->toDateTimeImmutable();
        if (NativeFlowSchedule::reminderTime($clock)>$clock) {
            $job=DB::table('aidos_native_jobs')->where('id',$jobId)->first();
            if (!$job || !$this->hasExactReminderDeadline($job,$clock)) return 'quiet_hours';
        }
        $this->adaptWaitingText($jobId);
        $now=now('UTC')->format('Y-m-d H:i:s');
        $ledger=app(NativeFlowLedger::class);
        $outbound=app(NativeFlowOutbound::class);$attemptId='robot:'.$jobId;
        // Claim and shared reservation commit together. A pre-HTTP schema/DB
        // exception must not strand a job in sending without an attempt.
        $reserved=DB::transaction(function () use($jobId,$now,$ledger,$outbound,$attemptId) {
            $body=null;
            if (!$ledger->claim($jobId,$now,function ($job) use (&$body) { return $this->eligible($job,$body); })) return false;
            $job=DB::table('aidos_native_jobs')->where('id',$jobId)->first();
            $body=$body??$job->body;
            if ($outbound->reserve((int)$job->lead_id,(int)$job->conversation_id,$attemptId,$body)) {
                if ($body!==$job->body) DB::table('aidos_native_jobs')->where('id',$jobId)->where('state','sending')
                    ->update(['body'=>$body,'body_sha256'=>hash('sha256',$body),'updated_at'=>now('UTC')]);
                return true;
            }
            $own=DB::table('aidos_native_outbound_attempts')->where('event_id',$attemptId)->exists();
            DB::table('aidos_native_jobs')->where('id',$jobId)->where('state','sending')->update(['state'=>$own?'uncertain':'waiting','updated_at'=>now('UTC')]);
            return false;
        },1);
        if (!$reserved) return 'guarded';
        // Claim is already durable. Recheck and retain CRM row locks through the
        // provider call; rollback cannot erase the earlier claim or cause a retry.
        try {
            return DB::transaction(function () use ($jobId,$ledger,$outbound,$attemptId) {
                $job=DB::table('aidos_native_jobs')->where('id',$jobId)->lockForUpdate()->first();
                if (!$job || $job->state!=='sending' || !$this->eligible($job)) {
                    DB::table('aidos_native_jobs')->where('id',$jobId)->where('state','sending')->update(['state'=>'cancelled','updated_at'=>now()]);
                    $outbound->cancelBeforeDispatch($attemptId);return 'guard_changed';
                }
                $chat=DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
                $clock=now('UTC')->toDateTimeImmutable();
                if (NativeFlowSchedule::reminderTime($clock)>$clock && !$this->hasExactReminderDeadline($job,$clock)) {
                    // This transaction owns the reservation; no provider call has occurred.
                    DB::table('aidos_native_outbound_attempts')->where('event_id',$attemptId)->where('state','sending')->whereNull('provider_id')->delete();
                    DB::table('aidos_native_jobs')->where('id',$jobId)->update(['state'=>'waiting','retry_at'=>NativeFlowSchedule::reminderTime($clock)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'updated_at'=>now('UTC')]);
                    return 'quiet_hours';
                }
                $response=Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))
                    ->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8)
                    ->post('/api/sendText',['session'=>$chat->session_name,'chatId'=>$chat->chat_id,'text'=>$job->body]);
                $provider=$response->successful() ? AidosWhatsAppTranscript::responseProviderId($response->json()) : null;
                $outbound->submitted($attemptId,is_string($provider)?$provider:null);
                $ledger->submitted($jobId,is_string($provider)?$provider:null,now('UTC')->format('Y-m-d H:i:s'));
                return DB::table('aidos_native_jobs')->where('id',$jobId)->value('state')==='awaiting_receipt'?'awaiting_receipt':'uncertain';
            },1);
        } catch (\Throwable $e) {
            $outbound->submitted($attemptId,null);
            $ledger->submitted($jobId,null,now('UTC')->format('Y-m-d H:i:s'));
            return 'uncertain';
        }
    }

    /** Recover a recently submitted reminder whose send response was lost. Never sends. */
    public function recoverMissingReminderReceipt(int $jobId): bool
    {
        $job = DB::table('aidos_native_jobs')->where('id', $jobId)->first();
        $attempt = DB::table('aidos_native_outbound_attempts')->where('event_id', 'robot:'.$jobId)->first();
        if (!$job || !$attempt || !$this->missingReminderReceipt($job, $attempt)) return false;

        $chat = DB::table('owner_whatsapp_conversations')->where('id', $job->conversation_id)->first();
        if (!$chat || $chat->session_name !== 'default' || (int)$chat->lead_id !== (int)$job->lead_id ||
            !preg_match('/\A[0-9]+@(?:c\.us|lid)\z/', $chat->chat_id)) return false;

        try {
            $response = Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'), '/'))
                ->withHeaders(['X-Api-Key' => (string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5)
                ->get('/api/default/chats/'.rawurlencode($chat->chat_id).'/messages', ['limit' => 40, 'downloadMedia' => 'false']);
            $history = $response->json();
            if (!$response->successful() || !is_array($history) || !array_is_list($history)) return false;
            $started = \Carbon\CarbonImmutable::parse($attempt->created_at, 'UTC')->timestamp;
            $ended = \Carbon\CarbonImmutable::parse($attempt->updated_at, 'UTC')->timestamp;
            $provider = self::matchLostOutboundReceipt($history, $job->body_sha256, $started, $ended);
            if ($provider === null) return false;

            $attached = DB::transaction(function () use ($jobId, $attempt, $job, $chat, $provider) {
                $currentJob = DB::table('aidos_native_jobs')->where('id', $jobId)->lockForUpdate()->first();
                $currentAttempt = DB::table('aidos_native_outbound_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
                $currentChat = DB::table('owner_whatsapp_conversations')->where('id', $chat->id)->lockForUpdate()->first();
                if (!$currentJob || !$currentAttempt || !$currentChat || !$this->missingReminderReceipt($currentJob, $currentAttempt) ||
                    $currentAttempt->updated_at !== $attempt->updated_at || !hash_equals($job->body_sha256, $currentJob->body_sha256) || $currentChat->chat_id !== $chat->chat_id ||
                    $currentChat->session_name !== $chat->session_name || (int)$currentChat->lead_id !== (int)$currentJob->lead_id ||
                    (int)$currentJob->conversation_id !== (int)$chat->id) return false;

                $core = AidosWhatsAppTranscript::providerCore($provider);
                $other = DB::table('aidos_native_outbound_attempts')->where('conversation_id', $chat->id)
                    ->where('id', '!=', $attempt->id)->where('provider_id', 'like', '%'.$core)->lockForUpdate()->exists();
                $manual = DB::table('owner_whatsapp_manual_sends')->where('conversation_id', $chat->id)
                    ->where('provider_id', 'like', '%'.$core)->lockForUpdate()->exists();
                if ($other || $manual) return false;

                $values = ['provider_id' => $provider, 'state' => 'awaiting_receipt', 'updated_at' => now('UTC')];
                DB::table('aidos_native_outbound_attempts')->where('id', $attempt->id)->update($values);
                DB::table('aidos_native_jobs')->where('id', $jobId)->update($values);
                return true;
            }, 1);
            return $attached;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function missingReminderReceipt(object $job, object $attempt): bool
    {
        $appointment = in_array($job->kind, ['meeting_24h', 'meeting_2h'], true)
            && $job->activity_id && $job->appointment_revision;
        $campaign = $job->kind === 'campaign' && !$job->activity_id && !$job->appointment_revision
            && preg_match('/\Acampaign:[1-9][0-9]*(?::g:[a-f0-9]{64})?:[0-4]\z/', $job->identity);
        return ($appointment || $campaign)
            && $job->state === 'uncertain' && $job->provider_id === null
            && $attempt->event_id === 'robot:'.$job->id && $attempt->state === 'uncertain' && $attempt->provider_id === null
            && (int)$attempt->conversation_id === (int)$job->conversation_id && (int)$attempt->lead_id === (int)$job->lead_id
            && is_string($job->body_sha256) && is_string($attempt->body_sha256)
            && hash_equals($job->body_sha256, $attempt->body_sha256);
    }

    public static function matchLostOutboundReceipt(array $history, string $digest, int $started, int $ended): ?string
    {
        if ($started <= 0 || $ended < $started || $ended - $started > 60) return null;

        $matches = [];
        foreach ($history as $message) {
            if (!is_array($message) || ($message['fromMe'] ?? null) !== true ||
                !is_int($message['timestamp'] ?? null) || $message['timestamp'] < $started - 2 || $message['timestamp'] > $ended + 2 ||
                !is_string($message['body'] ?? null) || !hash_equals($digest, hash('sha256', $message['body']))) continue;
            $id = $message['id'] ?? null;
            if (!is_string($id) || !preg_match('/\A(?:true_[0-9]+@(?:c\.us|lid)_)?([a-zA-Z0-9]{12,128})\z/', $id, $parts)) return null;
            $matches[$parts[1]] = in_array($message['ack'] ?? null, [1, 2, 3, 4], true) ? $id : null;
        }

        return count($matches) === 1 ? reset($matches) : null;
    }

    /** Parent receipt and conversation fence for one opt-in no-show follow-up. */
    public static function noShowFollowupReceipt(object $job): ?object
    {
        if (!preg_match('/\Amissed-followup:([1-9][0-9]*)\z/', $job->identity, $match)) return null;
        $parent=DB::table('aidos_native_jobs')->where('id',(int)$match[1])
            ->where('kind','no_show')->where('lead_id',$job->lead_id)->where('conversation_id',$job->conversation_id)
            ->where('activity_id',$job->activity_id)->where('appointment_revision',$job->appointment_revision)
            ->where('state','sent')->whereNotNull('confirmed_at')->lockForUpdate()->first();
        if (!$parent || !$parent->provider_id || !preg_match('/\Amissed:[1-9][0-9]*(?::[1-9][0-9]*)?\z/',$parent->identity) ||
            !hash_equals($parent->event_sha256,$job->event_sha256)) return null;
        $message=self::confirmedJobMessage($parent);
        if (!$message) return null;
        $newInbound=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('direction','inbound')
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','>=',$message->occurred_at))->lockForUpdate()->exists();
        return $newInbound ? null : $message;
    }

    /** Read only a unique matching native provider receipt. */
    public static function confirmedJobMessage(object $job): ?object
    {
        if (!$job->provider_id) return null;
        $core=AidosWhatsAppTranscript::providerCore($job->provider_id);
        if ($core==='') return null;
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)
            ->where('direction','outbound')->whereIn('delivery_status',['sent','delivered','read','played'])
            ->whereNotNull('occurred_at')->lockForUpdate()->get()
            ->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===$core &&
                hash_equals($job->body_sha256,hash('sha256',$m->body)));
        return $messages->count()===1 ? $messages->first() : null;
    }

    /** 30/20 allows late evening but not midnight to 09:00; only for the bound current campaign step. */
    private function hasExactReminderDeadline(object $job, \DateTimeImmutable $clock): bool
    {
        if ($job->kind!=='campaign') return $this->hasExactAppointmentDeadline($job);

        $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$job->lead_id)
            ->where('state','waiting')->first();
        return NativeFlowSchedule::earlyTime($clock)==$clock && $campaign && NativeFlowSchedule::keepsEarlyDeadline($campaign)
            && NativeFlowSchedule::currentJob($campaign,$job);
    }

    /** Exact event offsets bypass quiet hours; custom appointment edits do not. */
    private function hasExactAppointmentDeadline(object $job): bool
    {
        $window=NativeFlowSchedule::appointmentWindow($job);
        if ($window===null) return false;
        $starts=DB::table('aidos_native_appointments')->where('activity_id',$job->activity_id)
            ->where('lead_id',$job->lead_id)->where('state','active')->where('revision',$job->appointment_revision)
            ->value('starts_at');
        return $starts!==null && NativeFlowSchedule::appointmentDue(new \DateTimeImmutable($starts,new \DateTimeZone('UTC')),$window)
            ->format('Y-m-d H:i:s')===$job->due_at;
    }

    /** Only an unclaimed, source-bound legacy/default job may be adapted. */
    private function adaptWaitingText(int $jobId): void
    {
        DB::transaction(function () use ($jobId) {
            $job=DB::table('aidos_native_jobs')->where('id',$jobId)->lockForUpdate()->first();
            if (!$job || $job->kind!=='campaign' || $job->state!=='waiting') return;
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
            if (!$campaign || !$control || $campaign->state!=='waiting' || $control->stop_or_hold || $control->ingress_pending || (int)$control->conversation_id!==(int)$job->conversation_id || !NativeFlowSchedule::currentJob($campaign,$job)) return;
            if (DB::table('aidos_native_outbound_attempts')->where('event_id','robot:'.$jobId)->lockForUpdate()->exists()) return;
            $step=(int)$campaign->next_step;
            if (!isset(NativeFlowSchedule::TEXTS[$campaign->direction][$step]) || $job->body!==NativeFlowSchedule::body($campaign->direction,$step,false) || !hash_equals($job->body_sha256,hash('sha256',$job->body))) return;
            $safe=NativeFlowSchedule::body($campaign->direction,$step,NativeFlowStop::noCall((int)$job->lead_id,(int)$job->conversation_id));
            $alternative=NativeFlowSchedule::followupAlternative($campaign->direction,$step);
            if ($alternative!==null && !NativeFlowOwnerActions::isReviewedDaily($job) && NativeFlowApply::dailyStageJob($campaign,$job)) {
                $safe=$this->distinctWaitingText($campaign,$job,$safe,$alternative);
            }
            if ($safe!==$job->body) DB::table('aidos_native_jobs')->where('id',$jobId)->where('state','waiting')->update(['body'=>$safe,'body_sha256'=>hash('sha256',$safe),'updated_at'=>now('UTC')]);
        },1);
    }

    private function distinctWaitingText(object $campaign, object $job, string $standard, string $alternative): string
    {
        $guard=app(NativeFlowDuplicateGuard::class);
        $probe=clone $job;
        $probe->body=$standard;
        $duplicateId=null;
        if ($guard->clear($campaign,$probe,$duplicateId) || !$duplicateId) return $standard;
        $prior=DB::table('owner_whatsapp_messages')->where('id',$duplicateId)->value('body');
        if (!is_string($prior) || trim($prior)===trim($standard)) return $standard;
        $probe->body=$alternative;
        return $guard->clear($campaign,$probe) ? $alternative : $standard;
    }

    /** A verified appointment receipt grants only its own bound job, never a campaign. */
    private function hasAppointmentAuthority(object $job, object $control): bool
    {
        if ($control->authority_digest!==str_repeat('0',64) || !in_array($job->kind,['meeting_24h','meeting_2h','no_show'],true)
            || !$job->activity_id || !$job->appointment_revision) return false;

        $receipts=DB::table('aidos_native_control_receipts')->where('lead_id',$job->lead_id);
        if ($job->kind==='no_show') {
            $key=self::appointmentAuthorityKey($job,(int)$control->revision);
            return $receipts->whereIn('event_id',['appointment-authority:'.$key,'crm-move-authority:'.$key])
                ->where('revision',$control->revision)->where('fingerprint',$key)->lockForUpdate()->exists();
        }

        // Routine ingress updates the contact revision, not the meeting.
        // Recompute each immutable grant using its own issuance revision.
        // eligible() still checks current STOP/HOLD, ingress, target, meeting
        // revision, exact deadline, content and outbound deduplication.
        $grants=$receipts->where('revision','<=',$control->revision)->where(function ($query) use ($job) {
            $query->where('event_id','like','crm-move-authority:%');
            if ($job->kind==='meeting_2h') $query->orWhere('event_id','like','appointment-authority:%');
        })->lockForUpdate()->get(['event_id','revision','fingerprint']);
        foreach ($grants as $grant) {
            $key=self::appointmentAuthorityKey($job,(int)$grant->revision);
            if (hash_equals($key,(string)$grant->fingerprint)
                && in_array($grant->event_id,['appointment-authority:'.$key,'crm-move-authority:'.$key],true)) return true;
        }
        return false;
    }

    public static function appointmentAuthorityKey(object $job, int $revision): string
    {
        return hash('sha256',implode("\0",['appointment-authority/1',$job->id,$job->lead_id,$job->conversation_id,
            $job->identity,$job->event_sha256,$job->due_at,$revision]));
    }

    /** Stage-only check; never claim, reserve, or send a message. */
    public function coveredDailyStep(object $job): bool
    {
        $unused=null;
        return $job->kind==='campaign' && $job->state==='waiting' && $this->eligible($job,$unused,true);
    }

    private function firstMessageChronologyClear(object $campaign, object $origin, string $sourceAt): bool
    {
        $earlier=DB::table('owner_whatsapp_messages')->where('conversation_id',$campaign->conversation_id)
            ->where('id','!=',$origin->id)
            ->where(fn($q)=>$q->whereNull('occurred_at')->orWhere('occurred_at','<=',$sourceAt))
            ->lockForUpdate()->limit(2)->get();
        if ($earlier->isEmpty()) return true;
        if ($earlier->count()!==1 || $campaign->direction!=='investment' || $origin->direction!=='inbound' ||
            !AidosWhatsAppTranscript::inboundCampaignSource($campaign)) return false;

        $message=$earlier->first();
        if ($message->direction!=='outbound' || !$message->occurred_at || $message->occurred_at>=$sourceAt ||
            !in_array($message->delivery_status,['sent','delivered','read','played'],true)) return false;
        $lead=DB::table('leads')->where('id',$campaign->lead_id)->lockForUpdate()->first(['person_id']);
        if (!$lead) return false;
        $first=DB::table('aidos_native_first_contacts')->where('lead_id',$campaign->lead_id)
            ->where('conversation_id',$campaign->conversation_id)->where('person_id',$lead->person_id)
            ->where('direction','investment')->whereIn('state',['awaiting_receipt','sent'])
            ->lockForUpdate()->first();
        $provider=AidosWhatsAppTranscript::providerCore($message->provider_message_id);
        $hash=hash('sha256',$message->body);
        if (!$first || !$provider || !$first->provider_id ||
            AidosWhatsAppTranscript::providerCore($first->provider_id)!==$provider ||
            !hash_equals($first->body_sha256,$hash)) return false;

        $attempt=DB::table('aidos_native_outbound_attempts')->where('event_id','first:'.$first->id)
            ->where('lead_id',$campaign->lead_id)->where('conversation_id',$campaign->conversation_id)
            ->where('state','sent')->lockForUpdate()->first();
        return $attempt && $attempt->provider_id &&
            AidosWhatsAppTranscript::providerCore($attempt->provider_id)===$provider &&
            hash_equals($attempt->body_sha256,$hash);
    }

    private function eligible(object $job, ?string &$dispatchBody = null, bool $requireDuplicate = false): bool
    {
        $lead=DB::table('leads')->where('id',$job->lead_id)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$job->conversation_id)->lockForUpdate()->first();
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
        if (in_array($job->kind,['meeting_24h','meeting_2h','no_show'],true) && $job->activity_id && app(ManualAppointmentDebounce::class)->blocksReminder((int)$job->activity_id,(string)$job->kind)) return false;
        if (NativeFlowOwnerActions::isTerminalDuplicate($job) || NativeFlowOwnerActions::independent573StageOnly($job)) return false;
        $reviewedDaily=NativeFlowOwnerActions::isReviewedDaily($job);
        // Only later no-reply steps retire on ordinary inbound. Early reminders
        // retain their deadline; unresolved ingress and STOP still block sends.
        if ($job->kind==='campaign' && $lead && $chat && $control &&
            (int)$chat->lead_id===(int)$lead->id && (int)$chat->person_id===(int)$lead->person_id && (int)$control->conversation_id===(int)$chat->id) {
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
            // Ordinary replies do not cancel 30–20. Keep explicit owner no-reply
            // instructions and ambiguous chronology fenced.
            if ($campaign && $campaign->state==='waiting' && NativeFlowSchedule::currentJob($campaign,$job) && NativeFlowSchedule::keepsEarlyDeadline($campaign)) {
                if ($control->no_reply_source_id!==null &&
                    NativeFlowIngress::inboundAfterAnchor($campaign,$chat)!==false) return false;
            }
            if ($campaign && $campaign->state==='waiting' && NativeFlowSchedule::currentJob($campaign,$job) && !NativeFlowSchedule::keepsEarlyDeadline($campaign)) {
                $reply=NativeFlowApply::dailyStageJob($campaign,$job)
                    ? NativeFlowApply::morningReply($job) : NativeFlowIngress::inboundAfterAnchor($campaign,$chat);
                if ($reply!==false) {
                    if ($reply===true) DB::table('aidos_native_jobs')->where('id',$job->id)->where('kind','campaign')->where('state','waiting')->update(['state'=>'cancelled','updated_at'=>now('UTC')]);
                    return false;
                }
            }
        }
        if (!$lead || !$chat || !$control || $lead->closed_at!==null || (int)$chat->lead_id!==(int)$lead->id ||
            (int)$chat->person_id!==(int)$lead->person_id || (int)$control->conversation_id!==(int)$chat->id ||
            $control->stop_or_hold || $control->ingress_pending ||
            (!preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)
                && !$this->hasAppointmentAuthority($job,$control) && !$reviewedDaily)) return false;
        $otherAttempts=DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)
            ->where('event_id','!=','robot:'.$job->id)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->get();
        if ($otherAttempts->contains(fn($attempt)=>!NativeFlowOutbound::isOwner8386Continuation($job)
            || !NativeFlowOutbound::isOwner8386PriorAttempt($attempt))) return false;
        $links=DB::table('aidos_sender_links')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)
            ->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if ($links->isEmpty() || $links->pluck('person_id')->unique()->count()!==1 || $chat->canonical_phone!==$links[0]->canonical_phone) return false;
        if (!hash_equals($job->body_sha256,hash('sha256',$job->body))) return false;
        // An existing identical native outbound is never a new job.
        if (!$requireDuplicate && DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->where('body',$job->body)->lockForUpdate()->exists()) return false;
        if ($job->kind==='campaign') {
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$job->lead_id)->lockForUpdate()->first();
            if (!$campaign || $campaign->state!=='waiting' || !NativeFlowSchedule::currentJob($campaign,$job)) return false;
            if ($reviewedDaily && !NativeFlowOwnerActions::reviewedDailyAllowed($job,$campaign,$lead,$chat,$control,true)) return false;
            // Any explicit owner no-reply exception remains source-bound.
            if ($control->no_reply_source_id !== null && (empty($control->no_reply_owner_message_id) || !hash_equals($campaign->source_provider_id,$control->no_reply_source_id))) return false;
            $source=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
                ->where('provider_message_id',$campaign->source_provider_id)->where('direction','outbound')
                ->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->first();
            if (!NativeFlowSchedule::isChatStageCampaign($campaign)
                && (!$source || !hash_equals($campaign->source_sha256,hash('sha256',$source->body)))
                && !AidosWhatsAppTranscript::inboundCampaignSource($campaign)) {
                if (!$campaign->legacy_row_sha256 || !is_string($campaign->legacy_history_json) || !is_string($campaign->legacy_history_sha256) || !hash_equals($campaign->legacy_history_sha256,hash('sha256',$campaign->legacy_history_json))) return false;
                try { $history=json_decode($campaign->legacy_history_json,true,32,JSON_THROW_ON_ERROR); } catch (\Throwable $x) { return false; }
                if (!is_array($history)) return false;
                $proof=array_values(array_filter($history,fn($h)=>is_array($h) && is_string($h['provider_id']??null) && AidosWhatsAppTranscript::providerCore($h['provider_id'])===AidosWhatsAppTranscript::providerCore($campaign->source_provider_id) && is_string($h['body']??null) && hash_equals($campaign->source_sha256,hash('sha256',$h['body'])) && hash_equals($campaign->source_sha256,(string)($h['body_sha256']??'')) && preg_match('/\A[a-f0-9]{64}\z/',(string)($h['evidence_sha256']??''))));
                if (count($proof)!==1) return false;
            }
            if (NativeFlowSchedule::isFirstMessageCampaign($campaign)) {
                $origin=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('provider_message_id',$campaign->source_provider_id)->lockForUpdate()->get();
                $sourceAt=AidosWhatsAppTranscript::firstMessageSourceAt($campaign);
                if ($origin->count()!==1 || !$sourceAt) return false;
                // Ordinary chronology remains fail-closed. The native form
                // greeting can reach WhatsApp just before the client's quiz text.
                if (!NativeFlowSchedule::keepsEarlyDeadline($campaign) &&
                    !$this->firstMessageChronologyClear($campaign,$origin[0],$sourceAt)) return false;
            }
            $clear=app(NativeFlowDuplicateGuard::class)->clear($campaign,$job,$duplicateMessage);
            if ($requireDuplicate ? (!$duplicateMessage || !NativeFlowApply::dailyStageJob($campaign,$job)) : !$clear) return false;
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
            $zone=new \DateTimeZone('UTC');
            $decision=NativeFlowSchedule::decision($campaign->direction,(int)$campaign->next_step,(int)$lead->lead_pipeline_stage_id,
                (int)$campaign->manual_touch,$touch,new \DateTimeImmutable($campaign->due_at,$zone),now('UTC')->toDateTimeImmutable(),true,true,$campaign->state,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
            $alternative=!$reviewedDaily && NativeFlowApply::dailyStageJob($campaign,$job)
                ? NativeFlowSchedule::followupAlternative($campaign->direction,(int)$campaign->next_step) : null;
            return $decision['action']==='send' && (NativeFlowOwnerActions::isIndependentDaily($job)
                || $job->body===$decision['body'] || $job->body===$alternative);
        }
        if (!in_array($job->kind,['meeting_24h','meeting_2h','no_show'],true) || !$job->activity_id || !$job->appointment_revision) return false;
        $appointment=DB::table('aidos_native_appointments')->where('activity_id',$job->activity_id)->where('lead_id',$lead->id)->lockForUpdate()->first();
        if (!$appointment || (int)$appointment->revision!==(int)$job->appointment_revision) return false;
        $start=new \DateTimeImmutable($appointment->starts_at,new \DateTimeZone('UTC'));
        $direction=(int)$lead->lead_pipeline_id===4?'investment':((int)$lead->lead_pipeline_id===2?'consulting':'');
        $map=NativeFlowSchedule::PIPELINES[$direction]??null;
        if (!$map) return false;
        if ($job->kind==='no_show') {
            $stage=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','aidos_no_show')->lockForUpdate()->first();
            $evidence=DB::table('aidos_native_no_shows')->where('appointment_id',$appointment->id)->where('lead_id',$lead->id)->where('transition_sha256',$job->event_sha256)->lockForUpdate()->first();
            if ($appointment->state!=='missed' || !$stage || (int)$lead->lead_pipeline_stage_id!==(int)$stage->id || !$evidence || !hash_equals($evidence->transition_sha256,(string)$job->event_sha256)) return false;
            if (str_starts_with($job->identity,'missed-followup:')) {
                if (!$this->hasAppointmentAuthority($job,$control)) return false;
                $due=new \DateTimeImmutable($job->due_at,new \DateTimeZone('UTC'));
                $local=$due->setTimezone(new \DateTimeZone('Asia/Almaty'));
                $receipt=self::noShowFollowupReceipt($job);
                if (!$receipt || NativeFlowSchedule::firstOpportunityPassed($due,now('UTC')->toDateTimeImmutable())) {
                    DB::table('aidos_native_jobs')->where('id',$job->id)->where('state','waiting')
                        ->update(['state'=>$receipt?'expired_review':'cancelled','updated_at'=>now('UTC')]);
                    return false;
                }
                $parentAt=\Carbon\CarbonImmutable::parse($receipt->occurred_at,config('app.timezone','Asia/Almaty'))->setTimezone('Asia/Almaty');
                return $local->format('H:i:s')==='11:00:00' && $local->format('Y-m-d')===$parentAt->addDay()->format('Y-m-d') &&
                    $job->body===NativeFlowSchedule::body($direction,2,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
            }
            $kind='no_show';
        } else {
            if ($appointment->state!=='active' || (int)$lead->lead_pipeline_stage_id!==$map['meeting'] || $start<=now('UTC')->toDateTimeImmutable() || !hash_equals($appointment->agreement_sha256,(string)$job->event_sha256)) return false;
            $kind=NativeFlowSchedule::appointmentWindow($job);
            if ($kind===null) return false;
            $due=NativeFlowSchedule::appointmentDue($start,$kind);
            // One opportunity at the first minute tick on or after the exact slot.
            if ($job->due_at===$due->format('Y-m-d H:i:s')
                && intdiv(now('UTC')->getTimestamp(),60)>intdiv($due->getTimestamp()+59,60)) {
                DB::table('aidos_native_jobs')->where('id',$job->id)->where('state','waiting')
                    ->update(['state'=>'expired_review','updated_at'=>now('UTC')]);
                return false;
            }
        }
        $standard=NativeFlowSchedule::appointmentText($kind,$appointment->event_type,$start,$appointment->location);
        if ($kind==='no_show') return $job->body===$standard;

        $edited=NativeFlowSchedule::editedAppointmentText($job->kind,$appointment->event_type,$start,$appointment->location);
        $name=preg_replace('/\s+/u',' ',trim((string)DB::table('persons')->where('id',$lead->person_id)->value('name')));
        $name=is_string($name) && preg_match("/\A[\p{L}\p{M}]+(?:[ .'’\x{2010}\x{2011}-][\p{L}\p{M}]+)*\z/u",$name) && mb_strlen($name)<=80 ? $name : '';
        $templates=[$standard,$edited];
        if (DB::table('aidos_native_calendar_edits')->where('activity_id',$appointment->activity_id)
            ->where('appointment_revision',$appointment->revision)->exists()) {
            $templates[]=NativeFlowSchedule::movedAppointmentText($kind,$appointment->event_type,$start,$appointment->location);
        }
        foreach ($templates as $base) {
            $named=$base;
            if ($name!=='') {
                $named=match (true) {
                    str_starts_with($base,'Здравствуйте!') => 'Здравствуйте, '.$name.'!'.substr($base,strlen('Здравствуйте!')),
                    str_starts_with($base,'Добрый день!') => 'Добрый день, '.$name.'!'.substr($base,strlen('Добрый день!')),
                    default => $name.', '.mb_strtolower(mb_substr($base,0,1)).mb_substr($base,1),
                };
            }
            if ($job->body!==$base && $job->body!==$named) continue;
            if ($job->state==='sending') return $job->body===$named;
            if ($named!==$job->body && DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
                ->where('direction','outbound')->where('body',$named)->lockForUpdate()->exists()) return false;
            $dispatchBody=$named;
            return true;
        }
        return false;
    }
}
