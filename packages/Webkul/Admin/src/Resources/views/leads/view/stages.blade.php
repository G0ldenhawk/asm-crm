<!-- Stages Navigation -->
{!! view_render_event('admin.leads.view.stages.before', ['lead' => $lead]) !!}

<!-- Stages Vue Component -->
<v-lead-stages>
    <x-admin::shimmer.leads.view.stages :count="$lead->pipeline->stages->count() - 1" />
</v-lead-stages>

{!! view_render_event('admin.leads.view.stages.after', ['lead' => $lead]) !!}
@php
    $reminderUser = auth()->guard('user')->user();
    $canReadReminders = $reminderUser && $reminderUser->hasPermission('leads.edit');
    $scheduledReminders = $canReadReminders ? app(\App\Services\NativeFlowDueEdit::class)->scheduled((int) $lead->id) : [];
    $nearestReminder = $scheduledReminders[0] ?? null;
    $reminderControl = $nearestReminder ? \Illuminate\Support\Facades\DB::table('aidos_native_contact_controls')->where('lead_id', $lead->id)->first(['stop_or_hold', 'ingress_pending']) : null;
    $remindersPaused = !config('aidos_native_flow.enabled', false) || config('aidos_native_flow.staging', false) || @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false || ($reminderControl && ($reminderControl->stop_or_hold || $reminderControl->ingress_pending));
@endphp
<section class="mt-3 rounded border p-3 dark:text-white" aria-label="Запланированные напоминания">
    <h3 class="font-semibold">Напоминания и роботы по сделке</h3>
    @if (!$canReadReminders)
        <p class="text-sm">Нет доступа к напоминаниям сделки.</p>
    @elseif ($nearestReminder)
        <p class="my-2 text-sm"><strong>Ближайшее:</strong> {{ $nearestReminder['label'] }} · {{ \Carbon\Carbon::parse($nearestReminder['due_at'], 'UTC')->setTimezone('Asia/Almaty')->format('d.m.Y H:i') }} Алматы · {{ $remindersPaused ? 'Приостановлено' : 'Запланировано' }}</p>
        <p class="text-sm">Состояние записи в очереди; отправка не подтверждена.</p>
    @else
        <p class="text-sm">Ожидающих напоминаний нет.</p>
    @endif
    @if (config('aidos_native_flow.enabled', false) && in_array((int) $lead->lead_pipeline_id, [2, 4], true) && $canReadReminders)
        <p class="my-2 text-sm">Время Алматы (UTC+5). Перенос меняет только срок: этап остаётся прежним до выполнения действия. Для сообщения переход выполняется после подтверждения отправки. Смена этапа отменяет прежние ожидания.</p>
        @foreach ($scheduledReminders as $reminder)
            <form method="POST" action="{{ route('admin.leads.native_reminder.update', $lead->id) }}" class="mt-3 flex flex-wrap items-end gap-2">
                @csrf
                <input type="hidden" name="kind" value="{{ $reminder['kind'] }}">
                <input type="hidden" name="job_id" value="{{ $reminder['id'] }}">
                <input type="hidden" name="expected_due" value="{{ $reminder['due_at'] }}">
                <label class="text-sm">{{ $reminder['label'] }}
                    <input name="due_at" type="datetime-local" required value="{{ \Carbon\Carbon::parse($reminder['due_at'], 'UTC')->setTimezone('Asia/Almaty')->format('Y-m-d\TH:i') }}" class="block rounded border px-2 py-1 dark:text-black" style="max-width:100%">
                </label>
                <button type="submit" class="primary-button">Перенести</button>
            </form>
        @endforeach
    @endif
</section>

