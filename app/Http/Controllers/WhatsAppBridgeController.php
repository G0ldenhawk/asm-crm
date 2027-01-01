<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Throwable;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Models\Pipeline;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\User\Models\User;

class WhatsAppBridgeController extends Controller
{
    private function client()
    {
        return Http::baseUrl(rtrim((string) \App\Services\Tenant::value('WHATSAPP_API_URL'), '/'))
            ->withHeaders(['X-Api-Key' => (string) \App\Services\Tenant::value('WHATSAPP_API_KEY')])
            ->acceptJson()
            ->timeout(8);
    }

    private function sessionState(): array
    {
        try {
            $response = $this->client()->get('/api/sessions/default');
            if ($response->status() === 404) {
                return ['status' => 'NOT_CONNECTED'];
            }

            if (in_array($response->status(), [401, 403], true)) {
                return ['status' => 'GATEWAY_AUTH_ERROR'];
            }

            if (! $response->successful()) {
                return ['status' => 'GATEWAY_UNAVAILABLE'];
            }

            $data = $response->json();

            return ['status' => (string) ($data['status'] ?? 'UNKNOWN')];
        } catch (Throwable) {
            return ['status' => 'GATEWAY_UNAVAILABLE'];
        }
    }

    private function gatewayErrorMessage(string $state): string
    {
        return __('owner_whatsapp::app.'.($state === 'GATEWAY_AUTH_ERROR' ? 'gateway-auth-error' : 'gateway-unavailable'));
    }

    /**
     * Resolve the chat routing ID separately from the contact's phone ID.
     * WAHA NOWEB can use an @lid chat ID while exposing the corresponding
     * phone JID as _data.key.remoteJidAlt. Keep the LID for send/routing and
     * use only the alternate phone JID for CRM contact matching. If it is absent,
     * retain the conversation without inventing a phone number.
     */
    private function webhookRemoteIdentity(array $payload, bool $fromMe): ?array
    {
        $remoteId = (string) ($payload['chatId'] ?? ($fromMe ? ($payload['to'] ?? '') : ($payload['from'] ?? '')));

        if (! $fromMe) {
            $remoteId = (string) ($payload['from'] ?? $remoteId);
        }

        if (preg_match('/^(\d+)@lid$/', $remoteId)) {
            $contactJid = (string) data_get($payload, '_data.key.remoteJidAlt', '');
            if (! preg_match('/^(\d+)@(c\.us|s\.whatsapp\.net)$/', $contactJid, $matches)) {
                return ['chat_id' => $remoteId, 'phone' => null];
            }
        } elseif (preg_match('/^(\d+)@(c\.us|s\.whatsapp\.net)$/', $remoteId, $matches)) {
            // The chat ID itself is already a phone JID.
        } else {
            return null;
        }

        $phoneDigits = $matches[1];
        if (strlen($phoneDigits) < 6 || strlen($phoneDigits) > 18) {
            return str_ends_with($remoteId, '@lid') ? ['chat_id' => $remoteId, 'phone' => null] : null;
        }

        return ['chat_id' => $remoteId, 'phone' => '+'.$phoneDigits];
    }

    private function hasRolePermission(string $permission): bool
    {
        $user = auth()->guard('user')->user();
        return $user && $user->hasPermission($permission);
    }

    private function canManageWhatsApp(): bool
    {
        return $this->hasRolePermission('settings.integrations.whatsapp');
    }

    private function canReadConversation(object $conversation): bool
    {
        $user = auth()->guard('user')->user();
        if (! $user || ! $user->hasPermission('leads.view')) {
            return false;
        }

        return match ($user->view_permission) {
            'global' => true,
            'group' => $user->groups()->whereHas('users', fn ($query) => $query->where('users.id', $conversation->owner_id))->exists(),
            'individual' => (int) $conversation->owner_id === (int) $user->id,
            default => false,
        };
    }

    /** Lead cards reuse exactly the existing WhatsApp read scope, without reassigning a chat. */
    public function conversationsForPerson(int $personId)
    {
        if (!$this->hasRolePermission('leads.view') || !$this->hasRolePermission('contacts.persons.view')) return collect();
        $query = DB::table('owner_whatsapp_conversations as c')
            ->leftJoin('leads as l', 'l.id', '=', 'c.lead_id')
            ->leftJoin('aidos_native_contact_controls as n', 'n.lead_id', '=', 'c.lead_id')
            ->where('c.person_id', $personId)->select('c.id','c.last_activity_at','c.canonical_phone','n.conversation_id as bound_id');
        $this->applyConversationScope($query);
        return $query->orderByRaw('CASE WHEN n.conversation_id = c.id THEN 0 WHEN n.conversation_id IS NOT NULL AND c.canonical_phone IS NULL THEN 2 ELSE 1 END')->orderByDesc('c.last_activity_at')->get();
    }

    /** Read-only card target lookup; reuse the conversation's ownership scope. */
    private function cardTarget(string $kind, int $id): ?object
    {
        if (!in_array($kind,['lead','person'],true) || !$this->hasRolePermission('leads.view') || !$this->hasRolePermission('contacts.persons.view')) return null;
        $user=auth()->guard('user')->user();
        $q=DB::table('leads as l')->join('persons as p','p.id','=','l.person_id')
            ->where($kind==='lead'?'l.id':'p.id',$id)->whereNull('l.closed_at');
        if ($user->view_permission==='individual') $q->where('l.user_id',$user->id);
        elseif ($user->view_permission==='group') $q->whereIn('l.user_id',function($x) use($user) {$x->select('owner_membership.user_id')->from('user_groups as owner_membership')->whereIn('owner_membership.group_id',DB::table('user_groups as viewer_membership')->select('viewer_membership.group_id')->where('viewer_membership.user_id',$user->id));});
        elseif ($user->view_permission!=='global') return null;
        $rows=$q->select('l.id as lead_id','l.person_id','l.user_id as owner_id','p.contact_numbers')->limit(2)->get();
        if ($rows->count()!==1) return null;
        $row=$rows->first();$numbers=json_decode((string)$row->contact_numbers,true);$phones=[];
        foreach (is_array($numbers)?$numbers:[] as $number) { $phone=\App\Services\PhoneIdentityCoordinator::canonical(is_array($number)?($number['value']??null):null);if($phone!==null)$phones[$phone]=true; }
        if (count($phones)!==1) return null; $row->phone=(string)array_key_first($phones);return $row;
    }

    /** Only explicitly configured sessions with verified account and registered target. */
    private function cardChannels(object $target): array
    {
        $sessions=config('crm_manual_channels.whatsapp_sessions',[]);
        if (!is_array($sessions)) $sessions=[];
        if (!array_key_exists('default',$sessions)) $sessions=['default'=>['label'=>'WhatsApp','identity_sha256'=>config('aidos_native_flow.account_identity_sha256')]]+$sessions;
        $out=[];
        foreach ($sessions as $session=>$settings) {
            if (!is_string($session) || !preg_match('/\A[a-zA-Z0-9_-]{1,40}\z/',$session) || !is_array($settings) || !is_string($settings['identity_sha256']??null) || !preg_match('/\A[a-f0-9]{64}\z/',$settings['identity_sha256'])) continue;
            try {
                $state=$this->client()->get('/api/sessions/'.rawurlencode($session));$self=(string)data_get($state->json(),'me.id','');
                if (!$state->successful() || data_get($state->json(),'status')!=='WORKING' || $self==='' || !hash_equals($settings['identity_sha256'],hash('sha256',$self))) continue;
                $found=$this->client()->get('/api/contacts/check-exists',['phone'=>$target->phone,'session'=>$session]);$f=$found->json();
                if(!$found->successful() || ($f['numberExists']??false)!==true || ($f['chatId']??null)!==$target->phone.'@c.us')continue;
                $mapped=$this->client()->get('/api/'.rawurlencode($session).'/lids/pn/'.rawurlencode($target->phone));$m=$mapped->json();
                if(!$mapped->successful() || ($m['pn']??null)!==$target->phone.'@c.us' || (($m['lid']??null)!==null && !preg_match('/\A[0-9]+@lid\z/',$m['lid'])))continue;
                $out[$session]=['id'=>$session,'label'=>is_string($settings['label']??null)?mb_substr($settings['label'],0,80):'WhatsApp'];
            } catch (\Throwable $e) { continue; }
        }
        return $out;
    }

