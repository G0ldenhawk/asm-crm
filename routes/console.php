<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

require_once app_path('Services/NativeFlowAppointments.php');

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('inbound-emails:process')->everyFiveMinutes();

Artisan::command('aidos:provision-pipelines', function () {
    app(\App\Services\AidosPipelines::class)->provision();
    $this->info('Aidos pipeline mapping provisioned.');
});

Artisan::command('aidos:native-flow-tick', function () {
    $this->line(json_encode(app(\App\Services\NativeFlowTick::class)->run(), JSON_THROW_ON_ERROR));
})->purpose('Run one bounded native fixed-scenario pass');
Schedule::command('aidos:native-flow-tick')->everyMinute()->withoutOverlapping();
Artisan::command('aidos:robot-paced-tick', function () { app(\App\Services\NativeStageRobots::class)->runPaced(); });
Schedule::command('aidos:robot-paced-tick')->everyFiveSeconds()->withoutOverlapping();

// Explicit one-shot local administration only, rejected while the robot is enabled.
Artisan::command('aidos:native-flow-stage {kind}', function () {
    if (config('aidos_native_flow.enabled',false)===true || config('aidos_native_flow.staging',false)!==true) { $this->error('native_not_fenced');return 1; }
    $raw=stream_get_contents(STDIN,1048577);
    if (!is_string($raw) || strlen($raw)>1048576) { $this->error('input_invalid');return 1; }
    try {
        $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new \DomainException('input_invalid');
        $svc=app(\App\Services\NativeFlowCutover::class);
        if ($this->argument('kind')==='blocks') $out=['status'=>'staged','count'=>$svc->stageLegacyPhoneBlocks($input)];
        elseif ($this->argument('kind')==='one') $out=['status'=>$svc->stageControlAndImport($input,new \DateTimeImmutable('now',new \DateTimeZone('UTC')))];
        elseif ($this->argument('kind')==='verify') $out=['status'=>'verified','count'=>$svc->verifyImported($input)];
        elseif ($this->argument('kind')==='seal') $out=$svc->seal($input);
        else throw new \DomainException('input_invalid');
        $this->line(json_encode($out,JSON_THROW_ON_ERROR));return 0;
    } catch (\Throwable $e) { $this->error('stage_rejected');return 1; }
})->purpose('Stage one fenced source-bound native cutover without enabling sends');

// Read-only post-enable check; the hold file prevents any native robot dispatch.
Artisan::command('aidos:native-flow-readback', function () {
    if (config('aidos_native_flow.enabled',false)!==true || config('aidos_native_flow.staging',false)===true || @lstat(config_path('.aidos-native-cutover-hold'))===false) { $this->error('native_not_held');return 1; }
    try {
        $input=json_decode(stream_get_contents(STDIN,1048577),true,64,JSON_THROW_ON_ERROR);
        if (!is_array($input) || !is_array($input['rows']??null) || !preg_match('/\A[a-f0-9]{64}\z/',(string)($input['coverage_sha256']??''))) throw new \DomainException('invalid_input');
        $count=app(\App\Services\NativeFlowCutover::class)->verifyImported($input['rows']);
        $sealed=\Illuminate\Support\Facades\DB::table('aidos_native_cutover_state')->where('phase','active')->where('coverage_sha256',$input['coverage_sha256'])->whereIn('direction',['investment','consulting'])->whereNotNull('completed_at')->count();
        if ($sealed!==2) throw new \DomainException('seal_mismatch');
        $this->line(json_encode(['status'=>'held_verified','count'=>$count,'coverage_sha256'=>$input['coverage_sha256']],JSON_THROW_ON_ERROR));return 0;
    } catch (\Throwable $e) {$this->error('readback_rejected');return 1;}
})->purpose('Read back native ownership before releasing the cutover hold');

