<x-admin::layouts>
    <x-slot:title>
        {{ menu()->getLabel('leads', 'admin::app.leads.index.title') }}
    </x-slot>

    <!-- Header -->
    {!! view_render_event('admin.leads.index.header.before') !!}

    <div class="scroll-reactive-sticky sticky top-[60px] z-[1000] flex items-center justify-between rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-sm dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
        {!! view_render_event('admin.leads.index.header.left.before') !!}

        <div class="flex flex-col gap-2">
            <!-- Breadcrumb's -->


            <div class="text-xl font-bold dark:text-white">
                {{ menu()->getLabel('leads', 'admin::app.leads.index.title') }}
            </div>
        </div>

        {!! view_render_event('admin.leads.index.header.left.after') !!}

        {!! view_render_event('admin.leads.index.header.right.before') !!}

        <div class="flex items-center gap-x-2.5">
            @if ($pipeline && bouncer()->hasPermission('activities'))
                <a class="secondary-button" href="{{ route('admin.leads.index', ['pipeline_id' => $pipeline->id, 'view_type' => isset($calendarDays) ? 'kanban' : 'calendar']) }}">
                    {{ isset($calendarDays) ? 'К сделкам' : 'Календарь' }}
                </a>
            @endif
            <!-- Upload File for Lead Creation -->
            @if(core()->getConfigData('general.magic_ai.doc_generation.enabled'))
                @include('admin::leads.index.upload')
            @endif

            @if ((request()->view_type ?? "kanban") == "table")
                <!-- Export Modal -->
                <x-admin::datagrid.export :src="route('admin.leads.index')" />
            @endif

            <!-- Create button for Leads -->
            <div class="flex items-center gap-x-2.5">
                @if (bouncer()->hasPermission('leads.create'))
                    <a
                        href="{{ route('admin.leads.create', request()->query()) }}"
                        class="primary-button"
                    >
                        @lang('admin::app.leads.index.create-btn')
                    </a>
                @endif
            </div>
        </div>

        {!! view_render_event('admin.leads.index.header.right.after') !!}
    </div>

    {!! view_render_event('admin.leads.index.header.after') !!}

    {!! view_render_event('admin.leads.index.content.before') !!}

    <!-- Content -->
    <div class="[&>*>*>*.toolbarRight]:max-lg:w-full [&>*>*>*.toolbarRight]:max-lg:justify-between [&>*>*>*.toolbarRight]:max-md:gap-y-2 [&>*>*>*.toolbarRight]:max-md:flex-wrap mt-3.5 [&>*>*:nth-child(1)]:max-lg:!flex-wrap">
        @if (isset($calendarDays))
            @php
                $calendarUrl = fn ($id, $key) => route('admin.leads.index', ['pipeline_id' => $id, 'view_type' => 'calendar', 'month' => $key]);
                $monthKey = $month->format('Y-m');
                $offset = $month->dayOfWeekIso - 1;
                $kindOf = fn ($item) => preg_match('/\bразбор(?:а|у|ом|е|ы|ов)?\b/iu', $item->title ?? '') ? 'review' : $item->type;
                $types = ['review' => 'Разбор', 'call' => 'Звонок', 'meeting' => 'Встреча', 'lunch' => 'Обед'];
            @endphp
            @push('styles')
            <style>
                .pipeline-calendar {border:1px solid #929baa66;border-radius:12px;padding:16px}
                .pipeline-calendar {min-width:0;color:#1b2936}.dark .pipeline-calendar{color:#e5e7eb}.pipeline-calendar nav {display:flex;flex-wrap:wrap;align-items:center;gap:12px}
                .pipeline-calendar nav a {text-decoration:underline;text-underline-offset:3px}
                .pipeline-calendar nav a[aria-current] {font-weight:700;text-decoration:none}
                .pipeline-calendar .month-grid {display:grid;grid-template-columns:repeat(7,minmax(0,1fr));margin-top:14px;gap:1px;background:#929baa44}
                .pipeline-calendar .weekday,.pipeline-calendar .day {background:#fff;padding:8px}
                .dark .pipeline-calendar .weekday,.dark .pipeline-calendar .day {background:#111827}
                .pipeline-calendar .day {min-height:88px}
                .pipeline-calendar .day time {font-weight:600}
                .pipeline-calendar [aria-current=date] {outline:2px solid #3975bf;outline-offset:-2px}
                .pipeline-calendar .event {margin-top:5px;border-inline-start:3px solid #3975bf;padding-inline-start:6px;overflow-wrap:anywhere}
                .pipeline-calendar .activity-card {padding:6px 8px;border:0;border-radius:6px;overflow-wrap:anywhere}
                .pipeline-calendar [data-kind="call"] {background:#dcf5df;color:#193c23}
                .pipeline-calendar [data-kind="review"] {background:#dfedff;color:#203852}
                .pipeline-calendar [data-kind="meeting"] {background:#ffe2e2;color:#52282c}
                .pipeline-calendar .event a {text-decoration:underline}
                .pipeline-calendar .agenda {display:none}
                @media(max-width:700px){
                    .pipeline-calendar {padding:8px}.pipeline-calendar .day,.pipeline-calendar .weekday {min-height:32px;padding:4px;text-align:center;font-size:12px}
                    .pipeline-calendar .day:has(.event) time {background:#23644b;color:white;border-radius:10px;padding:2px 5px}
                    .pipeline-calendar .day .event {display:none}.pipeline-calendar .agenda{display:block}.pipeline-calendar .agenda li{margin:8px 0;}
                }
            </style>
            @endpush
            <section class="pipeline-calendar bg-white dark:bg-gray-900" aria-label="Календарь дел" v-pre>
                <h1 class="text-xl font-bold">Календарь дел · {{ $pipeline->name }}</h1>
                <nav class="my-3" aria-label="Воронки">
                    @foreach ($pipelines as $item)
                        <a href="{{ $calendarUrl($item->id, $monthKey) }}" @if ($item->id === $pipeline->id) aria-current="page" @endif>{{ $item->name }}</a>
                    @endforeach
                </nav>
                <nav aria-label="Выбор месяца">
                    <strong>{{ $month->locale('ru')->isoFormat('MMMM YYYY') }}</strong>
                    <a aria-label="Предыдущий месяц" href="{{ $calendarUrl($pipeline->id, $month->copy()->subMonth()->format('Y-m')) }}">← Назад</a>
                    <a href="{{ $calendarUrl($pipeline->id, $today->format('Y-m')) }}">Сегодня</a>
                    <a aria-label="Следующий месяц" href="{{ $calendarUrl($pipeline->id, $month->copy()->addMonth()->format('Y-m')) }}">Вперёд →</a>
                    <small>Время Алматы</small>
                </nav>
                @if (empty($calendarDays))
                    <p class="my-3">На этот месяц дел не назначено.</p>
                @endif
                <div class="month-grid">
                    @foreach (['Пн','Вт','Ср','Чт','Пт','Сб','Вс'] as $weekday)
                        <div class="weekday">{{ $weekday }}</div>
                    @endforeach
                    @for ($number = 1; $number <= $month->daysInMonth; $number++)
                        @php
                            $date = $month->copy()->day($number);
                            $entries = $calendarDays[$date->toDateString()] ?? [];
                        @endphp
                        <div class="day {{ $entries ? '' : 'empty' }}" @if ($number === 1) style="grid-column-start:{{ $offset + 1 }}" @endif @if ($date->isSameDay($today)) aria-current="date" @endif>
                            <time datetime="{{ $date->toDateString() }}">{{ $number }}</time>
                            @foreach ($entries as $entry)
                                @php($kind = $kindOf($entry))
                                <div class="event activity-card" data-kind="{{ $kind }}">
                                    <strong>{{ substr($entry->schedule_from, 0, 10) === $date->toDateString() ? substr($entry->schedule_from, 11, 5) : 'Продолжение' }}</strong>
                                    @if ($entry->schedule_to && substr($entry->schedule_to, 0, 10) === $date->toDateString()) – {{ substr($entry->schedule_to, 11, 5) }} @endif
                                    · {{ $types[$kind] ?? $entry->type }}
                                    <div>{{ $entry->title }}</div>
                                    @if ($entry->location)<div>{{ $entry->location }}</div>@endif
                                    @if (bouncer()->hasPermission('leads.view'))
                                        <a href="{{ route('admin.leads.view', $entry->lead_id) }}">{{ $entry->lead_title }}</a>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endfor
                </div>
                <ul class="agenda" aria-label="Назначенные дела">
                    @foreach ($calendarDays as $dateKey => $items)
                        @foreach ($items as $item)
                            @php($kind = $kindOf($item))
                            <li class="activity-card" data-kind="{{ $kind }}"><strong>{{ substr($dateKey,8,2) }}.{{ substr($dateKey,5,2) }} · {{ substr($item->schedule_from,0,10) === $dateKey ? substr($item->schedule_from,11,5) : 'Продолжение' }}</strong>
                                {{ $types[$kind] ?? $item->type }} · {{ $item->title }}
                                @if ($item->location) · {{ $item->location }} @endif
                                @if (bouncer()->hasPermission('leads.view'))<a class="underline" href="{{ route('admin.leads.view',$item->lead_id) }}">{{ $item->lead_title }}</a>@endif
                            </li>
                        @endforeach
                    @endforeach
                </ul>
            </section>
        @elseif ((request()->view_type ?? "kanban") == "table")
            @include('admin::leads.index.table')
        @else
            @include('admin::leads.index.kanban')
        @endif
    </div>

    {!! view_render_event('admin.leads.index.content.after') !!}
    @include('admin::components.card-overlay')
</x-admin::layouts>
