<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Fixed first-contact path for post-cutover, source-verified website intake. */
final class NativeFlowFirstContact
{
    public function queueFromIntake(\stdClass $event, string $identity, int $leadId, int $personId, string $receipt, bool $newPerson=false): string
    {
        if (config('aidos_native_flow.enabled',false)!==true || !AidosWire::isWebsiteSchema($event->schema)) return 'disabled';
        $direction=$event->schema===AidosWire::CONSULTING_WEBSITE_SCHEMA?'consulting':'investment';
        $p=$event->payload;$when=new \DateTimeImmutable($p->received_at);$cutover=config('aidos_native_flow.cutover_at');
        if (!is_string($cutover) || $when<new \DateTimeImmutable($cutover) || $p->consent!==true || !preg_match('/\A7[0-9]{10}\z/',$p->phone)) return 'ineligible';
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',$identity)->lockForUpdate()->first();
        $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
        if (!$guard || $guard->receipt_id!==$receipt || !hash_equals($guard->fingerprint,$event->fingerprint) || (int)$guard->lead_id!==$leadId || (int)$guard->person_id!==$personId || !$lead || (int)$lead->person_id!==$personId || $lead->closed_at!==null) return 'guarded';
        $map=NativeFlowSchedule::PIPELINES[$direction];
        if ((int)$lead->lead_pipeline_id!==($direction==='investment'?4:2) || (int)$lead->lead_pipeline_stage_id!==$map['new']) return 'stage_changed';
        $links=DB::table('aidos_sender_links')->where('lead_id',$leadId)->where('person_id',$personId)->where('canonical_phone',$p->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        if (!self::validLinks($direction,$leadId,$personId,$p->phone,$links)) return 'existing_or_ambiguous_conversation';
        $chats=DB::table('owner_whatsapp_conversations')->where('person_id',$personId)->where('session_name','default')->lockForUpdate()->get();
        $existingChat=null;
        if ($chats->count()) {
            if ($chats->count()!==1 || !self::provenIncomingChat($leadId,$personId,$p->phone,(int)$chats[0]->id)) return 'existing_or_ambiguous_conversation';
            $existingChat=(int)$chats[0]->id;
        }
        $now = new \DateTimeImmutable('now');
        $body = $direction === 'investment'
            ? self::investmentGreeting($now)
            : self::consultingGreeting($now);
        // New identities may be initialized only after full native authority cutover.
        // Existing identities without an imported control remain held for review.
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->lockForUpdate()->first();
        if ($existingChat && $control) {
            self::provisionFreshWebhookPerson($event,$identity,$leadId,$personId,$p->phone,$existingChat,$control);
        }
        if (!$control && $newPerson) {
            $cut=DB::table('aidos_native_cutover_state')->where('direction',$direction)->where('phase','active')->whereNotNull('completed_at')->lockForUpdate()->first();
            $blocked=DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$p->phone))->lockForUpdate()->exists();
            if ($cut && !$blocked && preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$cut->coverage_sha256)) {
                DB::table('aidos_native_contact_controls')->insert(['lead_id'=>$leadId,'conversation_id'=>null,'stop_or_hold'=>false,'ingress_pending'=>false,'revision'=>0,'authority_digest'=>hash('sha256',$cut->coverage_sha256.':'.$identity.':'.$p->phone),'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
            }
        }
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$leadId)->orderByDesc('id')->value('id')??0);
        $inserted=DB::table('aidos_native_first_contacts')->insertOrIgnore(['lead_id'=>$leadId,'person_id'=>$personId,'phone'=>$p->phone,'direction'=>$direction,'intake_identity'=>$identity,'intake_fingerprint'=>$event->fingerprint,'intake_receipt'=>$receipt,'body'=>$body,'body_sha256'=>hash('sha256',$body),'manual_touch'=>$touch,'conversation_id'=>$existingChat,'state'=>'waiting','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
        if ($inserted && $direction==='consulting') {
            // This immutable origin is made only in the new intake transaction; never backfill.
            $first=DB::table('aidos_native_first_contacts')->where('lead_id',$leadId)->where('intake_identity',$identity)->lockForUpdate()->first();
            if (!$first || $first->intake_receipt!==$receipt || !hash_equals($first->body_sha256,hash('sha256',$first->body))) throw new \DomainException('first_receipt_origin_changed');
            $proof=self::consultingReceiptOrigin($first);
            $fingerprint=hash('sha256',AidosWire::canonical($proof));
            DB::table('aidos_native_control_receipts')->insert(['event_id'=>'consulting-first-origin:'.hash('sha256',(string)$first->id.':'.$identity),'fingerprint'=>$fingerprint,'lead_id'=>$leadId,'revision'=>0,'created_at'=>now('UTC')]);
        }
        return $inserted?'queued':'already_recorded';
    }

    /** Lift only our own never-modified placeholder, after separately verified form consent. */
    private static function provisionFreshWebhookPerson(\stdClass $event, string $identity, int $leadId, int $personId, string $phone, int $chatId, object $control): void
    {
        if ((int)$control->conversation_id!==$chatId || (int)$control->revision!==0 || !$control->stop_or_hold || !$control->ingress_pending || $control->authority_digest!==str_repeat('0',64) || $control->no_reply_source_id!==null || $control->no_reply_owner_message_id!==null) return;
        try {
            $verified=AidosWire::validate(json_encode($event,JSON_THROW_ON_ERROR),false,'default');
            if (!AidosWire::isWebsiteSchema($verified->schema) || !hash_equals($identity,hash('sha256',AidosWire::canonical($verified->identity)))) return;
        } catch (\Throwable $e) { return; }
        if (!self::provenIncomingChat($leadId,$personId,$phone,$chatId)) return;
        if (DB::table('owner_whatsapp_conversations')->where('session_name','default')->where('canonical_phone',$phone)->lockForUpdate()->count()!==1) return;
        if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$phone))->lockForUpdate()->exists()) return;
        $msg=DB::table('owner_whatsapp_messages')->where('conversation_id',$chatId)->where('direction','inbound')->lockForUpdate()->first();
        if (!$msg) return;
        $proof=(object)['schema'=>'webhook-new-person/1','lead_id'=>$leadId,'person_id'=>$personId,'conversation_id'=>$chatId,'message_id'=>(int)$msg->id,'phone_sha256'=>hash('sha256',$phone)];
        $id='new-person:'.hash('sha256',$leadId.':'.$chatId.':'.$msg->id);
        $receipts=DB::table('aidos_native_control_receipts')->where('lead_id',$leadId)->lockForUpdate()->get();
        $fresh=$receipts->first(fn($r)=>$r->event_id===$id && (int)$r->revision===0 && hash_equals((string)$r->fingerprint,hash('sha256',AidosWire::canonical($proof))));
        if (!$fresh || $receipts->count()!==2) return;
        $direction=$verified->schema===AidosWire::CONSULTING_WEBSITE_SCHEMA?'consulting':'investment';
        if ($direction==='investment' && !str_ends_with(trim($msg->body),'Код заявки: '.$verified->identity->provider_event_id)) return;
        $cut=DB::table('aidos_native_cutover_state')->where('direction',$direction)->where('phase','active')->whereNotNull('completed_at')->lockForUpdate()->first();
        if (!$cut || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$cut->coverage_sha256)) return;
        $digest=hash('sha256',$cut->coverage_sha256.':'.$identity.':'.$phone);
        $changed=DB::table('aidos_native_contact_controls')->where('lead_id',$leadId)->where('conversation_id',$chatId)->where('revision',0)->where('stop_or_hold',true)->where('ingress_pending',true)->where('authority_digest',str_repeat('0',64))->update(['stop_or_hold'=>false,'ingress_pending'=>false,'authority_digest'=>$digest,'revision'=>1,'updated_at'=>now('UTC')]);
        if ($changed!==1) return;
        $authority=(object)['schema'=>'fresh-form-authority/1','lead_id'=>$leadId,'conversation_id'=>$chatId,'person_id'=>$personId,'intake_identity'=>$identity,'intake_fingerprint'=>$event->fingerprint,'coverage_sha256'=>$cut->coverage_sha256,'new_person_fingerprint'=>$fresh->fingerprint,'authority_digest'=>$digest];
        $authorityHash=hash('sha256',AidosWire::canonical($authority));
        DB::table('aidos_native_control_receipts')->insert(['event_id'=>'fresh-form-authority:'.$authorityHash,'fingerprint'=>$authorityHash,'lead_id'=>$leadId,'revision'=>1,'created_at'=>now('UTC')]);
    }

    /** Accept multiple source aliases only when all active links agree on identity. */
    private static function validLinks(string $direction, int $leadId, int $personId, string $phone, $links): bool
    {
        if ($direction!=='consulting') return $links->count()===1;
        if ($links->count()<1) return false;
        $all=DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $identity=DB::table('aidos_sender_links')->where('inactive_by_adapter',0)->where(fn($q)=>$q->where('lead_id',$leadId)->orWhere('person_id',$personId))->lockForUpdate()->get();
        if ($all->count()!==$links->count() || $identity->count()!==$links->count()) return false;
        foreach ($identity as $link) if ((int)$link->lead_id!==$leadId || (int)$link->person_id!==$personId || $link->canonical_phone!==$phone) return false;
        foreach ($all as $link) if ((int)$link->lead_id!==$leadId || (int)$link->person_id!==$personId || $link->canonical_phone!==$phone) return false;
        return true;
    }

    /** Provenance permits chat reuse only. It is never send authority. */
    private static function provenIncomingChat(int $leadId, int $personId, string $phone, int $chatId, ?string $ownAttempt=null): bool
    {
        $chats=DB::table('owner_whatsapp_conversations')->where('person_id',$personId)->where('session_name','default')->lockForUpdate()->get();
        if ($chats->count()!==1) return false;
        $chat=$chats[0];
        if ((int)$chat->id!==$chatId || (int)$chat->lead_id!==$leadId || $chat->canonical_phone!==$phone) return false;
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chatId)->lockForUpdate()->get();
        if ($messages->count()!==1 || $messages[0]->direction!=='inbound') return false;
        $message=$messages[0];
        $ingress=DB::table('aidos_native_ingress')->where('lead_id',$leadId)->lockForUpdate()->get();
        if ($ingress->count()!==1 || (int)$ingress[0]->conversation_id!==$chatId || (int)$ingress[0]->message_id!==(int)$message->id || $ingress[0]->state!=='processed' || $ingress[0]->stop || !$ingress[0]->processed_at || !hash_equals($ingress[0]->body_sha256,hash('sha256',$message->body)) || !hash_equals((string)$ingress[0]->processed_sha256,hash('sha256',$message->body))) return false;
        $proof=(object)['schema'=>'technical-ingress-placeholder/1','lead_id'=>$leadId,'conversation_id'=>$chatId,'message_id'=>(int)$message->id,'body_sha256'=>hash('sha256',$message->body),'plain_text'=>true,'stop'=>false];
        $eventId='technical-placeholder:'.hash('sha256',$leadId.':'.$chatId.':'.$message->id);
        $receipt=DB::table('aidos_native_control_receipts')->where('event_id',$eventId)->where('lead_id',$leadId)->where('revision',0)->lockForUpdate()->first();
        if (!$receipt || !hash_equals($receipt->fingerprint,hash('sha256',AidosWire::canonical($proof)))) return false;
        if (DB::table('aidos_manual_touches')->where('lead_id',$leadId)->lockForUpdate()->exists() || DB::table('aidos_native_owner_actions')->where('lead_id',$leadId)->lockForUpdate()->exists() || DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chatId)->lockForUpdate()->exists() || DB::table('aidos_native_outbound_attempts')->where('lead_id',$leadId)->when($ownAttempt,fn($q)=>$q->where('event_id','!=',$ownAttempt))->lockForUpdate()->exists()) return false;
        return true;
    }

    private static function consultingGreeting(\DateTimeImmutable $now): string
    {
        $opening = self::greetingOpening($now);

        // A validated consulting form already includes the niche and sales headcount.
        return $opening.' Меня зовут Айдос. В программе «Код Дохода 2.0» мы выстраиваем маркетинг и продажи под ключ. Наш менеджер может коротко и бесплатно созвониться с вами, рассказать, как проходит часовой разбор за 75 000 ₸, и объяснить порядок оплаты. Когда вам удобно, чтобы он с вами связался?';
    }

    /** Automated first contact has no dialogue to verify an address by name. */
    private static function greetingOpening(\DateTimeImmutable $now): string
    {
        $hour = (int) $now->setTimezone(new \DateTimeZone('Asia/Almaty'))->format('G');
        return match (true) {
            $hour >= 5 && $hour < 12 => 'Доброе утро!',
            $hour >= 12 && $hour < 18 => 'Добрый день!',
            $hour >= 18 && $hour < 23 => 'Добрый вечер!',
            default => 'Здравствуйте!',
        };
    }

    private static function investmentGreeting(\DateTimeImmutable $now): string
    {
        // The investment form does not collect the applicant's city.
        return self::greetingOpening($now).' Меня зовут Айдос. Проект находится в Алматинской области, в Отеген Батыре. Подскажите, из какого вы города?';
    }

    /** Claim and contact reservation commit before any message POST. */
    public function dispatch(int $id, ?int $expectedLeadId = null, ?string $expectedReceipt = null): string
    {
        if (@lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false) return 'disabled';
        if (config('aidos_native_flow.enabled',false)!==true || config('aidos_native_flow.staging',false)===true) return 'disabled';
        // Quiz identity checks require the phone lock before any row locks.
        $claimed=PhoneIdentityCoordinator::run(function () use($id,$expectedLeadId,$expectedReceipt) {
            $row=DB::table('aidos_native_first_contacts')->where('id',$id)->lockForUpdate()->first();
            if (!$row || $row->state!=='waiting') return false;
            if ($expectedLeadId !== null || $expectedReceipt !== null) {
                if ((int) $row->lead_id !== $expectedLeadId || !is_string($expectedReceipt)
                    || !hash_equals((string) $row->intake_receipt, $expectedReceipt)
                    || $row->provider_id !== null
                    || ($row->retry_at !== null && $row->retry_at > now('UTC')->format('Y-m-d H:i:s'))) {
                    return false;
                }
            }
            if (!$this->current($row,false)) return false;
            return DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','waiting')->update(['state'=>'sending','updated_at'=>now('UTC')])===1;
        },1);
        if (!$claimed) return 'guarded';
        $attempt='first:'.$id;$reserved=false;$dispatchStarted=false;
        try {
            $prepared=PhoneIdentityCoordinator::run(function () use($id,$attempt) {
                $row=DB::table('aidos_native_first_contacts')->where('id',$id)->lockForUpdate()->first();
                if (!$row || $row->state!=='sending' || !$this->current($row,false) || PhoneIdentityCoordinator::matchingPersonIds($row->phone)!==[(int)$row->person_id]) return false;
                $api=Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
                $session=$api->get('/api/sessions/default');$self=(string)data_get($session->json(),'me.id','');$expected=config('aidos_native_flow.account_identity_sha256');
                if (!$session->successful() || data_get($session->json(),'status')!=='WORKING' || !is_string($expected) || !preg_match('/\A[a-f0-9]{64}\z/',$expected) || $self==='' || !hash_equals($expected,hash('sha256',$self))) return false;
                $found=$api->get('/api/contacts/check-exists',['phone'=>$row->phone,'session'=>'default']);$data=$found->json();
                if (!$found->successful() || ($data['numberExists']??false)!==true || ($data['chatId']??null)!==$row->phone.'@c.us') return false;
                $mapped=$api->get('/api/default/lids/pn/'.rawurlencode($row->phone));$m=$mapped->json();
                if (!$mapped->successful() || ($m['pn']??null)!==$row->phone.'@c.us' || (($m['lid']??null)!==null && !preg_match('/\A[0-9]+@lid\z/',$m['lid']))) return false;
                if (DB::table('owner_whatsapp_conversations as c')->leftJoin('persons as p','p.id','=','c.person_id')->where('c.session_name','default')->where('c.chat_id','like','%@lid')->where(function($q){$q->whereNull('p.contact_numbers')->orWhere('p.contact_numbers','[]');})->lockForUpdate()->exists() || !$this->current($row,false)) return false;
                $lead=DB::table('leads')->where('id',$row->lead_id)->first();$stamp=now();
                if ($row->conversation_id) {
                    $chat=(int)$row->conversation_id;
                    if (!NativeFlowOwnerActions::isOwnerPn($row) && !AidosIntake::quizReplyChat($row) && !self::provenIncomingChat((int)$row->lead_id,(int)$row->person_id,$row->phone,$chat)) throw new \RuntimeException('conversation_changed');
                } else {
                    $chat=DB::table('owner_whatsapp_conversations')->insertGetId(['session_name'=>'default','chat_id'=>$row->phone.'@c.us','canonical_phone'=>$row->phone,'person_id'=>$row->person_id,'lead_id'=>$row->lead_id,'owner_id'=>$lead->user_id,'last_activity_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
                    if (DB::table('aidos_native_contact_controls')->where('lead_id',$row->lead_id)->whereNull('conversation_id')->update(['conversation_id'=>$chat,'updated_at'=>now('UTC')])!==1) throw new \RuntimeException('control_changed');
                    DB::table('aidos_native_first_contacts')->where('id',$id)->update(['conversation_id'=>$chat,'updated_at'=>now('UTC')]);
                }
                if (!app(NativeFlowOutbound::class)->reserve((int)$row->lead_id,(int)$chat,$attempt,$row->body)) throw new \RuntimeException('contact_fence_unavailable');
                return true;
            },1);
            if (!$prepared) { DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','sending')->update(['state'=>'waiting','updated_at'=>now('UTC')]);return 'guarded'; }
            $reserved=true;
            return PhoneIdentityCoordinator::run(function () use($id,$attempt,&$dispatchStarted) {
                $row=DB::table('aidos_native_first_contacts')->where('id',$id)->lockForUpdate()->first();
                if (!$row || $row->state!=='sending' || !$this->current($row,true)) {
                    app(NativeFlowOutbound::class)->cancelBeforeDispatch($attempt);
                    DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','sending')->update(['state'=>'guarded','updated_at'=>now('UTC')]);return 'guarded';
                }
                $api=Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'),'/'))->withHeaders(['X-Api-Key'=>(string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(8);
                $recipient=$row->phone.'@c.us';
                $quizChat=AidosIntake::quizReplyChat($row);
                if ($quizChat) {
                    if (!$this->quizProviderReady($api,$row,$quizChat)) {
                        app(NativeFlowOutbound::class)->cancelBeforeDispatch($attempt);
                        DB::table('aidos_native_first_contacts')->where('id',$id)->update(['state'=>'guarded','updated_at'=>now('UTC')]);
                        return 'guarded';
                    }
                    $recipient=$quizChat->chat_id;
                }
                $dispatchStarted=true;
                $reply=$api->post('/api/sendText',['session'=>'default','chatId'=>$recipient,'text'=>$row->body]);
                $provider=$reply->successful() ? AidosWhatsAppTranscript::responseProviderId($reply->json()) : null;
                if (!is_string($provider) || !preg_match('/\A[A-Za-z0-9_@.:-]{12,128}\z/',$provider)) throw new \RuntimeException('delivery_uncertain');
                if (!app(NativeFlowOutbound::class)->submitted($attempt,$provider)) throw new \RuntimeException('fence_state_changed');
                DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','sending')->update(['state'=>'awaiting_receipt','provider_id'=>$provider,'updated_at'=>now('UTC')]);
                return 'awaiting_receipt';
            },1);
        } catch (\Throwable $e) {
            if ($reserved) {
                if ($dispatchStarted) app(NativeFlowOutbound::class)->submitted($attempt,null);
                else app(NativeFlowOutbound::class)->cancelBeforeDispatch($attempt);
            }
            DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','sending')->update(['state'=>$dispatchStarted?'uncertain':($reserved?'guarded':'waiting'),'updated_at'=>now('UTC')]);
            return $dispatchStarted?'uncertain':'guarded';
        }
    }

    private function quizProviderReady(object $api, object $row, object $chat): bool
    {
        $map=$api->get('/api/default/lids/pn/'.rawurlencode($row->phone));
        if (!$map->successful() || $map->json('pn')!==$row->phone.'@c.us' ||
            ($chat->chat_id!==$row->phone.'@c.us' && $map->json('lid')!==$chat->chat_id)) return false;
        $history=$api->get('/api/default/chats/'.rawurlencode($chat->chat_id).'/messages',['limit'=>40,'downloadMedia'=>'false']);
        $messages=$history->json();
        if (!$history->successful() || !is_array($messages) || !array_is_list($messages) || !$messages) return false;
        $stored=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
            ->where('direction','inbound')->get()->keyBy(fn($message)=>AidosWhatsAppTranscript::providerCore($message->provider_message_id));
        if (count($messages)!==$stored->count()) return false;
        foreach ($messages as $message) {
            if (($message['fromMe']??null)!==false || !is_string($message['id']??null) ||
                !is_string($message['body']??null)) return false;
            $core=AidosWhatsAppTranscript::providerCore($message['id']);
            if (!$stored->has($core) || !hash_equals($stored->pull($core)->body,$message['body'])) return false;
        }
        return $stored->isEmpty();
    }

    /** Attach a verified provider ID to the original reservation; never resend. */
    public function recoverMissingFirstReceipt(int $id): bool
    {
        $row = DB::table('aidos_native_first_contacts')->where('id', $id)->first();
        $attempt = DB::table('aidos_native_outbound_attempts')->where('event_id', 'first:'.$id)->first();
        if (!$row || !$attempt || !$this->missingFirstReceipt($row, $attempt)) return false;

        $chat = DB::table('owner_whatsapp_conversations')->where('id', $row->conversation_id)
            ->where('lead_id', $row->lead_id)->where('person_id', $row->person_id)
            ->where('canonical_phone', $row->phone)->where('session_name', 'default')->first();
        if (!$chat || ($chat->chat_id !== $row->phone.'@c.us' && !DB::table('aidos_quiz_whatsapp_handoffs')
            ->where('conversation_id',$chat->id)->where('lead_id',$row->lead_id)->where('phone',$row->phone)
            ->where('remote_id',$chat->chat_id)->where('from_me',false)->exists())) return false;

        try {
            $response = Http::baseUrl(rtrim((string)\App\Services\Tenant::value('WHATSAPP_API_URL'), '/'))
                ->withHeaders(['X-Api-Key' => (string)\App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(5)
                ->get('/api/default/chats/'.rawurlencode($chat->chat_id).'/messages', ['limit' => 40, 'downloadMedia' => 'false']);
            $history = $response->json();
            if (!$response->successful() || !is_array($history) || !array_is_list($history)) return false;
            $started = \Carbon\CarbonImmutable::parse($attempt->created_at, 'UTC')->timestamp;
            $ended = \Carbon\CarbonImmutable::parse($attempt->updated_at, 'UTC')->timestamp;
            $provider = NativeFlowDispatcher::matchLostOutboundReceipt($history, $row->body_sha256, $started, $ended);
            if ($provider === null) return false;
            $matched = collect($history)->first(fn($message) => is_array($message) && ($message['id'] ?? null) === $provider);
            if (!is_int($matched['timestamp'] ?? null)) return false;
            $when = new \DateTimeImmutable('@'.$matched['timestamp']);
            if (NativeFlowSchedule::firstDue($when) <= now('UTC')->toDateTimeImmutable()) return false;

            return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function () use ($row, $attempt, $chat, $provider, $when) {
                $current = DB::table('aidos_native_first_contacts')->where('id', $row->id)->lockForUpdate()->first();
                $reserved = DB::table('aidos_native_outbound_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
                $bound = DB::table('owner_whatsapp_conversations')->where('id', $chat->id)->lockForUpdate()->first();
                if (!$current || !$reserved || !$bound || !$this->missingFirstReceipt($current, $reserved) ||
                    $reserved->created_at !== $attempt->created_at || $reserved->updated_at !== $attempt->updated_at ||
                    !hash_equals($row->body_sha256, $current->body_sha256) || $current->phone !== $row->phone ||
                    (int)$current->conversation_id !== (int)$chat->id ||
                    (int)$bound->lead_id !== (int)$current->lead_id || (int)$bound->person_id !== (int)$current->person_id ||
                    $bound->canonical_phone !== $current->phone || $bound->chat_id !== $chat->chat_id ||
                    $bound->session_name !== 'default' || NativeFlowSchedule::firstDue($when) <= now('UTC')->toDateTimeImmutable()) return false;

                $aliases = DB::table('owner_whatsapp_conversations')->where('canonical_phone', $current->phone)->lockForUpdate()->pluck('id');
                $core = AidosWhatsAppTranscript::providerCore($provider);
                $other = DB::table('aidos_native_outbound_attempts')->whereIn('conversation_id', $aliases)
                    ->where('id', '!=', $reserved->id)->where('provider_id', 'like', '%'.$core)->lockForUpdate()->exists();
                $manual = DB::table('owner_whatsapp_manual_sends')->whereIn('conversation_id', $aliases)
                    ->where('provider_id', 'like', '%'.$core)->lockForUpdate()->exists();
                if ($other || $manual) return false;

                $values = ['provider_id' => $provider, 'state' => 'awaiting_receipt', 'updated_at' => now('UTC')];
                DB::table('aidos_native_outbound_attempts')->where('id', $reserved->id)->update($values);
                DB::table('aidos_native_first_contacts')->where('id', $current->id)->update($values + ['retry_at' => null]);
                return true;
            }, 1), 1);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function missingFirstReceipt(object $row, object $attempt): bool
    {
        return $row->state === 'uncertain' && $row->provider_id === null && $row->conversation_id
            && $attempt->event_id === 'first:'.$row->id && $attempt->state === 'uncertain' && $attempt->provider_id === null
            && (int)$attempt->conversation_id === (int)$row->conversation_id && (int)$attempt->lead_id === (int)$row->lead_id
            && is_string($row->body_sha256) && is_string($attempt->body_sha256)
            && hash_equals($row->body_sha256, $attempt->body_sha256) && hash_equals($row->body_sha256, hash('sha256', $row->body));
    }

    /** Reconcile only a native confirmed receipt; never resend an unknown. */
    public function reconcileReceiptOnly(int $id): string
    {
        return $this->reconcile($id, true);
    }

    // A verified quiz can arrive before both intake and the greeting. Only
    // seed the normal origin worker AFTER receipt, never preempt the greeting.
    private function seedQuizOrigin(object $row, object $chat, object $message): bool
    {
        if ($row->direction!=='investment' || config('aidos_native_flow.enabled')!==true ||
            !DB::getSchemaBuilder()->hasTable('aidos_quiz_whatsapp_handoffs')) return false;
        $h=DB::table('aidos_quiz_whatsapp_handoffs')->where('conversation_id',$chat->id)
            ->orderBy('id')->lockForUpdate()->first();
        if (!$h || $h->from_me || (int)$h->lead_id!==(int)$row->lead_id || $h->phone!==$row->phone ||
            $h->remote_id!==$chat->chat_id || !$h->occurred_at || $h->occurred_at >= $message->occurred_at) return false;
        $identity=hash('sha256',AidosWire::canonical((object)['source'=>'investor_quiz_form','channel'=>'website',
            'account'=>Tenant::value('investment'),'provider_event_id'=>$h->event_id]));
        if (!hash_equals($row->intake_identity,$identity)) return false;
        $in=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
            ->where('provider_message_id',$h->provider_id)->where('direction','inbound')
            ->where('delivery_status','received')->lockForUpdate()->first();
        if (!$in || $in->occurred_at!==$h->occurred_at || $in->body!==$h->body ||
            !DB::table('aidos_native_ingress')->where('message_id',$in->id)->where('lead_id',$row->lead_id)
                ->where('conversation_id',$chat->id)->where('state','processed')->where('stop',0)
                ->where('processed_sha256',hash('sha256',$in->body))->exists()) return false;
        $at=new \DateTimeImmutable($h->occurred_at,new \DateTimeZone(config('app.timezone')));
        app(NativeFirstMessageOrigin::class)->capture((int)$row->lead_id,(int)$chat->id,(int)$in->id,'inbound',$at->getTimestamp(),true);
        return DB::table('aidos_native_first_message_origins')->where('message_id',$in->id)
            ->where('lead_id',$row->lead_id)->where('conversation_id',$chat->id)->where('source_side','inbound')
            ->where('provider_id',$h->provider_id)->where('body_sha256',hash('sha256',$h->body))
            ->where('source_at',$at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'))
            ->whereIn('state',['pending','registered'])->exists();
    }


    public function reconcile(int $id, bool $receiptOnly = false): string
    {
        if (@lstat(config('aidos_native_flow.hold_path',config_path('.aidos-native-cutover-hold')))!==false ||
            config('aidos_native_flow.staging',false)===true) return 'disabled';

        return DB::transaction(function () use($id, $receiptOnly) {
            $row=DB::table('aidos_native_first_contacts')->where('id',$id)->lockForUpdate()->first();
            if (!$row || $row->state!=='awaiting_receipt' || !$row->conversation_id || !$row->provider_id) return 'ineligible';
            $chat=DB::table('owner_whatsapp_conversations')->where('id',$row->conversation_id)
                ->where('lead_id',$row->lead_id)->where('person_id',$row->person_id)
                ->where('canonical_phone',$row->phone)->where('session_name','default')->lockForUpdate()->first();
            if (!$chat) return 'identity_ambiguous';

            $core=AidosWhatsAppTranscript::providerCore($row->provider_id);
            if (!preg_match('/\A[A-Za-z0-9_@.:-]{12,128}\z/',$core)
                || !hash_equals($row->body_sha256,hash('sha256',$row->body))) return 'outbound_receipt_unverified';
            try { $nativeId=AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$row->provider_id,'outbound',$row->body); }
            catch (\DomainException $e) { return 'identity_ambiguous'; }
            $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('provider_message_id',$nativeId)
                ->where('direction','outbound')->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->first();
            if (!$message || $message->occurred_at===null || $message->occurred_at==='') return 'awaiting_receipt';
            if (AidosWhatsAppTranscript::providerCore($message->provider_message_id)!==$core ||
                !hash_equals($row->body_sha256,hash('sha256',$message->body))) return 'outbound_receipt_unverified';

            $attempts=DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)
                ->whereIn('state',['awaiting_receipt','uncertain','sent'])->whereNotNull('provider_id')->lockForUpdate()->get()
                ->filter(fn($attempt)=>AidosWhatsAppTranscript::providerCore($attempt->provider_id)===$core);
            if ($attempts->count()!==1) return 'outbound_receipt_unverified';
            $attempt=$attempts->first();
            if ($attempt->event_id!=='first:'.$id || (int)$attempt->lead_id!==(int)$row->lead_id ||
                !hash_equals($row->body_sha256,$attempt->body_sha256)) return 'outbound_receipt_unverified';

            if (NativeFlowOwnerActions::isOwnerPn($row)) {
                if ($attempt->state!=='sent' && !app(NativeFlowOutbound::class)->confirm((int)$chat->id,$nativeId))
                    return 'awaiting_receipt';
                $attempt=DB::table('aidos_native_outbound_attempts')->where('id',$attempt->id)->lockForUpdate()->first();
                return NativeFlowOwnerActions::completeOwnerPn($row,$message,$attempt);
            }
            // Receipt-only is an explicitly selected consulting row, never an enrollment.
            // Existing normal reconcile and its historical opt-in stay unchanged.
            if ($receiptOnly) {
                if ($row->direction!=='consulting' || $attempt->state!=='sent') return 'outbound_receipt_unverified';
                $updated=DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','awaiting_receipt')->update(['state'=>'sent','updated_at'=>now('UTC')]);
                return $updated===1 ? 'receipt_recorded' : 'ineligible';
            }

            $when=\Carbon\Carbon::parse($message->occurred_at,config('app.timezone','Asia/Almaty'))->utc();
            if ($row->direction==='consulting') {
                // Receipt acknowledgement is not an Aidos decision to enroll.
                if (!self::freshConsultingReceipt($row,$attempt,$when)) return 'outbound_receipt_unverified';
                $control=DB::table('aidos_native_contact_controls')->where('lead_id',$row->lead_id)->lockForUpdate()->first();
                if (!$control || (int)$control->conversation_id!==(int)$chat->id || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)) return 'guarded';
                $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$row->phone)->select('id');
                if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$row->phone))->lockForUpdate()->exists() ||
                    DB::table('aidos_native_contact_controls')->whereIn('conversation_id',$aliases)->where(fn($q)=>$q->where('stop_or_hold',true)->orWhere('ingress_pending',true))->lockForUpdate()->exists()) return 'guarded';
                if ($attempt->state!=='sent' && !app(NativeFlowOutbound::class)->confirm((int)$chat->id,$nativeId)) return 'outbound_receipt_unverified';
                $updated=DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','awaiting_receipt')->update(['state'=>'sent','updated_at'=>now('UTC')]);
                // Seed only a fresh verified receipt; provider timestamp remains independently checked by the native tick.
                $originFrom=config('aidos_native_flow.first_message_from');
                if ($updated===1 && is_string($originFrom) && $originFrom!=='' && $when->toDateTimeImmutable() >= new \DateTimeImmutable($originFrom) && NativeFlowSchedule::firstDue($when->toDateTimeImmutable()) > now('UTC')->toDateTimeImmutable())
                    app(NativeFirstMessageOrigin::class)->capture((int)$row->lead_id,(int)$chat->id,(int)$message->id,'outbound',null,true);
                return $updated===1 ? 'receipt_recorded' : 'ineligible';
            }
            if ($attempt->state==='sent') {
                $status=$this->previouslyConfirmedStatus($row,$attempt,$when);
                if ($status!=='verified') return $status;
            } elseif (!app(NativeFlowOutbound::class)->confirm((int)$chat->id,$nativeId)) {
                return 'outbound_receipt_unverified';
            }

            $event=['direction'=>'outbound','delivery_status'=>'confirmed','business_direction'=>$row->direction,'occurred_at'=>$when->toIso8601String(),'provider_message_id'=>$core,'body'=>$row->body];
            $status=$this->seedQuizOrigin($row,$chat,$message) ? 'registered'
                : app(NativeFlowRegistration::class)->afterConfirmedOutbound($event,(int)$row->conversation_id,(int)$message->id);
            if ($status==='already_registered') {
                $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$row->lead_id)->lockForUpdate()->first();
                if (!$campaign || (int)$campaign->conversation_id!==(int)$row->conversation_id) return 'campaign_conflict';
                if (AidosWhatsAppTranscript::providerCore($campaign->source_provider_id)!==$event['provider_message_id']) {
                    // The verified website chat arrived before its greeting. Keep the one inbound-origin campaign.
                    $inboundOrigin=DB::table('aidos_native_first_message_origins')->where('lead_id',$row->lead_id)
                        ->where('conversation_id',$row->conversation_id)->where('source_side','inbound')->where('state','registered')
                        ->where('provider_id',$campaign->source_provider_id)->where('body_sha256',$campaign->source_sha256)
                        ->where('source_at',$campaign->greeting_at)->lockForUpdate()->exists();
                    $freshForm=DB::table('aidos_native_control_receipts')->where('lead_id',$row->lead_id)
                        ->where('event_id','like','fresh-form-authority:%')->lockForUpdate()->exists();
                    if ($row->direction!=='investment' || !$inboundOrigin || !$freshForm) return 'campaign_conflict';
                }
            } elseif (!in_array($status,['registered','aidos_decision_required'],true)) return $status;
            DB::table('aidos_native_first_contacts')->where('id',$id)->where('state','awaiting_receipt')->update(['state'=>'sent','updated_at'=>now('UTC')]);
            return 'sent';
        },1);
    }

    /** Binds a prospective first-contact to its signed intake and immutable message. */
    private static function consultingReceiptOrigin(object $row): \stdClass
    {
        return (object)['schema'=>'consulting-first-origin/1','first_contact_id'=>(int)$row->id,'lead_id'=>(int)$row->lead_id,'person_id'=>(int)$row->person_id,'phone_sha256'=>hash('sha256',$row->phone),'intake_identity'=>$row->intake_identity,'intake_fingerprint'=>$row->intake_fingerprint,'intake_receipt'=>$row->intake_receipt,'body_sha256'=>$row->body_sha256,'created_at'=>$row->created_at];
    }

    /** A post-install origin marker and original cutover prevent historical replay. */
    private static function freshConsultingReceipt(object $row, object $attempt, \DateTimeInterface $receiptAt): bool
    {
        $id='consulting-first-origin:'.hash('sha256',(string)$row->id.':'.$row->intake_identity);
        $proof=DB::table('aidos_native_control_receipts')->where('event_id',$id)->where('lead_id',$row->lead_id)->where('revision',0)->lockForUpdate()->first();
        if (!$proof || !hash_equals((string)$proof->fingerprint,hash('sha256',AidosWire::canonical(self::consultingReceiptOrigin($row))))) return false;
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',$row->intake_identity)->lockForUpdate()->first();
        if (!$guard || (int)$guard->lead_id!==(int)$row->lead_id || (int)$guard->person_id!==(int)$row->person_id || $guard->receipt_id!==$row->intake_receipt || !hash_equals((string)$guard->fingerprint,(string)$row->intake_fingerprint)) return false;
        $cut=config('aidos_native_flow.cutover_at');
        try {
            if (!is_string($cut) || trim($cut)==='') return false;
            $cutoff=new \DateTimeImmutable($cut);
            $first=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$row->created_at,new \DateTimeZone('UTC'));
            $out=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$attempt->created_at,new \DateTimeZone('UTC'));
            if (!$first || !$out || $first->format('Y-m-d H:i:s')!==$row->created_at || $out->format('Y-m-d H:i:s')!==$attempt->created_at) return false;
            return $first >= $cutoff && $out >= $cutoff && \DateTimeImmutable::createFromInterface($receiptAt) >= $cutoff;
        } catch (\Throwable $e) { return false; }
    }

    /** Webhook/receipt refresh may confirm this exact first attempt before the tick.
     *  Never activate previously confirmed contacts from before the opt-in cutoff.
     */
    private function previouslyConfirmedStatus(object $row, object $attempt, \DateTimeInterface $receiptAt): string
    {
        $from=config('aidos_native_flow.first_contact_sent_reconcile_from.'.$row->direction);
        $utc=new \DateTimeZone('UTC');
        $cutoff=is_string($from) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$from,$utc) : false;
        if (!$cutoff || $cutoff->format('Y-m-d\TH:i:s\Z')!==$from) return 'outbound_receipt_unverified';

        foreach ([$row->created_at,$attempt->created_at] as $createdAt) {
            $created=is_string($createdAt) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$createdAt,$utc) : false;
            if (!$created || $created->format('Y-m-d H:i:s')!==$createdAt || $created<$cutoff) return 'outbound_receipt_unverified';
        }
        $receipt=\DateTimeImmutable::createFromInterface($receiptAt);
        if ($receipt<$cutoff || NativeFlowSchedule::firstDue($receipt)<=now('UTC')) return 'outbound_receipt_unverified';

        // Keep the shared outbound phone-wide hold, including linked chat aliases.
        $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$row->phone)->select('id');
        if (DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$row->phone))->lockForUpdate()->exists() ||
            DB::table('aidos_native_contact_controls')->whereIn('conversation_id',$aliases)
                ->where(fn($query)=>$query->where('stop_or_hold',true)->orWhere('ingress_pending',true))->lockForUpdate()->exists()) return 'guarded';
        return 'verified';
    }

    private function current(object $row, bool $hasConversation): bool
    {
        if (NativeFlowOwnerActions::isOwnerPn($row)) return NativeFlowOwnerActions::ownerPnCurrent($row,true);
        $lead=DB::table('leads')->where('id',$row->lead_id)->lockForUpdate()->first();$control=DB::table('aidos_native_contact_controls')->where('lead_id',$row->lead_id)->lockForUpdate()->first();
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',$row->intake_identity)->lockForUpdate()->first();$map=NativeFlowSchedule::PIPELINES[$row->direction]??null;
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$row->lead_id)->orderByDesc('id')->lockForUpdate()->value('id')??0);
        $links=DB::table('aidos_sender_links')->where('lead_id',$row->lead_id)->where('person_id',$row->person_id)->where('canonical_phone',$row->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
        $quizChat=AidosIntake::quizReplyChat($row);
        $isQuizReply=$row->conversation_id && AidosIntake::isHeldInvestmentQuizChat((int)$row->conversation_id);
        if ($isQuizReply && !$quizChat) return false;
        return (bool)(!DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$row->phone))->lockForUpdate()->exists() && self::validLinks($row->direction,(int)$row->lead_id,(int)$row->person_id,$row->phone,$links) && $lead && $control && $guard && $map && $lead->closed_at===null && (int)$lead->person_id===(int)$row->person_id && (int)$lead->lead_pipeline_stage_id===$map['new'] && $touch===(int)$row->manual_touch &&
            !$control->stop_or_hold && !$control->ingress_pending && preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest) &&
            $guard->receipt_id===$row->intake_receipt && hash_equals($guard->fingerprint,$row->intake_fingerprint) &&
            hash_equals($row->body_sha256,hash('sha256',$row->body)) &&
            ($hasConversation ? ($row->conversation_id && (int)$control->conversation_id===(int)$row->conversation_id && DB::table('owner_whatsapp_conversations')->where('id',$row->conversation_id)->where('person_id',$row->person_id)->where('lead_id',$row->lead_id)->where('canonical_phone',$row->phone)->where('session_name','default')->lockForUpdate()->exists() &&
                (!DB::table('aidos_native_control_receipts')->where('lead_id',$row->lead_id)->where('event_id','like','technical-placeholder:%')->lockForUpdate()->exists() || self::provenIncomingChat((int)$row->lead_id,(int)$row->person_id,$row->phone,(int)$row->conversation_id,'first:'.$row->id))) :
                (($control->conversation_id===null && !$row->conversation_id && !DB::table('owner_whatsapp_conversations')->where('person_id',$row->person_id)->where('session_name','default')->lockForUpdate()->exists()) ||
                 ($row->conversation_id && (int)$control->conversation_id===(int)$row->conversation_id && ($quizChat || self::provenIncomingChat((int)$row->lead_id,(int)$row->person_id,$row->phone,(int)$row->conversation_id))))));
    }
}