// Local-only callback consumed by the existing Aidos host worker. No web route.
Artisan::command('aidos:calendar-edit-next {--activity=}', function () {
    $db=\Illuminate\Support\Facades\DB::class;
    $query=$db::table('aidos_native_calendar_edits as edit')
        ->whereIn('edit.state',['waiting','claimed'])
        ->where(fn($q)=>$q->whereNull('edit.retry_at')->orWhere('edit.retry_at','<=',now('UTC')))
        ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('aidos_native_calendar_edits as prior')
            ->whereColumn('prior.activity_id','edit.activity_id')->whereColumn('prior.id','<','edit.id')->where('prior.state','claimed'));
    if ($this->option('activity')!==null) $query->where('edit.activity_id',(int)$this->option('activity'));
    $edit=$query->orderBy('edit.id')->first();
    if (!$edit) { $this->line('null');return; }
    $edits=$db::table('aidos_native_calendar_edits')->where('activity_id',$edit->activity_id);
    $edit->search_from=$edits->min('previous_start');
    $edit->search_to=$edits->max('schedule_to');
    $this->line(json_encode($edit,JSON_THROW_ON_ERROR));
})->purpose('Read one pending Calendar edit or uncertain receipt');

Artisan::command('aidos:calendar-edit-apply {id} {--mode=readback}', function () {
    $db=\Illuminate\Support\Facades\DB::class;
    $id=(int)$this->argument('id');
    $mode=$this->option('mode');
    if (!in_array($mode,['readback','write'],true)) return 1;
    $emit=function ($value) { $this->line(json_encode($value,JSON_THROW_ON_ERROR));fflush(STDOUT); };
    $table='aidos_native_calendar_edits';
    $edit=$db::table($table)->where('id',$id)->first();
    if (!$edit || !in_array($edit->state,['waiting','claimed'],true)) { $emit(['status'=>'stale']);return; }
    // Commit the claim before any external effect. A crash cannot cause a
    // second write; the next worker may only reconcile Google's readback.
    if ($mode==='write' && !$db::table($table)->where('id',$id)->where('state','waiting')
        ->update(['state'=>'claimed','updated_at'=>now('UTC')])) { $emit(['status'=>'claimed']);return; }

    $db::transaction(function () use ($db,$edit,$table,$id,$mode,$emit) {
        $appointment=$db::table('aidos_native_appointments')->where('activity_id',$edit->activity_id)->lockForUpdate()->first();
        $lead=$db::table('leads')->where('id',$edit->lead_id)->lockForUpdate()->first();
        $activity=$db::table('activities')->where('id',$edit->activity_id)->lockForUpdate()->first();
        $current=$db::table($table)->where('id',$id)->lockForUpdate()->first();
        if (!$current || !in_array($current->state,['waiting','claimed'],true)
            || ($mode==='write' && $current->state!=='claimed')) { $emit(['status'=>'stale']);return; }
        $state=$db::table($table)->where('id',$id);
        $person=$lead ? $db::table('persons')->where('id',$lead->person_id)->first() : null;
        $links=$lead ? $db::table('aidos_sender_links')->where('lead_id',$lead->id)->where('person_id',$lead->person_id)
            ->where('inactive_by_adapter',0)->lockForUpdate()->pluck('canonical_phone')->unique()->values()->all() : [];
        $bound=$db::table('lead_activities')->where('activity_id',$edit->activity_id)->lockForUpdate()
            ->pluck('lead_id')->map(fn($link)=>(int)$link)->all();
        $direction=match ((int)($lead->lead_pipeline_id??0)) {2=>'Консалтинг',4=>'Инвестиции',default=>null};
        $priorClaim=$db::table($table)->where('activity_id',$edit->activity_id)->where('id','<',$id)->where('state','claimed')->exists();
        $manualPending=app(\App\Services\ManualAppointmentDebounce::class)->blocksReminder((int)$edit->activity_id);
        $valid=!$manualPending && $appointment && $appointment->state==='active'
            && (int)$appointment->lead_id===(int)$edit->lead_id && (int)$appointment->revision===(int)$edit->appointment_revision
            && $lead && $lead->closed_at===null && app(\App\Services\NativeFlowAppointments::class)->isScheduledLead($lead)
            && $activity && !$activity->is_done && in_array($activity->type,['meeting','call'],true)
            && $activity->schedule_from===$edit->schedule_from && $activity->schedule_to===$edit->schedule_to
            && $edit->schedule_from>now(config('app.timezone','Asia/Almaty'))->format('Y-m-d H:i:s')
            && $bound===[(int)$lead->id] && !$priorClaim && $direction
            && $person && trim((string)$person->name)!=='' && count($links)===1 && preg_match('/\A7[0-9]{10}\z/',$links[0]);
        if (!$valid && ($mode==='write' || $current->state==='waiting')) {
            $state->update(['state'=>'superseded','updated_at'=>now('UTC')]);$emit(['status'=>'stale']);return;
        }

        $summary=$person && $direction && count($links)===1
            ? ($activity?->type==='call'?'Созвон':'Встреча').' — '.$person->name.' — +'.$links[0].' — '.$direction : null;
        $emit(['status'=>'ready','write'=>$mode==='write','summary'=>$summary,'phone'=>$links[0]??null,
            'service'=>match($direction) {'Консалтинг'=>'consulting','Инвестиции'=>'investment',default=>null}]);
        stream_set_timeout(STDIN,20);
        $raw=fgets(STDIN,8192);
        $reply=is_string($raw) ? json_decode($raw,true) : null;
        $eventId=$reply['event_id']??null;
        if (is_string($eventId) && preg_match('/\A[A-Za-z0-9_-]{5,255}\z/',$eventId)) {
            $state->update(['state'=>'confirmed','calendar_event_id'=>$eventId,'retry_at'=>null,'updated_at'=>now('UTC')]);
            $emit(['status'=>'confirmed','id'=>$id,'calendar_event_id'=>$eventId]);
            return;
        }
        if ($mode==='write' && ($reply['not_attempted']??false)===true) {
            $state->update(['state'=>'waiting','retry_at'=>now('UTC')->addMinutes(3),'updated_at'=>now('UTC')]);
            $emit(['status'=>'retry_before_write']);return;
        }
        $state->update(['retry_at'=>now('UTC')->addMinutes(3),'updated_at'=>now('UTC')]);
        $emit(['status'=>$current->state==='claimed'?'awaiting_readback':'retry_before_write']);
    },1);
})->purpose('Fence an existing-event-only Aidos Calendar callback against the current CRM revision');

