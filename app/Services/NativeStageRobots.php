<?php

namespace App\Services;

require_once __DIR__.'/NativeFlowAppointments.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Carbon\CarbonImmutable;
/** Per-stage configuration on the existing native minute scheduler and contact send fence. */
final class NativeStageRobots
{
    private function ready(): bool
    {
        return Schema::hasTable('aidos_stage_robots');
    }
    public function observe(int $leadId, bool $explicitStageEntry = false): void
    {
        if (!$this->ready()) {
            return;
        }
        DB::transaction(function () use ($leadId, $explicitStageEntry) {
            $lead = DB::table('leads')->where('id', $leadId)->lockForUpdate()->first();
            if (!$lead) {
                return;
            }
            $state = DB::table('aidos_robot_contacts')->where('lead_id', $leadId)->lockForUpdate()->first();
            $chat = DB::table('aidos_native_contact_controls')->where('lead_id', $leadId)->first();
            $inbound = $chat ? (int) (DB::table('owner_whatsapp_messages')->where('conversation_id', $chat->conversation_id)->where('direction', 'inbound')->max('id') ?? 0) : 0;
            $appointment = DB::table('aidos_native_appointments')->where('lead_id', $leadId)->where('state', 'active')->orderByDesc('id')->first();
            $key = $appointment ? $appointment->activity_id . ':' . $appointment->revision : null;
            $stageEvent = DB::table('activities as a')->join('lead_activities as la', 'la.activity_id', '=', 'a.id')->where('la.lead_id', $leadId)->where('a.type', 'system')->where('a.additional', 'like', '%"Stage"%')->orderByDesc('a.id')->first(['a.id', 'a.created_at']);
            $marker = (int) ($stageEvent->id ?? 0);
            $now = now('UTC');
            if (!$state) {
                DB::table('aidos_robot_contacts')->insert(['lead_id' => $leadId, 'stage_id' => $lead->lead_pipeline_stage_id, 'epoch' => 1, 'stage_marker' => $marker, 'entered_at' => $now, 'inbound_id' => $inbound, 'appointment_key' => $key, 'created_at' => $now, 'updated_at' => $now]);
                // Baseline existing contacts without backfilling stage/reply/meeting events.
                $state = DB::table('aidos_robot_contacts')->where('lead_id', $leadId)->first();
                $entered = $explicitStageEntry ? $now : ($stageEvent->created_at ?? $lead->created_at);
                if ($entered) {
                    $this->enqueue($lead, $state, 'stage_enter', 'stage:1', CarbonImmutable::parse($entered, config('app.timezone', 'Asia/Almaty'))->utc(), $appointment, $inbound, $explicitStageEntry);
                }
                if ($inbound) {
                    $message = DB::table('owner_whatsapp_messages')->where('id', $inbound)->first();
                    if ($message->occurred_at) {
                        $this->enqueue($lead, $state, 'inbound', 'message:' . $inbound, CarbonImmutable::parse($message->occurred_at, config('app.timezone', 'Asia/Almaty'))->utc(), $appointment, $inbound);
                    }
                }
                if ($key) {
                    $this->enqueue($lead, $state, 'appointment', 'appointment:' . $key, CarbonImmutable::parse($appointment->updated_at, 'UTC'), $appointment, $inbound);
                }
            } else {
                $changed = $explicitStageEntry || (int) $state->stage_id !== (int) $lead->lead_pipeline_stage_id;
                if ($changed) {
                    DB::table('aidos_robot_runs')->where('lead_id', $leadId)->where('state', 'waiting')->update(['state' => 'cancelled', 'reason' => 'Этап изменён', 'updated_at' => $now]);
                    $state->epoch++;
                    $state->stage_id = $lead->lead_pipeline_stage_id;
                    $state->stage_marker = $marker;
                    $state->entered_at = $now->format('Y-m-d H:i:s');
                    $this->enqueue($lead, $state, 'stage_enter', 'stage:' . $state->epoch, CarbonImmutable::now('UTC'), $appointment, $inbound, $explicitStageEntry);
                }
                if ($inbound > (int) $state->inbound_id) {
                    $message = DB::table('owner_whatsapp_messages')->where('id', $inbound)->first();
                    if ($message && $message->occurred_at) {
                        $this->enqueue($lead, $state, 'inbound', 'message:' . $inbound, CarbonImmutable::parse($message->occurred_at, config('app.timezone', 'Asia/Almaty'))->utc(), $appointment, $inbound);
                    }
                }
                if ($key !== $state->appointment_key) {
                    DB::table('aidos_robot_runs')->where('lead_id', $leadId)->whereNotNull('activity_id')->where('state', 'waiting')->update(['state' => 'cancelled', 'reason' => 'Встреча изменена', 'updated_at' => $now]);
                }
                if ($key && $key !== $state->appointment_key) {
                    $this->enqueue($lead, $state, 'appointment', 'appointment:' . $key, CarbonImmutable::parse($appointment->updated_at, 'UTC'), $appointment, $inbound);
                }
                DB::table('aidos_robot_contacts')->where('lead_id', $leadId)->update(['stage_id' => $state->stage_id, 'epoch' => $state->epoch, 'stage_marker' => $marker, 'entered_at' => $state->entered_at, 'inbound_id' => $inbound, 'appointment_key' => $key, 'updated_at' => $now]);
            }
            $this->enqueue($lead, $state, 'schedule', 'date:' . $state->epoch, CarbonImmutable::now('UTC'), $appointment, $inbound);
        }, 1);
    }
    private function enqueue(object $lead, object $state, string $event, string $eventKey, CarbonImmutable $at, ?object $appointment, int $inbound, bool $explicitStageEntry = false): void
    {
        if ($lead->closed_at !== null) {
            return;
        }
        foreach (DB::table('aidos_stage_robots')->where('stage_id', $lead->lead_pipeline_stage_id)->where('enabled', true)->orderBy('priority')->orderBy('id')->get() as $robot) {
            $d = json_decode($robot->definition, true);
            if ($d['trigger'] !== $event || !$robot->enabled_at || $event !== 'schedule' && $at < CarbonImmutable::parse($robot->enabled_at, 'UTC')) {
                continue;
            }
            if (isset($d['native_stage_step']) && !$explicitStageEntry) {
                continue;
            }
            if (!empty($d['manager_id']) && (int) $lead->user_id !== (int) $d['manager_id']) {
                continue;
            }
            $starts = $appointment ? CarbonImmutable::parse($appointment->starts_at, 'UTC') : null;
            $due = NativeRobotDefinition::due($d, $at, $starts);
            if (isset($d['native_stage_step'])) {
                $local=$at->setTimezone('Asia/Almaty');
                $slot=$local->setTime(11,0);
                $due=($slot<$local ? $slot->addDay() : $slot)->utc();
            }
            if (!$due) {
                continue;
            }
            if (($event === 'appointment' || $event === 'schedule') && $due < CarbonImmutable::now('UTC')->subMinute()) {
                continue;
            }
            $chat = DB::table('aidos_native_contact_controls')->where('lead_id', $lead->id)->first();
            $person = DB::table('persons')->where('id', $lead->person_id)->first();
            $stage = DB::table('lead_pipeline_stages')->where('id', $lead->lead_pipeline_stage_id)->first();
            $d['rendered'] = strtr($d['text'] ?? '', ['{name}' => (string) ($person->name ?? ''), '{lead}' => (string) $lead->title, '{stage}' => (string) ($stage->name ?? ''), '{appointment_date}' => $starts ? $starts->setTimezone('Asia/Almaty')->format('d.m.Y H:i') : '']);
            if (isset($d['native_stage_step'])) {
                $direction = (int) $lead->lead_pipeline_id === 4 ? 'investment' : 'consulting';
                $d['rendered'] = NativeFlowSchedule::body($direction, (int) $d['native_stage_step'],
                    $chat && NativeFlowStop::noCall((int) $lead->id, (int) $chat->conversation_id));
            }
            $identity = hash('sha256', implode(':', [$robot->id, $robot->revision, $lead->id, $eventKey]));
            DB::table('aidos_robot_runs')->insertOrIgnore(['robot_id' => $robot->id, 'robot_revision' => $robot->revision, 'lead_id' => $lead->id, 'stage_id' => $lead->lead_pipeline_stage_id, 'stage_epoch' => $state->epoch, 'event_key' => $eventKey, 'identity' => $identity, 'conversation_id' => $chat?->conversation_id, 'inbound_id' => $inbound, 'manual_touch' => (int) (DB::table('aidos_manual_touches')->where('lead_id', $lead->id)->max('id') ?? 0), 'activity_id' => $event === 'appointment' ? $appointment?->activity_id : null, 'appointment_revision' => $event === 'appointment' ? $appointment?->revision : null, 'due_at' => $due->format('Y-m-d H:i:s'), 'payload' => json_encode($d, JSON_THROW_ON_ERROR), 'state' => 'waiting', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        }
    }
    public function run(): array
    {
        if (!$this->ready()) {
            return ['status' => 'not_installed'];
        }
        if (@lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false || config('aidos_native_flow.enabled') !== true || config('aidos_native_flow.staging') === true) {
            return ['status' => 'paused'];
        }
        // Current contacts are observed even when no rule exists, so enabling a rule cannot backfill an entry.
        DB::table('leads')->whereIn('lead_pipeline_id', [2, 4])->whereNull('closed_at')->orderBy('id')->chunkById(100, function ($leads) {
            foreach ($leads as $lead) {
                $this->observe((int) $lead->id);
            }
        });
        foreach (DB::table('aidos_robot_runs')->where('state', 'awaiting_receipt')->limit(20)->get() as $r) {
            $a = DB::table('aidos_native_outbound_attempts')->where('event_id', 'stage-robot:' . $r->id)->first();
            if ($a && $a->state === 'sent') {
                PhoneIdentityCoordinator::run(function () use ($r) {
                    $done = DB::table('aidos_robot_runs')->where('id', $r->id)->where('state', 'awaiting_receipt')
                        ->update(['state' => 'done', 'reason' => 'Отправка подтверждена', 'updated_at' => now('UTC')]);
                    if ($done) {
                        $result = $this->adoptLocked((int) $r->id);
                        if (!in_array($result, ['adopted', 'already_adopted', 'not_daily_stage_step', 'not_confirmed_stage_entry'], true)) {
                            DB::table('aidos_robot_runs')->where('id', $r->id)->update(['reason' => 'Отправлено; продолжение: '.$result]);
                        }
                    }
                }, 3);
            }
        }
        $out = [];
        foreach (DB::table('aidos_robot_runs as run')->join('aidos_stage_robots as robot', 'robot.id', '=', 'run.robot_id')->where('run.state', 'waiting')->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(run.payload, '$.random_send')), 'false') <> 'true'")->where('run.due_at', '<=', now('UTC'))->where(fn($q) => $q->whereNull('run.retry_at')->orWhere('run.retry_at', '<=', now('UTC')))->orderBy('run.due_at')->orderBy('robot.priority')->orderBy('run.id')->limit(20)->get(['run.*']) as $r) {
            $out[$r->id] = $this->dispatch((int) $r->id);
        }
        return ['status' => 'ok', 'processed' => count($out)];
    }
    /** Sub-minute drain uses the same dispatch and all its live contact fences. */
    public function runPaced(): array
    {
        if (!$this->ready() || @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false || config('aidos_native_flow.enabled') !== true || config('aidos_native_flow.staging') === true) return ['status'=>'paused'];
        $runs = DB::table('aidos_robot_runs')->where('state','waiting')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.random_send')) = 'true'")
            ->where('due_at','<=',now('UTC'))->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',now('UTC')))
            ->orderBy('due_at')->orderBy('id')->limit(20)->get();
        foreach ($runs as $r) {
            $this->dispatch((int)$r->id);
            // Exactly one scan pass, and the durable global gate decides if an HTTP attempt is allowed.
        }
        return ['status'=>'ok','examined'=>$runs->count()];
    }
    /** Gap is quantized to scheduler ticks. Preserve one tick for each later send. */
    public static function pacedGap(int $secondsLeft, int $remaining, ?int $selector = null): int
    {
        if ($remaining <= 1) return 5; // a completed/single-item batch must not delay the next batch
        $slots = $remaining - 1;
        // Reserve one extra scheduler tick per remaining send for phase/jitter.
        $ticks = max(0, intdiv($secondsLeft, 5) - $slots);
        if ($ticks < $slots) return 5; // oversubscribed or delayed: extend, never burst
        $average = $ticks / $slots;
        $lo = max(1, (int) floor($average));
        $hi = max($lo, min($ticks - ($slots - 1), (int) ceil($average)));
        $selected = $selector === null ? random_int($lo, $hi) : ($selector <= 0 ? $lo : $hi);
        return 5 * $selected;
    }
    public function invalid(object $r, array $d): ?string
    {
        $robot = DB::table('aidos_stage_robots')->where('id', $r->robot_id)->lockForUpdate()->first();
        $lead = DB::table('leads')->where('id', $r->lead_id)->lockForUpdate()->first();
        $s = DB::table('aidos_robot_contacts')->where('lead_id', $r->lead_id)->lockForUpdate()->first();
        if (!$robot || !$robot->enabled || (int) $robot->revision !== (int) $r->robot_revision) {
            return 'Робот изменён или выключен';
        }
        if (!$lead || $lead->closed_at !== null || (int) $lead->lead_pipeline_stage_id !== (int) $r->stage_id || !$s || (int) $s->epoch !== (int) $r->stage_epoch) {
            return 'Этап изменён';
        }
        $touch = (int) (DB::table('aidos_manual_touches')->where('lead_id', $lead->id)->max('id') ?? 0);
        if ($touch !== (int) $r->manual_touch) {
            return 'Ручное изменение имеет приоритет';
        }
        if (isset($d['native_stage_step']) && $r->conversation_id) {
            $direction = (int) $lead->lead_pipeline_id === 4 ? 'investment' : 'consulting';
            if (NativeFlowApply::morningReply($r)===true) return 'Клиент уже написал до 11:00 в день напоминания';
            if (NativeFlowStop::noCall((int) $lead->id, (int) $r->conversation_id)
                && $d['rendered'] !== NativeFlowSchedule::body($direction, (int) $d['native_stage_step'], true)) {
                return 'Клиент просил только переписку';
            }
        }
        if ($r->activity_id) {
            if (app(ManualAppointmentDebounce::class)->blocksReminder((int)$r->activity_id)) return 'Встреча изменяется';
            $a = DB::table('aidos_native_appointments')->where('activity_id', $r->activity_id)->lockForUpdate()->first();
            if (!$a || $a->state !== 'active' || (int) $a->revision !== (int) $r->appointment_revision || CarbonImmutable::parse($a->starts_at, 'UTC')->isPast()) {
                return 'Встреча изменена или уже прошла';
            }
        }
        if (!empty($d['no_reply']) && $r->conversation_id && DB::table('owner_whatsapp_messages')->where('conversation_id', $r->conversation_id)->where('direction', 'inbound')->where('id', '>', $r->inbound_id)->exists()) {
            return 'Клиент уже ответил';
        }
        if (!empty($d['manager_id']) && (int) $lead->user_id !== (int) $d['manager_id']) {
            return 'Менеджер изменён';
        }
        return null;
    }
    public function dispatch(int $id): string
    {
        if (@lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false || config('aidos_native_flow.enabled') !== true || config('aidos_native_flow.staging') === true) {
            return 'paused';
        }
        $outbound = app(NativeFlowOutbound::class);
        $event = 'stage-robot:' . $id;
        $claimed = PhoneIdentityCoordinator::run(function () use ($id, $outbound, $event) {
            $r = DB::table('aidos_robot_runs')->where('id', $id)->lockForUpdate()->first();
            if (!$r || $r->state !== 'waiting' || $r->due_at > now('UTC')->format('Y-m-d H:i:s')) {
                return false;
            }
            $d = json_decode($r->payload, true);
            if ($reason = $this->invalid($r, $d)) {
                $this->state($id, 'cancelled', $reason);
                return false;
            }
            if (CarbonImmutable::parse($r->due_at, 'UTC')->lt(now('UTC')->subDay())) {
                $this->state($id, 'expired', 'Просрочено более суток — без автоматического повтора');
                return false;
            }
            if (in_array($d['action'], ['text', 'file'], true)) {
                $clock=now('UTC')->toDateTimeImmutable(); $due=NativeFlowSchedule::reminderTime($clock);
                if ($due>$clock) {
                    DB::table('aidos_robot_runs')->where('id',$id)->update(['retry_at'=>$due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'updated_at'=>now('UTC')]);
                    return false;
                }

                $control = DB::table('aidos_native_contact_controls')->where('lead_id', $r->lead_id)->lockForUpdate()->first();
                $chat = DB::table('owner_whatsapp_conversations')->where('id', $r->conversation_id)->where('lead_id', $r->lead_id)->lockForUpdate()->first();
                $lead = DB::table('leads')->where('id', $r->lead_id)->first();
                if (!$chat || !$control || (int) $control->conversation_id !== (int) $chat->id || (int) $chat->person_id !== (int) $lead->person_id || $control->stop_or_hold || $control->ingress_pending || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/', (string) $control->authority_digest)) {
                    $this->defer($id, 'Нет разрешения на контакт или входящее ещё не обработано');
                    return false;
                }
                // Reuse the existing conservative duplicate guard, without a previous-step exemption.
                $pseudo = (object) ['active_provider_id' => null, 'legacy_row_sha256' => null, 'next_step' => 0, 'direction' => (int) $lead->lead_pipeline_id === 4 ? 'investment' : 'consulting'];
                if (!app(NativeFlowDuplicateGuard::class)->clear($pseudo, (object) ['conversation_id' => $chat->id, 'body' => $d['rendered']])) {
                    $this->state($id, 'cancelled', 'Похожее сообщение уже отправлено');
                    return false;
                }
                if ($d['action'] === 'file' && (!is_file($d['file']['path'] ?? '') || !hash_equals($d['file']['sha256'], hash_file('sha256', $d['file']['path'])))) {
                    $this->state($id, 'failed', 'Вложение отсутствует или изменено');
                    return false;
                }
                $paced = !empty($d['random_send']);
                if ($paced) {
                    $gate = DB::table('aidos_robot_pacer')->where('id',1)->lockForUpdate()->first();
                    if (!$gate) return false; // fail closed if migration was not installed
                    $clock = CarbonImmutable::now('UTC');
                    if ($gate->owner_run_id && DB::table('aidos_robot_runs')->where('id',$gate->owner_run_id)->where('state','sending')->lockForUpdate()->exists()) return false;
                    if ($gate->next_at && CarbonImmutable::parse($gate->next_at,'UTC')->gt($clock)) return false;
                }
                if (!$outbound->reserve((int) $r->lead_id, (int) $r->conversation_id, $event, $d['rendered'])) {
                    $this->defer($id, 'Другой отправитель, STOP или неподтверждённая отправка');
                    return false;
                }
                if ($paced) {
                    $remaining = DB::table('aidos_robot_runs')->where('robot_id',$r->robot_id)->where('robot_revision',$r->robot_revision)->where('due_at',$r->due_at)->where('state','waiting')->count();
                    $left = max(0, CarbonImmutable::parse($r->due_at,'UTC')->addMinutes((int)$d['random_window'])->getTimestamp() - $clock->getTimestamp());
                    $gap = self::pacedGap($left, $remaining);
                    // Reserve a conservative lease before I/O. A crash or uncertain send cannot flush the backlog.
                    DB::table('aidos_robot_pacer')->where('id',1)->update(['owner_run_id'=>$id,'gap_seconds'=>$gap,'next_at'=>$clock->addSeconds(30+$gap),'updated_at'=>$clock]);
                }
                $this->state($id, 'sending', null);
                return true;
            }
            $lead = DB::table('leads')->where('id', $r->lead_id)->first();
            if ($d['action'] === 'stage') {
                $target = DB::table('lead_pipeline_stages')->where('id', $d['target_stage'])->where('lead_pipeline_id', $lead->lead_pipeline_id)->first();
                if (!$target || in_array((int) $target->id, [31, 32, 33, 34, 35, 36], true)) {
                    $this->state($id, 'failed', 'Недопустимый переход');
                    return false;
                }
                app(NativeFlowOwnerActions::class)->manualStage((int) $lead->id, fn() => app(\Webkul\Lead\Repositories\LeadRepository::class)->update(['entity_type' => 'leads', 'lead_pipeline_stage_id' => $target->id], $lead->id, ['lead_pipeline_stage_id']));
            } else {
                $aid = DB::table('activities')->insertGetId(['title' => mb_substr($d['rendered'], 0, 255), 'type' => 'task', 'comment' => 'Создано роботом: ' . $r->robot_id, 'schedule_from' => now(config('app.timezone', 'Asia/Almaty')), 'is_done' => 0, 'user_id' => $lead->user_id, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('lead_activities')->insert(['lead_id' => $lead->id, 'activity_id' => $aid]);
                DB::table('person_activities')->insert(['person_id' => $lead->person_id, 'activity_id' => $aid]);
            }
            $this->state($id, 'done', 'Выполнено');
            return false;
        }, 1);
        if (!$claimed) {
            return 'guarded';
        }
        try {
            return DB::transaction(function () use ($id, $event, $outbound) {
                $r = DB::table('aidos_robot_runs')->where('id', $id)->lockForUpdate()->first();
                $d = json_decode($r->payload, true);
                if ($r->state !== 'sending') {
                    return 'guarded';
                }
                if ($reason = @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false ? 'Автоматизация приостановлена' : $this->invalid($r, $d)) {
                    $this->state($id, 'cancelled', $reason);
                    $outbound->cancelBeforeDispatch($event);
                    return 'cancelled';
                }
                $control = DB::table('aidos_native_contact_controls')->where('lead_id', $r->lead_id)->lockForUpdate()->first();
                if (!$control || $control->stop_or_hold || $control->ingress_pending) {
                    $this->state($id, 'cancelled', 'Контакт приостановлен');
                    $outbound->cancelBeforeDispatch($event);
                    return 'cancelled';
                }
                $chat = DB::table('owner_whatsapp_conversations')->where('id', $r->conversation_id)->lockForUpdate()->first();
                $body = ['session' => $chat->session_name, 'chatId' => $chat->chat_id];
                $path = '/api/sendText';
                if ($d['action'] === 'file') {
                    $path = '/api/sendFile';
                    $body += ['caption' => $d['rendered'], 'file' => ['filename' => $d['file']['name'], 'mimetype' => $d['file']['mime'], 'data' => base64_encode(file_get_contents($d['file']['path']))]];
                } else {
                    $body['text'] = $d['rendered'];
                }
                $clock=now('UTC')->toDateTimeImmutable(); $due=NativeFlowSchedule::reminderTime($clock);
                if ($due>$clock) {
                    DB::table('aidos_native_outbound_attempts')->where('event_id',$event)->where('state','sending')->whereNull('provider_id')->delete();
                    DB::table('aidos_robot_runs')->where('id',$id)->update(['state'=>'waiting','retry_at'=>$due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'updated_at'=>now('UTC')]);
                    return 'quiet_hours';
                }
                if (!empty($d['random_send'])) DB::table('aidos_robot_pacer')->where('id',1)->lockForUpdate()->first();
                $response = Http::baseUrl(rtrim((string) \App\Services\Tenant::value('WHATSAPP_API_URL'), '/'))->withHeaders(['X-Api-Key' => (string) \App\Services\Tenant::value('WHATSAPP_API_KEY')])->timeout(15)->post($path, $body);
                if (!empty($d['random_send'])) {
                    $gate = DB::table('aidos_robot_pacer')->where('id',1)->first();
                    DB::table('aidos_robot_pacer')->where('id',1)->update(['owner_run_id'=>null,'next_at'=>now('UTC')->addSeconds((int)$gate->gap_seconds),'updated_at'=>now('UTC')]);
                }
                $provider = $response->successful() ? AidosWhatsAppTranscript::responseProviderId($response->json()) : null;
                $outbound->submitted($event, $provider);
                DB::table('aidos_robot_runs')->where('id', $id)->update(['state' => $provider ? 'awaiting_receipt' : 'uncertain', 'reason' => $provider ? 'Ожидаем подтверждение' : 'Результат отправки неясен; автоматического повтора нет', 'provider_id' => $provider, 'updated_at' => now('UTC')]);
                return $provider ? 'awaiting_receipt' : 'uncertain';
            }, 1);
        } catch (\Throwable $e) {
            $outbound->submitted($event, null);
            $this->state($id, 'uncertain', 'Результат отправки неясен; автоматического повтора нет');
            return 'uncertain';
        }
    }
    private function state(int $id, string $state, ?string $reason): void
    {
        DB::table('aidos_robot_runs')->where('id', $id)->update(['state' => $state, 'reason' => $reason, 'updated_at' => now('UTC')]);
    }
    private function defer(int $id, string $reason): void
    {
        DB::table('aidos_robot_runs')->where('id', $id)->update(['retry_at' => now('UTC')->addMinutes(5), 'reason' => $reason, 'updated_at' => now('UTC')]);
    }

    public function adoptDailyReceipt(int $runId): string
    {
        return PhoneIdentityCoordinator::run(fn() => $this->adoptLocked($runId), 3);
    }

    /** Caller must own the shared phone identity lock and transaction. */
    private function adoptLocked(int $runId): string
    {
        $r=DB::table('aidos_robot_runs')->where('id',$runId)->lockForUpdate()->first();
        if (!$r || $r->state!=='done' || !preg_match('/\Astage:[1-9][0-9]*\z/',(string)$r->event_key)) return 'not_confirmed_stage_entry';
        $d=json_decode($r->payload,true);
        if (!is_array($d) || ($d['action']??null)!=='text' || !in_array($d['native_stage_step']??null,[2,3],true) || !is_string($d['rendered']??null)) return 'not_daily_stage_step';
        $step=$d['native_stage_step'];
        $lead=DB::table('leads')->where('id',$r->lead_id)->lockForUpdate()->first();
        $state=DB::table('aidos_robot_contacts')->where('lead_id',$r->lead_id)->lockForUpdate()->first();
        $control=DB::table('aidos_native_contact_controls')->where('lead_id',$r->lead_id)->lockForUpdate()->first();
        $chat=DB::table('owner_whatsapp_conversations')->where('id',$r->conversation_id)->lockForUpdate()->first();
        $direction=$lead && (int)$lead->lead_pipeline_id===4?'investment':($lead && (int)$lead->lead_pipeline_id===2?'consulting':null);
        $map=NativeFlowSchedule::PIPELINES[$direction]??null;
        if (!$lead || !$map || $lead->closed_at!==null || !$state || (int)$state->epoch!==(int)$r->stage_epoch || (int)$state->stage_id!==(int)$r->stage_id || (int)$lead->lead_pipeline_stage_id!==(int)$r->stage_id || (int)$r->stage_id!==$map[$step===2?'lost1':'lost2'] || $r->event_key!=='stage:'.$r->stage_epoch) return 'stage_or_epoch_changed';
        if (!$control || !$chat || (int)$chat->lead_id!==(int)$lead->id || (int)$chat->person_id!==(int)$lead->person_id || (int)$control->conversation_id!==(int)$chat->id || $control->stop_or_hold || $control->ingress_pending || !preg_match('/\A(?!0{64}\z)[a-f0-9]{64}\z/',(string)$control->authority_digest)) return 'contact_hold_or_mismatch';
        $robot = DB::table('aidos_stage_robots')->where('id', $r->robot_id)->lockForUpdate()->first();
        if (!$robot || !$robot->enabled || (int) $robot->revision !== (int) $r->robot_revision) return 'rule_changed';
        if (!$chat->canonical_phone || DB::table('aidos_native_phone_blocks')->where('phone_sha256', hash('sha256', $chat->canonical_phone))->exists()) return 'phone_held_or_unknown';
        $generation=hash('sha256','stage-robot-daily:v1:'.$r->identity);
        $campaign=DB::table('aidos_native_campaigns')->where('lead_id',$lead->id)->lockForUpdate()->first();
        if ($campaign && hash_equals((string)($campaign->source_event_sha256??''),$generation)) return 'already_adopted';
        $ownerContinuation=false;
        if ($campaign && ($campaign->state!=='stopped' || (!$ownerContinuation && ($campaign->active_provider_id ||
            $campaign->updated_at>=$r->created_at)) ||
            DB::table('aidos_native_jobs')->where('lead_id',$lead->id)->where('kind','campaign')
                ->when($ownerContinuation,fn($q)=>$q->where('id','!=',207))
                ->where(fn($q)=>$q->whereNotIn('state',['cancelled','expired_review','sent'])
                    ->orWhere(fn($q)=>$q->where('state','sent')->whereNull('applied_at')))->lockForUpdate()->exists())) return 'existing_campaign_conflict';
        $touch=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
        if ($touch!==(int)$r->manual_touch) return 'manual_change';
        if (DB::table('aidos_native_appointments')->where('lead_id',$lead->id)->where('state','active')->lockForUpdate()->exists()) return 'active_appointment';
        if (DB::table('aidos_native_ingress')->where('lead_id',$lead->id)->where('state','pending')->lockForUpdate()->exists()) return 'pending_ingress';
        if (DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','inbound')->where('id','>',(int)$r->inbound_id)->lockForUpdate()->exists()) return 'new_inbound';
        if (DB::table('aidos_native_outbound_attempts')->where('conversation_id',$chat->id)
            ->whereIn('state',['sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()
            || DB::table('aidos_native_jobs')->where('lead_id',$lead->id)
                ->when($ownerContinuation,fn($q)=>$q->where('id','!=',207))
                ->whereIn('state',['waiting','sending','awaiting_receipt','uncertain'])->lockForUpdate()->exists()) return 'active_send_or_job';
        $attempt=DB::table('aidos_native_outbound_attempts')->where('event_id','stage-robot:'.$r->id)->lockForUpdate()->first();
        if (!$attempt || $attempt->state!=='sent' || (int)$attempt->lead_id!==(int)$lead->id || (int)$attempt->conversation_id!==(int)$chat->id || !$attempt->provider_id || !$r->provider_id || AidosWhatsAppTranscript::providerCore($attempt->provider_id)!==AidosWhatsAppTranscript::providerCore($r->provider_id) || !hash_equals((string)$attempt->body_sha256,hash('sha256',$d['rendered'])) || !NativeFlowSchedule::validBody($direction,$step,$d['rendered'])) return 'attempt_mismatch';
        try {$native=AidosWhatsAppTranscript::existingProviderId((int)$chat->id,$attempt->provider_id,'outbound',$d['rendered']);} catch (\Throwable $e) {return 'provider_ambiguous';}
        $messages=DB::table('owner_whatsapp_messages')->where('conversation_id',$chat->id)->where('direction','outbound')->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->get()->filter(fn($m)=>AidosWhatsAppTranscript::providerCore($m->provider_message_id)===AidosWhatsAppTranscript::providerCore($native));
        if ($messages->count()!==1) return 'receipt_missing_or_ambiguous';
        $message=$messages->first();
        if (!$message->occurred_at || !hash_equals(hash('sha256',$d['rendered']),hash('sha256',$message->body))) return 'receipt_mismatch';
        try {$confirmed=CarbonImmutable::parse($message->occurred_at,config('app.timezone','Asia/Almaty'))->utc();} catch (\Throwable $e) {return 'receipt_time_invalid';}
        $now=CarbonImmutable::now('UTC');
        if ($confirmed->gt($now) || $confirmed->lt(CarbonImmutable::parse($r->created_at,'UTC')->subMinute())) return 'receipt_time_invalid';
        $due=NativeFlowSchedule::nextDue($direction,$step,$confirmed,$confirmed,$confirmed)->setTimezone(new \DateTimeZone('UTC'));
        if ($due <= $now) return 'missed_deadline_review';
        $stamp=$now->format('Y-m-d H:i:s');$receiptAt=$confirmed->format('Y-m-d H:i:s');$dueAt=$due->format('Y-m-d H:i:s');
        $values=['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'direction'=>$direction,'source_provider_id'=>$native,'source_sha256'=>hash('sha256',$d['rendered']),'source_event_sha256'=>$generation,'greeting_at'=>$receiptAt,'next_step'=>$step+1,'due_at'=>$dueAt,'manual_touch'=>$touch,'expected_stage'=>$r->stage_id,'state'=>'waiting','active_provider_id'=>null,'created_at'=>$stamp,'updated_at'=>$stamp];
        if ($campaign) {
            $auditId=DB::table('activities')->insertGetId(['title'=>'Предыдущая остановленная цепочка сохранена','type'=>'system',
                'additional'=>json_encode(['source'=>'confirmed_stage_robot','run_id'=>$r->id,'prior_campaign'=>$campaign],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                'is_done'=>1,'user_id'=>$lead->user_id,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('lead_activities')->insert(['lead_id'=>$lead->id,'activity_id'=>$auditId]);
            DB::table('person_activities')->insert(['person_id'=>$lead->person_id,'activity_id'=>$auditId]);
            $values['manual_touch']=(int)(DB::table('aidos_manual_touches')->where('lead_id',$lead->id)->lockForUpdate()->max('id')??0);
            $id=$campaign->id;
            DB::table('aidos_native_campaigns')->where('id',$id)->update($values+['legacy_row_sha256'=>null,'legacy_history_json'=>null,'legacy_history_sha256'=>null]);
        } else {
            $id=DB::table('aidos_native_campaigns')->insertGetId($values);
        }
        $campaign=(object)['id'=>$id,'legacy_row_sha256'=>null,'source_event_sha256'=>$generation];
        // Receipt-only prior job permits the existing duplicate guard to recognize this exact stage message.
        DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>NativeFlowSchedule::jobIdentity($campaign,$step),'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$receiptAt,'body'=>$d['rendered'],'body_sha256'=>hash('sha256',$d['rendered']),'state'=>'sent','provider_id'=>$native,'confirmed_at'=>$receiptAt,'applied_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);
        $body=NativeFlowSchedule::body($direction,$step+1,NativeFlowStop::noCall((int)$lead->id,(int)$chat->id));
        DB::table('aidos_native_jobs')->insert(['lead_id'=>$lead->id,'conversation_id'=>$chat->id,'identity'=>NativeFlowSchedule::jobIdentity($campaign,$step+1),'event_sha256'=>$generation,'kind'=>'campaign','due_at'=>$dueAt,'body'=>$body,'body_sha256'=>hash('sha256',$body),'state'=>'waiting','created_at'=>$stamp,'updated_at'=>$stamp]);
        return 'adopted';
    }
}
