<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Prettus\Repository\Criteria\RequestCriteria;
use Webkul\Admin\DataGrids\Lead\LeadDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Requests\LeadForm;
use Webkul\Admin\Http\Requests\MassDestroyRequest;
use Webkul\Admin\Http\Requests\MassUpdateRequest;
use Webkul\Admin\Http\Resources\LeadResource;
use Webkul\Admin\Http\Resources\StageResource;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\DataGrid\ColumnTypes\Date as DateColumn;
use Webkul\DataGrid\Enums\DateRangeOptionEnum;
use Webkul\Lead\Helpers\MagicAI;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\ProductRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\StageRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\Lead\Services\MagicAIService;
use Webkul\Quote\Repositories\QuoteItemRepository;
use Webkul\Quote\Repositories\QuoteRepository;
use Webkul\Tag\Repositories\TagRepository;
use Webkul\User\Repositories\UserRepository;

class LeadController extends Controller
{
    /**
     * Const variable for supported types.
     */
    const SUPPORTED_TYPES = 'pdf,bmp,jpeg,jpg,png,webp';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected UserRepository $userRepository,
        protected AttributeRepository $attributeRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
        protected PipelineRepository $pipelineRepository,
        protected StageRepository $stageRepository,
        protected LeadRepository $leadRepository,
        protected ProductRepository $productRepository,
        protected QuoteItemRepository $quoteItemRepository,
        protected QuoteRepository $quoteRepository,
        protected PersonRepository $personRepository
    ) {
        request()->request->add(['entity_type' => 'leads']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            return datagrid(LeadDataGrid::class)->process();
        }

        if (request('pipeline_id')) {
            $pipeline = $this->pipelineRepository->find(request('pipeline_id'));
        } elseif (request('view_type') === 'calendar' && session()->has('calendar_pipeline_id')) {
            $pipeline = $this->pipelineRepository->find(session('calendar_pipeline_id')) ?? $this->pipelineRepository->getDefaultPipeline();
        } else {
            $pipeline = $this->pipelineRepository->getDefaultPipeline();
        }
        if ($pipeline) {
            session(['calendar_pipeline_id' => $pipeline->id]);
        }

        if (request()->query('view_type') === 'calendar') {
            abort_unless(bouncer()->hasPermission('activities'), 403);
            abort_unless($pipeline, 404);

            return $this->calendar($pipeline);
        }

        return view('admin::leads.index', [
            'pipeline' => $pipeline,
            'columns' => $this->getKanbanColumns(),
        ]);
    }

    private function calendar($pipeline): View
    {
        $today = now(config('app.timezone'))->startOfDay();
        $monthKey = request()->query('month', $today->format('Y-m'));
        abort_unless(is_string($monthKey) && preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $monthKey), 404);
        $month = Carbon::parse($monthKey.'-01', $today->timezone);
        $nextMonth = $month->copy()->addMonth();

        // Use the same activity/participant visibility as the native activities list.
        $query = app(\Webkul\Admin\DataGrids\Activity\ActivityDataGrid::class)->prepareQueryBuilder()
            ->where('leads.lead_pipeline_id', $pipeline->id)
            ->where('activities.is_done', false)
            ->where('activities.schedule_from', '<', $nextMonth->toDateTimeString())
            ->where(function ($range) use ($month) {
                $range->where('activities.schedule_from', '>=', $month->toDateTimeString())
                    ->orWhere('activities.schedule_to', '>', $month->toDateTimeString());
            });
        if ($userIds = bouncer()->getAuthorizedUserIds()) {
            $query->whereIn('leads.user_id', $userIds);
        }

        $days = [];
        foreach ($query->orderBy('activities.schedule_from')->orderBy('activities.id')->get() as $activity) {
            $start = Carbon::parse($activity->schedule_from, $today->timezone);
            $end = $activity->schedule_to ? Carbon::parse($activity->schedule_to, $today->timezone)->subSecond() : $start;
            $last = $end->max($start)->min($nextMonth->copy()->subDay()->endOfDay());
            for ($day = $start->max($month)->copy()->startOfDay(); $day <= $last; $day->addDay()) {
                $days[$day->toDateString()][] = $activity;
            }
        }

        return view('admin::leads.index', [
            'pipeline' => $pipeline, 'pipelines' => $this->pipelineRepository->all(),
            'month' => $month, 'today' => $today, 'calendarDays' => $days,
        ]);
    }

    /**
     * Returns a listing of the resource.
     */
    public function get(): JsonResponse
    {
        if (request()->query('pipeline_id')) {
            $pipeline = $this->pipelineRepository->find(request()->query('pipeline_id'));
        } else {
            $pipeline = $this->pipelineRepository->getDefaultPipeline();
        }

        if (request()->query('pipeline_stage_id')) {
            $stages = $pipeline->stages->where('id', request()->query('pipeline_stage_id'));
        } else {
            $stages = $pipeline->stages;
        }

        foreach ($stages as $stage) {
            /**
             * We have to create a new instance of the lead repository every time, which is
             * why we're not using the injected one.
             */
            $query = app(LeadRepository::class)
                ->pushCriteria(app(RequestCriteria::class))
                ->where([
                    'lead_pipeline_id' => $pipeline->id,
                    'lead_pipeline_stage_id' => $stage->id,
                ]);

            if ($userIds = bouncer()->getAuthorizedUserIds()) {
                $query->whereIn('leads.user_id', $userIds);
            }

            $this->applyDateRangeFilters($query);

            $stage->lead_value = (clone $query)->sum('lead_value');

            $data[$stage->sort_order] = (new StageResource($stage))->jsonSerialize();

            // WhatsApp uses provider event time. Completed calls/meetings use the recorded
            // scheduled start as a proxy, only once in the past. Email lacks a reliable event time.
            $sorts = json_decode((string) request()->query('stage_sorts', '{}'), true);
            $mode = is_array($sorts) ? ($sorts[(string) $stage->id] ?? 'created_newest') : 'created_newest';
            $allowed = ['created_newest', 'created_oldest', 'contact_newest', 'contact_oldest'];
            if (! is_string($mode) || ! in_array($mode, $allowed, true)) $mode = 'created_newest';
            if (str_starts_with($mode, 'contact_')) {
                $authorized = is_array($userIds) ? array_map('intval', $userIds) : [];
                $waOwner = $authorized ? ' AND c.owner_id IN ('.implode(',', $authorized).')' : '';
                $activityOwner = $authorized ? ' AND a.user_id IN ('.implode(',', $authorized).')' : '';
                $wa = "(SELECT MAX(m.occurred_at) FROM owner_whatsapp_messages m JOIN owner_whatsapp_conversations c ON c.id = m.conversation_id WHERE (c.lead_id = leads.id OR (leads.person_id IS NOT NULL AND c.person_id = leads.person_id".$waOwner.")) AND m.occurred_at IS NOT NULL AND ((m.direction = 'inbound' AND m.delivery_status = 'received') OR (m.direction = 'outbound' AND m.delivery_status IN ('sent','delivered','read','played'))))";
                $activity = "(SELECT MAX(a.schedule_from) FROM activities a WHERE a.type IN ('call','meeting') AND a.is_done = 1 AND a.schedule_from IS NOT NULL AND a.schedule_from <= CURRENT_TIMESTAMP".$activityOwner." AND (EXISTS (SELECT 1 FROM lead_activities la WHERE la.activity_id = a.id AND la.lead_id = leads.id) OR (leads.person_id IS NOT NULL AND EXISTS (SELECT 1 FROM person_activities pa WHERE pa.activity_id = a.id AND pa.person_id = leads.person_id))))";
                $interaction = "NULLIF(GREATEST(COALESCE($wa, '1000-01-01 00:00:00'), COALESCE($activity, '1000-01-01 00:00:00')), '1000-01-01 00:00:00')";
                $query->orderByRaw($interaction.' '.($mode === 'contact_oldest' ? 'asc' : 'desc'));
            } else {
                $query->orderBy('leads.created_at', $mode === 'created_oldest' ? 'asc' : 'desc');
            }
            $query->orderBy('leads.id', 'asc');

            $paginator = $query->with([
                    'tags',
                    'type',
                    'source',
                    'user',
                    'person',
                    'person.organization',
                    'pipeline',
                    'pipeline.stages',
                    'stage',
                    'attribute_values',
                ])->paginate(10);
            $colors = DB::table('lead_manual_colors')->whereIn('lead_id', $paginator->getCollection()->pluck('id'))->pluck('color', 'lead_id');
            $records = LeadResource::collection($paginator->getCollection())->resolve();
            foreach ($records as &$record) $record['deal_color'] = $colors->get($record['id']);
            unset($record);
            $data[$stage->sort_order]['leads'] = [
                'data' => $records,

                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'from' => $paginator->firstItem(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'to' => $paginator->lastItem(),
                    'total' => $paginator->total(),
                ],
            ];
        }

        return response()->json($data);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        $attributes = $this->attributeRepository
            ->where('entity_type', 'leads')
            ->where(function ($query) {
                $query->whereIn('code', ['description', 'title', 'lead_value', 'lead_type_id', 'lead_source_id', 'expected_close_date', 'user_id'])
                    ->orWhere('is_user_defined', 1);
            })
            ->orderBy('sort_order', 'asc')
            ->get();

        return view('admin::leads.create', compact('attributes'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(LeadForm $request): RedirectResponse|JsonResponse
    {
        Event::dispatch('lead.create.before');

        $data = $request->all();

        $data['status'] = 1;

        if (request()->has('quick_add') && empty($data['user_id'])) {
            $data['user_id'] = auth()->guard('user')->user()->id;
        }

        if (! empty($data['lead_pipeline_stage_id'])) {
            $stage = $this->stageRepository->findOrFail($data['lead_pipeline_stage_id']);

            $data['lead_pipeline_id'] = $stage->lead_pipeline_id;
        } else {
            if (empty($data['lead_pipeline_id'])) {
                $pipeline = $this->pipelineRepository->getDefaultPipeline();

                $data['lead_pipeline_id'] = $pipeline->id;
            } else {
                $pipeline = $this->pipelineRepository->findOrFail($data['lead_pipeline_id']);
            }

            $stage = $pipeline->stages()->first();

            $data['lead_pipeline_stage_id'] = $stage->id;
        }

        if (in_array($stage->code, ['won', 'lost'])) {
            $data['closed_at'] = Carbon::now();
        }

        $lead = \App\Services\PhoneIdentityCoordinator::run(function () use ($data) {
            $this->updateSelectedPersonIfAuthorized($data);

            return $this->leadRepository->create($data);
        });

        if (request()->ajax()) {
            return response()->json([
                'message' => trans('admin::app.leads.create-success'),
                'data' => new LeadResource($lead),
            ]);
        }

        Event::dispatch('lead.create.after', $lead);

        session()->flash('success', trans('admin::app.leads.create-success'));

        if (! empty($data['lead_pipeline_id'])) {
            $params['pipeline_id'] = $data['lead_pipeline_id'];
        }

        return redirect()->route('admin.leads.index', $params ?? []);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View
    {
        $attributes = $this->attributeRepository
            ->where('entity_type', 'leads')
            ->where(function ($query) {
                $query->whereIn('code', ['description', 'title', 'lead_value', 'lead_type_id', 'lead_source_id', 'expected_close_date', 'user_id'])
                    ->orWhere('is_user_defined', 1);
            })
            ->orderBy('sort_order', 'asc')
            ->get();

        $lead = $this->leadRepository->findOrFail($id);

        $this->preventUnauthorizedAccess($lead->user_id);

        return view('admin::leads.edit', compact('lead', 'attributes'));
    }

    /**
     * Display a resource.
     */
    public function view(int $id)
    {
        $lead = $this->leadRepository->findOrFail($id);

        $userIds = bouncer()->getAuthorizedUserIds();

        if (
            $userIds
            && ! in_array($lead->user_id, $userIds)
        ) {
            return redirect()->route('admin.leads.index');
        }

        return view('admin::leads.view', compact('lead'));
    }

    /** Explicit manager decision from the lead card, not a stage inference. */
    public function updateQualification(\Illuminate\Http\Request $request, int $id): RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('leads.edit'), 403);
        $data = $request->validate([
            'qualification' => ['required', 'in:qualified,disqualified'],
            'revision' => ['required', 'integer', 'min:0'],
            'command' => ['required', 'regex:/\A[0-9a-f]{24}\z/'],
        ]);
        $lead = $this->leadRepository->findOrFail($id);
        $this->preventUnauthorizedAccess($lead->user_id);
        $userId = (int) auth()->guard('user')->id();
        abort_unless($userId > 0, 403);
        try {
            [$code] = app(\App\Services\OwnerQualification::class)->qualifyManualCard(
                $id, $userId, $data['qualification'], (int) $data['revision'], $data['command']
            );
            if (! in_array($code, [200, 201], true)) return back()->with('error', 'Квалификация уже изменена. Обновите карточку.');
        } catch (\DomainException $e) {
            return back()->with('error', 'Не удалось сохранить квалификацию: проверьте контакт и обновите карточку.');
        }
        return back()->with('success', 'Квалификация сохранена.');
    }

    /** Change only this lead's optional manual color. */
    public function updateDealColor(\Illuminate\Http\Request $request, int $id): JsonResponse|RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('leads.edit'), 403);
        $data = $request->validate([
            'color' => ['required', 'in:red,green,blue,yellow,none'],
            'source_command' => ['nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        $lead = $this->leadRepository->findOrFail($id);
        $userIds = bouncer()->getAuthorizedUserIds();
        abort_if($userIds !== null && ! in_array((int) $lead->user_id, array_map('intval', $userIds), true), 403);
        $result = DB::transaction(function () use ($id, $data, $userIds) {
            $lockedLead = DB::table('leads')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_if($userIds !== null && ! in_array((int) $lockedLead->user_id, array_map('intval', $userIds), true), 403);
            $command = $data['source_command'] ?? null;
            if ($command) {
                $prior = DB::table('lead_manual_color_commands')->where('command_id', $command)->first();
                if ($prior) {
                    abort_unless((int) $prior->lead_id === $id && $prior->color === $data['color'], 409);
                    return 'already_recorded';
                }
            }
            if ($data['color'] === 'none') {
                DB::table('lead_manual_colors')->where('lead_id', $id)->delete();
            } else {
                DB::table('lead_manual_colors')->updateOrInsert(['lead_id' => $id], ['color' => $data['color'], 'updated_at' => now()]);
            }
            if ($command) DB::table('lead_manual_color_commands')->insert(['command_id' => $command, 'lead_id' => $id, 'color' => $data['color'], 'created_at' => now()]);
            return 'recorded';
        });
        if ($request->expectsJson()) return response()->json(['status' => $result, 'color' => DB::table('lead_manual_colors')->where('lead_id', $id)->value('color')]);
        return back()->with('success', 'Цвет сделки сохранён.');
    }

    /** Edit the one next fixed-flow deadline without moving the current stage. */
    public function updateNativeDue(\Illuminate\Http\Request $request, int $id): RedirectResponse
    {
        abort_unless(config('aidos_native_flow.enabled', false) === true, 404);
        $data=$request->validate(['due_at'=>['required','date_format:Y-m-d\TH:i'],'kind'=>['nullable','in:native,robot'],'job_id'=>['required_with:kind','integer','min:1'],'expected_due'=>['required_with:kind','date_format:Y-m-d H:i:s']]);
        $due=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $data['due_at'], new \DateTimeZone('Asia/Almaty'));
        $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        try {
            $service=app(\App\Services\NativeFlowDueEdit::class);
            $saved=$due && $due>$now && (isset($data['kind']) ? $service->edit($id,$data['kind'],(int)$data['job_id'],$data['expected_due'],$due,$now) : $service->byUser($id,$due,$now));
        } catch (\DomainException $e) { $saved=false; }
        if (!$saved) return back()->with('error','Напоминание уже изменено, отправляется или больше не актуально. Обновите карточку; для встречи выберите время до её начала.');
        return back()->with('success','Дата следующего напоминания изменена.');
    }

    /**
     * Update the specified resource in storage.
     */
    /** Explicit owner42031 permission applies only to a deliberate authenticated single-lead stage move. */
    private function updateWithNegotiationQualification(array $data, int $id, $attributes = [])
    {
        if ((config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true)
            && (array_key_exists('lead_pipeline_stage_id',$data) || array_key_exists('closed_at',$data) || array_key_exists('lead_pipeline_id',$data))) {
            $pipeline=(int)DB::table('leads')->where('id',$id)->value('lead_pipeline_id');
            $target=$data['lead_pipeline_stage_id'] ?? null;
            $targetPipeline=is_scalar($target) && ctype_digit((string)$target) ? (int)DB::table('lead_pipeline_stages')->where('id',$target)->value('lead_pipeline_id') : 0;
            $requestedPipeline=$data['lead_pipeline_id'] ?? null;
            $requestedPipeline=is_scalar($requestedPipeline) && ctype_digit((string)$requestedPipeline) ? (int)$requestedPipeline : 0;
            if (in_array($pipeline,[2,4],true) || in_array($targetPipeline,[2,4],true) || in_array($requestedPipeline,[2,4],true)) return app(\App\Services\NativeFlowOwnerActions::class)->manualStage($id, fn()=>$this->updateWithNegotiationQualificationUnfenced($data,$id,$attributes));
        }
        return $this->updateWithNegotiationQualificationUnfenced($data,$id,$attributes);
    }

    private function updateWithNegotiationQualificationUnfenced(array $data, int $id, $attributes = [])
    {
        $target = $data['lead_pipeline_stage_id'] ?? null;
        if (config('aidos_native_flow.enabled',false) === true && is_scalar($target) && ctype_digit((string)$target)
            && \Illuminate\Support\Facades\DB::table('lead_pipeline_stages')->where('id',$target)->where('code','aidos_no_show')->exists()) {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($data,$id,$attributes,$target) {
                $lead=\Illuminate\Support\Facades\DB::table('leads')->where('id',$id)->lockForUpdate()->first();
                if (!$lead) throw new \DomainException('lead_missing');
                $this->preventUnauthorizedAccess($lead->user_id);
                if (!\Illuminate\Support\Facades\DB::table('lead_pipeline_stages')->where('id',$target)->where('lead_pipeline_id',$lead->lead_pipeline_id)->where('code','aidos_no_show')->exists()) throw new \DomainException('stage_pipeline_mismatch');
                if (!empty($data['closed_at']) || !empty($data['lost_reason'])) throw new \DomainException('no_show_cannot_close_lead');
                if ((int)$lead->lead_pipeline_stage_id!==(int)$target && !app(\App\Services\NativeFlowAppointments::class)->markUniqueMissedByUser($id,new \DateTimeImmutable('now',new \DateTimeZone('UTC')))) throw new \DomainException('no_show_requires_one_confirmed_past_appointment');
                unset($data['lead_pipeline_stage_id']);
                if (array_key_exists('closed_at',$data) && empty($data['closed_at'])) unset($data['closed_at']);
                if (array_key_exists('lost_reason',$data) && empty($data['lost_reason'])) unset($data['lost_reason']);
                $other=array_diff(array_keys($data),['entity_type']);
                return $other ? $this->leadRepository->update($data,$id,$attributes) : $this->leadRepository->findOrFail($id);
            },1);
        }
        $stage = is_scalar($target) && ctype_digit((string)$target)
            ? DB::table('lead_pipeline_stages')->where('id',$target)->first(['id','lead_pipeline_id','code'])
            : null;
        $direction=match (true) {
            $stage && (int)$stage->lead_pipeline_id===2 && in_array([(int)$stage->id,$stage->code],[[34,'consulting_negotiating']],true)=>'consulting',
            $stage && (int)$stage->lead_pipeline_id===4 && in_array([(int)$stage->id,$stage->code],[[32,'investment_negotiating']],true)=>'investment',
            default=>null,
        };
        return $direction===null ? $this->leadRepository->update($data,$id,$attributes)
            : $this->updateWithStageQualification($data,$id,$attributes,(int)$stage->lead_pipeline_id,$direction);
    }

    /** Same live CRM transaction commits the manager stage and its qualification evidence. */
    private function updateWithStageQualification(array $data, int $id, $attributes, int $pipeline, string $direction)
    {
        $transitionId = bin2hex(random_bytes(12));
        return \App\Services\PhoneIdentityCoordinator::run(function () use ($data, $id, $attributes, $transitionId, $pipeline, $direction) {
            $before = \Illuminate\Support\Facades\DB::table('leads')->where('id', $id)->lockForUpdate()->first();
            if (! $before) throw new \RuntimeException('lead_missing');
            $this->preventUnauthorizedAccess($before->user_id);
            $userId = auth()->guard('user')->id();
            if (! $userId) throw new \DomainException('authenticated_stage_user_required');
            $previous = \Illuminate\Support\Facades\DB::table('lead_pipeline_stages')->where('id', $before->lead_pipeline_stage_id)->where('lead_pipeline_id', $pipeline)->first();
            if ((int) $before->lead_pipeline_id !== $pipeline || ! $previous || $before->closed_at !== null || in_array($previous->code, ['won', 'lost'], true)) throw new \DomainException('existing_open_pipeline_lead_required');
            $current = \Illuminate\Support\Facades\DB::table('asm_owner_qualification_current')->where('lead_id', $id)->lockForUpdate()->first();
            $expectedRevision = $current ? (int) $current->revision : 0;
            $lead = $this->leadRepository->update($data, $id, $attributes);
            $after = \Illuminate\Support\Facades\DB::table('leads')->where('id', $id)->lockForUpdate()->first();
            if (! $after || (int) $after->lead_pipeline_id !== $pipeline) throw new \DomainException('existing_pipeline_lead_required');
            if ((int) $before->lead_pipeline_stage_id !== (int) $after->lead_pipeline_stage_id) {
                try {
                    // Roll back qualification effects separately if this exact
                    // consulting move cannot be attributed to a unique deal.
                    [$code] = DB::transaction(fn () => app(\App\Services\OwnerQualification::class)->qualifyStageTransition(
                        $id, (int) $userId, (int) $before->lead_pipeline_stage_id,
                        (int) $after->lead_pipeline_stage_id, $expectedRevision, $transitionId, $direction
                    ));
                } catch (\DomainException $exception) {
                    if ($direction !== 'consulting' || (int) $after->lead_pipeline_stage_id !== 14
                        || $exception->getMessage() !== 'ambiguous_direction_lead') {
                        throw $exception;
                    }

                    \Illuminate\Support\Facades\Log::notice('consulting_inactive_qualification_skipped', [
                        'lead_id' => $id,
                        'user_id' => (int) $userId,
                        'reason' => 'ambiguous_direction_lead',
                    ]);

                    return $lead;
                }

                if (! in_array($code, [200, 201], true)) throw new \DomainException('stage_qualification_failed');
            }
            return $lead;
        });
    }

    public function update(LeadForm $request, int $id): RedirectResponse|JsonResponse
    {
        $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($id)->user_id);

        Event::dispatch('lead.update.before', $id);

        $data = $request->all();

        if (array_key_exists('lead_pipeline_stage_id', $data)) {
            $stageId = $data['lead_pipeline_stage_id'];
            if (! is_scalar($stageId) || ! ctype_digit((string) $stageId) || ! $stage = $this->stageRepository->find($stageId)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['lead_pipeline_stage_id' => 'Выберите действительный этап сделки.']);
            }
            if (array_key_exists('lead_pipeline_id', $data)
                && (! is_scalar($data['lead_pipeline_id']) || (string) $data['lead_pipeline_id'] !== (string) $stage->lead_pipeline_id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['lead_pipeline_id' => 'Этап не соответствует выбранной воронке.']);
            }
            $data['lead_pipeline_id'] = $stage->lead_pipeline_id;
        } elseif (array_key_exists('lead_pipeline_id', $data)) {
            $existingPipeline = $this->leadRepository->findOrFail($id)->lead_pipeline_id;
            if (! is_scalar($data['lead_pipeline_id']) || (string) $data['lead_pipeline_id'] !== (string) $existingPipeline) {
                throw \Illuminate\Validation\ValidationException::withMessages(['lead_pipeline_id' => 'Для смены воронки выберите её этап.']);
            }
            unset($data['lead_pipeline_id']);
        }

        $lead = \App\Services\PhoneIdentityCoordinator::run(function () use ($data, $id) {
            $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($id)->user_id);
            $this->updateSelectedPersonIfAuthorized($data);

            return $this->updateWithNegotiationQualification($data, $id);
        });

        Event::dispatch('lead.update.after', $lead);

        if (request()->ajax()) {
            return response()->json([
                'message' => trans('admin::app.leads.update-success'),
            ]);
        }

        session()->flash('success', trans('admin::app.leads.update-success'));

        if (request()->has('closed_at')) {
            return redirect()->back();
        } else {
            return redirect()->route('admin.leads.index', ['pipeline_id' => $lead->lead_pipeline_id]);
        }
    }

    /**
     * Apply only submitted contact fields to a selected person, with contact ACL and ownership.
     * This is intentionally restricted to authenticated lead form controllers, not public forms.
     */
    private function updateSelectedPersonIfAuthorized(array $data): void
    {
        $input = $data['person'] ?? null;
        if (! is_array($input) || empty($input['id'])) {
            return;
        }

        $person = $this->personRepository->findOrFail($input['id']);
        $allowed = ['first_name', 'last_name', 'emails', 'contact_numbers', 'job_title',
            'organization_id', 'whatsapp', 'telegram', 'instagram', 'social_link'];
        $changes = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $current = $person->{$key};
            $submitted = $input[$key];
            // HTML forms submit numeric IDs as strings; treat empty nullable fields consistently.
            if (is_array($current) || is_array($submitted)) {
                $changed = $current != $submitted;
            } else {
                $changed = (string) ($current ?? '') !== (string) ($submitted ?? '');
            }
            if ($changed) {
                $changes[$key] = $submitted;
            }
        }

        if (! $changes) {
            return;
        }
        abort_unless(bouncer()->hasPermission('contacts.persons.edit'), 403);
        $this->preventUnauthorizedAccess($person->user_id);

        $this->personRepository->update(array_merge($changes, ['entity_type' => 'persons']), $person->id);
    }

    /**
     * Update the lead attributes.
     */
    public function updateAttributes(int $id)
    {
        $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($id)->user_id);

        $data = request()->all();

        $attributes = $this->attributeRepository->findWhere([
            'entity_type' => 'leads',
            ['code', 'NOTIN', ['title', 'description']],
        ]);

        Event::dispatch('lead.update.before', $id);

        $lead = $this->updateWithNegotiationQualification($data, $id, $attributes);

        Event::dispatch('lead.update.after', $lead);

        return response()->json([
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Update the lead stage.
     */
    public function updateStage(int $id)
    {
        $this->validate(request(), [
            'lead_pipeline_stage_id' => 'required',
        ]);

        $lead = $this->leadRepository->findOrFail($id);

        $this->preventUnauthorizedAccess($lead->user_id);

        $stage = $lead->pipeline->stages()
            ->where('id', request()->input('lead_pipeline_stage_id'))
            ->firstOrFail();

        Event::dispatch('lead.update.before', $id);

        $payload = request()->merge([
            'entity_type' => 'leads',
            'lead_pipeline_stage_id' => $stage->id,
        ])->only([
            'closed_at',
            'lost_reason',
            'lead_pipeline_stage_id',
            'entity_type',
        ]);

        $lead = $this->updateWithNegotiationQualification($payload, $id, ['lead_pipeline_stage_id']);

        Event::dispatch('lead.update.after', $lead);

        return response()->json([
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Search person results.
     */
    public function search(): AnonymousResourceCollection
    {
        if ($userIds = bouncer()->getAuthorizedUserIds()) {
            $results = $this->leadRepository
                ->pushCriteria(app(RequestCriteria::class))
                ->findWhereIn('user_id', $userIds);
        } else {
            $results = $this->leadRepository
                ->pushCriteria(app(RequestCriteria::class))
                ->all();
        }

        return LeadResource::collection($results);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($id)->user_id);

        try {
            Event::dispatch('lead.delete.before', $id);

            $this->leadRepository->delete($id);

            Event::dispatch('lead.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ], 400);
        }
    }

    /**
     * Mass update the specified resources.
     */
    public function massUpdate(MassUpdateRequest $massUpdateRequest): JsonResponse
    {
        $bulkTarget = \Illuminate\Support\Facades\DB::table('lead_pipeline_stages')->where('id', $massUpdateRequest->input('value'))->where('lead_pipeline_id', 4)->whereIn('code', ['investment_negotiating','inactive'])->exists();
        if ($bulkTarget) throw \Illuminate\Validation\ValidationException::withMessages(['value' => 'Квалификация по этапу выполняется только для одной сделки.']);
        $consultingBulkStage = is_scalar($massUpdateRequest->input('value'))
            ? \Illuminate\Support\Facades\DB::table('lead_pipeline_stages')->where('id', $massUpdateRequest->input('value'))->where('lead_pipeline_id', 2)->first(['id', 'code'])
            : null;
        $consultingBulkTarget = $consultingBulkStage && (
            ((int) $consultingBulkStage->id === 34 && $consultingBulkStage->code === 'consulting_negotiating')
            || ((int) $consultingBulkStage->id === 14 && $consultingBulkStage->code === 'inactive')
        );
        if ($consultingBulkTarget) throw \Illuminate\Validation\ValidationException::withMessages(['value' => 'Квалификация по этапу выполняется только для одной сделки.']);
        if ((config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true) && DB::table('lead_pipeline_stages')->where('id',$massUpdateRequest->input('value'))->where('code','aidos_no_show')->exists()) throw \Illuminate\Validation\ValidationException::withMessages(['value'=>'Отметка неявки выполняется только для одной подтверждённой встречи.']);

        $leads = $this->filterAuthorizedRecords(
            $this->leadRepository->findWhereIn('id', $massUpdateRequest->input('indices'))
        );

        try {
            foreach ($leads as $lead) {
                Event::dispatch('lead.update.before', $lead->id);

                $lead = $this->leadRepository->find($lead->id);

                if ($lead && (config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true) && in_array((int)$lead->lead_pipeline_id,[2,4],true)) {
                    $target=DB::table('lead_pipeline_stages')->where('id',$massUpdateRequest->input('value'))->where('lead_pipeline_id',$lead->lead_pipeline_id)->first();
                    if (!$target) throw new \DomainException('stage_pipeline_mismatch');
                    app(\App\Services\NativeFlowOwnerActions::class)->manualStage((int)$lead->id,fn()=>$lead->update(['lead_pipeline_stage_id'=>$target->id]));
                } else $lead?->update(['lead_pipeline_stage_id'=>$massUpdateRequest->input('value')]);

                Event::dispatch('lead.update.before', $lead->id);
            }

            return response()->json([
                'message' => trans('admin::app.leads.update-success'),
            ]);
        } catch (\Exception $th) {
            return response()->json([
                'message' => trans('admin::app.leads.update-failed'),
            ], 400);
        }
    }

    /**
     * Mass delete the specified resources.
     */
    public function massDestroy(MassDestroyRequest $massDestroyRequest): JsonResponse
    {
        $leads = $this->filterAuthorizedRecords(
            $this->leadRepository->findWhereIn('id', $massDestroyRequest->input('indices'))
        );

        try {
            foreach ($leads as $lead) {
                Event::dispatch('lead.delete.before', $lead->id);

                $this->leadRepository->delete($lead->id);

                Event::dispatch('lead.delete.after', $lead->id);
            }

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ]);
        }
    }

    /**
     * Attach product to lead.
     */
    public function addProduct(int $leadId): JsonResponse
    {
        $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($leadId)->user_id);

        $product = $this->productRepository->updateOrCreate(
            [
                'lead_id' => $leadId,
                'product_id' => request()->input('product_id'),
            ],
            array_merge(
                request()->all(),
                [
                    'lead_id' => $leadId,
                    'amount' => request()->input('price') * request()->input('quantity'),
                ],
            )
        );

        return response()->json([
            'data' => $product,
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Remove product attached to lead.
     */
    public function removeProduct(int $id): JsonResponse
    {
        $this->preventUnauthorizedAccess($this->leadRepository->findOrFail($id)->user_id);

        try {
            Event::dispatch('lead.product.delete.before', $id);

            $this->productRepository->deleteWhere([
                'lead_id' => $id,
                'product_id' => request()->input('product_id'),
            ]);

            Event::dispatch('lead.product.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ]);
        }
    }

    /**
     * Kanban lookup.
     */
    public function kanbanLookup()
    {
        $params = $this->validate(request(), [
            'column' => ['required'],
            'search' => ['required', 'min:2'],
        ]);

        /**
         * Finding the first column from the collection.
         */
        $column = collect($this->getKanbanColumns())->where('index', $params['column'])->firstOrFail();

        /**
         * Fetching on the basis of column options.
         */
        return app($column['filterable_options']['repository'])
            ->select([$column['filterable_options']['column']['label'].' as label', $column['filterable_options']['column']['value'].' as value'])
            ->where($column['filterable_options']['column']['label'], 'LIKE', '%'.$params['search'].'%')
            ->get()
            ->map
            ->only('label', 'value');
    }

    /**
     * Get columns for the kanban view.
     */
    private function getKanbanColumns(): array
    {
        return [
            [
                'index' => 'id',
                'label' => trans('admin::app.leads.index.kanban.columns.id'),
                'type' => 'integer',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => null,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'lead_value',
                'label' => trans('admin::app.leads.index.kanban.columns.lead-value'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => null,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'user_id',
                'label' => trans('admin::app.leads.index.kanban.columns.sales-person'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => UserRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'id',
                    ],
                ],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'person.id',
                'label' => trans('admin::app.leads.index.kanban.columns.contact-person'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => PersonRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'id',
                    ],
                ],
            ],
            [
                'index' => 'lead_type_id',
                'label' => trans('admin::app.leads.index.kanban.columns.lead-type'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'dropdown',
                'filterable_options' => $this->typeRepository->all(['name as label', 'id as value'])->toArray(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'lead_source_id',
                'label' => trans('admin::app.leads.index.kanban.columns.source'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'dropdown',
                'filterable_options' => $this->sourceRepository->all(['name as label', 'id as value'])->toArray(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'tags.name',
                'label' => trans('admin::app.leads.index.kanban.columns.tags'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => TagRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'name',
                    ],
                ],
            ],
            [
                'index' => 'expected_close_date',
                'label' => trans('admin::app.leads.index.kanban.columns.date-to'),
                'type' => 'date',
                'searchable' => false,
                'search_field' => 'between',
                'filterable' => true,
                'filterable_type' => 'date_range',
                'filterable_options' => DateRangeOptionEnum::options(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'created_at',
                'label' => trans('admin::app.leads.index.kanban.columns.created-at'),
                'type' => 'date',
                'searchable' => false,
                'search_field' => 'between',
                'filterable' => true,
                'filterable_type' => 'date_range',
                'filterable_options' => DateRangeOptionEnum::options(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
        ];
    }

    /**
     * Apply the kanban date range filters to the given lead query. These filters are sent as a
     * dedicated parameter rather than through the search string, so they are applied here.
     *
     * The datagrid's date column type is reused to resolve the requested value, which keeps the
     * quick filter options, the partial ranges and the day boundaries consistent between the
     * kanban and the lead listing.
     *
     * @param  mixed  $query
     */
    private function applyDateRangeFilters($query): void
    {
        foreach ($this->getKanbanDateColumns() as $index => $columnName) {
            $requestedDates = request($index);

            if (empty($requestedDates)) {
                continue;
            }

            $column = new DateColumn([
                'index' => $index,
                'label' => $index,
                'type' => 'date',
                'filterable' => true,
                'filterable_type' => 'date_range',
            ]);

            $column->setColumnName($columnName);

            $column->processFilter($query, $requestedDates);
        }
    }

    /**
     * Returns the kanban date columns, mapped to their qualified table column name.
     */
    private function getKanbanDateColumns(): array
    {
        return [
            'expected_close_date' => 'leads.expected_close_date',
            'created_at' => 'leads.created_at',
        ];
    }

    /**
     * Create lead with specified AI.
     */
    public function createByAI()
    {
        $leadData = [];

        $errorMessages = [];

        foreach (request()->file('files') as $file) {
            $lead = $this->processFile($file);

            if (
                isset($lead['status'])
                && $lead['status'] === 'error'
            ) {
                $errorMessages[] = $lead['message'];
            } else {
                $leadData[] = $lead;
            }
        }

        if (isset($errorMessages[0]['code'])) {
            return response()->json(MagicAI::errorHandler($errorMessages[0]['message']));
        }

        if (
            empty($leadData)
            && ! empty($errorMessages)
        ) {
            return response()->json(MagicAI::errorHandler(implode(', ', $errorMessages)), 400);
        }

        if (empty($leadData)) {
            return response()->json(MagicAI::errorHandler(trans('admin::app.leads.no-valid-files')), 400);
        }

        return response()->json([
            'message' => trans('admin::app.leads.create-success'),
            'leads' => $this->createLeads($leadData),
        ]);
    }

    /**
     * Process file.
     *
     * @param  mixed  $file
     */
    private function processFile($file)
    {
        $validator = Validator::make(
            ['file' => $file],
            ['file' => 'required|extensions:'.str_replace(' ', '', self::SUPPORTED_TYPES)]
        );

        if ($validator->fails()) {
            return MagicAI::errorHandler($validator->errors()->first());
        }

        $base64Pdf = base64_encode(file_get_contents($file->getRealPath()));

        $extractedData = MagicAIService::extractDataFromFile($base64Pdf);

        $lead = MagicAI::mapAIDataToLead($extractedData);

        return $lead;
    }

    /**
     * Create multiple leads.
     */
    private function createLeads($rawLeads): array
    {
        $leads = [];

        foreach ($rawLeads as $rawLead) {
            Event::dispatch('lead.create.before');

            foreach ($rawLead['person']['emails'] as $email) {
                $person = $this->personRepository
                    ->whereJsonContains('emails', [['value' => $email['value']]])
                    ->first();

                if ($person) {
                    $rawLead['person']['id'] = $person->id;

                    break;
                }
            }

            $pipeline = $this->pipelineRepository->getDefaultPipeline();

            $stage = $pipeline->stages()->first();

            $lead = $this->leadRepository->create(array_merge($rawLead, [
                'lead_pipeline_id' => $pipeline->id,
                'lead_pipeline_stage_id' => $stage->id,
            ]));

            Event::dispatch('lead.create.after', $lead);

            $leads[] = $lead;
        }

        return $leads;
    }
}