@pushOnce('scripts')
    <script type="text/x-template" id="v-lead-stages-template">
        <!-- Stages Container -->
        <div
            class="flex w-full max-w-full"
            :class="{'opacity-50 pointer-events-none': isUpdating}"
        >
            <!-- Stages Item -->
            <template v-for="stage in stages">
                {!! view_render_event('admin.leads.view.stages.items.before', ['lead' => $lead]) !!}

                <div
                    class="stage relative flex h-7 cursor-pointer items-center justify-center bg-white pl-7 pr-4 dark:bg-gray-900 ltr:first:rounded-l-lg rtl:first:rounded-r-lg"
                    :class="{
                        '!bg-green-500 text-white dark:text-gray-900 ltr:after:bg-green-500 rtl:before:bg-green-500': currentStage.sort_order >= stage.sort_order,
                        '!bg-red-500 text-white dark:text-gray-900 ltr:after:bg-red-500 rtl:before:bg-red-500': currentStage.code == 'lost',
                    }"
                    v-if="! ['won', 'lost'].includes(stage.code)"
                    @click="update(stage)"
                >
                    <span class="z-20 whitespace-nowrap text-sm font-medium dark:text-white">
                        @{{ displayStageName(stage) }}
                    </span>
                </div>

                {!! view_render_event('admin.leads.view.stages.items.after', ['lead' => $lead]) !!}
            </template>

            {!! view_render_event('admin.leads.view.stages.items.dropdown.before', ['lead' => $lead]) !!}

            <!-- Won/Lost Stage Item -->
            <x-admin::dropdown position="bottom-right">
                <x-slot:toggle>
                    {!! view_render_event('admin.leads.view.stages.items.dropdown.toggle.before', ['lead' => $lead]) !!}

                    <div
                        class="relative flex h-7 min-w-24 cursor-pointer items-center justify-center rounded-r-lg bg-white pl-7 pr-4 dark:bg-gray-900"
                        :class="{
                            '!bg-green-500 text-white dark:text-gray-900 after:bg-green-500': ['won', 'lost'].includes(currentStage.code) && currentStage.code == 'won',
                            '!bg-red-500 text-white dark:text-gray-900 after:bg-red-500': ['won', 'lost'].includes(currentStage.code) && currentStage.code == 'lost',
                        }"
                        @click="stageToggler = ! stageToggler"
                    >
                        <span class="z-20 whitespace-nowrap text-sm font-medium dark:text-white">
                             @{{ stages.filter(stage => ['won', 'lost'].includes(stage.code)).map(stage => displayStageName(stage)).join('/') }}
                        </span>

                        <span
                            class="text-2xl dark:text-gray-900"
                            :class="{'icon-up-arrow': stageToggler, 'icon-down-arrow': ! stageToggler}"
                        ></span>
                    </div>

                    {!! view_render_event('admin.leads.view.stages.items.dropdown.toggle.after', ['lead' => $lead]) !!}
                </x-slot>

                <x-slot:menu>
                    {!! view_render_event('admin.leads.view.stages.items.dropdown.menu_item.before', ['lead' => $lead]) !!}

                    <x-admin::dropdown.menu.item
                        v-for="stage in stages.filter(stage => ['won', 'lost'].includes(stage.code))"
                        @click="openModal(stage)"
                    >
                        @{{ displayStageName(stage) }}
                    </x-admin::dropdown.menu.item>

                    {!! view_render_event('admin.leads.view.stages.items.dropdown.menu_item.after', ['lead' => $lead]) !!}
                </x-slot>
            </x-admin::dropdown>

            {!! view_render_event('admin.leads.view.stages.items.dropdown.after', ['lead' => $lead]) !!}

            {!! view_render_event('admin.leads.view.stages.form_controls.before', ['lead' => $lead]) !!}

            <x-admin::form
                v-slot="{ meta, errors, handleSubmit }"
                as="div"
                ref="stageUpdateForm"
                >
                <form @submit="handleSubmit($event, handleFormSubmit)">
                    {!! view_render_event('admin.leads.view.stages.form_controls.modal.before', ['lead' => $lead]) !!}

                    <x-admin::modal ref="stageUpdateModal">
                        <x-slot:header>
                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.header.before', ['lead' => $lead]) !!}

                            <h3 class="text-base font-semibold dark:text-white">
                                @lang('admin::app.leads.view.stages.need-more-info')
                            </h3>

                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.header.after', ['lead' => $lead]) !!}
                        </x-slot>

                        <x-slot:content>
                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.content.before', ['lead' => $lead]) !!}

                            <!-- Won Value -->
                            <template v-if="nextStage.code == 'won'">
                                <x-admin::form.control-group>
                                    <x-admin::form.control-group.label>
                                        @lang('admin::app.leads.view.stages.won-value')
                                    </x-admin::form.control-group.label>

                                    <x-admin::form.control-group.control
                                        type="price"
                                        name="lead_value"
                                        :value="$lead->lead_value"
                                        v-model="nextStage.lead_value"
                                    />
                                </x-admin::form.control-group>
                            </template>

                            <!-- Lost Reason -->
                            <template v-else>
                                <x-admin::form.control-group>
                                    <x-admin::form.control-group.label>
                                        @lang('admin::app.leads.view.stages.lost-reason')
                                    </x-admin::form.control-group.label>

                                    <x-admin::form.control-group.control
                                        type="textarea"
                                        name="lost_reason"
                                        v-model="nextStage.lost_reason"
                                    />
                                </x-admin::form.control-group>
                            </template>

                            <!-- Closed At -->
                            <x-admin::form.control-group>
                                <x-admin::form.control-group.label>
                                    @lang('admin::app.leads.view.stages.closed-at')
                                </x-admin::form.control-group.label>

                                <x-admin::form.control-group.control
                                    type="datetime"
                                    name="closed_at"
                                    v-model="nextStage.closed_at"
                                    :label="trans('admin::app.leads.view.stages.closed-at')"
                                />

                                <x-admin::form.control-group.error control-name="closed_at"/>
                            </x-admin::form.control-group>

                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.content.after', ['lead' => $lead]) !!}
                        </x-slot>

                        <x-slot:footer>
                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.footer.before', ['lead' => $lead]) !!}

                            <button
                                type="submit"
                                class="primary-button"
                            >
                                @lang('admin::app.leads.view.stages.save-btn')
                            </button>

                            {!! view_render_event('admin.leads.view.stages.form_controls.modal.footer.after', ['lead' => $lead]) !!}
                        </x-slot>
                    </x-admin::modal>

                    {!! view_render_event('admin.leads.view.stages.form_controls.modal.after', ['lead' => $lead]) !!}
                </form>
            </x-admin::form>

            {!! view_render_event('admin.leads.view.stages.form_controls.after', ['lead' => $lead]) !!}
        </div>
    </script>

    <script type="module">
        app.component('v-lead-stages', {
            template: '#v-lead-stages-template',

            data() {
                return {
                    isUpdating: false,

                    currentStage: @json($lead->stage),

                    nextStage: null,

                    stages: @json($lead->pipeline->stages),

                    locale: @json(app()->getLocale()),

                    stockStageLabels: {
                        'new': { en: 'New', ru: 'Новая сделка' },
                        'follow-up': { en: 'Follow Up', ru: 'Повторный контакт' },
                        'prospect': { en: 'Prospect', ru: 'Квалификация' },
                        'negotiation': { en: 'Negotiation', ru: 'Переговоры' },
                        'won': { en: 'Won', ru: 'Успешно закрыта' },
                        'lost': { en: 'Lost', ru: 'Закрыта без продажи' },
                    },

                    stageToggler: '',
                }
            },

            methods: {
                displayStageName(stage) {
                    if (this.locale !== 'ru') {
                        return stage.name;
                    }

                    const known = this.stockStageLabels[stage.code];

                    return known && stage.name === known.en ? known.ru : stage.name;
                },

                openModal(stage) {
                    if (this.currentStage.code == stage.code) {
                        return;
                    }

                    this.nextStage = stage;

                    this.$refs.stageUpdateModal.open();
                },

                handleFormSubmit(event) {
                    let params = {
                        'lead_pipeline_stage_id': this.nextStage.id
                    };

                    if (this.nextStage.code == 'won') {
                        params.lead_value = this.nextStage.lead_value;

                        params.closed_at = this.nextStage.closed_at;
                    } else if (this.nextStage.code == 'lost') {
                        params.lost_reason = this.nextStage.lost_reason;

                        params.closed_at = this.nextStage.closed_at;
                    }

                    this.update(this.nextStage, params);
                },

                update(stage, params = null) {
                    if (this.currentStage.code == stage.code) {
                        return;
                    }

                    this.$refs.stageUpdateModal.close();

                    this.isUpdating = true;

                    this.$axios
                        .put("{{ route('admin.leads.stage.update', $lead->id) }}", params ?? {
                            'lead_pipeline_stage_id': stage.id
                        })
                        .then ((response) => {
                            this.isUpdating = false;

                            this.currentStage = stage;
                            window.location.reload();

                            this.$parent.$refs.activities.get();

                            this.$emitter.emit('add-flash', { type: 'success', message: response.data.message });
                        })
                        .catch ((error) => {
                            this.isUpdating = false;

                            this.$emitter.emit('add-flash', { type: 'error', message: error.response.data.message });
                        });
                },
            },
        });
    </script>
@endPushOnce