// Candidate fragment for routes/console.php; no web route or new privileges.
Artisan::command('aidos:manual-calendar-next', function () {
    $db=\Illuminate\Support\Facades\DB::class;
    $pending=$db::table('aidos_manual_appointment_sync')->where('state','calendar_confirmed')->orderBy('updated_at')->first();
    if ($pending) {$this->line(json_encode(['mode'=>'reconcile','activity_id'=>$pending->activity_id,'revision'=>$pending->revision],JSON_THROW_ON_ERROR));return;}
    $old=$db::table('aidos_manual_calendar_attempts')->whereIn('state',['attempting','uncertain'])->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',now('UTC')))->orderBy('id')->first();
    if ($old) {$this->line(json_encode(['mode'=>'readback','id'=>$old->id],JSON_THROW_ON_ERROR));return;}
    $claimed=$db::table('aidos_manual_calendar_attempts')->where('state','claimed')->orderBy('id')->first();
    if ($claimed) {$this->line(json_encode(['mode'=>'apply','id'=>$claimed->id],JSON_THROW_ON_ERROR));return;}
    $row=$db::table('aidos_manual_appointment_sync')->where('state','waiting')->where('not_before','<=',now('UTC'))->whereNotExists(fn($q)=>$q->selectRaw('1')->from('aidos_manual_calendar_attempts as a')->whereColumn('a.activity_id','aidos_manual_appointment_sync.activity_id')->whereIn('a.state',['claimed','attempting','uncertain']))->orderBy('not_before')->first();
    $attempt=$row ? app(\App\Services\ManualCalendarSync::class)->claim((int)$row->activity_id) : null;
    $this->line(json_encode($attempt?['mode'=>'apply','id'=>$attempt->id]:null,JSON_THROW_ON_ERROR));
});
Artisan::command('aidos:manual-calendar-effect {id} {mode}', function () {
    $id=(int)$this->argument('id');$mode=$this->argument('mode');
    if (!in_array($mode,['apply','readback'],true)) return 1;
    $emit=function($item){$this->line(json_encode($item,JSON_THROW_ON_ERROR));fflush(STDOUT);};
    $effect=function($gate)use($emit){
        $emit(['status'=>'ready','gate'=>$gate]);stream_set_timeout(STDIN,40);
        $raw=fgets(STDIN,8192);$value=is_string($raw)?json_decode($raw,true):null;
        return is_array($value)?$value:[];
    };
    $svc=app(\App\Services\ManualCalendarSync::class);
    $result=$mode==='apply'?$svc->apply($id,$effect):$svc->readback($id,$effect);
    $attempt=\Illuminate\Support\Facades\DB::table('aidos_manual_calendar_attempts')->where('id',$id)->first();
    if ($attempt && in_array($result['status'],['calendar_confirmed','confirmed'],true)) {
        $result['reminder_status']=app(\App\Services\NativeFlowAppointments::class)->reconcileManualCalendar((int)$attempt->activity_id,(int)$attempt->revision);
    }
    $emit($result);
});
Artisan::command('aidos:manual-calendar-status {activity}', function () {
    $db=\Illuminate\Support\Facades\DB::class;$activity=(int)$this->argument('activity');
    $sync=$db::table('aidos_manual_appointment_sync')->where('activity_id',$activity)->first();
    if (!$sync) {$this->line(json_encode(['status'=>'not_tracked']));return;}
    $attempt=$db::table('aidos_manual_calendar_attempts')->where('activity_id',$activity)->orderByDesc('id')->first();
    $binding=$db::table('aidos_manual_calendar_attempts')->where('activity_id',$activity)->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
    $nativeBinding=$db::table('aidos_native_calendar_edits')->where('activity_id',$activity)->where('state','confirmed')->whereNotNull('calendar_event_id')->orderByDesc('id')->first();
    if ($nativeBinding && (!$binding || $nativeBinding->updated_at > $binding->updated_at)) $binding=$nativeBinding;
    $currentActivity=$db::table('activities')->where('id',$activity)->first(['type','schedule_from','schedule_to','is_done']);
    $appointment=$db::table('aidos_native_appointments')->where('activity_id',$activity)->first();
    $reminders=$appointment ? $db::table('aidos_native_jobs')->where('activity_id',$activity)->where('appointment_revision',$appointment->revision)
        ->whereIn('kind',['meeting_24h','meeting_2h'])->orderBy('due_at')->get(['identity','kind','due_at','state'])->all() : [];
    $this->line(json_encode(['lead_id'=>(int)$sync->lead_id,'activity_id'=>$activity,'revision'=>(int)$sync->revision,
        'state'=>$sync->state,'not_before'=>$sync->not_before,'desired'=>json_decode($sync->desired_json,true),'current_activity'=>$currentActivity,'desired_timezone'=>config('app.timezone','Asia/Almaty'),'reminders_timezone'=>'UTC','reminder_status'=>$sync->reminder_status,'reminders'=>$reminders,
        'calendar_state'=>$attempt?->state,'calendar_event_id'=>$binding?->calendar_event_id,'calendar_summary'=>$attempt?->calendar_summary,'failure_code'=>$sync->failure_code??$attempt?->failure_code,
        'updated_at'=>$sync->updated_at],JSON_THROW_ON_ERROR));
});

