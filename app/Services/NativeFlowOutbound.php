<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Native per-contact reservation shared by UI, Aidos inputs and robot. */
final class NativeFlowOutbound
{
    public function reserve(int $leadId, int $conversationId, string $eventId, string $body, ?array $expectedSource=null, ?array $review=null): bool
    {
        if (!preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/',$eventId) || trim($body)==='') return false;
        return DB::transaction(function () use($leadId,$conversationId,$eventId,$body,$expectedSource,$review) {
            // Owner-source fence follows ingress chat-first ordering for this
            // same conversation; other native send paths retain their old order.
            if ($expectedSource !== null && !DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->where('lead_id',$leadId)->lockForUpdate()->first()) return false;
            // Lock the common phone identity before per-lead rows, avoiding
            // opposite lead locks deadlocking when aliases send concurrently.
            $probe=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->where('lead_id',$leadId)->first();
            if (!$probe || !preg_match('/\A7[0-9]{10}\z/',(string)$probe->canonical_phone)) return false;
            $links=DB::table('aidos_sender_links')->where('canonical_phone',$probe->canonical_phone)->where('inactive_by_adapter',0)->orderBy('sender_hash')->lockForUpdate()->get();
            if ($links->isEmpty()) return false;
            $control=DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->lockForUpdate()->first();
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$conversationId)->where('lead_id',$leadId)->lockForUpdate()->first();
            if (!$control || !$chat || (int)$control->conversation_id!==$conversationId || $chat->canonical_phone!==$probe->canonical_phone) return false;
            $marker = null;
            if ($review !== null) {
                if ($expectedSource !== null || !str_starts_with($eventId, 'crm-ui:')) return false;
                $marker = $this->reviewedManualMarker($chat, $control, $eventId, $body, $review);
                if (DB::table('aidos_native_control_receipts')->where('event_id', $marker)->lockForUpdate()->exists()) return false;
            } elseif (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$chat->canonical_phone))->lockForUpdate()->exists() &&
                !NativeFlowOwnerActions::independentDailyReservation($leadId,$chat,$control,$eventId,$body) &&
                (!NativeFlowOwnerActions::independent573ForAttempt($leadId,$conversationId,$eventId,$body) ||
                (str_starts_with($eventId,'robot:') && $body===NativeFlowSchedule::body('consulting',4,false)))) return false;
            $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$chat->canonical_phone)->select('id');
            $blockingControls = DB::table('aidos_native_contact_controls')->whereIn('conversation_id', $aliases)
                ->where(fn($q) => $q->where('stop_or_hold', true)->orWhere('ingress_pending', true))->lockForUpdate()->get();
            $reviewed = false;
            if ($blockingControls->count() === 1 && isset($expectedSource['owner_source_at'],$expectedSource['reply_lead_id']) &&
                str_starts_with($eventId,'aidos:') && (int)$blockingControls->first()->lead_id === $leadId) {
                $anchor = DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->where('id',$expectedSource['message_id'])->lockForUpdate()->first();
                $reviewed = $anchor && NativeFlowControlEvents::reviewedFormReply($control,$anchor,$expectedSource['owner_source_at'],$body);
            }
            if ($blockingControls->isNotEmpty() && !$reviewed && ($blockingControls->count() !== 1 ||
                !$this->permitsOwner43059($blockingControls->first(), $chat, $eventId, $expectedSource))) return false;
            $pending=DB::table('aidos_native_outbound_attempts')->whereIn('conversation_id',$aliases)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->get();
            $continuation = $expectedSource === null && preg_match('/\Arobot:([1-9][0-9]*)\z/', $eventId, $matched)
                ? DB::table('aidos_native_jobs')->where('id', (int)$matched[1])->where('lead_id',$leadId)
                    ->where('conversation_id',$conversationId)->where('body',$body)->first()
                : null;
            foreach ($pending as $attempt) {
                if ($continuation && self::isOwner8386Continuation($continuation) && self::isOwner8386PriorAttempt($attempt)) continue;
                if ($expectedSource === null && $review === null
                    && self::matchesOwner8412Manual($chat, $control, $eventId, $body, $attempt, time())
                    && DB::table('leads')->where('id', 266)->where('person_id', $chat->person_id)
                        ->where('lead_pipeline_id', 4)->where('lead_pipeline_stage_id', 27)->whereNull('closed_at')->lockForUpdate()->first()
                    && (int) DB::table('owner_whatsapp_messages')->whereIn('conversation_id', $aliases)
                        ->lockForUpdate()->max('id') === 1362
                    && !DB::table('aidos_native_outbound_attempts')->whereIn('conversation_id', $aliases)
                        ->where('id', '!=', 272)->where('body_sha256', hash('sha256', $body))->lockForUpdate()->exists()
                    && !DB::table('owner_whatsapp_messages')->whereIn('conversation_id', $aliases)
                        ->where('direction', 'outbound')->where('body', $body)->lockForUpdate()->exists()) continue;
                if ($expectedSource === null && $this->isIndependentOwnerReminder($leadId, $conversationId, $eventId, $body, $attempt)) continue;
                if (($expectedSource['client_source_bound']??false) === true && in_array($attempt->state,['awaiting_receipt','uncertain'],true)) continue;
                if ($expectedSource===null || $attempt->state!=='awaiting_receipt' || !is_string($attempt->provider_id) || $attempt->provider_id==='') return false;
                $core=AidosWhatsAppTranscript::providerCore($attempt->provider_id);
                $confirmed=$expectedSource['confirmed_provider_outbounds'][$core]??null;
                if (!is_string($confirmed) || !hash_equals($attempt->body_sha256,$confirmed)) return false;
            }
            // Aidos must not answer a client message already answered by a manager.
            // The phone lock serializes this check with manual send reservation.
            if ($expectedSource===null && str_starts_with($eventId,'aidos:')) {
                $lastManual=DB::table('owner_whatsapp_manual_sends')->whereIn('conversation_id',$aliases)->whereIn('state',['sending','submitted','uncertain'])->orderByDesc('id')->lockForUpdate()->first();
                if ($lastManual) {
                    $lastInbound=(int)(DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$aliases)->where('direction','inbound')->max('id') ?? 0);
                    if ($lastInbound <= (int)$lastManual->inbound_message_id) return false;
                }
            }

            if ($expectedSource !== null) {
                // Submitted means provider accepted; it is safe only with its
                // unique receipt-backed canonical transcript and exact body.
                $clientSource = null;
                if (($expectedSource['client_source_bound'] ?? false) === true && !isset($expectedSource['owner_source_at'])) {
                    $clientSource = DB::table('owner_whatsapp_messages')->where('conversation_id', $conversationId)
                        ->where('direction', 'inbound')->where('id', $expectedSource['message_id'])->lockForUpdate()->first();
                    if (!$clientSource || !$clientSource->occurred_at || str_starts_with($clientSource->occurred_at, '0000-')) return false;
                }
                $manual=DB::table('owner_whatsapp_manual_sends')->whereIn('conversation_id',$aliases)->whereIn('state',['preparing','sending','submitted','uncertain'])->lockForUpdate()->get();
                foreach ($manual as $m) {
                    if ($clientSource) {
                        if (!in_array($m->state, ['submitted', 'uncertain'], true)) return false;
                        $anchorTime = DB::table('owner_whatsapp_messages')->where('conversation_id', $m->conversation_id)
                            ->where('direction', 'inbound')->where('id', $m->inbound_message_id)->lockForUpdate()->value('occurred_at');
                        if (!$anchorTime || str_starts_with($anchorTime, '0000-') || $anchorTime >= $clientSource->occurred_at) return false;
                        if ($m->state === 'submitted') {
                            if (!is_string($m->provider_id) || $m->provider_id === '') return false;
                            $core = AidosWhatsAppTranscript::providerCore($m->provider_id);
                            $matched = DB::table('owner_whatsapp_messages')->where('conversation_id', $m->conversation_id)
                                ->where('direction', 'outbound')->whereIn('delivery_status', ['submitted','sent','delivered','read','played'])
                                ->where('occurred_at', '<', $clientSource->occurred_at)->lockForUpdate()->get()
                                ->filter(fn($r) => AidosWhatsAppTranscript::providerCore($r->provider_message_id) === $core
                                    && hash('sha256', (string)$r->body) === $m->body_sha256);
                            if ($matched->count() !== 1) return false;
                        }
                        continue;
                    }
                    if (($expectedSource['client_source_bound']??false) === true && $m->state==='uncertain' && (int)$m->inbound_message_id < (int)$expectedSource['message_id']) continue;
                    if ($m->state!=='submitted' || !is_string($m->provider_id) || $m->provider_id==='') return false;
                    if ((int)$m->inbound_message_id < (int)$expectedSource['message_id']) continue;
                    $core=AidosWhatsAppTranscript::providerCore($m->provider_id);
                    $receipts=DB::table('owner_whatsapp_messages')->where('conversation_id',$m->conversation_id)->where('direction','outbound')->whereIn('delivery_status',['submitted','sent','delivered','read','played'])->lockForUpdate()->get()->filter(fn($r)=>AidosWhatsAppTranscript::providerCore($r->provider_message_id)===$core);
                    if ($receipts->count()!==1 || !is_string($m->body_sha256) || !hash_equals($m->body_sha256,hash('sha256',$receipts->first()->body)) || !isset($expectedSource['confirmed_provider_outbounds'][$core]) || !hash_equals($m->body_sha256,$expectedSource['confirmed_provider_outbounds'][$core])) return false;
                }
                if (!is_int($expectedSource['message_id']??null) || !is_int($expectedSource['revision']??null) || !is_string($expectedSource['message_sha256']??null) || !preg_match('/\A[a-f0-9]{64}\z/',$expectedSource['message_sha256']) || (int)$control->revision!==$expectedSource['revision']) return false;
                if (isset($expectedSource['first_contact_id'])) {
                    $anchor=NativeFlowExternalOutbound::firstContactSource($chat,$expectedSource['first_contact_id']);
                    if ($anchor['message_id']!==$expectedSource['message_id'] ||
                        !hash_equals($anchor['message_sha256'],$expectedSource['message_sha256']) ||
                        strtotime($anchor['received_at']) >= $expectedSource['owner_source_at']) return false;
                } else {
                    $source=DB::table('owner_whatsapp_messages')->where('id',$expectedSource['message_id'])->where('conversation_id',$conversationId)->where('direction','inbound')->lockForUpdate()->first();
                    if (!$source || !hash_equals($expectedSource['message_sha256'],hash('sha256',$source->body))) return false;
                    if (isset($expectedSource['voice_transcript_sha256'])) {
                        if (isset($expectedSource['reply_lead_id']) || $control->no_reply_source_id !== null ||
                            !$source->occurred_at || \Carbon\Carbon::parse($source->occurred_at, config('app.timezone'))->timestamp >= $expectedSource['owner_source_at'] ||
                            DB::table('owner_whatsapp_messages')->whereIn('conversation_id', $aliases)->where('id', '!=', $source->id)
                                ->where(fn($q) => $q->whereNull('occurred_at')->orWhere('occurred_at', '>=', $source->occurred_at))
                                ->when(isset($expectedSource['archived_after_outbound']),fn($q)=>$q->where(fn($q)=>$q
                                    ->whereNull('occurred_at')->orWhere('direction','!=','outbound')
                                    ->orWhere('occurred_at','=', $source->occurred_at)
                                    ->orWhere('occurred_at','>=',\Carbon\Carbon::createFromTimestamp($expectedSource['owner_source_at'],config('app.timezone'))->format('Y-m-d H:i:s'))
                                    ->orWhereNotIn('delivery_status',['sent','delivered','read','played'])))
                                ->lockForUpdate()->exists()) return false;
                        $ingress = DB::table('aidos_native_ingress')->where('lead_id', $leadId)
                            ->where('conversation_id', $conversationId)->where('message_id', $source->id)->lockForUpdate()->first();
                        if (!NativeFlowControlEvents::verifiedVoiceIngress($ingress, $source, $expectedSource['voice_transcript_sha256']) ||
                            DB::table('aidos_native_ingress')->where('lead_id', $leadId)
                                ->where(fn($q) => $q->where('state', 'pending')->orWhere('stop', true))->lockForUpdate()->exists()) return false;
                    }
                    if (isset($expectedSource['reply_lead_id'])) {
                        // Recheck the commercial branch under the same locks as the transport reservation.
                        DB::table('leads')->where('id',$expectedSource['reply_lead_id'])->lockForUpdate()->first();
                        $commercial=NativeFlowControlEvents::explicitFormLead($chat,$source);
                        if (!$commercial && $reviewed && is_int($expectedSource['owner_source_at']??null)) {
                            $commercial=NativeFlowControlEvents::reviewedContinuationForm($chat,$source,$expectedSource['owner_source_at']);
                        }
                        if (!$commercial || (int)$commercial->id!==$expectedSource['reply_lead_id'] ||
                            DB::table('aidos_native_contact_controls')->where('lead_id',$commercial->id)
                            ->where(fn($q)=>$q->where('stop_or_hold',true)->orWhere('ingress_pending',true)->orWhereNotNull('no_reply_source_id'))->lockForUpdate()->exists()) return false;
                    }
                    if ($clientSource) {
                        // A provider event can be imported late. Row IDs describe insert order, not chat order.
                        $superseded = DB::table('owner_whatsapp_messages')->whereIn('conversation_id', $aliases)
                            ->where('id', '!=', $source->id)
                            ->where(fn($q) => $q->whereNull('occurred_at')->orWhere('occurred_at', '0000-00-00 00:00:00')
                                ->orWhere('occurred_at', '>=', $source->occurred_at))
                            ->lockForUpdate()->exists();
                        if ($superseded) return false;
                    } elseif (DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$aliases)->where('direction','inbound')->where(fn($q)=>$q->where('id','>',$source->id)->orWhere('occurred_at','>',$source->occurred_at))->lockForUpdate()->exists()) return false;
                }
            }
            if (DB::table('aidos_native_outbound_attempts')->where('event_id',$eventId)->exists()) return false;
            if ($marker !== null) {
                DB::table('aidos_native_control_receipts')->insert(['event_id'=>$marker,
                    'fingerprint'=>hash('sha256', AidosWire::canonical(json_decode(json_encode($review['payload'], JSON_THROW_ON_ERROR), false, 16, JSON_THROW_ON_ERROR))),
                    'lead_id'=>$leadId, 'revision'=>$control->revision, 'created_at'=>now('UTC')]);
            }
            DB::table('aidos_native_outbound_attempts')->insert(['lead_id'=>$leadId,'conversation_id'=>$conversationId,'event_id'=>$eventId,'body_sha256'=>hash('sha256',$body),'state'=>'sending','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
            return true;
        },1);
    }

    /**
     * A reviewed manual operation may differ from every legacy unknown in a
     * sealed phone fence. Historical rows and all ordinary holds stay intact.
     * Return a one-use audit marker, committed with the actual reservation.
     */
    private function reviewedManualMarker(object $chat, object $control, string $event, string $body, array $review): string
    {
        $p = $review['payload'] ?? null;
        $sig = $review['signature'] ?? null;
        if (!is_array($p) || !is_string($sig) || !NativeFlowOwnerActions::verifyManualRecovery($p, $sig)
            || !is_int($p['owner_at'] ?? null) || time() < $p['owner_at'] || time() >= $p['owner_at'] + 3600
            || !in_array($p['source_session'] ?? null, [('agent:aidos-owner:telegram:direct:'.Tenant::value('actor')), ('agent:orchestrator:telegram:direct:'.Tenant::value('actor'))], true)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/', (string) ($p['source_id'] ?? ''))
            || !preg_match('/\A[1-9][0-9]{0,19}\z/', (string) ($p['continuation_id'] ?? ''))
            || !preg_match('/\A[a-f0-9]{64}\z/', (string) ($p['source_sha256'] ?? ''))
            || ($p['lead'] ?? null) !== (int) $chat->lead_id || ($p['chat'] ?? null) !== (int) $chat->id
            || ($p['person'] ?? null) !== (int) $chat->person_id || ($p['phone'] ?? null) !== $chat->canonical_phone
            || ($p['revision'] ?? null) !== (int) $control->revision || ($p['event'] ?? null) !== $event
            || ($p['body_sha256'] ?? null) !== hash('sha256', $body)
            || $chat->session_name !== 'default' || $control->stop_or_hold || $control->ingress_pending
            || $control->no_reply_source_id !== null || $control->no_reply_owner_message_id !== null
            || @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false) {
            throw new \DomainException('reviewed_manual_authority_changed');
        }

        $lead = DB::table('leads')->where('id', $chat->lead_id)->lockForUpdate()->first();
        $request = DB::table('owner_whatsapp_manual_sends')->where('request_id', substr($event, 7))->lockForUpdate()->first();
        $links = DB::table('aidos_sender_links')->where('canonical_phone', $chat->canonical_phone)->where('inactive_by_adapter', 0)->lockForUpdate()->get();
        $aliases = DB::table('owner_whatsapp_conversations')->where('session_name', 'default')
            ->where(fn ($q) => $q->where('canonical_phone', $chat->canonical_phone)->orWhere('person_id', $chat->person_id))
            ->lockForUpdate()->get();
        if (!$lead || $lead->closed_at !== null || (int) $lead->person_id !== (int) $chat->person_id
            || (int) $lead->lead_pipeline_stage_id !== ($p['stage'] ?? null) || !in_array((int) $lead->lead_pipeline_id, [2, 4], true)
            || !$request || $request->state !== 'preparing' || (int) $request->conversation_id !== (int) $chat->id
            || (int) $request->user_id !== ($p['user'] ?? null) || $request->body_sha256 !== $p['body_sha256']
            || $aliases->count() !== 1 || (int) $aliases[0]->id !== (int) $chat->id
            || $links->contains(fn ($l) => (int) $l->lead_id !== (int) $lead->id || (int) $l->person_id !== (int) $lead->person_id)
            || DB::table('aidos_native_ingress')->where('lead_id', $lead->id)
                ->where(fn ($q) => $q->where('state', 'pending')->orWhere('stop', true))->lockForUpdate()->exists()
            || DB::table('aidos_native_first_contacts')->where('phone', $chat->canonical_phone)
                ->whereIn('state', ['waiting', 'sending', 'awaiting_receipt', 'uncertain'])->lockForUpdate()->exists()
            || DB::table('owner_whatsapp_manual_sends')->where('conversation_id', $chat->id)->where('id', '!=', $request->id)
                ->whereIn('state', ['preparing', 'sending', 'uncertain'])->lockForUpdate()->exists()) {
            throw new \DomainException('reviewed_manual_identity_or_pending');
        }

        $fences = DB::table('aidos_native_phone_blocks')->where('phone_sha256', hash('sha256', $chat->canonical_phone))->lockForUpdate()->get();
        $attempts = $p['attempts'] ?? null;
        if ($fences->count() !== 1 || $fences[0]->reason !== 'legacy_unknown_send'
            || !is_array($attempts) || !array_is_list($attempts) || !$attempts || count($attempts) > 30) {
            throw new \DomainException('reviewed_manual_fence_changed');
        }
        $history = [];
        $entries = [];
        foreach ($attempts as $old) {
            if (!is_int($old['id'] ?? null) || $old['id'] < 1 || isset($entries[$old['id']])
                || ($old['status'] ?? null) !== 'error_after_attempt' || !is_string($old['text'] ?? null)
                || !is_string($old['created_at'] ?? null)
                || strtotime($old['created_at']) >= strtotime($fences[0]->created_at.' UTC')
                || ($old['hash'] ?? null) !== hash('sha256', $chat->canonical_phone."\n".trim($old['text']))) {
                throw new \DomainException('reviewed_manual_bad_attempt_proof');
            }
            $entries[$old['id']] = hash('sha256', 'transport:'.$old['status'].':'.$old['id']);
            $history[] = ['body'=>$old['text'], 'sent_at'=>$old['created_at'], 'body_sha256'=>hash('sha256', $old['text'])];
        }
        sort($entries, SORT_STRING);
        $sealed = json_encode($history, JSON_THROW_ON_ERROR);
        $prior = (object) ['legacy_row_sha256'=>$fences[0]->source_sha256, 'legacy_history_json'=>$sealed,
            'legacy_history_sha256'=>hash('sha256', $sealed), 'active_provider_id'=>null, 'source_provider_id'=>'',
            'next_step'=>0, 'direction'=>(int) $lead->lead_pipeline_id === 4 ? 'investment' : 'consulting'];
        if (!hash_equals($fences[0]->source_sha256, hash('sha256', implode("\n", $entries)))
            || !app(NativeFlowDuplicateGuard::class)->clear($prior, (object) ['conversation_id'=>$chat->id, 'body'=>$body])) {
            throw new \DomainException('reviewed_manual_fence_or_duplicate');
        }

        $latest = DB::table('owner_whatsapp_messages')->where('conversation_id', $chat->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->lockForUpdate()->first();
        if (!$latest || ($p['latest_id'] ?? null) !== (int) $latest->id
            || ($p['latest_sha256'] ?? null) !== hash('sha256', $latest->body)
            || !is_int($p['latest_at'] ?? null) || $p['latest_at'] >= $p['owner_at']) {
            throw new \DomainException('reviewed_manual_context_changed');
        }
        $api = \Illuminate\Support\Facades\Http::baseUrl(rtrim((string) \App\Services\Tenant::value('WHATSAPP_API_URL'), '/'))
            ->withHeaders(['X-Api-Key' => (string) \App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5);
        $session = $api->get('/api/sessions/default');
        $mapping = $api->get('/api/default/lids/pn/'.rawurlencode($chat->canonical_phone));
        $phone = $chat->canonical_phone.'@c.us';
        if (!$session->successful() || $session->json('status') !== 'WORKING'
            || !hash_equals((string) config('aidos_native_flow.account_identity_sha256'), hash('sha256', (string) $session->json('me.id')))
            || !$mapping->successful() || $mapping->json('pn') !== $phone
            || !in_array($chat->chat_id, [$phone, $mapping->json('lid')], true)) {
            throw new \DomainException('reviewed_manual_provider_identity');
        }
        $addresses = array_unique(array_filter([$chat->chat_id, $phone, $mapping->json('lid')]));
        foreach ($addresses as $address) {
            $r = $api->get('/api/default/chats/'.rawurlencode($address).'/messages', ['limit'=>5, 'downloadMedia'=>'false']);
            $rows = $r->json();
            if (!$r->successful() || !is_array($rows) || !array_is_list($rows) || !$rows) {
                throw new \DomainException('reviewed_manual_provider_history');
            }
            $match = 0;
            foreach ($rows as $m) {
                $at = $m['timestamp'] ?? null;
                if (!is_int($at) || $at > $p['latest_at']) throw new \DomainException('reviewed_manual_new_message');
                if ($at === $p['latest_at']) {
                    if (AidosWhatsAppTranscript::providerCore((string) ($m['id'] ?? '')) !== AidosWhatsAppTranscript::providerCore($latest->provider_message_id)
                        || ($m['body'] ?? null) !== $latest->body || ($m['fromMe'] ?? null) !== ($latest->direction === 'outbound')) {
                        throw new \DomainException('reviewed_manual_latest_mismatch');
                    }
                    $match++;
                }
            }
            if ($match !== 1) throw new \DomainException('reviewed_manual_latest_missing');
        }
        return 'reviewed-manual:'.hash('sha256', implode(':', [$p['source_session'], $p['source_id'], $lead->id]));
    }

    private function permitsOwner43059(object $control, object $chat, string $eventId, ?array $source): bool
    {
        return false;
    }

    public function submitted(string $eventId, ?string $providerId): bool
    {
        $valid=is_string($providerId) && preg_match('/\A[A-Za-z0-9_@.:-]{12,128}\z/',$providerId);
        return DB::table('aidos_native_outbound_attempts')->where('event_id',$eventId)->where('state','sending')->update(['state'=>$valid?'awaiting_receipt':'uncertain','provider_id'=>$valid?$providerId:null,'updated_at'=>now('UTC')])===1;
    }
    /** Only the caller that reserved and has not invoked HTTP may use this. */
    public function cancelBeforeDispatch(string $eventId): bool
    {
        return DB::table('aidos_native_outbound_attempts')->where('event_id',$eventId)->where('state','sending')->update(['state'=>'verified_not_sent','updated_at'=>now('UTC')])===1;
    }
    /** Read the exact acknowledged provider message when webhook delivery is delayed/missing. Never sends. */
    public static function isOwner8386Continuation(object $job): bool
    {
        return false;
    }

    public static function isOwner8386PriorAttempt(object $attempt): bool
    {
        return false;
    }

    /** Owner 8370 authorizes only the distinct stage reminder; the old attempt stays unresolved. */
    private function isIndependentOwnerReminder(int $leadId, int $conversationId, string $eventId, string $body, object $attempt): bool
    {
        return false;
    }


    private static function matchesOwner8412Manual(object $chat, object $control, string $event, string $body, object $attempt, int $now): bool
    {
        return false;
    }

    public function refreshReceipt(int $attemptId): bool
    {
        $a=DB::table('aidos_native_outbound_attempts')->where('id',$attemptId)->whereIn('state',['awaiting_receipt','uncertain'])->first();
        if (!$a || !$a->provider_id) return false;
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$a->conversation_id)->where('lead_id',$a->lead_id)->first();
        if (!$chat || $chat->session_name!=='default') return false;
        $core=AidosWhatsAppTranscript::providerCore($a->provider_id);
        $id='true_'.$chat->chat_id.'_'.$core;
        try {
            $r=\Illuminate\Support\Facades\Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5)->get('/api/'.rawurlencode($chat->session_name).'/chats/'.rawurlencode($chat->chat_id).'/messages/'.rawurlencode($id),['downloadMedia'=>'false']);
            $m=$r->json();
            if (!$r->successful() || !is_array($m) || ($m['fromMe']??null)!==true || !is_string($m['id']??null) || AidosWhatsAppTranscript::providerCore($m['id'])!==$core || !is_string($m['body']??null) || !hash_equals($a->body_sha256,hash('sha256',$m['body'])) || !in_array($m['ack']??null,[1,2,3,4],true) || !is_int($m['timestamp']??null)) return false;
            $when=\Carbon\Carbon::createFromTimestampUTC($m['timestamp']);
            if ($when->lt(\Carbon\Carbon::parse($a->created_at,'UTC')->subSeconds(120)) || $when->gt(now('UTC')->addSeconds(120))) return false;
            return DB::transaction(function () use($a,$chat,$m,$when) {
                $current=DB::table('aidos_native_outbound_attempts')->where('id',$a->id)->lockForUpdate()->first();
                $bound=DB::table('owner_whatsapp_conversations')->where('id',$chat->id)->lockForUpdate()->first();
                if (!$current || !in_array($current->state,['awaiting_receipt','uncertain'],true) || $current->provider_id!==$a->provider_id || !$bound || (int)$bound->lead_id!==(int)$a->lead_id || $bound->chat_id!==$chat->chat_id) return false;
                $provider=AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$m['id'],'outbound',$m['body']);
                $values=['direction'=>'outbound','body'=>$m['body'],'delivery_status'=>[1=>'sent',2=>'delivered',3=>'read',4=>'played'][$m['ack']],'occurred_at'=>$when->copy()->setTimezone(config('app.timezone','Asia/Almaty'))->format('Y-m-d H:i:s'),'updated_at'=>now()];
                $old=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('provider_message_id',$provider)->lockForUpdate()->first();
                if ($old) DB::table('owner_whatsapp_messages')->where('id',$old->id)->update($values);
                else DB::table('owner_whatsapp_messages')->insert($values+['conversation_id'=>$chat->id,'provider_message_id'=>$provider,'created_at'=>now()]);
                return $this->confirm((int)$chat->id,$provider);
            },1);
        } catch (\Throwable $e) { return false; }
    }

    public function confirm(int $conversationId, string $providerId): bool
    {
        return DB::transaction(function () use($conversationId,$providerId) {
            $core=AidosWhatsAppTranscript::providerCore($providerId);
            $attempts=DB::table('aidos_native_outbound_attempts')->where('conversation_id',$conversationId)->whereIn('state',['awaiting_receipt','uncertain'])->lockForUpdate()->get()
                ->filter(fn($a)=>$a->provider_id && AidosWhatsAppTranscript::providerCore($a->provider_id)===$core);
            if ($attempts->count()!==1) return false;
            $a=$attempts->first();
            $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$conversationId)->where('direction','outbound')->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->get()
                ->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===$core);
            if ($messages->count()!==1 || !hash_equals($a->body_sha256,hash('sha256',$messages->first()->body))) return false;
            return DB::table('aidos_native_outbound_attempts')->where('id',$a->id)->whereIn('state',['awaiting_receipt','uncertain'])->update(['state'=>'sent','updated_at'=>now('UTC')])===1;
        },1);
    }
}
