<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
final class NativeRobotDefinition
{
    public static function validate(array $input, int $stageId, ?int $id = null): array
    {
        $v = Validator::make($input, ['name' => 'required|string|max:120', 'enabled' => 'required|boolean', 'priority' => 'required|integer|min:1|max:100', 'trigger' => 'required|in:stage_enter,inbound,appointment,schedule', 'timing' => 'required|in:delay,clock,before,exact', 'minutes' => 'required|integer|min:0|max:525600', 'days' => 'required|integer|min:0|max:365', 'clock' => 'nullable|date_format:H:i', 'at' => 'nullable|date_format:Y-m-d\TH:i', 'action' => 'required|in:text,file,stage,task', 'text' => 'nullable|string|max:4000', 'target_stage' => 'nullable|integer|min:1', 'no_reply' => 'required|boolean', 'manager_id' => 'nullable|integer|min:1', 'random_send' => 'sometimes|boolean', 'random_window' => 'nullable|integer|min:1|max:1440'])->validate();
        $v['random_send'] = (bool) ($v['random_send'] ?? false);
        $v['random_window'] = (int) ($v['random_window'] ?? 20);
        $fail = fn($key, $message) => throw ValidationException::withMessages([$key => $message]);
        if ($v['random_send'] && (!in_array($v['action'], ['text', 'file'], true) || $v['random_window'] < 1)) {
            $fail('random_window', 'Укажите интервал от 1 до 1440 минут для отправки сообщения или файла.');
        }
        $stage = DB::table('lead_pipeline_stages')->where('id', $stageId)->first();
        if (!$stage) {
            $fail('stage', 'Этап не найден.');
        }
        if ($v['timing'] === 'before' && $v['trigger'] !== 'appointment') {
            $fail('timing', 'Запуск до даты доступен только для согласованной встречи.');
        }
        if ($v['trigger'] === 'appointment' && $v['timing'] !== 'before') {
            $fail('timing', 'Для встречи задайте время до её начала.');
        }
        if ($v['trigger'] === 'schedule' && $v['timing'] !== 'exact') {
            $fail('timing', 'Укажите точную дату запуска.');
        }
        if ($v['timing'] === 'exact' && ($v['trigger'] !== 'schedule' || empty($v['at']) || \Carbon\Carbon::parse($v['at'], 'Asia/Almaty')->isPast())) {
            $fail('at', 'Нужна будущая дата и время.');
        }
        if ($v['timing'] === 'clock' && empty($v['clock'])) {
            $fail('clock', 'Укажите время.');
        }
        if (in_array($v['action'], ['text', 'task'], true) && trim($v['text'] ?? '') === '') {
            $fail('text', 'Введите текст.');
        }
        if ($v['action'] === 'task' && mb_strlen($v['text'] ?? '') > 255) {
            $fail('text', 'Для задачи — не более 255 символов.');
        }
        preg_match_all('/\{([^{}]+)\}/', $v['text'] ?? '', $matches);
        if (array_diff($matches[1], ['name', 'lead', 'stage', 'appointment_date'])) {
            $fail('text', 'Допустимые поля: {name}, {lead}, {stage}, {appointment_date}.');
        }
        if (!empty($v['manager_id']) && !DB::table('users')->where('id', $v['manager_id'])->exists()) {
            $fail('manager_id', 'Менеджер не найден.');
        }
        if ($v['action'] === 'stage') {
            $target = DB::table('lead_pipeline_stages')->where('id', $v['target_stage'] ?? 0)->where('lead_pipeline_id', $stage->lead_pipeline_id)->first();
            if (!$target || (int) $target->id === $stageId) {
                $fail('target_stage', 'Выберите другой этап этой воронки.');
            }
            if (in_array((int) $target->id, [31, 32, 33, 34, 35, 36], true)) {
                $fail('target_stage', 'Встреча, «Не пришёл» и переговоры требуют отдельного подтверждённого события; обычный переход робота их не подменяет.');
            }
            if ($v['enabled']) {
                $edges = [];
                foreach (DB::table('aidos_stage_robots')->where('enabled', true)->when($id, fn($q) => $q->where('id', '!=', $id))->get() as $r) {
                    $d = json_decode($r->definition, true);
                    if (($d['action'] ?? '') === 'stage') {
                        $edges[(int) $r->stage_id][] = (int) $d['target_stage'];
                    }
                }
                $todo = [(int) $target->id];
                $seen = [];
                while ($todo) {
                    $at = array_pop($todo);
                    if ($at === $stageId) {
                        $fail('target_stage', 'Цикл переходов между этапами запрещён.');
                    }
                    if (isset($seen[$at])) {
                        continue;
                    }
                    $seen[$at] = true;
                    foreach ($edges[$at] ?? [] as $to) {
                        $todo[] = $to;
                    }
                }
            }
        }
        return $v;
    }
    public static function due(array $d, \Carbon\CarbonImmutable $event, ?\Carbon\CarbonImmutable $appointment = null): ?\Carbon\CarbonImmutable
    {
        if ($d['timing'] === 'before') {
            return $appointment?->subMinutes((int) $d['minutes']);
        }
        if ($d['timing'] === 'exact') {
            return \Carbon\CarbonImmutable::parse($d['at'], 'Asia/Almaty')->utc();
        }
        if ($d['timing'] === 'delay') {
            return $event->addMinutes((int) $d['minutes']);
        }
        [$h, $m] = array_map('intval', explode(':', $d['clock']));
        $due = $event->setTimezone('Asia/Almaty')->addDays((int) $d['days'])->setTime($h, $m);
        if ($due < $event) {
            $due = $due->addDay();
        }
        return $due->utc();
    }
}
