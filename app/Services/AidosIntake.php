<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AidosIntake
{
    /** Serialize intake and lookup for the same identity, including no-receipt fencing. */
    public function process(\stdClass $event, bool $lookup, int $signedAt, int $ownerId): array
    {
        if (!$lookup && AidosWire::isWebsiteSchema($event->schema) && config('aidos_native_flow.staging',false)===true) return [202,['status'=>'pending']];
        return PhoneIdentityCoordinator::run(fn () => $this->processUnderPhoneLock($event, $lookup, $signedAt, $ownerId), 3);
    }

    private function processUnderPhoneLock(\stdClass $event, bool $lookup, int $signedAt, int $ownerId): array
    {
        $key=hash('sha256', AidosWire::canonical($event->identity));
        $names=['aidos:event:'.substr($key,0,48)];
        if (! $lookup) {
            $senderKey=hash('sha256',AidosWire::canonical((object)['source'=>$event->identity->source,'channel'=>$event->identity->channel,'account'=>$event->identity->account,'phone'=>self::normalizedPhone(AidosWire::isWebsiteSchema($event->schema) ? $event->payload->phone : $event->payload->sender)]));
            $names[]='aidos:sender:'.substr($senderKey,0,47);
        }
        $held=[];
        try {
            // Named locks avoid duplicate-key insert races and serialize same-phone effects.
            foreach ($names as $name) {
                if ((int)DB::selectOne('SELECT GET_LOCK(?, 5) AS acquired',[$name])->acquired !== 1) throw new \RuntimeException('lock_unavailable');
                $held[]=$name;
            }
            return DB::transaction(function () use ($event,$lookup,$signedAt,$ownerId,$key) {
            DB::table('aidos_intake_guards')->insertOrIgnore(['identity_hash'=>$key,'fingerprint'=>$event->fingerprint,'fence_until'=>0,'created_at'=>now(),'updated_at'=>now()]);
            $guard=DB::table('aidos_intake_guards')->where('identity_hash',$key)->lockForUpdate()->first();
            if (! hash_equals($guard->fingerprint,$event->fingerprint)) return [409,['status'=>'identity_conflict']];
            if ($guard->receipt_id) return [200,['status'=>$lookup?'committed':'duplicate','fingerprint'=>$guard->fingerprint,'receipt_id'=>$guard->receipt_id]];
            if ($lookup) {
                // A not-found response establishes a durable fence for any valid prior POST,
                // including an HTTP request not yet admitted to the application transaction.
                // Every lookup renews the fence, even after prior fences expire.
                // retry_after is a server-clock bound; the host waits an additional
                // clock-skew margin before a fresh, newly signed intake attempt.
                $fence=max((int)$guard->fence_until,time()+AidosWire::SKEW);
                DB::table('aidos_intake_guards')->where('identity_hash',$key)->update(['fence_until'=>$fence,'updated_at'=>now()]);
                return [200,['status'=>'not_found','retry_after'=>$fence+1]];
            }
            if ($signedAt <= (int)$guard->fence_until) return [202,['status'=>'pending']];
            // Recheck age after waiting on the lock to avoid pre-authenticated stale posts.
            if (abs(time()-$signedAt)>AidosWire::SKEW) return [202,['status'=>'pending']];
            if (!AidosWire::isWebsiteSchema($event->schema) && DB::table(self::QUIZ_WA)
                ->where('phone',self::normalizedPhone($event->payload->sender))
                ->where('provider_core',AidosWhatsAppTranscript::providerCore($event->identity->provider_event_id))
                ->whereNull('conversation_id')->lockForUpdate()->exists()) return [202,['status'=>'pending']];
            $out=$this->apply($event,$ownerId);[$person,$lead]=$out;$newPerson=(bool)($out[2]??false);
            $receipt=(string)Str::uuid();
            DB::table('aidos_intake_guards')->where('identity_hash',$key)->update(['receipt_id'=>$receipt,'person_id'=>$person,'lead_id'=>$lead,'updated_at'=>now()]);
            if (config('aidos_native_flow.enabled',false) === true && AidosWire::isWebsiteSchema($event->schema))
                app(NativeFlowFirstContact::class)->queueFromIntake($event,$key,(int)$lead,(int)$person,$receipt,$newPerson);
            if ($event->schema===AidosWire::WEBSITE_SCHEMA) {
                self::bindInvestmentQuizWhatsApp($event->identity->provider_event_id,
                    (object)['lead_id'=>$lead,'person_id'=>$person,'receipt_id'=>$receipt]);
            }
            return [201,['status'=>'committed','fingerprint'=>$event->fingerprint,'receipt_id'=>$receipt]];
            },3);
        } finally {
            foreach (array_reverse($held) as $name) DB::selectOne('SELECT RELEASE_LOCK(?) AS released',[$name]);
        }
    }

    private function apply(\stdClass $event,int $ownerId): array
    {
        if (AidosWire::isWebsiteSchema($event->schema)) return $this->applyWebsite($event,$ownerId);
        if ($ownerId<=0 || ! DB::table('users')->where('id',$ownerId)->exists()) throw new \DomainException('owner_configuration_invalid');
        $p=$event->payload; $c=$p->classification;
        $direction=$c->kind==='matched' ? $c->direction : 'consulting';
        $inactive=$c->kind==='eligible_unmatched';
        $map=DB::table('aidos_pipeline_map')->where('direction',$direction)->first();
        if (! $map) throw new \DomainException('pipeline_mapping_missing');
        $targetStage=$inactive ? $map->inactive_stage_id : $map->new_stage_id;
        $expectedName=['consulting'=>'Консалтинг','sites24'=>'Сайт24','investment'=>'Инвестиции'][$direction];
        $expectedCode=$inactive ? 'inactive' : 'new';
        if (($direction==='consulting' && (int)$map->pipeline_id!==2)
            || ! DB::table('lead_pipelines')->where('id',$map->pipeline_id)->where('name',$expectedName)->exists()
            || ! DB::table('lead_pipeline_stages')->where('id',$targetStage)->where('lead_pipeline_id',$map->pipeline_id)->where('code',$expectedCode)->exists()) throw new \DomainException('pipeline_mapping_invalid');
        $phone=self::normalizedPhone($p->sender);
        if ($phone===null) throw new \DomainException('invalid_verified_phone');
        $matches=PhoneIdentityCoordinator::matchingPersonIds($phone);
        if (count($matches)>1) throw new \DomainException('ambiguous_phone');
        if ($matches) {
            $existing=$this->existingWhatsAppLead($event,(int)$matches[0],$phone,$inactive?null:(int)$map->pipeline_id);
            if ($existing) return [(int)$matches[0],(int)$existing->id];
        }
        $senderKey=hash('sha256',AidosWire::canonical((object)['source'=>$event->identity->source,'channel'=>$event->identity->channel,'account'=>$event->identity->account,'phone'=>$phone]));
        DB::table('aidos_sender_links')->insertOrIgnore(['sender_hash'=>$senderKey,'canonical_phone'=>$phone,'inactive_by_adapter'=>false,'created_at'=>now(),'updated_at'=>now()]);
        $link=DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->lockForUpdate()->first();
        if ($link->canonical_phone !== null && $link->canonical_phone !== $phone) throw new \DomainException('linked_phone_changed');
        $foreignLinkedPerson=null; $directionAliasUsed=false;
        // Preserve a foreign-funnel sender binding and use a stable alias for this direction.
        if ($link->lead_id) {
            $prior=DB::table('leads')->where('id',$link->lead_id)->lockForUpdate()->first();
            if (! $prior) throw new \DomainException('linked_lead_missing');
            if ((int)$prior->lead_pipeline_id !== (int)$map->pipeline_id) {
                if (! $link->person_id || (int)$link->person_id !== (int)$prior->person_id) throw new \DomainException('linked_person_mismatch');
                $foreignLinkedPerson=(int)$prior->person_id; $directionAliasUsed=true;
                $senderKey=hash('sha256',AidosWire::canonical((object)[
                    'source'=>$event->identity->source,'channel'=>$event->identity->channel,
                    'account'=>$event->identity->account,'phone'=>$phone,'direction'=>$direction,
                ]));
                DB::table('aidos_sender_links')->insertOrIgnore(['sender_hash'=>$senderKey,'canonical_phone'=>$phone,'inactive_by_adapter'=>false,'created_at'=>now(),'updated_at'=>now()]);
                $link=DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->lockForUpdate()->first();
                if ($link->canonical_phone !== null && $link->canonical_phone !== $phone) throw new \DomainException('linked_phone_changed');
            }
        }
        if ($link->person_id) {
            if (count($matches)!==1 || $matches[0]!==(int)$link->person_id) throw new \DomainException('linked_phone_changed');
            $personId=(int)$link->person_id;
        } elseif (count($matches)===1) {
            $personId=$matches[0];
        } else {
            $person=app(\Webkul\Contact\Repositories\PersonRepository::class)->create([
                'entity_type'=>'persons', 'name'=>'+'.$phone, 'emails'=>[],
                'contact_numbers'=>[['value'=>'+'.$phone,'label'=>'mobile']], 'user_id'=>$ownerId,
            ]);
            $personId=(int)$person->id;
        }
        if ($foreignLinkedPerson !== null && $foreignLinkedPerson !== $personId) throw new \DomainException('linked_person_mismatch');
        $lead=$link->lead_id ? DB::table('leads')->where('id',$link->lead_id)->lockForUpdate()->first() : null;
        if ($lead && (int)$lead->person_id!==$personId) throw new \DomainException('linked_person_mismatch');
        if ($directionAliasUsed && $link->lead_id && (! $lead || (int)$lead->lead_pipeline_id!==(int)$map->pipeline_id)) throw new \DomainException('direction_alias_conflict');
        if (!$lead && !$directionAliasUsed) {
            $adopted=$this->adoptWebhookPlaceholder($event,$personId,$phone,$senderKey,$map,(int)$targetStage,$direction,$inactive,$ownerId);
            if ($adopted!==null) return [$personId,$adopted];
        }
        // Consulting only: never select or create across ambiguous opportunities.
        if ($direction==='consulting') {
            if ($link->lead_id && (! $lead || (int)$lead->lead_pipeline_id !== (int)$map->pipeline_id)) {
                throw new \DomainException('consulting_sender_link_direction_conflict');
            }
            $same=DB::table('leads')->where('person_id',$personId)
                ->where('lead_pipeline_id',$map->pipeline_id)->orderBy('id')
                ->limit(2)->lockForUpdate()->get();
            if ($same->count()>1) throw new \DomainException('ambiguous_same_pipeline_leads');
            if ($same->count()===1) {
                $existing=$same->first();
                if ($existing->closed_at!==null) throw new \DomainException('closed_consulting_lead_requires_review');
                if ($link->lead_id && (int)$existing->id!==(int)$link->lead_id) throw new \DomainException('consulting_sender_link_identity_conflict');
                if (! $link->lead_id) {
                    DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update([
                        'person_id'=>$personId,'canonical_phone'=>$phone,'lead_id'=>(int)$existing->id,
                        'inactive_by_adapter'=>false,'lead_snapshot'=>$this->snapshot($existing),'updated_at'=>now(),
                    ]);
                    return [$personId,(int)$existing->id];
                }
            }
        }
        if ($lead && $lead->closed_at===null) {
            // Reuse only our own mapped open lead; preserve every manual opportunity.
            if ($link->inactive_by_adapter && ! $inactive && $link->lead_snapshot && hash_equals($link->lead_snapshot,$this->snapshot($lead)) && $this->untouched((int)$lead->id)) {
                DB::statement('SET @aidos_adapter_mutation = 1');
                try { DB::table('leads')->where('id',$lead->id)->update(['lead_pipeline_id'=>$map->pipeline_id,'lead_pipeline_stage_id'=>$targetStage,'updated_at'=>now()]); }
                finally { DB::statement('SET @aidos_adapter_mutation = NULL'); }
                $lead=DB::table('leads')->where('id',$lead->id)->first();
                DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update(['inactive_by_adapter'=>false,'lead_snapshot'=>$this->snapshot($lead),'updated_at'=>now()]);
            }
            return [$personId,(int)$lead->id];
        }
        // A later real WhatsApp message may adopt ONLY this site's linked investment
        // opportunity. Never rewrite its stage, owner, title or submitted details.
        if ($direction==='investment' && ! $inactive) {
            $siteKey=$this->websiteSenderKey($phone);
            $siteLink=DB::table('aidos_sender_links')->where('sender_hash',$siteKey)->lockForUpdate()->first();
            if ($siteLink && (int)$siteLink->person_id===$personId && $siteLink->canonical_phone===$phone && $siteLink->lead_id) {
                $siteLead=DB::table('leads')->where('id',$siteLink->lead_id)->where('person_id',$personId)->where('lead_pipeline_id',4)->whereNull('closed_at')->lockForUpdate()->first();
                if ($siteLead) {
                    DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update(['person_id'=>$personId,'canonical_phone'=>$phone,'lead_id'=>(int)$siteLead->id,'inactive_by_adapter'=>false,'lead_snapshot'=>$this->snapshot($siteLead),'updated_at'=>now()]);
                    return [$personId,(int)$siteLead->id];
                }
            }
        }
        $leadOwnerId=$this->newDirectionOwner($direction, $ownerId);
        $leadId=(int)DB::table('leads')->insertGetId(['title'=>'Заявка WhatsApp','description'=>null,'lead_value'=>null,'status'=>null,'closed_at'=>null,'user_id'=>$leadOwnerId,'person_id'=>$personId,'lead_source_id'=>null,'lead_type_id'=>null,'lead_pipeline_id'=>$map->pipeline_id,'lead_pipeline_stage_id'=>$targetStage,'created_at'=>now(),'updated_at'=>now()]);
        $lead=DB::table('leads')->where('id',$leadId)->first();
        DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update(['person_id'=>$personId,'canonical_phone'=>$phone,'lead_id'=>$leadId,'inactive_by_adapter'=>$inactive,'lead_snapshot'=>$this->snapshot($lead),'updated_at'=>now()]);
        return [$personId,$leadId];
    }

    /** A WhatsApp classification may route a conversation, but is not a second application. */
    private function existingWhatsAppLead(\stdClass $event,int $personId,string $phone,?int $preferredPipeline): ?object
    {
        $leads=DB::table('leads')->where('person_id',$personId)->whereIn('lead_pipeline_id',[2,3,4])
            ->orderBy('id')->lockForUpdate()->get();
        if ($leads->isEmpty()) return null;

        // An exact provider-bound placeholder is still handled by its original adoption path.
        // Unmatched adapter cards are routing placeholders, not evidence of another funnel.
        $links=DB::table('aidos_sender_links')->where('person_id',$personId)->where('canonical_phone',$phone)
            ->whereNotNull('lead_id')->lockForUpdate()->get()->groupBy('lead_id');
        $real=$leads->reject(fn($lead)=>$lead->title==='Заявка WhatsApp' && $lead->lead_source_id===null &&
            $links->has($lead->id) && $links->get($lead->id)->every(fn($link)=>(bool)$link->inactive_by_adapter));
        $open=$real->whereNull('closed_at');
        $candidates=$open->isNotEmpty()?$open:$real;
        if ($candidates->isEmpty()) return null;

        if ($candidates->count()===1 && DB::table('aidos_whatsapp_placeholders')
            ->where('lead_id',$candidates->first()->id)->lockForUpdate()->exists()) return null;

        if ($preferredPipeline!==null) {
            $preferred=$candidates->where('lead_pipeline_id',$preferredPipeline);
            if ($preferred->count()>1) throw new \DomainException('ambiguous_same_pipeline_leads');
            if ($preferred->count()===1) return $preferred->first();
        }
        if ($candidates->count()===1) return $candidates->first();

        $bound=DB::table('owner_whatsapp_conversations')->where('session_name',$event->identity->account)
            ->where('canonical_phone',$phone)->where('person_id',$personId)
            ->whereIn('lead_id',$candidates->pluck('id'))->lockForUpdate()->pluck('lead_id')->unique();
        if ($bound->count()===1) return $candidates->firstWhere('id',$bound->first());
        throw new \DomainException('ambiguous_existing_whatsapp_lead');
    }

    /** Stable proof of the exact auto-created lead and its original linked activities. */
    public static function placeholderSnapshot(int $leadId): string
    {
        $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
        if (!$lead) throw new \DomainException('placeholder_missing');
        $chat=DB::table('owner_whatsapp_conversations')->where('lead_id',$leadId)->select('id','session_name','canonical_phone','person_id','lead_id','owner_id')->orderBy('id')->lockForUpdate()->get()->all();
        $attributes=DB::table('attribute_values')->where('entity_type','leads')->where('entity_id',$leadId)->orderBy('id')->lockForUpdate()->get()->all();
        $activityIds=DB::table('lead_activities')->where('lead_id',$leadId)->orderBy('activity_id')->lockForUpdate()->pluck('activity_id')->all();
        $activities=DB::table('activities')->whereIn('id',$activityIds)->orderBy('id')->lockForUpdate()->get()->all();
        return hash('sha256',AidosWire::canonical((object)['lead'=>$lead,'chats'=>$chat,'attributes'=>$attributes,'activity_ids'=>$activityIds,'activities'=>$activities]));
    }

    /** Only an exact provider-bound, still-unmodified webhook-created lead is adopted. */
    private function adoptWebhookPlaceholder(\stdClass $event,int $personId,string $phone,string $senderKey,object $map,int $stage,string $direction,bool $inactive,int $fallbackOwner): ?int
    {
        $provider=AidosWhatsAppTranscript::providerCore($event->identity->provider_event_id);
        $chats=DB::table('owner_whatsapp_conversations')->where('session_name',$event->identity->account)->where('canonical_phone',$phone)->where('person_id',$personId)->lockForUpdate()->get();
        if($chats->count()!==1)return null;
        $chat=$chats->first();$mark=DB::table('aidos_whatsapp_placeholders')->where('conversation_id',$chat->id)->where('provider_core',$provider)->lockForUpdate()->first();
        if(!$mark)return null;
        $id=(int)$mark->lead_id;
        $lead=DB::table('leads')->where('id',$id)->where('person_id',$personId)->whereNull('closed_at')->lockForUpdate()->first();
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->lockForUpdate()->get();
        if(!$lead||(int)$chat->lead_id!==$id||$messages->count()!==1||$messages[0]->direction!=='inbound'||AidosWhatsAppTranscript::providerCore($messages[0]->provider_message_id)!==$provider||!hash_equals($event->payload->content_sha256,hash('sha256',trim((string)$messages[0]->body)))||!hash_equals($mark->snapshot_sha256,self::placeholderSnapshot($id)))throw new \DomainException('placeholder_changed_review');
        if(DB::table('aidos_sender_links')->where('canonical_phone',$phone)->where('inactive_by_adapter',0)->whereNotNull('lead_id')->where('lead_id','!=',$id)->lockForUpdate()->exists())throw new \DomainException('placeholder_other_lead_review');
        foreach(['aidos_manual_touches','aidos_native_campaigns','aidos_native_jobs','aidos_native_outbound_attempts','aidos_native_appointments','aidos_robot_runs','lead_tags','lead_products','lead_quotes','emails'] as $table)
            if(DB::table($table)->where('lead_id',$id)->lockForUpdate()->exists())throw new \DomainException('placeholder_used_review');
        if(DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->lockForUpdate()->exists())throw new \DomainException('placeholder_send_review');
        $ctrl=DB::table('aidos_native_contact_controls')->where('lead_id',$id)->lockForUpdate()->first();
        if($ctrl && (int)$ctrl->conversation_id!==(int)$chat->id)throw new \DomainException('placeholder_control_review');
        $owner=$this->newDirectionOwner($direction,$fallbackOwner);
        $attrs=DB::table('attributes')->where('entity_type','leads')->whereIn('code',['lead_pipeline_id','lead_pipeline_stage_id','user_id'])->lockForUpdate()->pluck('id','code');
        if($attrs->count()!==3)throw new \DomainException('placeholder_attributes_missing');
        foreach(['lead_pipeline_id'=>(int)$map->pipeline_id,'lead_pipeline_stage_id'=>$stage,'user_id'=>$owner] as $code=>$value) {
            $field=DB::table('attribute_values')->where('entity_type','leads')->where('entity_id',$id)->where('attribute_id',$attrs[$code]);
            if(!$field->lockForUpdate()->exists())throw new \DomainException('placeholder_attribute_changed');
            $field->update(['integer_value'=>$value]);
        }
        $mysql=DB::connection()->getDriverName()==='mysql';if($mysql)DB::statement('SET @aidos_adapter_mutation = 1');
        try {DB::table('leads')->where('id',$id)->update(['lead_pipeline_id'=>$map->pipeline_id,'lead_pipeline_stage_id'=>$stage,'user_id'=>$owner,'updated_at'=>now()]);} finally {if($mysql)DB::statement('SET @aidos_adapter_mutation = NULL');}
        DB::table('owner_whatsapp_conversations')->where('id',$chat->id)->update(['owner_id'=>$owner]);
        $robot=DB::table('aidos_robot_contacts')->where('lead_id',$id)->lockForUpdate()->first();
        if($robot){
            $marker=(int)(DB::table('activities as a')->join('lead_activities as la','la.activity_id','=','a.id')->where('la.lead_id',$id)->where('a.type','system')->where('a.additional','like','%"Stage"%')->max('a.id')??0);
            DB::table('aidos_robot_contacts')->where('lead_id',$id)->update(['stage_id'=>$stage,'stage_marker'=>$marker,'inbound_id'=>(int)$messages[0]->id,'updated_at'=>now('UTC')]);
        }
        $lead=DB::table('leads')->where('id',$id)->first();
        DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update(['person_id'=>$personId,'canonical_phone'=>$phone,'lead_id'=>$id,'inactive_by_adapter'=>$inactive,'lead_snapshot'=>$this->snapshot($lead),'updated_at'=>now()]);
        DB::table('aidos_whatsapp_placeholders')->where('conversation_id',$chat->id)->delete();
        return $id;
    }

    /** Promote a still-empty adapter placeholder instead of opening a second card. */
    private function promoteInactivePlaceholder(int $personId,string $phone,int $pipeline,int $stage,int $ownerId,?object $sameLead): ?object
    {
        $links=DB::table('aidos_sender_links')->where('person_id',$personId)->where('canonical_phone',$phone)
            ->whereNotNull('lead_id')->lockForUpdate()->get();
        $ids=$links->where('inactive_by_adapter',true)->pluck('lead_id')->unique();
        if ($ids->count()!==1 || $links->where('inactive_by_adapter',false)->isNotEmpty()) return null;
        $id=(int)$ids->first();
        if ($sameLead && (int)$sameLead->id!==$id) return null;
        $lead=DB::table('leads')->where('id',$id)->where('person_id',$personId)->whereNull('closed_at')->lockForUpdate()->first();
        if (!$lead || $lead->title!=='Заявка WhatsApp' || $lead->lead_source_id!==null ||
            !$links->every(fn($link)=>hash_equals((string)$link->lead_snapshot,$this->snapshot($lead))) ||
            !DB::table('lead_pipeline_stages')->where('id',$lead->lead_pipeline_stage_id)
                ->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','inactive')->exists() ||
            !$this->untouched($id)) return null;
        foreach (['owner_whatsapp_conversations','aidos_native_contact_controls','aidos_native_first_contacts',
            'aidos_native_campaigns','aidos_native_jobs','aidos_native_outbound_attempts','aidos_native_appointments',
            'aidos_robot_runs','emails'] as $table) {
            if (DB::table($table)->where('lead_id',$id)->lockForUpdate()->exists()) return null;
        }
        $direction=$pipeline===2?'consulting':'investment';
        $owner=$this->newDirectionOwner($direction,$ownerId);
        $mysql=DB::connection()->getDriverName()==='mysql';
        if ($mysql) DB::statement('SET @aidos_adapter_mutation = 1');
        try {
            DB::table('leads')->where('id',$id)->update(['title'=>$pipeline===2?'Заявка с сайта — консалтинг':'Заявка с сайта — инвестиции',
                'lead_source_id'=>3,'lead_pipeline_id'=>$pipeline,'lead_pipeline_stage_id'=>$stage,'user_id'=>$owner,'updated_at'=>now()]);
        } finally {
            if ($mysql) DB::statement('SET @aidos_adapter_mutation = NULL');
        }
        $lead=DB::table('leads')->where('id',$id)->first();
        DB::table('aidos_sender_links')->where('lead_id',$id)->where('person_id',$personId)->where('canonical_phone',$phone)
            ->update(['inactive_by_adapter'=>false,'lead_snapshot'=>$this->snapshot($lead),'updated_at'=>now()]);
        return $lead;
    }

    // Only generated new deals get the direction default. Existing owners are untouched.
    private function newDirectionOwner(string $direction, int $fallback): int
    {
        $target=['consulting'=>11,'investment'=>341][$direction] ?? $fallback;
        if (! DB::table('users')->where('id',$target)->exists()) throw new \DomainException('direction_owner_missing');
        return $target;
    }

    private function websiteSenderKey(string $phone, string $direction='investment'): string
    {
        $consulting=$direction==='consulting';
        return hash('sha256',AidosWire::canonical((object)['source'=>$consulting?'consulting_quiz_form':'investor_quiz_form','channel'=>'website','account'=>$consulting?Tenant::value('consulting'):Tenant::value('investment'),'phone'=>$phone]));
    }

    private const QUIZ_WA = 'aidos_quiz_whatsapp_handoffs';

    public static function investmentQuizCode(string $body): ?string
    {
        $body=trim(str_replace("\r\n","\n",$body));
        if (!str_starts_with($body,"Здравствуйте! Хочу обсудить строительный проект в Алматинской области.\n\nМои ответы:\n")) return null;
        return preg_match('/\nКод заявки: (iq_[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12})\z/D',$body,$matches) ? $matches[1] : null;
    }

    private static function quizWaIdentity(string $eventId): string
    {
        return hash('sha256',AidosWire::canonical((object)[
            'source'=>'investor_quiz_form','channel'=>'website',
            'account'=>Tenant::value('investment'),'provider_event_id'=>$eventId,
        ]));
    }

    private static function quizWaMatches(string $body, object $details): bool
    {
        if (self::investmentQuizCode($body)!==($details->event_id??null) || ($details->consent??null)!==true) return false;
        $a=$details->answers??null;
        $experience=['none'=>'Без опыта','developer'=>'Есть опыт строительства','investor'=>'Есть опыт инвестирования'][$a->experience??'']??null;
        $budget=['under50'=>'Менее 50 млн ₸','50to299'=>'50–299 млн ₸','300plus'=>'От 300 млн ₸'][$a->budget??'']??null;
        $timeline=['now'=>'В ближайший месяц','quarter'=>'В течение 1–3 месяцев','later'=>'Изучаю возможности'][$a->timeline??'']??null;
        if (!$experience || !$budget || !$timeline) return false;
        $lines=explode("\n",trim(str_replace("\r\n","\n",$body)));
        $expected=[
            'Какой у вас опыт в строительстве жилых проектов? '.$experience,
            'Какую сумму готовы рассмотреть для участия? '.$budget,
            'Когда готовы предметно обсудить участие и источник средств? '.$timeline,
        ];
        return array_slice($lines,3,3)===$expected &&
            (count($lines)===7 || (count($lines)===8 && str_starts_with($lines[6],'Источник: ')));
    }

    /** Persist the real inbound while its signed website intake may still be in transit. */
    public static function captureInvestmentQuizWhatsApp(
        string $remote, string $phone, string $provider, string $body, bool $fromMe,
        bool $plainText, \DateTimeInterface $occurred, bool $existingChat
    ): bool {
        if (!preg_match('/\A([0-9]+)@(c\.us|s\.whatsapp\.net|lid)\z/D',$remote,$jid) || !preg_match('/\A7[0-9]{10}\z/D',$phone)) return false;
        if ($jid[2]!=='lid' && $jid[1]!==$phone) return false;
        $q=DB::table(self::QUIZ_WA);
        $pending=(clone $q)->where('remote_id',$remote)->where('phone',$phone)->whereNull('conversation_id')->orderBy('id')->lockForUpdate()->first();
        if ($existingChat && !$pending) return false;
        $code=!$fromMe&&$plainText ? self::investmentQuizCode($body) : null;
        if (!$code && !$pending) return false;
        $eventId=$code??$pending->event_id;
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',self::quizWaIdentity($eventId))->whereNotNull('receipt_id')->lockForUpdate()->first();
        // Keep the normal provider-bound path for a committed same-phone application.
        if (!$pending && $guard && $phone===self::quizWaSubmittedPhone($guard,$eventId)) return false;

        $core=AidosWhatsAppTranscript::providerCore($provider);
        if (!preg_match('/\A[A-Za-z0-9]{12,128}\z/D',$core) || strlen($provider)>255) return false;
        $q->insertOrIgnore(['event_id'=>$eventId,'remote_id'=>$remote,'phone'=>$phone,
            'provider_id'=>$provider,'provider_core'=>$core,'body'=>$body,'from_me'=>$fromMe,
            'occurred_at'=>$occurred->format('Y-m-d H:i:s'),'created_at'=>now(),'updated_at'=>now()]);
        $stored=(clone $q)->where('provider_id',$provider)->lockForUpdate()->first();
        if (!$stored || $stored->remote_id!==$remote || $stored->phone!==$phone ||
            $stored->body!==$body || (bool)$stored->from_me!==$fromMe) throw new \DomainException('quiz_handoff_source_conflict');
        if ($guard) self::bindInvestmentQuizWhatsApp($eventId,$guard);
        return true;
    }

    private static function quizWaDetails(object $guard,string $eventId): ?object
    {
        $notes=DB::table('activities as a')->join('lead_activities as la','la.activity_id','=','a.id')
            ->where('la.lead_id',$guard->lead_id)->where('a.type','note')
            ->where('a.additional->source','investor_quiz_form')->where('a.additional->event_id',$eventId)->get(['a.additional']);
        return $notes->count()===1 ? json_decode($notes[0]->additional) : null;
    }

    private static function quizWaSubmittedPhone(object $guard,string $eventId): ?string
    {
        return self::quizWaDetails($guard,$eventId)->phone??null;
    }

    /** Bind only one sender, one exact submitted questionnaire and one open investment card. */
    private static function bindInvestmentQuizWhatsApp(string $eventId,object $guard): bool
    {
        $details=self::quizWaDetails($guard,$eventId);
        if (!$details || !is_string($details->phone??null)) return false;
        $target=DB::table('leads')->where('id',$guard->lead_id)->where('person_id',$guard->person_id)
            ->where('lead_pipeline_id',4)->whereNull('closed_at')->lockForUpdate()->first();
        if (!$target) return false;
        $targetId=(int)$target->id;
        $personId=(int)$target->person_id;
        $rows=DB::table(self::QUIZ_WA)->where('event_id',$eventId)->orderBy('id')->lockForUpdate()->get();
        $first=$rows->first();
        if (!$first || $first->from_me || !self::quizWaMatches($first->body,$details)) return false;
        if ($rows->contains(fn($r)=>$r->phone!==$first->phone || $r->remote_id!==$first->remote_id ||
            ($r->lead_id!==null && (int)$r->lead_id!==$targetId))) return false;
        if ($first->conversation_id!==null) return true;
        $sentAt=\Carbon\CarbonImmutable::parse($first->occurred_at,config('app.timezone'));
        $formAt=\Carbon\CarbonImmutable::parse($details->received_at);
        if ($sentAt->lt($formAt->subMinutes(2)) || $sentAt->gt($formAt->addDays(2))) return false;
        $owners=PhoneIdentityCoordinator::matchingPersonIds($first->phone);
        if ($owners!==[] && $owners!==[$personId]) return false;
        if (DB::table('aidos_sender_links')->where('canonical_phone',$first->phone)->whereNotNull('person_id')
            ->where('person_id','!=',$personId)->lockForUpdate()->exists()) return false;
        if (DB::table('owner_whatsapp_conversations')->where('session_name','default')
            ->where(fn($q)=>$q->where('chat_id',$first->remote_id)->orWhere('canonical_phone',$first->phone))->lockForUpdate()->exists()) return false;
        $person=DB::table('persons')->where('id',$personId)->lockForUpdate()->first();
        $numbers=json_decode($person->contact_numbers??'[]',true,32,JSON_THROW_ON_ERROR);
        if (!is_array($numbers) || !in_array($details->phone,array_map(fn($n)=>PhoneIdentityCoordinator::canonical($n['value']??null),$numbers),true)) return false;
        if ($owners===[]) {
            $numbers[]=['value'=>'+'.$first->phone,'label'=>'WhatsApp'];
            app(\Webkul\Contact\Repositories\PersonRepository::class)->update(
                ['entity_type'=>'persons','contact_numbers'=>$numbers],$personId,['contact_numbers']);
        }

        // Only a proved incoming quiz and a fresh, unsent contact may inherit the reply route.
        $contact=DB::table('aidos_native_first_contacts')->where('lead_id',$targetId)
            ->where('intake_identity',self::quizWaIdentity($eventId))->lockForUpdate()->first();
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$targetId)->lockForUpdate()->first();
        $route=self::canRouteQuizReply($contact,$control,$target,$details,$first,$rows);
        $last=$rows->max('occurred_at');
        $chat=(int) DB::table('owner_whatsapp_conversations')->insertGetId([
            'session_name'=>'default','chat_id'=>$first->remote_id,'canonical_phone'=>$first->phone,
            'person_id'=>$personId,'lead_id'=>$route?$targetId:null,'owner_id'=>$target->user_id,
            'last_activity_at'=>$last,'created_at'=>now(),'updated_at'=>now(),
        ]);
        foreach ($rows as $row) {
            DB::table('owner_whatsapp_messages')->insert([
                'conversation_id'=>$chat,'provider_message_id'=>$row->provider_id,'direction'=>$row->from_me?'outbound':'inbound',
                'body'=>$row->body,'delivery_status'=>$row->from_me?'submitted':'received',
                'occurred_at'=>$row->occurred_at,'created_at'=>$row->created_at,'updated_at'=>now(),
            ]);
        }
        DB::table(self::QUIZ_WA)->where('event_id',$eventId)->update(['lead_id'=>$targetId,'conversation_id'=>$chat,'updated_at'=>now()]);
        if ($route) {
            if ($first->phone!==$details->phone) {
                $senderKey=hash('sha256',AidosWire::canonical((object)[
                    'source'=>'verified_investment_quiz_whatsapp','account'=>'default','phone'=>$first->phone,
                ]));
                DB::table('aidos_sender_links')->insert([
                    'sender_hash'=>$senderKey,'canonical_phone'=>$first->phone,'person_id'=>$personId,'lead_id'=>$targetId,
                    'inactive_by_adapter'=>false,'lead_snapshot'=>(new self)->snapshot($target),'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            DB::table('aidos_native_contact_controls')->where('lead_id',$targetId)
                ->update(['conversation_id'=>$chat,'updated_at'=>now('UTC')]);
            DB::table('aidos_native_first_contacts')->where('id',$contact->id)
                ->update(['phone'=>$first->phone,'conversation_id'=>$chat,'updated_at'=>now('UTC')]);
            foreach ($rows as $row) {
                app(NativeFlowIngress::class)->record($chat,$row->provider_id,true);
            }
            return true;
        }
        // A delivered/claimed/unknown greeting is never reset. Cancel only unclaimed work for this application.
        DB::table('aidos_native_first_contacts')->where('lead_id',$targetId)->where('intake_identity',self::quizWaIdentity($eventId))
            ->where('state','waiting')->whereNull('provider_id')->update(['state'=>'guarded','updated_at'=>now('UTC')]);
        return true;
    }

    private static function canRouteQuizReply(?object $contact, ?object $control, object $lead, object $details, object $first, $rows): bool
    {
        if (!$contact || !$control || $contact->state!=='waiting' || $contact->provider_id!==null ||
            $contact->conversation_id!==null || $contact->phone!==$details->phone ||
            $control->conversation_id!==null || $control->stop_or_hold || $control->ingress_pending ||
            $control->no_reply_source_id!==null || $control->no_reply_owner_message_id!==null ||
            !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',$control->authority_digest) ||
            $rows->contains(fn($row)=>$row->from_me || !self::quizReplyText($row->body))) return false;

        $phones=[$details->phone,$first->phone];
        $links=DB::table('aidos_sender_links')->where('canonical_phone',$first->phone)->lockForUpdate()->get();
        if ($first->phone===$details->phone) {
            // The form already owns this number. Reuse its sole active sender
            // binding rather than creating a second link for the same phone.
            if ($links->count()!==1 || $links[0]->inactive_by_adapter ||
                (int)$links[0]->lead_id!==(int)$lead->id || (int)$links[0]->person_id!==(int)$lead->person_id) return false;
        } elseif ($links->isNotEmpty()) return false;
        return !DB::table('aidos_native_phone_blocks')->whereIn('phone_sha256',array_map(fn($p)=>hash('sha256',$p),$phones))->lockForUpdate()->exists()
            && !DB::table('owner_whatsapp_conversations')->where(fn($q)=>$q->where('person_id',$lead->person_id)->orWhereIn('canonical_phone',$phones))->lockForUpdate()->exists()
            && !DB::table('aidos_native_outbound_attempts')->where('lead_id',$lead->id)->lockForUpdate()->exists()
            && !DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->exists();
    }

    private static function quizReplyText(string $body): bool
    {
        return trim($body)!=='' && !preg_match('/\A(?:\[|<media:)/i',trim($body)) && !NativeFlowStop::matches($body);
    }

    /** Re-prove the alternate recipient from the original form and signed WhatsApp handoff. */
    public static function quizReplyChat(object $contact): ?object
    {
        if ($contact->direction!=='investment' || !$contact->conversation_id) return null;
        $first=DB::table(self::QUIZ_WA)->where('conversation_id',$contact->conversation_id)->orderBy('id')->lockForUpdate()->first();
        if (!$first || $first->from_me || $first->phone!==$contact->phone || (int)$first->lead_id!==(int)$contact->lead_id ||
            !hash_equals($contact->intake_identity,self::quizWaIdentity($first->event_id))) return null;
        $guard=DB::table('aidos_intake_guards')->where('identity_hash',$contact->intake_identity)->lockForUpdate()->first();
        $details=$guard ? self::quizWaDetails($guard,$first->event_id) : null;
        if (!$details || !is_string($details->phone??null) ||
            !self::quizWaMatches($first->body,$details) || $guard->receipt_id!==$contact->intake_receipt ||
            !hash_equals($guard->fingerprint,$contact->intake_fingerprint) ||
            (int)$guard->lead_id!==(int)$contact->lead_id || (int)$guard->person_id!==(int)$contact->person_id) return null;
        $personId=(int)$contact->person_id;
        if (PhoneIdentityCoordinator::matchingPersonIds($contact->phone)!==[$personId] ||
            PhoneIdentityCoordinator::matchingPersonIds($details->phone)!==[$personId] ||
            DB::table('aidos_native_phone_blocks')->whereIn('phone_sha256',[hash('sha256',$details->phone),hash('sha256',$contact->phone)])->lockForUpdate()->exists() ||
            DB::table(self::QUIZ_WA)->where('event_id',$first->event_id)->where(fn($q)=>$q->where('phone','!=',$first->phone)->orWhere('remote_id','!=',$first->remote_id))->lockForUpdate()->exists()) return null;

        $chat=DB::table('owner_whatsapp_conversations')->where('id',$contact->conversation_id)
            ->where('person_id',$personId)->where('lead_id',$contact->lead_id)->where('session_name','default')
            ->where('chat_id',$first->remote_id)->where('canonical_phone',$contact->phone)->lockForUpdate()->first();
        if (!$chat || DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->lockForUpdate()->exists() ||
            DB::table('owner_whatsapp_manual_sends')->where('conversation_id',$chat->id)->lockForUpdate()->exists() ||
            DB::table('aidos_native_ingress')->where('lead_id',$contact->lead_id)->where(fn($q)=>$q->where('stop',true)->orWhere('state','pending'))->lockForUpdate()->exists()) return null;
        $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)
            ->where('provider_message_id',$first->provider_id)->where('direction','inbound')->lockForUpdate()->first();
        return $message && hash_equals($first->body,$message->body) ? $chat : null;
    }

    public static function isHeldInvestmentQuizChat(int $chatId): bool
    {
        return DB::table(self::QUIZ_WA)->where('conversation_id',$chatId)->exists();
    }

    /** Same transactional identity coordinator/receipts, but truthful website provenance. */
    private function applyWebsite(\stdClass $event,int $ownerId): array
    {
        if ($ownerId<=0 || ! DB::table('users')->where('id',$ownerId)->exists()) throw new \DomainException('owner_configuration_invalid');
        $consulting=$event->schema===AidosWire::CONSULTING_WEBSITE_SCHEMA;
        $direction=$consulting ? 'consulting' : 'investment';
        $pipeline=$consulting ? 2 : 4; $newStage=$consulting ? 7 : 23;
        $pipelineName=$consulting ? 'Консалтинг' : 'Инвестиции';
        $page=$consulting ? ('https://'.Tenant::value('consulting').'/') : ('https://'.Tenant::value('investment').'/');
        $map=DB::table('aidos_pipeline_map')->where('direction',$direction)->first();
        if (! $map || (int)$map->pipeline_id!==$pipeline || (int)$map->new_stage_id!==$newStage
            || ! DB::table('lead_pipelines')->where('id',$pipeline)->where('name',$pipelineName)->exists()
            || ! DB::table('lead_pipeline_stages')->where('id',$newStage)->where('lead_pipeline_id',$pipeline)->where('code','new')->exists()
            || ! DB::table('lead_sources')->where('id',3)->where('name','Web Form')->exists()) throw new \DomainException('website_mapping_invalid');
        $p=$event->payload;
        $phone=self::normalizedPhone($p->phone);
        if ($phone===null || $phone!==$p->phone) throw new \DomainException('invalid_submitted_phone');
        $matches=PhoneIdentityCoordinator::matchingPersonIds($phone);
        if (count($matches)>1) throw new \DomainException('ambiguous_phone');
        $personId=$matches ? $matches[0] : null;
        $senderKey=$this->websiteSenderKey($phone,$direction);
        $link=DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->lockForUpdate()->first();
        if ($link && (($link->canonical_phone!==null && $link->canonical_phone!==$phone) || ($link->person_id && (int)$link->person_id!==$personId))) throw new \DomainException('linked_phone_changed');
        $personWasNew=$personId===null;
        if ($personId===null) {
            $name=self::websiteContactName($p->name);
            $person=app(\Webkul\Contact\Repositories\PersonRepository::class)->create([
                'entity_type'=>'persons', 'name'=>$name!=='' ? $name : '+'.$phone,
                'emails'=>[], 'contact_numbers'=>[['value'=>'+'.$phone,'label'=>'mobile']], 'user_id'=>$ownerId,
            ]);
            $personId=(int)$person->id;
        }
        // Reuse an unambiguous existing same-direction opportunity without modifying any
        // person/deal field. All new submitted information is a separate immutable note.
        $open=DB::table('leads')->where('person_id',$personId)->where('lead_pipeline_id',$pipeline)->whereNull('closed_at')->orderBy('id')->lockForUpdate()->get();
        if ($open->count()>1) throw new \DomainException($consulting?'ambiguous_consulting_opportunity':'ambiguous_investment_opportunity');
        $lead=$open->first();
        if ($link && $link->lead_id) {
            $prior=DB::table('leads')->where('id',$link->lead_id)->lockForUpdate()->first();
            if (! $prior || (int)$prior->person_id!==$personId || (int)$prior->lead_pipeline_id!==$pipeline) throw new \DomainException('linked_person_mismatch');
            if ($prior->closed_at===null && (! $lead || (int)$lead->id!==(int)$prior->id)) throw new \DomainException('linked_lead_changed');
        }
        $lead=$this->promoteInactivePlaceholder($personId,$phone,$pipeline,$newStage,$ownerId,$lead) ?? $lead;
        if (! $lead) {
            $leadOwnerId=$this->newDirectionOwner($direction, $ownerId);
            $leadId=(int)DB::table('leads')->insertGetId([
                'title'=>$consulting?'Заявка с сайта — консалтинг':'Заявка с сайта — инвестиции','description'=>'Источник: '.$page.'; форма до перехода в WhatsApp.',
                'lead_value'=>null,'status'=>null,'closed_at'=>null,'user_id'=>$leadOwnerId,'person_id'=>$personId,
                'lead_source_id'=>3,'lead_type_id'=>null,'lead_pipeline_id'=>$pipeline,'lead_pipeline_stage_id'=>$newStage,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $lead=DB::table('leads')->where('id',$leadId)->first();
        }
        $leadId=(int)$lead->id;
        // Note-only intake does not schedule an activity, notify customers, trigger a
        // CRM workflow or touch existing manager-owned person/deal fields.
        $details=(object)['source'=>$event->identity->source,'channel'=>'website','page'=>$page,
            'event_id'=>$event->identity->provider_event_id,'received_at'=>$p->received_at,'phone'=>$phone,'submitted_name'=>$p->name,
            'answers'=>$p->answers,'attribution'=>$p->attribution,'consent'=>$p->consent,'consent_version'=>$p->consent_version,'content_sha256'=>$p->content_sha256];
        $plain=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        if ($consulting) {
            $summary='Имя в анкете: '.$p->name."\nТелефон: +".$phone."\nБизнес: ".$p->answers->business."\nГород: ".$p->answers->city."\nСотрудников: ".$p->answers->employees."\nМенеджеров продаж: ".$p->answers->sales_managers;
            if (($p->answers->problem??'')!=='') $summary.="\nОсновная задача: ".$p->answers->problem;
            $summary.="\nДата отправки: ".$p->received_at."\nЭто ответы анкеты, не подтверждённая квалификация. Сообщение в WhatsApp может ещё не быть отправлено.";
        } else {
            $budget=['under50'=>'Менее 50 млн ₸','50to299'=>'50–299 млн ₸','300plus'=>'300 млн ₸ и более'][$p->answers->budget];
            $experience=['none'=>'Без опыта','developer'=>'Застройщик','investor'=>'Инвестор'][$p->answers->experience];
            $timeline=['now'=>'Сейчас','quarter'=>'В течение квартала','later'=>'Позже'][$p->answers->timeline];
            $summary='Имя в анкете: '.($p->name!==''?$p->name:'не указано')."\nТелефон: +".$phone."\nБюджет: ".$budget."\nОпыт: ".$experience."\nСрок: ".$timeline."\nДата отправки: ".$p->received_at."\nЭто ответы анкеты, не подтверждённая квалификация. Сообщение в WhatsApp может ещё не быть отправлено.";
        }
        $activityId=(int)DB::table('activities')->insertGetId(['title'=>$consulting?'Заявка с квиза — консалтинг':'Заявка с инвестиционного квиза','type'=>'note',
            'comment'=>'<p>'.nl2br(htmlspecialchars($summary,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p><pre>'.htmlspecialchars($plain,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</pre>',
            'additional'=>json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            'is_done'=>1,'user_id'=>$ownerId,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('lead_activities')->insert(['lead_id'=>$leadId,'activity_id'=>$activityId]);
        DB::table('person_activities')->insert(['person_id'=>$personId,'activity_id'=>$activityId]);
        $values=['person_id'=>$personId,'canonical_phone'=>$phone,'lead_id'=>$leadId,'inactive_by_adapter'=>false,'lead_snapshot'=>$this->snapshot($lead),'updated_at'=>now()];
        if ($link) DB::table('aidos_sender_links')->where('sender_hash',$senderKey)->update($values);
        else DB::table('aidos_sender_links')->insert(array_merge(['sender_hash'=>$senderKey,'created_at'=>now()],$values));
        return [$personId,$leadId,$personWasNew];
    }
    /** Form labels are not contact names; keep the original value in the intake receipt. */
    public static function websiteContactName(string $submitted): string
    {
        $name=trim($submitted);
        $label=mb_strtolower(trim($name, " ()"), 'UTF-8');
        return $label==='необязательно' ? '' : $name;
    }

    /** C4 canonical rule, after the existing accepted-phone character guard. */
    private static function normalizedPhone(string $value): ?string
    {
        return PhoneIdentityCoordinator::canonical($value);
    }
    private function snapshot(object $lead): string { return hash('sha256',AidosWire::canonical((object)get_object_vars($lead))); }
    private function untouched(int $lead): bool
    {
        if (DB::table('aidos_manual_touches')->where('lead_id',$lead)->lockForUpdate()->exists()) return false;
        foreach (['lead_activities','lead_tags','lead_quotes','lead_products'] as $table) if (DB::table($table)->where('lead_id',$lead)->exists()) return false;
        return ! DB::table('attribute_values')->where('entity_type','leads')->where('entity_id',$lead)->exists();
    }
}
