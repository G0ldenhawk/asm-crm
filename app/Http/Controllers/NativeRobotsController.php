<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\NativeRobotDefinition;
use App\Services\NativeFlowSchedule;
final class NativeRobotsController extends Controller
{
    private function stage(int $id): object
    {
        $user = auth()->guard('user')->user();
        abort_unless($user && $user->view_permission === 'global' && $user->hasPermission('settings.pipelines.edit'), 403);
        $stage = DB::table('lead_pipeline_stages')->where('id', $id)->whereIn('lead_pipeline_id', [2, 4])->first();
        abort_unless($stage, 404);
        return $stage;
    }
    public function index(int $stage): mixed
    {
        $current = $this->stage($stage);
        $robots = DB::table('aidos_stage_robots')->where('stage_id', $stage)->orderBy('priority')->orderBy('id')->get()->map(function ($r) {
            $r->definition = json_decode($r->definition, true);
            unset($r->definition['file']['path']);
            return $r;
        });
        $history = DB::table('aidos_robot_runs as run')->join('aidos_stage_robots as robot', 'robot.id', '=', 'run.robot_id')->join('leads as l', 'l.id', '=', 'run.lead_id')->where('run.stage_id', $stage)->orderByDesc('run.id')->limit(30)->get(['run.id', 'run.lead_id', 'l.title as lead', 'robot.name', 'run.state', 'run.reason', 'run.due_at', 'run.updated_at']);
        $stages = DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $current->lead_pipeline_id)->orderBy('sort_order')->get(['id', 'name']);
        $managers = DB::table('users')->where('status', 1)->orderBy('name')->get(['id', 'name']);
        $direction = (int) $current->lead_pipeline_id === 4 ? 'investment' : 'consulting';
        $defaults = [];
        $map = NativeFlowSchedule::PIPELINES[$direction];
        if ($stage === $map['chat']) {
            $defaults = ['Базовая цепочка: 30 минут → ещё 20 минут → на следующий день «Потерялся 1».'];
        }
        if ($stage === $map['lost1']) {
            $defaults = ['Базовая цепочка: на следующий день «Потерялся 2» и соответствующее сообщение.'];
        }
        if ($stage === $map['lost2']) {
            $defaults = ['Базовая цепочка: на следующий день «Ручной обзвон» и финальное сообщение.'];
        }
        if ($stage === $map['meeting']) {
            $defaults = ['Согласованная встреча: напоминания за сутки и за 2 часа. Перенос даты пересчитывает ожидания.'];
        }
        return view('native-robots.index', compact('current', 'robots', 'history', 'stages', 'managers', 'defaults'));
    }
    public function save(Request $request, int $stage): mixed
    {
        $this->stage($stage);
        $id = $request->input('id');
        $id = $id ? (int) $id : null;
        $input = $request->all();
        foreach (['enabled', 'no_reply', 'random_send'] as $k) {
            $input[$k] = $request->boolean($k, $k === 'enabled' && !$id);
        }
        $d = NativeRobotDefinition::validate($input, $stage, $id);
        $request->validate(['revision' => 'required|integer|min:0', 'attachment' => 'nullable|file|max:10240|mimes:pdf,png,jpg,jpeg,txt,docx,xlsx']);
        DB::transaction(function () use ($request, $stage, $id, $d) {
            $old = $id ? DB::table('aidos_stage_robots')->where('id', $id)->where('stage_id', $stage)->lockForUpdate()->first() : null;
            if ($id) {
                if (!$old || (int) $old->revision !== (int) $request->input('revision')) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['revision' => 'Робот уже изменён. Обновите страницу перед сохранением.']);
                }
            }
            if (!$id) {
                if ((int) $request->input('revision') !== 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['revision' => 'Обновите страницу перед созданием робота.']);
                }
            }
            // Serialize cross-stage cycle validation with saves on this pipeline.
            $pipeline = DB::table('lead_pipeline_stages')->where('id', $stage)->value('lead_pipeline_id');
            DB::table('lead_pipelines')->where('id', $pipeline)->lockForUpdate()->first();
            $d = NativeRobotDefinition::validate($d, $stage, $id);
            $previous = $old ? json_decode($old->definition, true) : [];
            if ($d['action'] === 'file') {
                if ($file = $request->file('attachment')) {
                    $sha = hash_file('sha256', $file->getRealPath());
                    $ext = strtolower($file->extension());
                    $dir = storage_path('app/private/native-robot-files');
                    if (!is_dir($dir)) {
                        mkdir($dir, 0700, true);
                    }
                    $path = $dir . '/' . $sha . '.' . $ext;
                    if (!is_file($path)) {
                        $file->move($dir, basename($path));
                        chmod($path, 0600);
                    }
                    $name = preg_replace('/[\x00-\x1f\x7f]/', '', basename($file->getClientOriginalName()));
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                    $d['file'] = ['path' => $path, 'name' => $name, 'mime' => $mime, 'sha256' => $sha];
                } else {
                    $d['file'] = $previous['file'] ?? null;
                }
                if (!$d['file']) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['attachment' => 'Прикрепите файл.']);
                }
                if (trim($d['text'] ?? '') === '') {
                    $d['text'] = 'Файл: ' . $d['file']['name'];
                }
            }
            $now = now('UTC');
            $values = ['stage_id' => $stage, 'name' => $d['name'], 'enabled' => $d['enabled'], 'priority' => $d['priority'], 'revision' => $old ? (int) $old->revision + 1 : 1, 'definition' => json_encode($d, JSON_THROW_ON_ERROR), 'enabled_at' => $d['enabled'] ? $now : null, 'updated_at' => $now];
            if ($old) {
                DB::table('aidos_stage_robots')->where('id', $id)->update($values);
                DB::table('aidos_robot_runs')->where('robot_id', $id)->where('state', 'waiting')->update(['state' => 'cancelled', 'reason' => 'Настройки робота изменены', 'updated_at' => $now]);
            } else {
                DB::table('aidos_stage_robots')->insert($values + ['created_by' => auth()->guard('user')->id(), 'created_at' => $now]);
            }
        }, 1);
        return redirect()->route('admin.leads.robots.index', $stage)->with('success', 'Настройки сохранены. Новые правила действуют на будущие события.');
    }
    public function disable(Request $request, int $stage, int $robot): mixed
    {
        $this->stage($stage);
        $request->validate(['revision' => 'required|integer|min:1']);
        DB::transaction(function () use ($stage, $robot, $request) {
            $r = DB::table('aidos_stage_robots')->where('id', $robot)->where('stage_id', $stage)->lockForUpdate()->first();
            if (!$r || (int) $r->revision !== (int) $request->input('revision')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['revision' => 'Робот уже изменён. Обновите страницу.']);
            }
            DB::table('aidos_stage_robots')->where('id', $robot)->update(['enabled' => false, 'revision' => $r->revision + 1, 'enabled_at' => null, 'updated_at' => now('UTC')]);
            DB::table('aidos_robot_runs')->where('robot_id', $robot)->where('state', 'waiting')->update(['state' => 'cancelled', 'reason' => 'Робот выключен', 'updated_at' => now('UTC')]);
        });
        return back()->with('success', 'Робот выключен. Неотправленные задания отменены.');
    }
    public function file(int $stage, int $robot): mixed
    {
        $this->stage($stage);
        $r = DB::table('aidos_stage_robots')->where('id', $robot)->where('stage_id', $stage)->first();
        abort_unless($r, 404);
        $file = json_decode($r->definition, true)['file'] ?? null;
        abort_unless($file && is_file($file['path']) && str_starts_with($file['path'], storage_path('app/private/native-robot-files/')), 404);
        return response()->download($file['path'], $file['name'], ['X-Content-Type-Options' => 'nosniff']);
    }
}
