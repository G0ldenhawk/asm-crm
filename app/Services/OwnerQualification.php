<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class OwnerQualification {


 const PIPELINES=['consulting'=>2,'investment'=>4,'sites24'=>3];
 private const E='asm_owner_qualification_events';
 private const G='asm_owner_qualification_guards';
 private const D='asm_owner_qualification_decisions';
 private const C='asm_owner_qualification_current';
 public function summary(int $lead):?array {
  $c=DB::table(self::C)->where('lead_id',$lead)->first();if(!$c)return null;
  $e=DB::table(self::E)->where('lead_id',$lead)->where('revision',$c->revision)->first();
  $delivery=match($e?->state){null=>'Не передано в Meta: контакт не подтверждён','accepted'=>'Передано в Meta','queued'=>'Ожидает передачи в Meta','submitting'=>'Передача в Meta', 'cancelled'=>'Отменено новым решением',default=>'Нужна проверка отправки в Meta'};
  return ['revision'=>(int)$c->revision,'label'=>$c->qualification==='qualified'?'Квал':'Неквал','date'=>\Carbon\Carbon::createFromTimestampUTC((int)$c->updated_at)->timezone('Asia/Almaty')->format('d.m.Y H:i'),'delivery'=>$delivery];
 }
 private function exact(array $v,array $required,array $optional=[]):void {
  if(array_diff($required,array_keys($v))||array_diff(array_keys($v),array_merge($required,$optional)))throw new \InvalidArgumentException('fields');
 }
 private function hashValue($s):bool{return is_string($s)&&preg_match('/\A[0-9a-f]{64}\z/',$s)===1;}
 private function eventId($s):bool{return is_string($s)&&preg_match('/\Aasmq_(consulting|investment|sites24)_[0-9a-f]{40}\z/',$s)===1;}
 private function commandId($s):bool{return is_string($s)&&preg_match('/\Aoq_[0-9a-f]{48}\z/',$s)===1;}
 private function canonical(array $a):string{ksort($a);return json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
 public function dispatch(string $action,array $a):array {
  if(($a['actor']??null)!==Tenant::value('actor'))throw new \InvalidArgumentException('trusted_owner_actor');
  return match($action){'status'=>$this->status($a),'submit'=>$this->submit($a),'pending'=>$this->pending($a),'claim'=>$this->claim($a),'result'=>$this->result($a),'receipt'=>$this->receipt($a),'lead'=>$this->lead($a),'resolve'=>$this->resolve($a),default=>throw new \InvalidArgumentException('action')};
 }
 private function status(array $a):array {
  $this->exact($a,['actor']);$s=DB::table('asm_owner_qualification_settings')->where('id',1)->first();
  return [200,['status'=>'ready','activated_at'=>$s->activated_at,'decisions'=>DB::table(self::D)->count(),'outbox'=>DB::table(self::E)->select('state',DB::raw('count(*) as n'))->groupBy('state')->get()->pluck('n','state')->all(),'inferred_qualification_allowed'=>false]];
 }
 private function phone(string $p):?string {
  $v=preg_replace('/[\s().-]/u','',trim($p));
  if(str_starts_with($v,'+'))$v=substr($v,1);elseif(str_starts_with($v,'00'))$v=substr($v,2);else return null;
  return preg_match('/\A[1-9][0-9]{7,14}\z/',$v)?$v:null;
 }
 private function identity(array $a):void {
  $lead=DB::table('leads')->where('id',$a['lead_id'])->lockForUpdate()->first();
  if(!$lead||(int)$lead->lead_pipeline_id!==self::PIPELINES[$a['direction']])throw new \DomainException('lead_direction_mismatch');
  $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
  if(!$person)throw new \DomainException('person_missing');
  $phones=json_decode($person->contact_numbers??'[]',true,512,JSON_THROW_ON_ERROR);$matches=0;
  foreach($phones as $p){$v=$this->phone((string)($p['value']??''));if($v&&hash_equals($a['phone_sha256'],hash('sha256',$v)))$matches++;}
  if($matches!==1)throw new \DomainException('verified_contact_identity_required');
 }
 private function commandReceipt($d):array {
  $e=DB::table(self::E)->where('decision_id',$d->id)->first();
  return ['status'=>$d->changed?'recorded':'unchanged','command_id'=>$d->command_id,'lead_id'=>(int)$d->lead_id,'direction'=>$d->direction,'qualification'=>$d->qualification,'revision'=>(int)$d->revision,'phone_sha256'=>$d->phone_sha256,'source_chat'=>$d->source_chat,'source_message_id'=>$d->source_message_id,'source_time'=>(int)$d->source_time,'event'=>$e?['event_id'=>$e->event_id,'name'=>$e->event_name,'state'=>$e->state,'receipt'=>$e->receipt?json_decode($e->receipt,true,32,JSON_THROW_ON_ERROR):null]:null];
 }
 /** Owner42031 authorizes this exact prospective CRM stage transition only. Caller holds the CRM transaction and lead lock. */
 public function qualifyInvestmentNegotiation(int $leadId, int $crmUserId): array {
  if ($crmUserId<1 || DB::transactionLevel()<1) throw new \DomainException('authenticated_stage_transaction_required');
  $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
  $stage=$lead?DB::table('lead_pipeline_stages')->where('id',$lead->lead_pipeline_stage_id)->where('lead_pipeline_id',4)->first():null;
  if (!$lead || (int)$lead->lead_pipeline_id!==4 || !$stage || $stage->code!=='investment_negotiating') throw new \DomainException('exact_investment_negotiation_required');
  $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
  if (!$person) throw new \DomainException('person_missing');
  $phones=json_decode($person->contact_numbers??'[]',true,512,JSON_THROW_ON_ERROR);$valid=[];
  foreach($phones as $p){$v=$this->phone((string)($p['value']??''));if($v)$valid[$v]=true;}
  if(count($valid)!==1)throw new \DomainException('unique_verified_contact_required');
  $number=array_key_first($valid);$people=PhoneIdentityCoordinator::matchingPersonIds($number);
  if(count($people)!==1 || (int)$people[0] !== (int)$lead->person_id)throw new \DomainException('ambiguous_person');
  if(DB::table('leads')->where('person_id',$lead->person_id)->where('lead_pipeline_id',4)->count()!==1)throw new \DomainException('ambiguous_investment_lead');
  $current=DB::table(self::C)->where('lead_id',$leadId)->lockForUpdate()->first();
  $guard=DB::table(self::G)->where('dataset_id',Tenant::datasets()['investment'])->where('direction','investment')->where('phone_sha256',hash('sha256',$number))->lockForUpdate()->first();
  if ($guard && in_array($guard->state,['reserved','submitting','unknown','rejected'],true)) throw new \DomainException('prior_qualification_uncertain');
  if ($guard && $guard->state==='accepted' && (!$current || $current->qualification!=='qualified')) throw new \DomainException('accepted_qualification_requires_review');
  $now=time();$a=['actor'=>'crm:'.$crmUserId,'command_id'=>'oq_'.substr(hash('sha256','crm-stage:investment-negotiating:42031|'.$leadId.'|investment'),0,48),'lead_id'=>$leadId,'direction'=>'investment','phone_sha256'=>hash('sha256',$number),'qualification'=>'qualified','expected_revision'=>$current?(int)$current->revision:0,'source_chat'=>'crm:investment-negotiating:auth-42031','source_message_id'=>'42031','source_time'=>$now];
  return $this->submit($a,true);
 }
 public function qualifyConsultingStageTransition(int $leadId,int $crmUserId,int $fromStageId,int $toStageId,int $expectedRevision,string $transitionId):array {
  return $this->qualifyStageTransition($leadId,$crmUserId,$fromStageId,$toStageId,$expectedRevision,$transitionId,'consulting');
 }
 /** Prospective authenticated manager transition; source is CRM evidence, not a Telegram owner command. */
 public function qualifyStageTransition(int $leadId,int $crmUserId,int $fromStageId,int $toStageId,int $expectedRevision,string $transitionId,string $direction):array {
  if(!in_array($direction,['consulting','investment'],true))throw new \DomainException('unsupported_stage_direction');
  $pipeline=self::PIPELINES[$direction];
  if($crmUserId<1||DB::transactionLevel()<1||$expectedRevision<0||$fromStageId===$toStageId||!preg_match('/\A[0-9a-f]{24}\z/',$transitionId))throw new \DomainException('authenticated_qualification_transition_required');
  $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
  $target=DB::table('lead_pipeline_stages')->where('id',$toStageId)->where('lead_pipeline_id',$pipeline)->first();
  $previous=DB::table('lead_pipeline_stages')->where('id',$fromStageId)->where('lead_pipeline_id',$pipeline)->first();
  $qualification=match(true){$toStageId===($direction==='consulting'?34:32)&&$target?->code===$direction.'_negotiating'=>'qualified',default=>null};
  if(!$lead||(int)$lead->lead_pipeline_id!==$pipeline||(int)$lead->lead_pipeline_stage_id!==$toStageId||!$qualification||!$previous||$lead->closed_at!==null||in_array($previous->code,['won','lost'],true))throw new \DomainException('exact_open_qualification_transition_required');
  $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
  if(!$person)throw new \DomainException('person_missing');
  $phones=json_decode($person->contact_numbers??'[]',true,512,JSON_THROW_ON_ERROR);$valid=[];
  foreach($phones as$p){$number=$this->phone((string)($p['value']??''));if($number)$valid[$number]=true;}
  if(count($valid)!==1)throw new \DomainException('unique_verified_contact_required');
  $number=array_key_first($valid);$people=PhoneIdentityCoordinator::matchingPersonIds($number);
  if(count($people)!==1||(int)$people[0]!== (int)$lead->person_id)throw new \DomainException('ambiguous_person');
  if(DB::table('leads')->where('person_id',$lead->person_id)->where('lead_pipeline_id',$pipeline)->count()!==1)throw new \DomainException('ambiguous_direction_lead');
  $current=DB::table(self::C)->where('lead_id',$leadId)->lockForUpdate()->first();
  if(($current?(int)$current->revision:0)!==$expectedRevision)throw new \DomainException('stage_qualification_revision_conflict');
  $guard=DB::table(self::G)->where('dataset_id',Tenant::datasets()[$direction])->where('direction',$direction)->where('phone_sha256',hash('sha256',$number))->lockForUpdate()->first();
  if(($guard&&in_array($guard->state,['reserved','submitting','unknown','rejected'],true))||DB::table(self::E)->where('lead_id',$leadId)->whereIn('state',['submitting','unknown','rejected'])->lockForUpdate()->exists())throw new \DomainException('prior_qualification_uncertain');
  if($direction==='investment'&&$qualification==='qualified'&&$guard?->state==='accepted'&&!$current)throw new \DomainException('accepted_qualification_requires_review');
  $a=['actor'=>'crm:'.$crmUserId,'lead_id'=>$leadId,'direction'=>$direction,'phone_sha256'=>hash('sha256',$number),'qualification'=>$qualification,'expected_revision'=>$expectedRevision,'source_chat'=>'crm:'.$direction.'-stage:v1:'.$fromStageId.':'.$toStageId.':r'.$expectedRevision,'source_message_id'=>$transitionId,'source_time'=>time()];
  $a['command_id']='oq_'.substr(hash('sha256',$a['source_chat'].'|'.$transitionId.'|'.$leadId.'|'.$direction.'|'.$a['actor']),0,48);
  return $this->submit($a,true);
 }
 /** Explicit card decision; retain existing identity, revision, outbox and dedup rules. */
 public function qualifyManualCard(int $leadId,int $crmUserId,string $qualification,int $expectedRevision,string $nonce):array {
  if($leadId<1||$crmUserId<1||!in_array($qualification,['qualified','disqualified'],true)||$expectedRevision<0||!preg_match('/\A[0-9a-f]{24}\z/',$nonce))throw new \InvalidArgumentException('manual_qualification_schema');
  return PhoneIdentityCoordinator::run(function()use($leadId,$crmUserId,$qualification,$expectedRevision,$nonce){
   $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
   $direction=$lead?array_search((int)$lead->lead_pipeline_id,self::PIPELINES,true):false;
   if(!$lead||$direction===false)throw new \DomainException('unsupported_direction');
   $source='crm:card:v1:r'.$expectedRevision;$actor='crm:'.$crmUserId;
   $command='oq_'.substr(hash('sha256',$source.'|'.$nonce.'|'.$leadId.'|'.$direction.'|'.$actor),0,48);
   $existing=DB::table(self::D)->where('command_id',$command)->lockForUpdate()->first();
   if($existing){if((int)$existing->lead_id!==$leadId||$existing->direction!==$direction||$existing->actor!==$actor||$existing->qualification!==$qualification||$existing->source_chat!==$source||$existing->source_message_id!==$nonce)throw new \DomainException('card_identity_changed');return [200,$this->commandReceipt($existing)];}
   $current=DB::table(self::C)->where('lead_id',$leadId)->lockForUpdate()->first();
   if(($current?(int)$current->revision:0)!==$expectedRevision)return [409,['status'=>'revision_conflict']];
   if($current&&$current->direction!==$direction)throw new \DomainException('owner_identity_change_requires_review');
   $person=DB::table('persons')->where('id',$lead->person_id)->lockForUpdate()->first();
   $phones=$person?json_decode($person->contact_numbers??'[]',true):[];$valid=[];
   foreach(is_array($phones)?$phones:[] as $p){$number=$this->phone((string)(is_array($p)?($p['value']??''):''));if($number)$valid[$number]=true;}
   $number=count($valid)===1?array_key_first($valid):null;
   $people=$number?PhoneIdentityCoordinator::matchingPersonIds($number):[];
   $verified=$number&&count($people)===1&&(int)$people[0]===(int)$lead->person_id&&DB::table('leads')->where('person_id',$lead->person_id)->where('lead_pipeline_id',self::PIPELINES[$direction])->count()===1;
   $placeholder=hash('sha256','crm:unverified-lead:'.$leadId);
   $hash=$verified?hash('sha256',$number):($current->phone_sha256??$placeholder);
   if($current&&$current->phone_sha256!==$hash&&$current->phone_sha256!==$placeholder)$verified=false;
   if(!$verified){
    $hash=$current->phone_sha256??$placeholder;$now=time();$changed=!$current||$current->qualification!==$qualification;$revision=$expectedRevision+($changed?1:0);
    $a=['actor'=>$actor,'command_id'=>$command,'lead_id'=>$leadId,'direction'=>$direction,'phone_sha256'=>$hash,'qualification'=>$qualification,'expected_revision'=>$expectedRevision,'source_chat'=>$source,'source_message_id'=>$nonce,'source_time'=>$now];
    $id=DB::table(self::D)->insertGetId(['command_id'=>$command,'request_fingerprint'=>hash('sha256',$this->canonical($a)),'lead_id'=>$leadId,'direction'=>$direction,'phone_sha256'=>$hash,'qualification'=>$qualification,'revision'=>$revision,'changed'=>$changed,'actor'=>$actor,'source_chat'=>$source,'source_message_id'=>$nonce,'source_time'=>$now,'observed_at'=>$now]);
    if($changed){
     $queued=DB::table(self::E)->where('lead_id',$leadId)->where('state','queued')->lockForUpdate()->get();
     foreach($queued as $old){DB::table(self::E)->where('event_id',$old->event_id)->update(['state'=>'cancelled','reason'=>'superseded_by_owner','updated_at'=>$now]);DB::table(self::G)->where('event_id',$old->event_id)->where('state','queued')->update(['state'=>'cancelled','updated_at'=>$now]);}
     DB::table(self::C)->updateOrInsert(['lead_id'=>$leadId],['direction'=>$direction,'phone_sha256'=>$hash,'qualification'=>$qualification,'revision'=>$revision,'updated_at'=>$now]);
    }
    return [201,$this->commandReceipt(DB::table(self::D)->where('id',$id)->first())];
   }
   if($current&&$current->phone_sha256===$placeholder)DB::table(self::C)->where('lead_id',$leadId)->update(['phone_sha256'=>$hash]);
   $a=['actor'=>$actor,'lead_id'=>$leadId,'direction'=>$direction,'phone_sha256'=>$hash,'qualification'=>$qualification,'expected_revision'=>$expectedRevision,'source_chat'=>$source,'source_message_id'=>$nonce,'source_time'=>time(),'command_id'=>$command];
   $unresolved=DB::table(self::E)->where('lead_id',$leadId)->whereIn('state',['submitting','unknown','rejected'])->lockForUpdate()->exists();
   $guard=DB::table(self::G)->where('dataset_id',Tenant::datasets()[$direction])->where('direction',$direction)->where('phone_sha256',$a['phone_sha256'])->lockForUpdate()->first();
   $unresolved=$unresolved||($guard&&in_array($guard->state,['reserved','submitting','unknown','rejected'],true));
   $blocked=\Illuminate\Support\Facades\Schema::hasTable('aidos_native_phone_blocks') && DB::table('aidos_native_phone_blocks')->where('phone_sha256',$a['phone_sha256'])->lockForUpdate()->exists();
   [$code,$receipt]=$this->submit($a,true);
   if($code===201 && ($receipt['event']??null) && ($unresolved||$blocked)) {
    $event=$receipt['event']['event_id'];$reason=$blocked?'explicit_phone_block':'prior_delivery_uncertain';
    DB::table(self::E)->where('event_id',$event)->where('state','queued')->update(['state'=>'blocked','reason'=>$reason,'updated_at'=>time()]);
    DB::table(self::G)->where('event_id',$event)->where('state','queued')->update(['state'=>'blocked','updated_at'=>time()]);
    $receipt['event']['state']='blocked';
   }
   return [$code,$receipt];
  });
 }
 private function validateManualCommand(array $a):void {
  if(!preg_match('/\Acrm:[1-9][0-9]*\z/',$a['actor'])||!is_int($a['lead_id'])||$a['lead_id']<1||!array_key_exists($a['direction'],Tenant::datasets())||!$this->hashValue($a['phone_sha256'])||!in_array($a['qualification'],['qualified','disqualified'],true)||!is_int($a['expected_revision'])||$a['expected_revision']<0||!is_int($a['source_time'])||!preg_match('/\A[0-9a-f]{24}\z/',$a['source_message_id'])||$a['source_chat']!=='crm:card:v1:r'.$a['expected_revision'])throw new \InvalidArgumentException('manual_qualification_schema');
  $command='oq_'.substr(hash('sha256',$a['source_chat'].'|'.$a['source_message_id'].'|'.$a['lead_id'].'|'.$a['direction'].'|'.$a['actor']),0,48);
  if(!hash_equals($command,$a['command_id']))throw new \InvalidArgumentException('canonical_card_command_required');
 }
 private function validateStageCommand(array $a):void {
  $pattern=match($a['direction']){
   'consulting'=>'/\Acrm:consulting-stage:v1:([1-9][0-9]*):(34):r([0-9]+)\z/',
   'investment'=>'/\Acrm:investment-stage:v1:([1-9][0-9]*):(32):r([0-9]+)\z/',
   default=>throw new \InvalidArgumentException('unsupported_stage_direction'),
  };
  if(!preg_match('/\Acrm:[1-9][0-9]*\z/',$a['actor'])||!is_int($a['lead_id'])||$a['lead_id']<1||!is_int($a['expected_revision'])||$a['expected_revision']<0||!is_int($a['source_time'])||!$this->hashValue($a['phone_sha256'])||!preg_match('/\A[0-9a-f]{24}\z/',$a['source_message_id'])||!preg_match($pattern,$a['source_chat'],$source)||$source[1]===$source[2]||(int)$source[3]!==$a['expected_revision']||$a['qualification']!==(in_array($source[2],['32','34'],true)?'qualified':'disqualified'))throw new \InvalidArgumentException('stage_qualification_transition_schema');
  $command='oq_'.substr(hash('sha256',$a['source_chat'].'|'.$a['source_message_id'].'|'.$a['lead_id'].'|'.$a['direction'].'|'.$a['actor']),0,48);
  if(!hash_equals($command,$a['command_id']))throw new \InvalidArgumentException('canonical_crm_transition_required');
 }
 private function submit(array $a,bool $stageTransition=false):array {
  $this->exact($a,['actor','command_id','lead_id','direction','phone_sha256','qualification','expected_revision','source_chat','source_message_id','source_time']);
  if (!$stageTransition) {
   if(!$this->commandId($a['command_id'])||!is_int($a['lead_id'])||$a['lead_id']<1||!array_key_exists($a['direction'],Tenant::datasets())||!$this->hashValue($a['phone_sha256'])||!in_array($a['qualification'],['qualified','disqualified'],true)||!is_int($a['expected_revision'])||$a['expected_revision']<0||$a['source_chat']!==('telegram:'.Tenant::value('actor'))||!is_string($a['source_message_id'])||!preg_match('/\A[1-9][0-9]{0,19}\z/',$a['source_message_id'])||!is_int($a['source_time']))throw new \InvalidArgumentException('schema');
   $command='oq_'.substr(hash('sha256',$a['source_chat'].'|'.$a['source_message_id'].'|'.$a['lead_id'].'|'.$a['direction']),0,48);
   if(!hash_equals($command,$a['command_id']))throw new \InvalidArgumentException('canonical_owner_command_required');
  } else {
   if(str_starts_with($a['source_chat'],'crm:card:v1:'))$this->validateManualCommand($a);
   elseif($a['source_chat']!=='crm:investment-negotiating:auth-42031')$this->validateStageCommand($a);
   else {if (!preg_match('/\Acrm:[1-9][0-9]*\z/',$a['actor']) || $a['source_chat']!=='crm:investment-negotiating:auth-42031' || $a['source_message_id']!=='42031' || $a['direction']!=='investment' || $a['qualification']!=='qualified' || !$this->commandId($a['command_id']) || !$this->hashValue($a['phone_sha256'])) throw new \InvalidArgumentException('stage_qualification_schema');}
  }
  $fp=hash('sha256',$this->canonical($a));
  return DB::transaction(function()use($a,$fp,$stageTransition){
   $existing=DB::table(self::D)->where('command_id',$a['command_id'])->lockForUpdate()->first();
   if($existing){if($stageTransition){if($a['source_chat']!=='crm:investment-negotiating:auth-42031'&&($existing->direction!==$a['direction']||$existing->qualification!==$a['qualification']||$existing->actor!==$a['actor']||$existing->source_message_id!==$a['source_message_id']))throw new \DomainException('stage_identity_changed');if((int)$existing->lead_id!==$a['lead_id'] || $existing->source_chat!==$a['source_chat'] || !hash_equals($existing->phone_sha256,$a['phone_sha256']))throw new \DomainException('stage_identity_changed');return [200,$this->commandReceipt($existing)];}if(!hash_equals($existing->request_fingerprint,$fp))return [409,['status'=>'command_conflict']];return [200,$this->commandReceipt($existing)];}
   $s=DB::table('asm_owner_qualification_settings')->where('id',1)->first();$now=time();
   if(!$s||$a['source_time']<(int)$s->activated_at||$a['source_time']>$now+60||$a['source_time']<$now-604800)throw new \DomainException('fresh_owner_evidence_required_no_historical_replay');
   $this->identity($a);
   $c=DB::table(self::C)->where('lead_id',$a['lead_id'])->lockForUpdate()->first();$revision=$c?(int)$c->revision:0;
   if($revision!==$a['expected_revision'])return [409,['status'=>'revision_conflict','current_revision'=>$revision]];
   if($c&&(!hash_equals($c->phone_sha256,$a['phone_sha256'])||$c->direction!==$a['direction']))throw new \DomainException('owner_identity_change_requires_review');
   $changed=!$c||$c->qualification!==$a['qualification'];$revision+=$changed?1:0;
   $id=DB::table(self::D)->insertGetId(['command_id'=>$a['command_id'],'request_fingerprint'=>$fp,'lead_id'=>$a['lead_id'],'direction'=>$a['direction'],'phone_sha256'=>$a['phone_sha256'],'qualification'=>$a['qualification'],'revision'=>$revision,'changed'=>$changed,'actor'=>$a['actor'],'source_chat'=>$a['source_chat'],'source_message_id'=>$a['source_message_id'],'source_time'=>$a['source_time'],'observed_at'=>$now]);
   if($changed){
    $previous=DB::table(self::E)->where('lead_id',$a['lead_id'])->where('state','queued')->lockForUpdate()->get();
    foreach($previous as $old){DB::table(self::E)->where('event_id',$old->event_id)->update(['state'=>'cancelled','reason'=>'superseded_by_owner','updated_at'=>$now]);DB::table(self::G)->where('event_id',$old->event_id)->where('state','queued')->update(['state'=>'cancelled','updated_at'=>$now]);}
    DB::table(self::C)->updateOrInsert(['lead_id'=>$a['lead_id']],['direction'=>$a['direction'],'phone_sha256'=>$a['phone_sha256'],'qualification'=>$a['qualification'],'revision'=>$revision,'updated_at'=>$now]);
    $dataset=Tenant::datasets()[$a['direction']];$guard=DB::table(self::G)->where('dataset_id',$dataset)->where('direction',$a['direction'])->where('phone_sha256',$a['phone_sha256'])->lockForUpdate()->first();
    $used=$guard&&!in_array($guard->state,['cancelled','expired'],true);
    $name=$a['qualification']==='disqualified'?'DisqualifiedLead':($used?'QualificationStatusChanged':'QualifiedLead');
    $event='asmq_'.$a['direction'].'_'.substr(hash('sha256',$a['command_id'].'|'.$revision.'|'.$name),0,40);
    $payload=['event_name'=>$name,'event_time'=>$a['source_time'],'event_id'=>$event,'action_source'=>'system_generated','user_data'=>['ph'=>[$a['phone_sha256']],'external_id'=>[hash('sha256','asm:'.$a['direction'].':'.$a['phone_sha256'])]],'custom_data'=>['funnel'=>$a['direction'],'qualification_status'=>$a['qualification'],'qualification_revision'=>$revision]];
    DB::table(self::E)->insert(['event_id'=>$event,'decision_id'=>$id,'lead_id'=>$a['lead_id'],'direction'=>$a['direction'],'dataset_id'=>$dataset,'phone_sha256'=>$a['phone_sha256'],'revision'=>$revision,'event_name'=>$name,'event_time'=>$a['source_time'],'state'=>'queued','attempts'=>0,'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'updated_at'=>$now]);
    if($name==='QualifiedLead')DB::table(self::G)->updateOrInsert(['dataset_id'=>$dataset,'direction'=>$a['direction'],'phone_sha256'=>$a['phone_sha256']],['event_id'=>$event,'state'=>'queued','updated_at'=>$now]);
   }
   return [201,$this->commandReceipt(DB::table(self::D)->where('id',$id)->first())];
  },3);
 }
 private function pending(array $a):array {
  $this->exact($a,['actor']);$rows=DB::table(self::E)->where('state','queued')->orderBy('updated_at')->orderBy('event_id')->limit(3)->get(['event_id','dataset_id','direction','phone_sha256','event_name']);
  return [200,['status'=>'ok','events'=>$rows->toArray()]];
 }
 private function claim(array $a):array {
  $this->exact($a,['actor','event_id','legacy_positive_guard','legacy_guard_fingerprint']);
  if(!$this->eventId($a['event_id'])||!is_bool($a['legacy_positive_guard'])||!$this->hashValue($a['legacy_guard_fingerprint']))throw new \InvalidArgumentException('claim_schema');
  return DB::transaction(function()use($a){
   $e=DB::table(self::E)->where('event_id',$a['event_id'])->lockForUpdate()->first();if(!$e)return [404,['status'=>'not_found']];
   if($e->state!=='queued')return [409,['status'=>$e->state]];
   $decision=DB::table(self::D)->where('id',$e->decision_id)->first();
   if($decision && str_starts_with($decision->source_chat,'crm:card:v1:') && \Illuminate\Support\Facades\Schema::hasTable('aidos_native_phone_blocks') && DB::table('aidos_native_phone_blocks')->where('phone_sha256',$e->phone_sha256)->lockForUpdate()->exists()) {
    DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>'blocked','reason'=>'explicit_phone_block','updated_at'=>time()]);
    DB::table(self::G)->where('event_id',$e->event_id)->where('state','queued')->update(['state'=>'blocked','updated_at'=>time()]);
    return [409,['status'=>'blocked']];
   }
   $c=DB::table(self::C)->where('lead_id',$e->lead_id)->lockForUpdate()->first();
   if(!$c||(int)$c->revision!==(int)$e->revision){DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>'cancelled','reason'=>'owner_revision_superseded','updated_at'=>time()]);return [409,['status'=>'cancelled']];}
   if((int)$e->event_time<time()-604800){DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>'expired','updated_at'=>time()]);return [409,['status'=>'expired']];}
   try{$this->identity(['lead_id'=>(int)$e->lead_id,'direction'=>$e->direction,'phone_sha256'=>$e->phone_sha256]);}
   catch(\DomainException){DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>'blocked_identity','reason'=>'live_lead_identity_or_direction_changed','updated_at'=>time()]);return [409,['status'=>'blocked_identity']];}
   $payload=json_decode($e->payload,true,512,JSON_THROW_ON_ERROR);$reason=null;
   if($e->event_name==='QualifiedLead'&&$a['legacy_positive_guard']){
    $e->event_name='QualificationStatusChanged';$payload['event_name']=$e->event_name;$reason='legacy_positive_guard:'.$a['legacy_guard_fingerprint'];
    DB::table(self::G)->where('dataset_id',$e->dataset_id)->where('direction',$e->direction)->where('phone_sha256',$e->phone_sha256)->where('event_id',$e->event_id)->update(['state'=>'legacy_guarded','updated_at'=>time()]);
   }
   $token=bin2hex(random_bytes(32));DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>'submitting','attempts'=>(int)$e->attempts+1,'claim_hash'=>hash('sha256',$token),'event_name'=>$e->event_name,'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'reason'=>$reason,'updated_at'=>time()]);
   if($e->event_name==='QualifiedLead')DB::table(self::G)->where('event_id',$e->event_id)->update(['state'=>'submitting','updated_at'=>time()]);
   return [200,['status'=>'claimed','event_id'=>$e->event_id,'dataset_id'=>$e->dataset_id,'phone_sha256'=>$e->phone_sha256,'claim_token'=>$token,'payload'=>$payload]];
  },3);
 }
 private function result(array $a):array {
  $this->exact($a,['actor','event_id','claim_token','outcome','receipt']);
  if(!$this->eventId($a['event_id'])||!$this->hashValue($a['claim_token'])||!in_array($a['outcome'],['accepted','unknown','rejected'],true)||!is_array($a['receipt'])||array_diff(array_keys($a['receipt']),['events_received','fbtrace_id','http_status','code','error_subcode','reason']))throw new \InvalidArgumentException('result_schema');
  if($a['outcome']==='accepted'&&($a['receipt']['events_received']??null)!==1)throw new \InvalidArgumentException('acceptance_receipt_required');
  return DB::transaction(function()use($a){
   $e=DB::table(self::E)->where('event_id',$a['event_id'])->lockForUpdate()->first();if(!$e)return [404,['status'=>'not_found']];
   if(!$e->claim_hash||!hash_equals($e->claim_hash,hash('sha256',$a['claim_token'])))return [403,['status'=>'claim_token_mismatch']];
   if($e->state==='accepted')return [200,['status'=>'accepted','event_id'=>$e->event_id]];
   if(!in_array($e->state,['submitting','unknown','rejected'],true))return [409,['status'=>$e->state]];
   DB::table(self::E)->where('event_id',$e->event_id)->update(['state'=>$a['outcome'],'receipt'=>json_encode($a['receipt'],JSON_THROW_ON_ERROR),'updated_at'=>time()]);
   if($e->event_name==='QualifiedLead')DB::table(self::G)->where('event_id',$e->event_id)->update(['state'=>$a['outcome'],'updated_at'=>time()]);
   return [200,['status'=>$a['outcome'],'event_id'=>$e->event_id]];
  },3);
 }
 private function lead(array $a):array {
  $this->exact($a,['actor','lead_id','direction','phone_sha256']);
  if(!is_int($a['lead_id'])||$a['lead_id']<1||!array_key_exists($a['direction'],Tenant::datasets())||!$this->hashValue($a['phone_sha256']))throw new \InvalidArgumentException('lead_schema');
  return DB::transaction(function()use($a){$this->identity($a);$c=DB::table(self::C)->where('lead_id',$a['lead_id'])->first();return [200,['status'=>'verified','lead_id'=>$a['lead_id'],'direction'=>$a['direction'],'phone_sha256'=>$a['phone_sha256'],'qualification'=>$c?->qualification,'revision'=>$c?(int)$c->revision:0]];});
 }
 private function resolve(array $a):array {
  $this->exact($a,['actor','direction','phone_sha256']);
  if(!array_key_exists($a['direction'],Tenant::datasets())||!$this->hashValue($a['phone_sha256']))throw new \InvalidArgumentException('resolve_schema');
  $found=[];$rows=DB::table('leads')->join('persons','persons.id','=','leads.person_id')->where('leads.lead_pipeline_id',self::PIPELINES[$a['direction']])->select('leads.id','persons.contact_numbers')->get();
  foreach($rows as $r){$phones=json_decode($r->contact_numbers??'[]',true,512,JSON_THROW_ON_ERROR);foreach($phones as $p){$v=$this->phone((string)($p['value']??''));if($v&&hash_equals($a['phone_sha256'],hash('sha256',$v)))$found[(int)$r->id]=true;}}
  if(!$found)return [404,['status'=>'not_found']];if(count($found)!==1)return [409,['status'=>'ambiguous_identity','matches'=>count($found)]];
  return $this->lead($a+['lead_id'=>(int)array_key_first($found)]);
 }
 private function receipt(array $a):array {
  $this->exact($a,['actor','command_id']);if(!$this->commandId($a['command_id']))throw new \InvalidArgumentException('command_schema');
  $d=DB::table(self::D)->where('command_id',$a['command_id'])->first();return $d?[200,$this->commandReceipt($d)]:[404,['status'=>'not_found']];
 }
}
