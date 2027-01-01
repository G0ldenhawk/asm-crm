<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Native per-deal deadlines; moving a deadline never performs the action or changes stage. */
final class NativeFlowDueEdit
{
    public function byUser(int $leadId, \DateTimeImmutable $newDue, \DateTimeImmutable $now): bool
    {
        $user=$this->user($newDue,$now);
        return $this->apply($leadId,$newDue,$user);
    }
    public function byVerifiedOwner(int $leadId, \DateTimeImmutable $newDue, \DateTimeImmutable $now): bool
    {
        if ($newDue <= $now) throw new \DomainException('future_due_required');
        return $this->apply($leadId,$newDue,(object)['id'=>(int)Tenant::value('actor'),'view_permission'=>'global']);
    }
    private function user(\DateTimeImmutable $due, \DateTimeImmutable $now): object
    {
        $u=auth()->guard('user')->user();
        if (!$u || !$u->hasPermission('leads.edit') || $due<=$now) throw new \DomainException('authorized_future_due_required');
        return $u;
    }
    private function permitted(object $lead, object $user): bool
    {
        if ($user->view_permission==='global') return true;
        $ids=bouncer()->getAuthorizedUserIds();
        return is_array($ids) && in_array((int)$lead->user_id,array_map('intval',$ids),true);
    }
    /** List only pending work; cancelled/sent records remain in the existing history. */
    public function scheduled(int $leadId): array
    {
        $user=auth()->guard('user')->user();$lead=DB::table('leads')->where('id',$leadId)->first();
        if (!$user || !$user->hasPermission('leads.edit') || !$lead || !$this->permitted($lead,$user) || $lead->closed_at!==null) return [];
        $rows=[];$c=DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->where('state','waiting')->first();
        foreach(DB::table('aidos_native_jobs')->where('lead_id',$leadId)->where('state','waiting')->orderBy('due_at')->get() as $j) {
            $label=match (NativeFlowSchedule::appointmentWindow($j)) {
                '24h'=>'Напоминание о встрече · за сутки',
                '2h'=>'Напоминание о встрече · за 2 часа',
                '30m'=>'Напоминание о встрече · за 30 минут',
                default=>$j->kind==='no_show' ? 'Предложение перенести встречу' : null,
            };
            if ($j->kind==='campaign') {
                if (!$c || (int)$lead->lead_pipeline_stage_id!==(int)$c->expected_stage) continue;
                $step=(int)$c->next_step;
                if ($step===0 && (NativeFlowSchedule::isFirstMessageCampaign($c) || NativeFlowSchedule::isChatStageCampaign($c)) &&
                    $j->identity===NativeFlowSchedule::jobIdentity($c,1)) {
                    $step=1;
                } elseif ($j->identity!==NativeFlowSchedule::jobIdentity($c,$step)) {
                    continue;
                }
                $label=['Напоминание · 30 минут','Напоминание · ещё 20 минут','Сообщение → Потерялся 1','Сообщение → Потерялся 2','Сообщение → Ручной обзвон'][$step]??'Напоминание';
            }
            if ($label) $rows[]=['kind'=>'native','id'=>$j->id,'due_at'=>$j->due_at,'label'=>$label,'text'=>$j->body];
        }
        foreach(DB::table('aidos_robot_runs as run')->join('aidos_stage_robots as r','r.id','=','run.robot_id')->where('run.lead_id',$leadId)->where('run.state','waiting')->where('run.stage_id',$lead->lead_pipeline_stage_id)->where('r.enabled',true)->get(['run.*','r.name']) as $run) {
            $d=json_decode($run->payload,true);$rows[]=['kind'=>'robot','id'=>$run->id,'due_at'=>$run->due_at,'label'=>'Робот: '.$run->name,'text'=>$d['rendered']??''];
        }
        usort($rows,fn($a,$b)=>strcmp($a['due_at'],$b['due_at']));return $rows;
    }
    /** CAS plus the same contact fence as dispatch: a stale form cannot rearm sent/claimed work. */
    public function edit(int $leadId,string $kind,int $id,string $expectedDue,\DateTimeImmutable $due,\DateTimeImmutable $now): bool
    {
        $user=$this->user($due,$now);
        if (!in_array($kind,['native','robot'],true)) return false;
        return PhoneIdentityCoordinator::run(fn()=>DB::transaction(function() use($leadId,$kind,$id,$expectedDue,$due,$now,$user) {
            $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
            if (!$lead || $lead->closed_at!==null || !$this->permitted($lead,$user)) return false;
            $table=$kind==='native'?'aidos_native_jobs':'aidos_robot_runs';
            $j=DB::table($table)->where('id',$id)->where('lead_id',$leadId)->lockForUpdate()->first();
            if (!$j || $j->state!=='waiting' || $j->due_at!==$expectedDue) return false;
            if ($kind==='native' && $j->kind==='campaign') return $this->apply($leadId,$due,$user,$id,$expectedDue);
            $stamp=$due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');$values=['due_at'=>$stamp,'retry_at'=>null,'updated_at'=>now('UTC')];
            if ($kind==='robot') {
                if (app(NativeStageRobots::class)->invalid($j,json_decode($j->payload,true))) return false;
                if ($j->activity_id) {
                    $a=DB::table('aidos_native_appointments')->where('activity_id',$j->activity_id)->first();
                    if (!$a || $stamp>=$a->starts_at) return false;
                }
            } else {
                $a=DB::table('aidos_native_appointments')->where('activity_id',$j->activity_id)->where('lead_id',$leadId)->lockForUpdate()->first();
                if (!$a || (int)$a->revision!==(int)$j->appointment_revision) return false;
                $map=NativeFlowSchedule::PIPELINES[(int)$lead->lead_pipeline_id===4?'investment':'consulting'];
                if (in_array($j->kind,['meeting_24h','meeting_2h'],true)) {
                    if ($a->state!=='active' || (int)$lead->lead_pipeline_stage_id!==$map['meeting'] || $stamp>=$a->starts_at) return false;
                    // A custom reminder instant must not say "tomorrow" or "in two hours" incorrectly.
                    $start=new \DateTimeImmutable($a->starts_at,new \DateTimeZone('UTC'));
                    $body=NativeFlowSchedule::editedAppointmentText($j->kind,$a->event_type,$start,$a->location);
                    $values+=['body'=>$body,'body_sha256'=>hash('sha256',$body)];
                } elseif ($j->kind==='no_show') {
                    $stage=DB::table('lead_pipeline_stages')->where('id',$lead->lead_pipeline_stage_id)->value('code');
                    if ($a->state!=='missed' || $stage!=='aidos_no_show') return false;
                } else return false;
            }
            DB::table($table)->where('id',$id)->update($values);
            $activity=DB::table('activities')->insertGetId(['title'=>'Время напоминания изменено','type'=>'note','comment'=>'Алматы: '.(new \DateTimeImmutable($expectedDue,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Almaty'))->format('d.m.Y H:i').' → '.$due->setTimezone(new \DateTimeZone('Asia/Almaty'))->format('d.m.Y H:i'),'user_id'=>$user->id,'is_done'=>1,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('lead_activities')->insert(['lead_id'=>$leadId,'activity_id'=>$activity]);return true;
        },1),3);
    }
    private function apply(int $leadId, \DateTimeImmutable $newDue, object $user, ?int $jobId=null, ?string $expectedDue=null): bool
    {
        return DB::transaction(function () use ($leadId,$newDue,$user,$jobId,$expectedDue) {
            $lead=DB::table('leads')->where('id',$leadId)->lockForUpdate()->first();
            $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$leadId)->lockForUpdate()->first();
            if (!$lead || !$campaign || $lead->closed_at!==null || $campaign->state!=='waiting' || (int)$lead->lead_pipeline_stage_id!==(int)$campaign->expected_stage || !$this->permitted($lead,$user)) return false;
            $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$leadId)->orderByDesc('id')->lockForUpdate()->value('id')??0);
            if ($touch!==(int)$campaign->manual_touch) return false;
            $job=DB::table('aidos_native_jobs')->where('lead_id',$leadId)->where('kind','campaign')->where('identity',NativeFlowSchedule::jobIdentity($campaign,(int)$campaign->next_step))->lockForUpdate()->first();
            if (!$job) return false;
            $utc=new \DateTimeZone('UTC');
            $stamp=$newDue->setTimezone($utc)->format('Y-m-d H:i:s');
            $planned=null;
            if ((int)$campaign->next_step===0 && (NativeFlowSchedule::isFirstMessageCampaign($campaign) || NativeFlowSchedule::isChatStageCampaign($campaign))) {
                $planned=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($campaign,1))
                    ->where('state','waiting')->lockForUpdate()->first();
            }
            if ($planned && $jobId===(int)$planned->id) {
                $firstDue=new \DateTimeImmutable($campaign->due_at,$utc);
                $secondDue=NativeFlowSchedule::nextDue($campaign->direction,0,$firstDue,$firstDue,$firstDue);
                if ($planned->due_at!==$expectedDue || $newDue<$secondDue) return false;
                DB::table('aidos_native_jobs')->where('id',$jobId)->update(['due_at'=>$stamp,'retry_at'=>null,'updated_at'=>now('UTC')]);
                DB::table('aidos_native_due_edits')->insert(['campaign_id'=>$campaign->id,'actor_user_id'=>$user->id,'old_due_at'=>$expectedDue,'new_due_at'=>$stamp,'created_at'=>now('UTC')]);
                return true;
            }
            if ($job->state!=='waiting' || $jobId!==null && (int)$job->id!==$jobId || $expectedDue!==null && ($job->due_at!==$expectedDue || $campaign->due_at!==$expectedDue)) return false;
            if ($planned) {
                $oldFirst=new \DateTimeImmutable($campaign->due_at,$utc);
                $oldSecond=NativeFlowSchedule::nextDue($campaign->direction,0,$oldFirst,$oldFirst,$oldFirst)->setTimezone($utc)->format('Y-m-d H:i:s');
                $newSecond=NativeFlowSchedule::nextDue($campaign->direction,0,$newDue,$newDue,$newDue)->setTimezone($utc)->format('Y-m-d H:i:s');
                $deadline=$planned->due_at===$oldSecond ? $newSecond : max($newSecond,$planned->due_at);
                DB::table('aidos_native_jobs')->where('id',$planned->id)->update(['due_at'=>$deadline,'retry_at'=>null,'updated_at'=>now('UTC')]);
            }
            DB::table('aidos_native_due_edits')->insert(['campaign_id'=>$campaign->id,'actor_user_id'=>$user->id,'old_due_at'=>$campaign->due_at,'new_due_at'=>$stamp,'created_at'=>now('UTC')]);
            DB::table('aidos_native_campaigns')->where('id',$campaign->id)->update(['due_at'=>$stamp,'updated_at'=>now('UTC')]);
            DB::table('aidos_native_jobs')->where('id',$job->id)->update(['due_at'=>$stamp,'retry_at'=>null,'updated_at'=>now('UTC')]);
            return true;
        },3);
    }
}
