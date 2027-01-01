<?php

namespace Webkul\Admin\Http\Controllers\Activity;

use App\Services\NativeFlowAppointments;
use App\Services\PhoneIdentityCoordinator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Activity\Repositories\ActivityRepository;
use Webkul\Activity\Repositories\FileRepository;
use Webkul\Admin\DataGrids\Activity\ActivityDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Requests\MassDestroyRequest;
use Webkul\Admin\Http\Requests\MassUpdateRequest;
use Webkul\Admin\Http\Resources\ActivityResource;
use Webkul\Attribute\Repositories\AttributeRepository;

class ActivityController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected ActivityRepository $activityRepository,
        protected FileRepository $fileRepository,
        protected AttributeRepository $attributeRepository,
    ) {}

    /**
     * Resolve the user ids that own or participate in the given activity (owner or participant).
     */
    private function activityOwnerIds($activity): array
    {
        return array_merge(
            [$activity->user_id],
            $activity->participants->pluck('user_id')->filter()->all()
        );
    }

    /**
     * Display a listing of the resource.
     */
    public function index(): View|\Illuminate\Http\RedirectResponse
    {
        if (request('view-type') === 'calendar' && bouncer()->hasPermission('leads')) {
            return redirect()->route('admin.leads.index', ['view_type' => 'calendar']);
        }
        return view('admin::activities.index');
    }

    /**
     * Returns a listing of the resource.
     */
    public function get(): JsonResponse
    {
        if (! request()->has('view_type')) {
            return datagrid(ActivityDataGrid::class)->process();
        }

        $startDate = request()->get('startDate')
            ? Carbon::createFromTimeString(request()->get('startDate').' 00:00:01')
            : Carbon::now()->startOfWeek()->format('Y-m-d H:i:s');

        $endDate = request()->get('endDate')
            ? Carbon::createFromTimeString(request()->get('endDate').' 23:59:59')
            : Carbon::now()->endOfWeek()->format('Y-m-d H:i:s');

        $activities = $this->activityRepository->getActivities([$startDate, $endDate])->toArray();

        return response()->json([
            'activities' => $activities,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(): RedirectResponse|JsonResponse
    {
        $this->validate(request(), [
            'type' => 'required',
            'comment' => 'required_if:type,note',
            'schedule_from' => 'required_unless:type,note,file',
            'schedule_to' => 'required_unless:type,note,file',
            'file' => 'required_if:type,file',
        ]);

        if (request('type') === 'meeting') {
            /**
             * Check if meeting is overlapping with other meetings.
             */
            $isOverlapping = $this->activityRepository->isDurationOverlapping(
                request()->input('schedule_from'),
                request()->input('schedule_to'),
                request()->input('participants'),
                request()->input('id')
            );

            if ($isOverlapping) {
                if (request()->ajax()) {
                    return response()->json([
                        'message' => trans('admin::app.activities.overlapping-error'),
                    ], 400);
                }

                session()->flash('success', trans('admin::app.activities.overlapping-error'));

                return redirect()->back();
            }
        }

        Event::dispatch('activity.create.before');

        $activity = $this->saveScheduledActivity(request('type'), function () {
            $activity = $this->activityRepository->create(array_merge(request()->all(), [
                'is_done' => request('type') == 'note' ? 1 : 0,
                'user_id' => auth()->guard('user')->user()->id,
            ]));

            Event::dispatch('activity.create.after', $activity);

            return $activity;
        });

        if (request()->ajax()) {
            return response()->json([
                'data' => new ActivityResource($activity),
                'message' => trans('admin::app.activities.create-success'),
            ]);
        }

        session()->flash('success', trans('admin::app.activities.create-success'));

        return redirect()->back();
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View
    {
        $activity = $this->activityRepository->findOrFail($id);

        $this->preventUnauthorizedAccess($this->activityOwnerIds($activity));

        $leadId = old('lead_id') ?? optional($activity->leads()->first())->id;

        $lookUpEntityData = $this->attributeRepository->getLookUpEntity('leads', $leadId);

        return view('admin::activities.edit', compact('activity', 'lookUpEntityData'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update($id): RedirectResponse|JsonResponse
    {
        $existing = $this->activityRepository->findOrFail($id);
        $this->preventUnauthorizedAccess($this->activityOwnerIds($existing));

        Event::dispatch('activity.update.before', $id);

        $data = request()->all();

        $update=function () use ($data,$id) {
            $activity=$this->activityRepository->update($data,$id);
            if (isset($data['lead_id'])) $activity->leads()->sync(! empty($data['lead_id']) ? [$data['lead_id']] : []);
            return $activity;
        };
        $activity = $this->saveScheduledActivity($data['type'] ?? $existing->type ?? null, function () use ($id, $update) {
            $activity = (config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true)
                ? app(NativeFlowAppointments::class)->manualActivityChange((int)$id, $update) : $update();

            Event::dispatch('activity.update.after', $activity);

            return $activity;
        }, (int)$id);

        if (request()->ajax()) {
            return response()->json([
                'data' => new ActivityResource($activity),
                'message' => trans('admin::app.activities.update-success'),
            ]);
        }

        session()->flash('success', trans('admin::app.activities.update-success'));

        return redirect()->route('admin.activities.index');
    }

    /** Attach reminders when the exact activity is saved after the stage was set. */
    private function saveScheduledActivity(mixed $type, callable $save, ?int $activityId = null): mixed
    {
        if (! in_array($type, ['call', 'meeting'], true)
            || config('aidos_native_flow.enabled', false) !== true
            || config('aidos_native_flow.staging', false) === true) {
            return $save();
        }

        $user = auth()->guard('user')->user();
        if (! $user || ! $user->hasPermission('leads.edit')) {
            return $save();
        }

        $leadId = request('lead_id');
        if (! request()->has('lead_id') && $activityId !== null) {
            $links = DB::table('lead_activities')->where('activity_id', $activityId)->limit(2)->pluck('lead_id');
            $leadId = $links->count() === 1 ? $links->first() : null;
        }
        if (! is_scalar($leadId) || ! ctype_digit((string)$leadId) || (int)$leadId < 1) {
            return $save();
        }

        return PhoneIdentityCoordinator::run(function () use ($leadId, $user, $save, $activityId) {
            $before = $activityId===null ? null : DB::table('activities')->where('id',$activityId)->lockForUpdate()->first();
            $beforeLinks = $activityId===null ? [] : DB::table('lead_activities')->where('activity_id',$activityId)->orderBy('lead_id')->pluck('lead_id')->map(fn($id)=>(int)$id)->all();
            $lead = DB::table('leads')->where('id', $leadId)->lockForUpdate()->first();
            $activity = $save();
            $after = DB::table('activities')->where('id',(int)$activity->id)->lockForUpdate()->first();
            $afterLinks = DB::table('lead_activities')->where('activity_id',(int)$activity->id)->orderBy('lead_id')->pluck('lead_id')->map(fn($id)=>(int)$id)->all();
            $relevant = $activityId===null || ($before && $after && ($before->schedule_from!==$after->schedule_from
                || $before->schedule_to!==$after->schedule_to || $before->type!==$after->type
                || $before->location!==$after->location || (int)$before->is_done!==(int)$after->is_done || $beforeLinks!==$afterLinks));
            if ($relevant && $lead && ($user->view_permission === 'global'
                || in_array((int)$lead->user_id, array_map('intval', bouncer()->getAuthorizedUserIds() ?? []), true))) {
                app(NativeFlowAppointments::class)->scheduleFromCrm($lead, (int)$activity->id);
            }

            return $activity;
        });
    }

    /**
     * Mass Update the specified resources.
     */
    public function massUpdate(MassUpdateRequest $massUpdateRequest): JsonResponse
    {
        $activities = $this->filterAuthorizedRecords(
            $this->activityRepository->findWhereIn('id', $massUpdateRequest->input('indices')),
            fn ($activity) => $this->activityOwnerIds($activity)
        );

        foreach ($activities as $activity) {
            Event::dispatch('activity.update.before', $activity->id);

            $update=fn()=>$this->activityRepository->update(['is_done'=>$massUpdateRequest->input('value')],$activity->id);
            $activity=(config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true)
                ? app(\App\Services\NativeFlowAppointments::class)->manualActivityChange((int)$activity->id,$update) : $update();

            Event::dispatch('activity.update.after', $activity);
        }

        return response()->json([
            'message' => trans('admin::app.activities.mass-update-success'),
        ]);
    }

    /**
     * Download file from storage.
     */
    public function download(int $id): StreamedResponse
    {
        $file = $this->fileRepository->findOrFail($id);

        $this->preventUnauthorizedAccess($this->activityOwnerIds($file->activity));

        try {
            return Storage::download($file->path);
        } catch (\Exception $exception) {
            abort(404);
        }
    }

    /*
     * Remove the specified resource from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $activity = $this->activityRepository->findOrFail($id);

        $this->preventUnauthorizedAccess($this->activityOwnerIds($activity));

        try {
            Event::dispatch('activity.delete.before', $id);

            $delete=fn()=>$activity?->delete($id);
            if (config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true) app(\App\Services\NativeFlowAppointments::class)->manualActivityChange($id,$delete); else $delete();

            Event::dispatch('activity.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.activities.destroy-success'),
            ], 200);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.activities.destroy-failed'),
            ], 400);
        }
    }

    /**
     * Mass Delete the specified resources.
     */
    public function massDestroy(MassDestroyRequest $massDestroyRequest): JsonResponse
    {
        $activities = $this->filterAuthorizedRecords(
            $this->activityRepository->findWhereIn('id', $massDestroyRequest->input('indices')),
            fn ($activity) => $this->activityOwnerIds($activity)
        );

        try {
            foreach ($activities as $activity) {
                Event::dispatch('activity.delete.before', $activity->id);

                $delete=fn()=>$this->activityRepository->delete($activity->id);
                if (config('aidos_native_flow.enabled',false) === true || config('aidos_native_flow.staging',false) === true) app(\App\Services\NativeFlowAppointments::class)->manualActivityChange((int)$activity->id,$delete); else $delete();

                Event::dispatch('activity.delete.after', $activity->id);
            }

            return response()->json([
                'message' => trans('admin::app.activities.mass-destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.activities.mass-delete-failed'),
            ], 400);
        }
    }
}