Artisan::command('aidos:manual-calendar-reconcile {activity} {revision}', function () {
    $status=app(\App\Services\NativeFlowAppointments::class)->reconcileManualCalendar((int)$this->argument('activity'),(int)$this->argument('revision'));
    $this->line(json_encode(['status'=>$status],JSON_THROW_ON_ERROR));
});
// Explicit owner-directed local repair of a known failed revision only.
Artisan::command('aidos:manual-calendar-repair {activity} {revision}', function () {
    $activity=(int)$this->argument('activity');$revision=(int)$this->argument('revision');
    $db=\Illuminate\Support\Facades\DB::class;
    $hint=$db::table('aidos_manual_appointment_sync')->where('activity_id',$activity)->first();
    $status=$hint?$db::transaction(function()use($db,$hint,$activity,$revision){
        $lead=$db::table('leads')->where('id',$hint->lead_id)->lockForUpdate()->first();
        $row=$db::table('aidos_manual_appointment_sync')->where('activity_id',$activity)->lockForUpdate()->first();
        if (!$lead || !$row || $row->state!=='failed' || (int)$row->revision!==$revision
            || !app(\App\Services\NativeFlowAppointments::class)->isScheduledLead($lead)
            || $db::table('aidos_manual_calendar_attempts')->where('activity_id',$activity)->whereIn('state',['claimed','attempting','uncertain'])->lockForUpdate()->exists()) return 'blocked';
        $db::table('aidos_manual_appointment_sync')->where('activity_id',$activity)->where('revision',$revision)
            ->update(['revision'=>$revision+1,'state'=>'waiting','not_before'=>now('UTC')->addSeconds(30)->ceilSecond(),'failure_code'=>null,'updated_at'=>now('UTC')]);
        return 'queued';
    },1):'missing';
    $this->line(json_encode(['status'=>$status],JSON_THROW_ON_ERROR));
});

