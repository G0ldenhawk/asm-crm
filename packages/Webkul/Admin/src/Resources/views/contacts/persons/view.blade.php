<x-admin::layouts>
    <x-slot:title>
        @lang('admin::app.contacts.persons.view.title', ['name' => strip_tags($person->name)])
    </x-slot>

    <!-- Content -->
    <div class="flex gap-4 max-lg:flex-wrap">
        <!-- Left Panel -->
        {!! view_render_event('admin.contact.persons.view.left.before', ['person' => $person]) !!}

        <div class="max-lg:min-w-full max-lg:max-w-full [&>div:last-child]:border-b-0 lg:sticky lg:top-[73px] flex min-w-[394px] max-w-[394px] flex-col self-start rounded-lg border border-gray-300 bg-white dark:border-gray-800 dark:bg-gray-900">
            <!-- Person Information -->
            <div class="flex w-full flex-col gap-2 border-b border-gray-300 p-4 dark:border-gray-800">
                <!-- Breadcrumbs -->
                <div class="flex items-center justify-between">
                    <x-admin::breadcrumbs
                        name="contacts.persons.view"
                        :entity="$person"
                    />
                </div>

                {!! view_render_event('admin.contact.persons.view.tags.before', ['person' => $person]) !!}

                <!-- Tags -->
                <x-admin::tags
                    :attach-endpoint="route('admin.contacts.persons.tags.attach', $person->id)"
                    :detach-endpoint="route('admin.contacts.persons.tags.detach', $person->id)"
                    :added-tags="$person->tags"
                />

                {!! view_render_event('admin.contact.persons.view.tags.after', ['person' => $person]) !!}

                
                <!-- Title -->
                <div class="mb-4 flex flex-col gap-0.5">
                    {!! view_render_event('admin.contact.persons.view.title.before', ['person' => $person]) !!}

                    <h3 class="text-lg font-bold dark:text-white">
                        {{ $person->name }}
                    </h3>

                    <p class="dark:text-white">
                        {{ $person->job_title }}
                    </p>

                    {!! view_render_event('admin.contact.persons.view.title.after', ['person' => $person]) !!}
                </div>
                
                <!-- Activity Actions -->
                <div class="flex flex-wrap gap-2">
                    {!! view_render_event('admin.contact.persons.view.actions.before', ['person' => $person]) !!}

                    <!-- Mail Activity Action -->
                    <x-admin::activities.actions.mail
                        :entity="$person"
                        entity-control-name="person_id"
                    />

                    <!-- File Activity Action -->
                    <x-admin::activities.actions.file
                        :entity="$person"
                        entity-control-name="person_id"
                    />

                    <!-- Note Activity Action -->
                    <x-admin::activities.actions.note
                        :entity="$person"
                        entity-control-name="person_id"
                    />

                    <!-- Activity Action -->
                    <x-admin::activities.actions.activity
                        :entity="$person"
                        entity-control-name="person_id"
                    />

                    {!! view_render_event('admin.contact.persons.view.actions.after', ['person' => $person]) !!}
                </div>
            </div>

            @php
                $reminderUser = auth()->guard('user')->user();
                $canReadReminders = $reminderUser && $reminderUser->hasPermission('leads.edit');
                $personReminders = [];
                if ($canReadReminders) {
                    $leadQuery = \Illuminate\Support\Facades\DB::table('leads')->where('person_id', $person->id);
                    if ($reminderUser->view_permission !== 'global') {
                        $authorizedIds = bouncer()->getAuthorizedUserIds();
                        $leadQuery->whereIn('user_id', is_array($authorizedIds) ? $authorizedIds : []);
                    }
                    foreach ($leadQuery->get(['id']) as $linkedLead) {
                        $items = app(\App\Services\NativeFlowDueEdit::class)->scheduled((int) $linkedLead->id);
                        if (!$items) continue;
                        $control = \Illuminate\Support\Facades\DB::table('aidos_native_contact_controls')->where('lead_id', $linkedLead->id)->first(['stop_or_hold', 'ingress_pending']);
                        $paused = !config('aidos_native_flow.enabled', false) || config('aidos_native_flow.staging', false) || @lstat(config('aidos_native_flow.hold_path', config_path('.aidos-native-cutover-hold'))) !== false || ($control && ($control->stop_or_hold || $control->ingress_pending));
                        $personReminders[] = ['lead_id' => $linkedLead->id, 'item' => $items[0], 'paused' => $paused];
                    }
                    usort($personReminders, fn ($a, $b) => strcmp($a['item']['due_at'], $b['item']['due_at']));
                }
            @endphp
            <section class="border-b border-gray-300 p-4 dark:text-white" aria-label="Запланированные напоминания">
                <h3 class="font-semibold">Напоминания по сделкам</h3>
                @if (!$canReadReminders)
                    <p class="text-sm">Нет доступа к напоминаниям сделок.</p>
                @else
                @forelse ($personReminders as $entry)
                    <p class="mt-2 text-sm"><a href="{{ route('admin.leads.view', $entry['lead_id']) }}">Сделка #{{ $entry['lead_id'] }}</a>: {{ $entry['item']['label'] }} · {{ \Carbon\Carbon::parse($entry['item']['due_at'], 'UTC')->setTimezone('Asia/Almaty')->format('d.m.Y H:i') }} Алматы · {{ $entry['paused'] ? 'Приостановлено' : 'Запланировано' }}</p>
                @empty
                    <p class="text-sm">Ожидающих напоминаний нет.</p>
                @endforelse
                @endif
                @if ($personReminders)<p class="text-sm">Состояние записи в очереди; отправка не подтверждена.</p>@endif
            </section>

            <!-- Person Attributes -->
            @include ('admin::leads.view.aidos-whatsapp', ['waPersonId' => $person->id])

            @include ('admin::contacts.persons.view.attributes')

            <!-- Contact Organization -->
            @include ('admin::contacts.persons.view.organization')
        </div>

        {!! view_render_event('admin.contact.persons.view.left.after', ['person' => $person]) !!}

        <!-- Right Panel -->
        <div class="flex w-full flex-col gap-4 rounded-lg">
            {!! view_render_event('admin.contact.persons.view.right.before', ['person' => $person]) !!}

            <!-- Stages Navigation -->
            <x-admin::activities :endpoint="route('admin.contacts.persons.activities.index', $person->id)" />

            {!! view_render_event('admin.contact.persons.view.right.after', ['person' => $person]) !!}
        </div>
    </div>
</x-admin::layouts>