    public function cardFirstHistory(string $kind, int $id)
    {
        $target=$this->cardTarget($kind,$id);$channels=$target && $this->hasRolePermission('mail.compose') ? $this->cardChannels($target) : []; $available=!empty($channels);
        $requests=[];$existingUrl=null;$uuid=request()->query('request_id');
        if ($target && is_string($uuid) && preg_match('/\A[0-9a-f-]{36}\z/',$uuid)) {
            $r=DB::table('owner_whatsapp_manual_sends as m')->join('owner_whatsapp_conversations as c','c.id','=','m.conversation_id')->where('m.request_id',$uuid)->where('m.user_id',auth()->guard('user')->id())->where('c.lead_id',$target->lead_id)->select('m.request_id','m.state')->first();
            if($r){$requests[]=['id'=>$r->request_id,'state'=>$r->state];$chat=DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->value('conversation_id');if($chat)$existingUrl=route('admin.whatsapp.conversations.inline',$chat);}
        }
        return response()->json(['messages'=>[],'requests'=>$requests,'canSend'=>(bool)$available,'url'=>$existingUrl,'channels'=>array_values($channels)])->header('Cache-Control','no-store, private');
    }

    /** Explicit authenticated first submit; reserve under phone lock before provider POST. */
    public function cardFirstSend(Request $request, string $kind, int $id)
    {
        abort_unless($this->hasRolePermission('mail.compose'),404);$target=$this->cardTarget($kind,$id);abort_if(!$target,404);
        $data=$request->validate(['channel'=>['required','string','max:40'],'body'=>['required','string','max:4096'],'request_id'=>['required','uuid']]);
        $body=trim($data['body']);if($body==='')return response()->json(['error'=>'Введите сообщение'],422);
        $uuid=strtolower($data['request_id']);$user=(int)auth()->guard('user')->id();$digest=hash('sha256',$body);$selected=$data['channel'];$native=false;$event='crm-ui:'.$uuid;
        if(!isset($this->cardChannels($target)[$selected])) return response()->json(['error'=>'Выбранный канал недоступен'],409);
        $existing=DB::table('owner_whatsapp_conversations')->where('session_name',$selected)->where('lead_id',$target->lead_id)->where('person_id',$target->person_id)->where('canonical_phone',$target->phone)->limit(2)->get();
        if($existing->count()>1)return response()->json(['error'=>'Неоднозначная переписка'],409);
        if($existing->count()===1){$existingId=(int)$existing->first()->id;$r=$this->inlineSend($request,$existingId);$payload=$r->getData(true);$payload['url']=route('admin.whatsapp.conversations.inline',$existingId);return response()->json($payload,$r->getStatusCode());}

        try {
            $result=\App\Services\PhoneIdentityCoordinator::run(function() use($kind,$id,$target,$uuid,$user,$digest,$body,$event,$selected,&$native) {
                $nowTarget=$this->cardTarget($kind,$id);if(!$nowTarget || (int)$nowTarget->lead_id!==(int)$target->lead_id || (int)$nowTarget->person_id!==(int)$target->person_id || $nowTarget->phone!==$target->phone) throw new \DomainException('identity');
                $lead=DB::table('leads')->where('id',$target->lead_id)->lockForUpdate()->first();
                if(!$lead || $lead->closed_at!==null || (int)$lead->person_id!==(int)$target->person_id || (int)$lead->user_id!==(int)$target->owner_id || \App\Services\PhoneIdentityCoordinator::matchingPersonIds($target->phone)!==[(int)$target->person_id]) throw new \DomainException('identity');
                $old=DB::table('owner_whatsapp_manual_sends as m')->join('owner_whatsapp_conversations as c','c.id','=','m.conversation_id')->where('m.request_id',$uuid)->select('m.*','c.lead_id','c.session_name')->lockForUpdate()->first();
                if($old) {if((int)$old->lead_id!==(int)$lead->id || $old->session_name!==$selected || (int)$old->user_id!==$user || !hash_equals($old->body_sha256,$digest))throw new \DomainException('request_conflict'); return ['state'=>in_array($old->state,['preparing','sending'],true)?'uncertain':$old->state,'chat'=>$old->conversation_id,'existing'=>true];}
                if(DB::table('aidos_native_phone_blocks')->where('phone_sha256',hash('sha256',$target->phone))->lockForUpdate()->exists())throw new \DomainException('hold');
                $links=DB::table('aidos_sender_links')->where('canonical_phone',$target->phone)->where('inactive_by_adapter',0)->lockForUpdate()->get();
                foreach($links as $link)if((int)$link->person_id!==(int)$target->person_id || (int)$link->lead_id!==(int)$lead->id)throw new \DomainException('identity');
                if(DB::table('aidos_native_first_contacts')->where('phone',$target->phone)->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists())throw new \DomainException('pending_first');
                $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$target->phone)->pluck('id');
                if(DB::table('aidos_native_contact_controls')->whereIn('conversation_id',$aliases)->where(fn($q)=>$q->where('stop_or_hold',true)->orWhere('ingress_pending',true))->lockForUpdate()->exists() || DB::table('aidos_native_outbound_attempts')->whereIn('conversation_id',$aliases)->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists() || DB::table('owner_whatsapp_manual_sends')->whereIn('conversation_id',$aliases)->whereIn('state',['preparing','sending','uncertain'])->lockForUpdate()->exists()) throw new \DomainException('hold');
                $chats=DB::table('owner_whatsapp_conversations')->where('session_name',$selected)->where(fn($q)=>$q->where('canonical_phone',$target->phone)->orWhere('person_id',$target->person_id))->lockForUpdate()->get();
                if($chats->isNotEmpty() || DB::table('owner_whatsapp_conversations as c')->leftJoin('persons as p','p.id','=','c.person_id')->where('c.session_name',$selected)->where('c.chat_id','like','%@lid')->where(fn($q)=>$q->whereNull('p.contact_numbers')->orWhere('p.contact_numbers','[]'))->lockForUpdate()->exists())throw new \DomainException('existing_chat');
                $control=DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->lockForUpdate()->first();
                if($control && ($control->stop_or_hold || $control->ingress_pending || $control->conversation_id || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)))throw new \DomainException('hold');
                if(!isset($this->cardChannels($target)[$selected]))throw new \DomainException('channel');
                $stamp=now();$chat=DB::table('owner_whatsapp_conversations')->insertGetId(['session_name'=>$selected,'chat_id'=>$target->phone.'@c.us','canonical_phone'=>$target->phone,'person_id'=>$target->person_id,'lead_id'=>$lead->id,'owner_id'=>$lead->user_id,'last_activity_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
                if($control) {
                    if($selected!=='default')throw new \DomainException('hold');
                    if(DB::table('aidos_native_contact_controls')->where('lead_id',$lead->id)->whereNull('conversation_id')->update(['conversation_id'=>$chat,'updated_at'=>now('UTC')])!==1 || !app(\App\Services\NativeFlowOutbound::class)->reserve((int)$lead->id,(int)$chat,$event,$body))throw new \DomainException('hold');$native=true;
                }
                DB::table('owner_whatsapp_manual_sends')->insert(['request_id'=>$uuid,'conversation_id'=>$chat,'user_id'=>$user,'body_sha256'=>$digest,'body'=>$body,'inbound_message_id'=>0,'state'=>'sending','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
                return ['state'=>'sending','chat'=>$chat,'existing'=>false];
            },1);
        } catch (\Throwable $e) {return response()->json(['error'=>'Отправка недоступна: проверьте канал, номер и текущие ограничения. Сообщение не отправлено.'],409);}
        if($result['existing'])return response()->json(['state'=>$result['state'],'url'=>route('admin.whatsapp.conversations.inline',$result['chat'])]);
        try {$response=$this->client()->post('/api/sendText',['session'=>$selected,'chatId'=>$target->phone.'@c.us','text'=>$body]);$provider=$response->successful()?\App\Services\AidosWhatsAppTranscript::responseProviderId($response->json()):null;}catch(\Throwable $e){$provider=null;}
        if($native)app(\App\Services\NativeFlowOutbound::class)->submitted($event,$provider);
        if(!$provider){DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'uncertain','updated_at'=>now('UTC')]);return response()->json(['state'=>'uncertain','error'=>'Результат неизвестен; проверьте переписку.'],202);}
        try {DB::transaction(function() use($result,$uuid,$body,$provider){$stamp=now();$stored=\App\Services\AidosWhatsAppTranscript::existingProviderId((int)$result['chat'],$provider,'outbound',$body);DB::table('owner_whatsapp_messages')->insertOrIgnore(['conversation_id'=>$result['chat'],'provider_message_id'=>$stored,'direction'=>'outbound','body'=>$body,'delivery_status'=>'submitted','occurred_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);$msg=DB::table('owner_whatsapp_messages')->where('provider_message_id',$stored)->lockForUpdate()->first();if(!$msg || (int)$msg->conversation_id!==(int)$result['chat'] || $msg->direction!=='outbound' || !hash_equals($msg->body,$body))throw new \DomainException('receipt');DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'submitted','provider_id'=>$provider,'updated_at'=>now('UTC')]);},1);}catch(\Throwable $e){DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'uncertain','provider_id'=>$provider,'updated_at'=>now('UTC')]);return response()->json(['state'=>'uncertain','error'=>'Подтверждение не сохранено; проверьте переписку.'],202);}
        return response()->json(['state'=>'submitted','url'=>route('admin.whatsapp.conversations.inline',$result['chat'])]);
    }

    public function index()
    {
        abort_unless($this->hasRolePermission('leads.view'), 401);
        $user = auth()->guard('user')->user();
        $hasContactView = $this->hasRolePermission('contacts.persons.view');
        $query = DB::table('owner_whatsapp_conversations as c')
            ->leftJoin('leads as l', 'l.id', '=', 'c.lead_id')
            ->select('c.id', 'c.last_activity_at', 'c.owner_id', 'c.lead_id', 'l.title as lead_title');
        if ($hasContactView) {
            $query->leftJoin('persons as p', 'p.id', '=', 'c.person_id')->addSelect('p.name as person_name', 'c.chat_id');
        }
        $this->applyConversationScope($query);
        $historicActivity = DB::table('crm_wa_display_history')
            ->selectRaw('conversation_id, lead_id, person_id, MAX(occurred_at) AS latest')
            ->groupBy('conversation_id','lead_id','person_id');
        $query->leftJoinSub($historicActivity,'history',function ($join) {
            $join->on('history.conversation_id','=','c.id')->on('history.lead_id','=','c.lead_id')->on('history.person_id','=','c.person_id');
        });
        $latestMessages = DB::table('owner_whatsapp_messages')
            ->selectRaw('conversation_id, MAX(occurred_at) AS latest_message_at')
            ->groupBy('conversation_id');
        $query->leftJoinSub($latestMessages, 'recent', 'recent.conversation_id', '=', 'c.id')
            ->selectRaw('GREATEST(COALESCE(recent.latest_message_at, c.last_activity_at, history.latest), COALESCE(history.latest, recent.latest_message_at, c.last_activity_at)) AS latest_activity');
        $pipelines = (clone $query)->join('lead_pipelines as funnel', 'funnel.id', '=', 'l.lead_pipeline_id')
            ->select('funnel.id', 'funnel.name')->distinct()->orderBy('funnel.name')->get();
        if (request()->filled('pipeline_id')) {
            $query->where('l.lead_pipeline_id', request()->integer('pipeline_id'));
        }
        $conversations = $query->orderByDesc('latest_activity')->orderByDesc('c.id')->paginate(25)->withQueryString();
        $isIntegrationAdmin = $this->canManageWhatsApp();
        $canSendWhatsApp = $hasContactView && $this->hasRolePermission('leads.view') && $this->hasRolePermission('mail.compose');

        return view('owner_whatsapp::index', [
            'status' => $isIntegrationAdmin ? $this->sessionState()['status'] : 'NOT_EXPOSED',
            'canManageWhatsApp' => $isIntegrationAdmin,
            'canSeeContactDetails' => $hasContactView,
            'canSendWhatsApp' => $canSendWhatsApp,
            'conversations' => $conversations,
            'pipelines' => $pipelines,
        ]);
    }

    /** Scope in SQL before lookup/pagination; unknown and empty group scopes fail closed. */
    private function applyConversationScope($query): void
    {
        $user = auth()->guard('user')->user();
        abort_unless($user && $user->hasPermission('leads.view'), 401);
        if ($user->view_permission === 'global') return;
        if ($user->view_permission === 'individual') {
            $query->whereRaw('COALESCE(c.owner_id, l.user_id) = ?', [$user->id]);
            return;
        }
        if ($user->view_permission === 'group') {
            $query->whereIn(DB::raw('COALESCE(c.owner_id, l.user_id)'), function ($q) use ($user) {
                $q->select('owner_membership.user_id')->from('user_groups as owner_membership')
                    ->whereIn('owner_membership.group_id', DB::table('user_groups as viewer_membership')
                        ->select('viewer_membership.group_id')->where('viewer_membership.user_id', $user->id));
            });
            return;
        }
        $query->whereRaw('1 = 0');
    }

    /** Return the same null result for a missing and non-visible record. */
    private function visibleConversation(int $id): ?object
    {
        $user = auth()->guard('user')->user();
        if (! $user || ! $user->hasPermission('leads.view') || ! $user->hasPermission('contacts.persons.view')) return null;
        $query = DB::table('owner_whatsapp_conversations as c')
            ->leftJoin('leads as l', 'l.id', '=', 'c.lead_id')
            ->leftJoin('persons as p', 'p.id', '=', 'c.person_id')
            ->where('c.id', $id)
            ->select('c.*', 'p.name as person_name', 'l.title as lead_title', 'l.user_id as lead_owner_id');
        $this->applyConversationScope($query);
        return $query->first();
    }

    public function connect()
    {
        abort_unless($this->canManageWhatsApp(), 401);
        $state = $this->sessionState()['status'];

        if (in_array($state, ['GATEWAY_UNAVAILABLE', 'GATEWAY_AUTH_ERROR'], true)) {
            return back()->with('error', $this->gatewayErrorMessage($state));
        }

        if (! in_array($state, ['NOT_CONNECTED', 'WORKING', 'SCAN_QR_CODE', 'STARTING', 'STOPPED', 'FAILED'], true)) {
            return back()->with('error', __('owner_whatsapp::app.session-state-unknown'));
        }

        if ($state === 'NOT_CONNECTED') {
            $hmac = (string) \App\Services\Tenant::value('WHATSAPP_HOOK_HMAC_KEY');
            try {
                $created = $this->client()->post('/api/sessions', [
                    'name' => 'default',
                    'config' => [
                        'webhooks' => [[
                            'url' => \App\Services\Tenant::value('webhook'),
                            'events' => ['session.status', 'message', 'message.any', 'message.ack'],
                            'hmac' => ['key' => $hmac],
                            'retries' => ['policy' => 'exponential', 'delaySeconds' => 2, 'attempts' => 6],
                        ]],
                    ],
                ]);
            } catch (Throwable) {
                return back()->with('error', __('owner_whatsapp::app.session-create-failed'));
            }

            if (! $created->successful() && $created->status() !== 409) {
                return back()->with('error', __('owner_whatsapp::app.session-create-failed'));
            }
        }

        if ($state !== 'WORKING' && $state !== 'SCAN_QR_CODE') {
            $action = $state === 'FAILED' ? 'restart' : 'start';
            try {
                $started = $this->client()->post('/api/sessions/default/'.$action);
            } catch (Throwable) {
                return back()->with('error', __('owner_whatsapp::app.session-start-failed'));
            }
            if (! $started->successful() && $started->status() !== 409) {
                return back()->with('error', __('owner_whatsapp::app.session-start-failed'));
            }
        }

        return redirect()->route('admin.whatsapp.index')->with('success', __('owner_whatsapp::app.connection-started'));
    }

    /** Explicitly refresh an in-progress QR or restart a failed/unresponsive session. */
    public function reconnect()
    {
        abort_unless($this->canManageWhatsApp(), 401);
        $state = $this->sessionState()['status'];

        if (in_array($state, ['GATEWAY_UNAVAILABLE', 'GATEWAY_AUTH_ERROR'], true)) {
            return back()->with('error', $this->gatewayErrorMessage($state));
        }

        if ($state === 'NOT_CONNECTED') {
            return $this->connect();
        }

        if (! in_array($state, ['WORKING', 'SCAN_QR_CODE', 'STARTING', 'STOPPED', 'FAILED'], true)) {
            return back()->with('error', __('owner_whatsapp::app.session-state-unknown'));
        }

        $action = $state === 'STOPPED' ? 'start' : 'restart';

        try {
            $response = $this->client()->post('/api/sessions/default/'.$action);
        } catch (Throwable) {
            return back()->with('error', __('owner_whatsapp::app.session-start-failed'));
        }

        if (! $response->successful() && $response->status() !== 409) {
            return back()->with('error', __('owner_whatsapp::app.session-start-failed'));
        }

        return redirect()->route('admin.whatsapp.index')->with('success', __('owner_whatsapp::app.connection-restarted'));
    }

    /** Stop the session while retaining its WAHA authorization/configuration. */
    public function disconnect()
    {
        abort_unless($this->canManageWhatsApp(), 401);
        $state = $this->sessionState()['status'];

        if (in_array($state, ['GATEWAY_UNAVAILABLE', 'GATEWAY_AUTH_ERROR'], true)) {
            return back()->with('error', $this->gatewayErrorMessage($state));
        }

        if (in_array($state, ['NOT_CONNECTED', 'STOPPED'], true)) {
            return back()->with('success', __('owner_whatsapp::app.already-stopped'));
        }

        if (! in_array($state, ['WORKING', 'SCAN_QR_CODE', 'STARTING', 'FAILED'], true)) {
            return back()->with('error', __('owner_whatsapp::app.session-state-unknown'));
        }

        try {
            $response = $this->client()->post('/api/sessions/default/stop');
        } catch (Throwable) {
            return back()->with('error', __('owner_whatsapp::app.session-stop-failed'));
        }

        if (! $response->successful() && $response->status() !== 404) {
            return back()->with('error', __('owner_whatsapp::app.session-stop-failed'));
        }

        return redirect()->route('admin.whatsapp.index')->with('success', __('owner_whatsapp::app.session-stopped'));
    }

    /** Delete WAHA session/auth data. This does not delete CRM conversation rows. */
    public function deleteSession()
    {
        abort_unless($this->canManageWhatsApp(), 401);
        $state = $this->sessionState()['status'];

        if (in_array($state, ['GATEWAY_UNAVAILABLE', 'GATEWAY_AUTH_ERROR'], true)) {
            return back()->with('error', $this->gatewayErrorMessage($state));
        }

        if ($state === 'NOT_CONNECTED') {
            return back()->with('success', __('owner_whatsapp::app.session-already-deleted'));
        }

        if (! in_array($state, ['WORKING', 'SCAN_QR_CODE', 'STARTING', 'STOPPED', 'FAILED'], true)) {
            return back()->with('error', __('owner_whatsapp::app.session-state-unknown'));
        }

        try {
            $response = $this->client()->delete('/api/sessions/default');
        } catch (Throwable) {
            return back()->with('error', __('owner_whatsapp::app.session-delete-failed'));
        }

        if (! $response->successful() && $response->status() !== 404) {
            return back()->with('error', __('owner_whatsapp::app.session-delete-failed'));
        }

        return redirect()->route('admin.whatsapp.index')->with('success', __('owner_whatsapp::app.session-deleted'));
    }

    public function qr()
    {
        abort_unless($this->canManageWhatsApp(), 401);
        if ($this->sessionState()['status'] !== 'SCAN_QR_CODE') {
            return response('', 409)->header('Cache-Control', 'no-store, private');
        }

        try {
            $response = $this->client()->withHeaders(['Accept' => 'image/png'])->get('/api/default/auth/qr');
            if (! $response->successful()) {
                return response('', 503)->header('Cache-Control', 'no-store, private');
            }

            return response($response->body(), 200, [
                'Content-Type' => $response->header('Content-Type', 'image/png'),
                'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable) {
            return response('', 503)->header('Cache-Control', 'no-store, private');
        }
    }

    public function conversation(int $id)
    {
        $conversation = $this->visibleConversation($id);
        abort_if(! $conversation, 404);
        $messages = DB::table('owner_whatsapp_messages')->where('conversation_id', $id)->orderBy('occurred_at')->get();
        return view('owner_whatsapp::conversation', [
            'conversation' => $conversation,
            'messages' => $messages,
            'canSendWhatsApp' => $this->hasRolePermission('mail.compose')
                && $this->hasRolePermission('leads.view')
                && $this->hasRolePermission('contacts.persons.view'),
        ]);
    }

    /** Keep the old endpoint behind the same idempotent audited send boundary. */
    public function send(Request $request, int $id)
    {
        return $this->inlineSend($request, $id);
    }

    /** Resolve a verified native binding without turning a phone match into cross-person access. */
    private function inlineCanonical(object $chat): object
    {
        if (!$chat->lead_id || !$chat->person_id || !$chat->canonical_phone) return $chat;
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$chat->lead_id)->first();
        if (!$control || (int)$control->conversation_id===(int)$chat->id) return $chat;
        $bound=$this->visibleConversation((int)$control->conversation_id);
        if (!$bound || (int)$bound->lead_id!==(int)$chat->lead_id || (int)$bound->person_id!==(int)$chat->person_id || $bound->session_name!==$chat->session_name || $bound->canonical_phone!==$chat->canonical_phone) abort(404);
        return $bound;
    }

    private function inlineIsArchive(object $chat): bool
    {
        if (!$chat->lead_id) {
            // A merged contact may retain its original held thread without a deal.
            // Treat it as read-only; detaching the deal must not enable legacy sending.
            return \App\Services\AidosIntake::isHeldInvestmentQuizChat((int)$chat->id) ||
                DB::table('aidos_native_contact_controls')->where('conversation_id', $chat->id)
                ->where(fn ($query) => $query->where('stop_or_hold', true)->orWhere('ingress_pending', true))->exists();
        }
        $bound=DB::table('aidos_native_contact_controls')->where('lead_id',$chat->lead_id)->value('conversation_id');
        return $bound && (int)$bound!==(int)$chat->id && !$chat->canonical_phone;
    }

    private function inlineAliases(object $chat): array
    {
        if (!$chat->lead_id || !$chat->person_id || !$chat->canonical_phone) return [(int)$chat->id];
        $q=DB::table('owner_whatsapp_conversations as c')->leftJoin('leads as l','l.id','=','c.lead_id')
          ->where('c.person_id',$chat->person_id)->where('c.lead_id',$chat->lead_id)
          ->where('c.canonical_phone',$chat->canonical_phone)->where('c.session_name',$chat->session_name);
        $this->applyConversationScope($q);
        return $q->pluck('c.id')->map(fn($v)=>(int)$v)->all();
    }

    public function inlineHistory(int $id)
    {
        $chat=$this->visibleConversation($id); abort_if(!$chat,404);
        $archive=$this->inlineIsArchive($chat); $chat=$this->inlineCanonical($chat); $aliases=$this->inlineAliases($chat);
        $manual=DB::table('owner_whatsapp_manual_sends as s')->leftJoin('users as u','u.id','=','s.user_id')
          ->whereIn('s.conversation_id',$aliases)->select('s.*','u.name as author')->orderBy('s.id')->get();
        $messages=DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$aliases)->orderByDesc('occurred_at')->orderByDesc('id')->get()->reverse()->values();
        $rows=$messages->map(function($m) use($manual) {
            $audit=$manual->first(fn($a)=>$a->provider_id && \App\Services\AidosWhatsAppTranscript::providerCore($a->provider_id)===\App\Services\AidosWhatsAppTranscript::providerCore($m->provider_message_id));
            return ['body'=>$m->body,'direction'=>$m->direction,'status'=>$m->delivery_status,'time'=>$m->occurred_at,'author'=>$audit?->author];
        })->all();
        $nativeIds = $messages->map(fn ($m) => \App\Services\AidosWhatsAppTranscript::providerCore($m->provider_message_id))->flip();
        $archiveRows = DB::table('crm_wa_display_history')->whereIn('conversation_id',$aliases)
            ->where('lead_id',$chat->lead_id)->where('person_id',$chat->person_id)->orderBy('occurred_at')->get();
        foreach ($archiveRows as $entry) {
            if (!$nativeIds->has($entry->provider_id)) {
                $rows[] = ['body'=>$entry->body,'direction'=>$entry->direction,'time'=>$entry->occurred_at,'status'=>'Из истории WhatsApp','author'=>null];
            }
        }
        foreach ($manual as $a) if (in_array($a->state,['sending','uncertain'],true) && (!$a->provider_id || !$messages->contains(fn($m)=>\App\Services\AidosWhatsAppTranscript::providerCore($a->provider_id)===\App\Services\AidosWhatsAppTranscript::providerCore($m->provider_message_id)))) $rows[]=['body'=>$a->body,'direction'=>'outbound','status'=>'uncertain','time'=>$a->created_at,'author'=>$a->author];
        usort($rows, fn ($a,$b) => strcmp($a['time'],$b['time']));
        return response()->json(['messages'=>$rows,'canSend'=>!$archive && $this->hasRolePermission('mail.compose'),'requests'=>$manual->where('user_id',auth()->guard('user')->id())->map(fn($a)=>['id'=>$a->request_id,'state'=>$a->state])->values()->all()])->header('Cache-Control','no-store, private');
    }

    public function inlineSend(Request $request, int $id)
    {
        if (!$this->hasRolePermission('mail.compose')) abort(404);
        $chat=$this->visibleConversation($id); abort_if(!$chat,404); if ($this->inlineIsArchive($chat)) return response()->json(['error'=>'Архивная переписка доступна только для чтения'],409); $chat=$this->inlineCanonical($chat);
        $data=$request->validate(['body'=>['required','string','max:4096'],'request_id'=>['required','uuid'],
            'recovery_payload'=>['nullable','required_with:recovery_signature','string','max:24000'],
            'recovery_signature'=>['nullable','required_with:recovery_payload','string','max:128']]);
        $review = null;
        if (isset($data['recovery_payload'])) {
            $payload = json_decode($data['recovery_payload'], true, 12);
            if (!is_array($payload) || !isset($data['recovery_signature'])) return response()->json(['error'=>'Некорректное подтверждение восстановления'],422);
            $review = ['payload'=>$payload, 'signature'=>$data['recovery_signature']];
        }
        $body=trim($data['body']); if ($body==='') return response()->json(['error'=>'Введите сообщение'],422);
        $uuid=strtolower($data['request_id']); $user=(int)auth()->guard('user')->id(); $digest=hash('sha256',$body);
        $old=DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->first();
        if ($old) return $this->inlineExisting($old,$chat,$user,$digest);
        if ($chat->session_name==='default' ? $this->sessionState()['status']!=='WORKING' : !isset($this->cardChannels((object)['phone'=>(string)$chat->canonical_phone])[$chat->session_name])) return response()->json(['error'=>'WhatsApp не подключён'],503);
        $event='crm-ui:'.$uuid; $native=false;
        try {
            $outcome=DB::transaction(function() use($chat,$uuid,$user,$digest,$body,$event,&$native,$review) {
                // Serialize all manual sends, including chats outside the native flow.
                DB::table('owner_whatsapp_conversations')->where('id',$chat->id)->lockForUpdate()->first();
                if (DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->exists()) return 'duplicate';
                if (DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->whereIn('state',['preparing','sending','uncertain'])->lockForUpdate()->exists()) throw new \DomainException('unresolved_manual');
                $insert=DB::table('owner_whatsapp_manual_sends')->insertOrIgnore(['request_id'=>$uuid,'conversation_id'=>$chat->id,'user_id'=>$user,'body_sha256'=>$digest,'body'=>$body,'inbound_message_id'=>0,'state'=>'preparing','created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
                if (!$insert) return 'duplicate';
                if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)===true) {
                    $phone=(string)($chat->canonical_phone??'');
                    $pipeline=$chat->lead_id ? DB::table('leads')->where('id',$chat->lead_id)->value('lead_pipeline_id') : null;
                    if (($chat->lead_id && $pipeline===null) || (!$chat->lead_id && $phone==='')) throw new \DomainException('identity');
                    $scope=in_array((int)$pipeline,[2,4],true) || ($phone!=='' && DB::table('aidos_sender_links as s')->join('leads as l','l.id','=','s.lead_id')->where('s.canonical_phone',$phone)->where('s.inactive_by_adapter',0)->whereIn('l.lead_pipeline_id',[2,4])->exists());
                    if ($scope) {
                        if (config('aidos_native_flow.staging',false)===true || !$chat->lead_id || !in_array((int)$pipeline,[2,4],true)) throw new \DomainException('guard');
                        if (!app(\App\Services\NativeFlowOutbound::class)->reserve((int)$chat->lead_id,(int)$chat->id,$event,$body,null,$review)) throw new \DomainException('guard');
                        $native=true;
                        $aliases=DB::table('owner_whatsapp_conversations')->where('canonical_phone',$phone)->select('id');
                        $inbound=(int)(DB::table('owner_whatsapp_messages')->whereIn('conversation_id',$aliases)->where('direction','inbound')->max('id')??0);
                        // A manual reply alone does not cancel scheduled reminders.
                        DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->update(['inbound_message_id'=>$inbound]);
                    }
                }
                if ($review !== null && !$native) throw new \DomainException('reviewed_manual_native_required');
                DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->update(['state'=>'sending','updated_at'=>now('UTC')]);
                return 'reserved';
            },1);
            if ($outcome==='duplicate') return $this->inlineExisting(DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->first(),$chat,$user,$digest);
        } catch (\DomainException $e) { return response()->json(['error'=>$e->getMessage()==='unresolved_manual' ? 'Есть сообщение с неподтверждённым результатом. Проверьте его статус перед новой отправкой.' : 'Сейчас отправка недоступна. Сообщение не отправлено.'],409); } catch (\Throwable $e) { return response()->json(['error'=>'Сейчас отправка недоступна. Сообщение не отправлено.'],409); }
        try {
            $response=$this->client()->post('/api/sendText',['session'=>$chat->session_name,'chatId'=>$chat->chat_id,'text'=>$body]);
            $provider=$response->successful()?\App\Services\AidosWhatsAppTranscript::responseProviderId($response->json()):null;
        } catch (\Throwable $e) { $provider=null; }
        // The durable sending record precedes HTTP. Never automatically replay an unknown result.
        if ($native) app(\App\Services\NativeFlowOutbound::class)->submitted($event,$provider);
        if (!$provider) {
            DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'uncertain','updated_at'=>now('UTC')]);
            return response()->json(['state'=>'uncertain','error'=>'Не удалось подтвердить отправку. Проверьте переписку прежде чем отправлять снова.'],202);
        }
        try {
            DB::transaction(function () use ($chat,$uuid,$body,$provider) {
                $now=now();
                $stored=\App\Services\AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$provider,'outbound',$body);
                DB::table('owner_whatsapp_messages')->insertOrIgnore(['conversation_id'=>$chat->id,'provider_message_id'=>$stored,'direction'=>'outbound','body'=>$body,'delivery_status'=>'submitted','occurred_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
                $row=DB::table('owner_whatsapp_messages')->where('provider_message_id',$stored)->lockForUpdate()->first();
                if (!$row || (int)$row->conversation_id!==(int)$chat->id || $row->direction!=='outbound' || !hash_equals($row->body,$body)) throw new \DomainException('receipt_conflict');
                DB::table('owner_whatsapp_conversations')->where('id',$chat->id)->update(['last_activity_at'=>$now,'updated_at'=>$now]);
                DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'submitted','provider_id'=>$provider,'updated_at'=>now('UTC')]);
            },1);
        } catch (\Throwable $e) {
            DB::table('owner_whatsapp_manual_sends')->where('request_id',$uuid)->where('state','sending')->update(['state'=>'uncertain','provider_id'=>$provider,'updated_at'=>now('UTC')]);
            return response()->json(['state'=>'uncertain','error'=>'Не удалось сохранить подтверждение. Проверьте переписку, не отправляя повторно.'],202);
        }
        return response()->json(['state'=>'submitted']);
    }

    private function inlineExisting(?object $old, object $chat, int $user, string $digest)
    {
        if (!$old || (int)$old->conversation_id!==(int)$chat->id || (int)$old->user_id!==$user || !hash_equals($old->body_sha256,$digest)) return response()->json(['error'=>'Идентификатор запроса уже занят'],409);
        return response()->json(['state'=>in_array($old->state,['sending','preparing'],true)?'uncertain':$old->state]);
    }

    /** Preserve available inbound evidence without granting text-processing authority. */
    public static function inboundDisplayBody(array $payload): string
    {
        $body = $payload['body'] ?? null;
        if (is_string($body) && $body !== '') {
            return mb_substr($body, 0, 20000);
        }

        // Inspect only the actual message, never its quoted reply or a disappearing/view-once wrapper.
        $message = data_get($payload, '_data.message');
        if (!is_array($message)) return '';
        unset($message['messageContextInfo']);
        if (count($message) !== 1) return '';
        $kind = array_key_first($message);
        if (($payload['hasMedia'] ?? null) === false) {
            $text = match ($kind) {
                'conversation' => $message[$kind],
                'extendedTextMessage' => data_get($message[$kind], 'text'),
                default => null,
            };
            return is_string($text) ? mb_substr($text, 0, 20000) : '';
        }
        if (($payload['hasMedia'] ?? null) !== true || !is_array($message[$kind])) return '';
        if (data_get($message[$kind], 'viewOnce') === true) return '';
        $types = ['audioMessage'=>'audio', 'imageMessage'=>'image', 'videoMessage'=>'video',
                  'documentMessage'=>'document', 'stickerMessage'=>'sticker'];
        return isset($types[$kind]) ? '<media:'.$types[$kind].'>' : '';
    }

    /** Only the exact NOWEB timer-setting protocol message, with no client content. */
    public static function isTimerOnlyInbound(array $payload): bool
    {
        if (($payload['fromMe'] ?? null) !== false || ($payload['hasMedia'] ?? null) !== false || !in_array($payload['body'] ?? null, [null, ''], true) || !empty($payload['replyTo']) || !empty($payload['location']) || !empty($payload['vCards'])) return false;
        $id=$payload['id'] ?? null; $key=data_get($payload,'_data.key'); $message=data_get($payload,'_data.message');
        if (!is_string($id) || !preg_match('/\Afalse_([^_]+)_([A-Fa-f0-9]{12,128})\z/',$id,$parts) || !is_array($key) || ($key['fromMe'] ?? null)!==false || ($key['id'] ?? null)!==$parts[2] || !is_string($key['remoteJid'] ?? null)) return false;
        $jid=preg_replace('/@s\.whatsapp\.net\z/','@c.us',$key['remoteJid']);
        if ($jid!==$parts[1] || !is_array($message) || array_keys($message)!==['protocolMessage'] || !is_array($message['protocolMessage'])) return false;
        $protocol=$message['protocolMessage'];
        if (array_diff(array_keys($protocol),['type','ephemeralExpiration','ephemeralSettingTimestamp','disappearingMode']) || ($protocol['type'] ?? null)!==3 || !is_int($protocol['ephemeralExpiration'] ?? null) || $protocol['ephemeralExpiration']<0 || $protocol['ephemeralExpiration']>4294967295) return false;
        if (isset($protocol['ephemeralSettingTimestamp']) && !(is_int($protocol['ephemeralSettingTimestamp']) || (is_string($protocol['ephemeralSettingTimestamp']) && ctype_digit($protocol['ephemeralSettingTimestamp'])))) return false;
        if (isset($protocol['disappearingMode'])) {
            $mode=$protocol['disappearingMode'];
            if (!is_array($mode) || array_diff(array_keys($mode),['initiator','trigger','initiatorDeviceJid','initiatedByMe']) || (isset($mode['initiator']) && !is_int($mode['initiator'])) || (isset($mode['trigger']) && !is_int($mode['trigger'])) || (isset($mode['initiatorDeviceJid']) && !is_string($mode['initiatorDeviceJid'])) || (isset($mode['initiatedByMe']) && !is_bool($mode['initiatedByMe']))) return false;
        }
        return true;
    }

    /** A signed, chat-bound ACK may arrive without a message.any or a stored provider body.
     * Recover the submitted body only from the exact job and its matching transport attempt.
     * Never submits a message or advances a campaign here.
     */
    public static function recordRobotAck(string $session, string $chatId, string $core, string $delivery): bool
    {
        if ($session !== 'default' || !preg_match('/\A[A-Fa-f0-9]{12,128}\z/', $core)
            || !in_array($delivery, ['sent', 'delivered', 'read', 'played'], true)) return false;
        return DB::transaction(function () use ($session, $chatId, $core, $delivery) {
            // The dispatcher holds this chat lock through the provider call and commit.
            $chat = DB::table('owner_whatsapp_conversations')->where('session_name', $session)
                ->where('chat_id', $chatId)->lockForUpdate()->first();
            if (!$chat) return false;
            $wrapped = 'true_'.$chatId.'_'.$core;
            $rows = DB::table('aidos_native_outbound_attempts')->where('conversation_id', $chat->id)
                ->where('lead_id', $chat->lead_id)->whereIn('provider_id', [$core, $wrapped])
                ->where('state','awaiting_receipt')->lockForUpdate()->get();
            if ($rows->count() !== 1) return false;
            $attempt = $rows->first();
            if (!preg_match('/\Arobot:([1-9][0-9]*)\z/', $attempt->event_id, $ids)) return false;
            $job = DB::table('aidos_native_jobs')->where('id', $ids[1])->where('lead_id',$chat->lead_id)
                ->where('conversation_id',$chat->id)->where('state','awaiting_receipt')
                ->whereIn('provider_id', [$core,$wrapped])->lockForUpdate()->first();
            if (!$job || !$attempt->updated_at || !hash_equals($job->body_sha256, hash('sha256',$job->body))
                || !hash_equals($attempt->body_sha256,$job->body_sha256)) return false;
            $messages = DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
                ->whereIn('provider_message_id',[$core,$wrapped])->lockForUpdate()->get();
            if ($messages->isNotEmpty()) {
                if ($messages->count() !== 1 || $messages[0]->direction !== 'outbound'
                    || !hash_equals($attempt->body_sha256,hash('sha256',$messages[0]->body))) return false;
                if ($messages[0]->delivery_status === 'submitted')
                    DB::table('owner_whatsapp_messages')->where('id',$messages[0]->id)->update(['delivery_status'=>$delivery,'updated_at'=>now()]);
            } else {
                $at = \Carbon\Carbon::parse($attempt->updated_at,'UTC')->setTimezone(config('app.timezone'));
                DB::table('owner_whatsapp_messages')->insert(['conversation_id'=>$chat->id,'provider_message_id'=>$core,
                    'body'=>$job->body,'direction'=>'outbound','delivery_status'=>$delivery,
                    'occurred_at'=>$at->format('Y-m-d H:i:s'),'created_at'=>now(),'updated_at'=>now()]);
            }
            return app(\App\Services\NativeFlowOutbound::class)->confirm((int)$chat->id,$core);
        }, 3);
    }

    public function webhook(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $secret = (string) \App\Services\Tenant::value('WHATSAPP_HOOK_HMAC_KEY');
        $signature = (string) $request->header('X-Webhook-Hmac');
        $algorithm = strtolower((string) $request->header('X-Webhook-Hmac-Algorithm'));
        $timestamp = (int) $request->header('X-Webhook-Timestamp', 0);

        if ($secret === '' || $algorithm !== 'sha512' || $signature === '' || ! hash_equals(hash_hmac('sha512', $raw, $secret), $signature)) {
            return response()->json(['ok' => false], 401);
        }

        $nowMs = (int) floor(microtime(true) * 1000);
        if ($timestamp < 1 || abs($nowMs - $timestamp) > 300000) {
            return response()->json(['ok' => false], 401);
        }

        $event = $request->json()->all();
        $name = (string) ($event['event'] ?? '');
        $session = (string) ($event['session'] ?? 'default');
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];

        if ($name === 'session.status') {
            $status = (string) ($payload['status'] ?? 'UNKNOWN');
            DB::table('owner_whatsapp_sessions')->updateOrInsert(
                ['session_name' => $session],
                ['status' => $status, 'last_event_at' => now(), 'updated_at' => now(), 'created_at' => now()]
            );

            if ($status === 'WORKING') {
                Log::info('WhatsApp session connected', ['session' => $session]);
            }

            return response()->json(['ok' => true]);
        }

        if ($name === 'message.ack') {
            $messageId = (string) ($payload['id'] ?? '');
            $ack = (int) ($payload['ack'] ?? 0);
            $delivery = match ($ack) {
                1 => 'sent',
                2 => 'delivered',
                3 => 'read',
                4 => 'played',
                default => null,
            };
            if ($messageId !== '' && $delivery !== null) {
                $query=DB::table('owner_whatsapp_messages as m')->join('owner_whatsapp_conversations as c','c.id','=','m.conversation_id')
                    ->where('c.session_name',$session)->where('m.direction','outbound');
                if (preg_match('/\Atrue_([^_]+)_([A-Fa-f0-9]{12,128})\z/',$messageId,$parts)) {
                    self::recordRobotAck($session,$parts[1],$parts[2],$delivery);
                    $query->where('c.chat_id',$parts[1])->whereIn('m.provider_message_id',[$messageId,$parts[2]]);
                } else {
                    $query->where('m.provider_message_id',$messageId);
                }
                $matches=$query->select('m.id','m.delivery_status')->get();
                if ($matches->count()===1) {
                    $row=$matches->first(); $rank=['submitted'=>0,'sent'=>1,'delivered'=>2,'read'=>3,'played'=>4];
                    if (($rank[$delivery]??0) >= ($rank[$row->delivery_status]??0)) DB::table('owner_whatsapp_messages')->where('id',$row->id)->update(['delivery_status'=>$delivery,'updated_at'=>now()]);
                }
            }

            return response()->json(['ok' => true]);
        }

        if (! in_array($name, ['message', 'message.any'], true)) {
            return response()->json(['ok' => true]);
        }

        $providerId = (string) ($payload['id'] ?? '');
        $fromMe = (bool) ($payload['fromMe'] ?? str_starts_with($providerId, 'true_'));
        $identity = $this->webhookRemoteIdentity($payload, $fromMe);
        if ($providerId === '' || $identity === null) {
            return response()->json(['ok' => true]);
        }
        // HMAC and freshness were verified above. An exact timer-only system
        // event is not a client message and must not create or alter ingress.
        if (!$fromMe && self::isTimerOnlyInbound($payload)) {
            return response()->json(['ok' => true]);
        }

        $remoteId = $identity['chat_id'];
        $phone = $identity['phone'];
        // Resolve an otherwise anonymous LID only through the provider's mapping; never infer digits.
        if ($phone === null && str_ends_with($remoteId, '@lid')) {
            try {
                $mapping = $this->client()->get('/api/'.rawurlencode($session).'/lids/'.rawurlencode($remoteId));
                $pn = $mapping->successful() ? ($mapping->json()['pn'] ?? null) : null;
                if (is_string($pn) && preg_match('/^(\d+)@c\.us$/', $pn, $matches)) $phone = '+'.$matches[1];
            } catch (\Throwable $e) { /* Keep native anonymous inbound rather than invent a phone. */ }
        }
        $body = $fromMe ? (is_string($payload['body'] ?? null) ? mb_substr($payload['body'], 0, 20000) : '')
            : self::inboundDisplayBody($payload);
        $plainText = \App\Services\NativeFlowIngress::isPlainText($payload);
        $displayName = trim((string) ($payload['pushName'] ?? data_get($payload, '_data.notifyName', '')));
        $providerEpoch = filter_var($payload['timestamp'] ?? null, FILTER_VALIDATE_INT);
        if ($providerEpoch === false || $providerEpoch < 1 || $providerEpoch > time()+120) $providerEpoch = null;
        $occurredAt = $providerEpoch !== null ? now()->setTimestamp($providerEpoch) : now();

        // A genuine quiz handoff with incomplete provider evidence must be retried,
        // not routed into the generic new-deal path.
        if ($session==='default' && !$fromMe && $plainText &&
            \App\Services\AidosIntake::investmentQuizCode($body)!==null &&
            ($providerEpoch===null || !\App\Services\PhoneIdentityCoordinator::canonical($phone))) {
            return response()->json(['ok'=>false,'reason'=>'quiz_handoff_provider_pending'],503);
        }

        \App\Services\PhoneIdentityCoordinator::run(function () use ($session, $remoteId, $phone, $displayName, $providerId, $fromMe, $body, $occurredAt, $plainText, $providerEpoch) {
                $createdFreshCanonicalPerson = false;
                $conversation = DB::table('owner_whatsapp_conversations')
                ->where('session_name', $session)->where('chat_id', $remoteId)->lockForUpdate()->first();

            if ($session==='default' && $phone!==null && $providerEpoch!==null &&
                ($canonicalQuizPhone=\App\Services\PhoneIdentityCoordinator::canonical($phone)) &&
                \App\Services\AidosIntake::captureInvestmentQuizWhatsApp(
                    $remoteId,$canonicalQuizPhone,$providerId,$body,$fromMe,$plainText,$occurredAt,$conversation!==null
                )) return;

            // A historical LID chat can coexist with the sealed native PN chat.
            // Resolve only the same person/lead and provider-proven phone; retain both histories.
            if ($conversation && $phone !== null && $conversation->lead_id) {
                $canonical = \App\Services\PhoneIdentityCoordinator::canonical($phone);
                $control = DB::table('aidos_native_contact_controls')->where('lead_id',$conversation->lead_id)->lockForUpdate()->first();
                if ($canonical && $control && (int)$control->conversation_id !== (int)$conversation->id) {
                    $bound = DB::table('owner_whatsapp_conversations')->where('id',$control->conversation_id)->lockForUpdate()->first();
                    if ($bound && (int)$bound->lead_id === (int)$conversation->lead_id && (int)$bound->person_id === (int)$conversation->person_id && $bound->session_name === $session && $bound->canonical_phone === $canonical) {
                        $conversation = $bound;
                    } elseif ((int)DB::table('leads')->where('id',$conversation->lead_id)->lockForUpdate()->value('lead_pipeline_id') !== 2) {
                        throw new \DomainException('ingress_alias_identity_conflict');
                    }
                    // Consulting disagreement retains the exact input; ingress persists and fences it.
                }
            }

            // Reuse an existing CRM chat in either native funnel when the provider proves the same phone.
            if (! $conversation && $phone !== null && \App\Services\PhoneIdentityCoordinator::canonical($phone) !== null) {
                $ids = \App\Services\PhoneIdentityCoordinator::matchingPersonIds($phone);
                if (count($ids) > 1) throw new \DomainException('ambiguous_phone');
                if (count($ids) === 1) {
                    $aliases = DB::table('owner_whatsapp_conversations as c')->join('leads as l','l.id','=','c.lead_id')
                        ->where('c.session_name',$session)->where('c.person_id',$ids[0])->whereIn('l.lead_pipeline_id',[2,4])
                        ->select('c.*')->lockForUpdate()->get();
                    if ($aliases->count() > 1) $aliases=collect([\App\Services\AidosWhatsAppTranscript::conversationForPhone($aliases,\App\Services\PhoneIdentityCoordinator::canonical($phone),$session)]);
                    if ($aliases->count() === 1) {
                        $conversation=$aliases->first();
                        DB::table('owner_whatsapp_conversations')->where('id',$conversation->id)->update(['chat_id'=>$remoteId,'updated_at'=>now()]);
                        $conversation->chat_id=$remoteId;
                    }
                }
            }

            if (! $conversation) {
                $person = null;
                if ($phone !== null) {
                    if (\App\Services\PhoneIdentityCoordinator::canonical($phone) !== null) {
                        $matches=\App\Services\PhoneIdentityCoordinator::matchingPersonIds($phone);
                        if (count($matches)>1) throw new \DomainException('ambiguous_phone');
                        if ($matches) $person=DB::table('persons')->where('id',$matches[0])->lockForUpdate()->first();
                    } else {
                        // Preserve pre-existing behavior for unsupported legacy numbers.
                        $person=DB::table('persons')->whereRaw("JSON_SEARCH(contact_numbers, 'one', ?, NULL, '$[*].value') IS NOT NULL", [$phone])->lockForUpdate()->first();
                    }
                }

            if (! $person) {
                    $userId = null;
                    $personData = [
                        'name' => $displayName !== '' ? $displayName : ($phone ?? 'Контакт WhatsApp'),
                        'user_id' => $userId,
                        'entity_type' => 'persons',
                    ];
                    if ($phone !== null) {
                        $personData['contact_numbers'] = [['value' => $phone, 'label' => 'WhatsApp']];
                        $personData['whatsapp'] = $phone;
                        $personModel = app(PersonRepository::class)->create($personData);
                        // Fact only: not consent and not permission to send.
                        $createdFreshCanonicalPerson = !$fromMe && $session==='default'
                            && preg_match('/\A7[0-9]{10}\z/',(string)\App\Services\PhoneIdentityCoordinator::canonical($phone))===1;
                    } else {
                        // The repository assumes a nonempty phone array and derives an
                        // empty unique_id without phone/email. Use the same model and
                        // attribute writer with a stable, non-phone identity instead.
                        $personData['unique_id'] = 'whatsapp:'.hash('sha256', $session."\0".$remoteId);
                        $personModel = \Webkul\Contact\Models\Person::create($personData);
                        app(\Webkul\Attribute\Repositories\AttributeValueRepository::class)
                            ->save(array_merge($personData, ['entity_id' => $personModel->id]));
                    }
                    $personId = $personModel->id;
                } else {
                    $personId = $person->id;
                }

                $createdWebhookLead = false;
                $wonLost = DB::table('lead_pipeline_stages')->whereIn('code', ['won', 'lost'])->pluck('id');
                $leadId = null;
                if (!$fromMe && $phone !== null && \App\Services\PhoneIdentityCoordinator::canonical($phone) !== null) {
                    $core=\App\Services\AidosWhatsAppTranscript::providerCore($providerId);$keys=[];
                    foreach(array_unique([$providerId,$core]) as $sourceId){
                        $identity=(object)['source'=>'aidos_native_inbound','channel'=>'whatsapp','account'=>$session,'provider_event_id'=>$sourceId];
                        $keys[]=hash('sha256',\App\Services\AidosWire::canonical($identity));
                    }
                    $received=DB::table('aidos_intake_guards as g')->join('leads as l','l.id','=','g.lead_id')->whereIn('g.identity_hash',$keys)->whereNotNull('g.receipt_id')->where('g.person_id',$personId)->where('l.person_id',$personId)->whereNull('l.closed_at')->select('l.id')->distinct()->lockForUpdate()->get();
                    if($received->count()===1)$leadId=(int)$received->first()->id;
                }
                if (!$leadId) $leadId = DB::table('leads')->where('person_id', $personId)->whereNotIn('lead_pipeline_stage_id', $wonLost)->orderByDesc('updated_at')->value('id');

                if (! $leadId) {
                    $investmentForm = !$fromMe && preg_match('/(?:^|\R)Код заявки: iq_[a-f0-9-]{36}\s*$/u', $body)
                        && str_starts_with($body, 'Здравствуйте! Хочу обсудить строительный проект');
                    $pipeline = ($investmentForm ? Pipeline::query()->with('stages')->where('id',4)->where('name','Инвестиции')->first() : null)
                        ?? Pipeline::query()->with('stages')->where('is_default', 1)->first()
                        ?? Pipeline::query()->with('stages')->orderBy('id')->first();
                    $stage = $pipeline?->stages?->sortBy('sort_order')->first();
                    $ownerId = User::query()->where('role_id', 1)->orderBy('id')->value('id');
                    if (! $ownerId) {
                        throw new \RuntimeException('No administrator user is configured to own new WhatsApp leads.');
                    }
                    $lead = app(LeadRepository::class)->create([
                        'title' => 'WhatsApp: '.($displayName !== '' ? $displayName : ($phone ?? 'Контакт без номера')),
                        'description' => 'Сделка создана из нового диалога WhatsApp.',
                        'lead_value' => 0,
                        'status' => 1,
                        'user_id' => $ownerId,
                        'person_id' => $personId,
                        'lead_pipeline_id' => $pipeline?->id ?? 1,
                        'lead_pipeline_stage_id' => $stage?->id ?? 1,
                        'entity_type' => 'leads',
                    ]);
                    $leadId = $lead->id;
                    $createdWebhookLead = true;
                }

                $now = now();
                $ownerId = DB::table('leads')->where('id', $leadId)->value('user_id');
                $conversationId = DB::table('owner_whatsapp_conversations')->insertGetId([
                    'session_name' => $session,
                    'chat_id' => $remoteId,
                    'canonical_phone' => $phone !== null ? \App\Services\PhoneIdentityCoordinator::canonical($phone) : null,
                    'person_id' => $personId,
                    'lead_id' => $leadId,
                    'owner_id' => $ownerId,
                    'last_activity_at' => $occurredAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $conversation = (object) ['id' => $conversationId];
            } elseif (! $conversation->owner_id && $conversation->lead_id) {
                $conversation->owner_id = DB::table('leads')->where('id', $conversation->lead_id)->value('user_id');
                DB::table('owner_whatsapp_conversations')->where('id', $conversation->id)->update(['owner_id' => $conversation->owner_id]);
            }

            // Native Aidos receipts and WAHA wrappers refer to the same real provider ID.
            if ($fromMe) {
                $providerId = \App\Services\AidosWhatsAppTranscript::existingProviderId((int)$conversation->id, $providerId, 'outbound', $body);
            }

            $messageInserted = DB::table('owner_whatsapp_messages')->insertOrIgnore([
                'conversation_id' => $conversation->id,
                'provider_message_id' => $providerId,
                'direction' => $fromMe ? 'outbound' : 'inbound',
                'body' => $body,
                'delivery_status' => $fromMe ? 'submitted' : 'received',
                'occurred_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('owner_whatsapp_conversations')->where('id', $conversation->id)->update(['last_activity_at' => $occurredAt, 'updated_at' => now()]);
            if ($fromMe && $providerEpoch!==null && config('aidos_native_flow.enabled',false)===true) {
                // Provider observation records time only.  It is not Aidos-send
                // authority until the matching trusted receipt is committed.
                $nativeChat=DB::table('owner_whatsapp_conversations')->where('id',$conversation->id)->lockForUpdate()->first();
                $nativeMessage=DB::table('owner_whatsapp_messages')->where('conversation_id',$conversation->id)->where('provider_message_id',$providerId)->where('direction','outbound')->lockForUpdate()->first();
                if ($nativeChat && $nativeChat->lead_id && $nativeMessage && hash_equals(hash('sha256',$body),hash('sha256',(string)$nativeMessage->body)))
                    app(\App\Services\NativeFirstMessageOrigin::class)->capture((int)$nativeChat->lead_id,(int)$conversation->id,(int)$nativeMessage->id,'outbound',$providerEpoch,false);
            }
            if (! $fromMe && (config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true)) {
                $ingressChat=DB::table('owner_whatsapp_conversations')->where('id',$conversation->id)->first();
                if ($ingressChat && ($ingressChat->lead_id || !$this->inlineIsArchive($ingressChat))) {
                    app(\App\Services\NativeFlowIngress::class)->record((int)$conversation->id,$providerId,$plainText,$createdFreshCanonicalPerson,$providerEpoch);
                }
            }
            if (! $fromMe) {
                $leadId = $conversation->lead_id ?? ($leadId ?? null);
                if ($leadId) {
                    $placeholderReplay = !$messageInserted && DB::table('aidos_whatsapp_placeholders')->where('conversation_id',$conversation->id)->where('lead_id',$leadId)->exists();
                    if (!$placeholderReplay) DB::table('leads')->where('id', $leadId)->update(['updated_at' => now()]);
                }
            }
            if (($createdWebhookLead ?? false) && !$fromMe) {
                DB::table('aidos_whatsapp_placeholders')->insert(['conversation_id'=>(int)$conversation->id,'lead_id'=>(int)$leadId,'provider_core'=>\App\Services\AidosWhatsAppTranscript::providerCore($providerId),'snapshot_sha256'=>\App\Services\AidosIntake::placeholderSnapshot((int)$leadId),'created_at'=>now(),'updated_at'=>now()]);
            }
        });

        return response()->json(['ok' => true]);
    }
}