/** Explicit owner-only caller; native owner-message verification is performed by its adapter. */
Artisan::command('aidos:lead-color {id} {color} {source_command}', function () {
    $rawId = (string) $this->argument('id');
    $color = (string) $this->argument('color');
    $command = (string) $this->argument('source_command');
    if (! preg_match('/\A[1-9][0-9]{0,9}\z/', $rawId) || ! in_array($color, ['red', 'green', 'blue', 'yellow', 'none'], true) || ! preg_match('/\A[0-9a-f]{64}\z/', $command)) {
        $this->error('invalid'); return 1;
    }
    $id = (int) $rawId;
    $db = \Illuminate\Support\Facades\DB::class;
    $result = $db::transaction(function () use ($db, $id, $color, $command) {
        if (! $db::table('leads')->where('id', $id)->lockForUpdate()->first()) return ['status' => 'not_found'];
        $prior = $db::table('lead_manual_color_commands')->where('command_id', $command)->first();
        if ($prior) {
            if ((int) $prior->lead_id !== $id || $prior->color !== $color) return ['status' => 'conflict'];
            return ['status' => 'already_recorded', 'color' => $db::table('lead_manual_colors')->where('lead_id', $id)->value('color')];
        }
        if ($color === 'none') $db::table('lead_manual_colors')->where('lead_id', $id)->delete();
        else $db::table('lead_manual_colors')->updateOrInsert(['lead_id' => $id], ['color' => $color, 'updated_at' => now()]);
        $db::table('lead_manual_color_commands')->insert(['command_id' => $command, 'lead_id' => $id, 'color' => $color, 'created_at' => now()]);
        return ['status' => 'recorded', 'color' => $color === 'none' ? null : $color];
    });
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));
    return in_array($result['status'], ['recorded', 'already_recorded'], true) ? 0 : 1;
})->purpose('Set a source-verified explicit owner color on one lead');
