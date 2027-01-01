<x-admin::layouts>
    <x-slot:title>{{ __('owner_whatsapp::app.title') }}</x-slot>

    <div class="p-4">
        <div class="mb-4 flex items-center justify-between">
            <h1 class="text-xl font-bold">{{ __('owner_whatsapp::app.title') }}</h1>
            @if ($canManageWhatsApp)
                <span>{{ __('owner_whatsapp::app.connection') }}: <strong>{{ __('owner_whatsapp::app.statuses.' . $status) }}</strong></span>
            @endif
        </div>

        @if (session('error')) <div class="mb-3 rounded border border-red-300 p-3">{{ session('error') }}</div> @endif
        @if (session('success')) <div class="mb-3 rounded border border-green-300 p-3">{{ session('success') }}</div> @endif

        @if ($canManageWhatsApp && $status === 'SCAN_QR_CODE')
            <div class="mb-6 max-w-2xl rounded border p-4">
                <p class="mb-3">{{ __('owner_whatsapp::app.scan') }}</p>
                <p class="mb-4 font-semibold text-amber-700">{{ __('owner_whatsapp::app.risk') }}</p>
                <img src="{{ route('admin.whatsapp.qr') }}?v={{ now()->timestamp }}" alt="{{ __('owner_whatsapp::app.qr-alt') }}" class="h-64 w-64 bg-white">
                <form method="POST" action="{{ route('admin.whatsapp.reconnect') }}" class="mt-4" data-confirm="{{ __('owner_whatsapp::app.reconnect-confirm') }}" onsubmit="return confirm(this.dataset.confirm)">
                    @csrf
                    <button class="secondary-button">{{ __('owner_whatsapp::app.refresh-qr') }}</button>
                </form>
            </div>
        @elseif ($canManageWhatsApp && $status === 'WORKING')
            <form method="POST" action="{{ route('admin.whatsapp.reconnect') }}" class="mb-6" data-confirm="{{ __('owner_whatsapp::app.reconnect-confirm') }}" onsubmit="return confirm(this.dataset.confirm)">
                @csrf
                <button class="secondary-button">{{ __('owner_whatsapp::app.reconnect') }}</button>
            </form>
        @elseif ($canManageWhatsApp && in_array($status, ['FAILED', 'STOPPED', 'NOT_CONNECTED', 'NOT_FOUND'], true))
            <form method="POST" action="{{ route('admin.whatsapp.connect') }}" class="mb-6">
                @csrf
                <button class="primary-button">{{ in_array($status, ['FAILED', 'STOPPED'], true) ? __('owner_whatsapp::app.reconnect') : __('owner_whatsapp::app.start') }}</button>
            </form>
        @endif

        @if ($canManageWhatsApp && ! in_array($status, ['NOT_CONNECTED', 'NOT_FOUND', 'GATEWAY_UNAVAILABLE', 'GATEWAY_AUTH_ERROR', 'UNKNOWN'], true))
            <div class="mb-6 flex flex-wrap gap-2">
                @if ($status !== 'STOPPED')
                    <form method="POST" action="{{ route('admin.whatsapp.disconnect') }}" data-confirm="{{ __('owner_whatsapp::app.disconnect-confirm') }}" onsubmit="return confirm(this.dataset.confirm)">
                        @csrf
                        <button class="secondary-button">{{ __('owner_whatsapp::app.disconnect') }}</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('admin.whatsapp.delete') }}" data-confirm="{{ __('owner_whatsapp::app.delete-confirm') }}" onsubmit="return confirm(this.dataset.confirm)">
                    @csrf
                    <button class="secondary-button border-red-600 text-red-700">{{ __('owner_whatsapp::app.delete-session') }}</button>
                </form>
            </div>
        @endif

        @if ($canManageWhatsApp)<p class="mb-4 text-sm text-gray-600">{{ __('owner_whatsapp::app.status-notice') }}</p>@endif
        <h2 class="mb-2 text-lg font-semibold">{{ __('owner_whatsapp::app.conversations') }}</h2>
        <nav aria-label="Воронки" class="mb-3 flex flex-wrap gap-3">
            <a href="{{ route('admin.whatsapp.index') }}" class="{{ !request()->filled('pipeline_id') ? 'font-bold' : 'underline' }}">Все диалоги</a>
            @foreach ($pipelines as $pipeline)
                <a href="{{ route('admin.whatsapp.index', ['pipeline_id'=>$pipeline->id]) }}" class="{{ request()->integer('pipeline_id') === (int)$pipeline->id ? 'font-bold' : 'underline' }}">{{ $pipeline->name }}</a>
            @endforeach
        </nav>
        <div class="overflow-x-auto rounded border">
            <table class="w-full text-left text-sm">
                <thead><tr><th class="p-2">{{ __('owner_whatsapp::app.person') }}</th><th class="p-2">{{ __('owner_whatsapp::app.lead') }}</th><th class="p-2">{{ __('owner_whatsapp::app.last_activity') }}</th><th class="p-2"></th></tr></thead>
                <tbody>
                    @forelse ($conversations as $conversation)
                        <tr class="border-t">
                            <td class="p-2">{{ $canSeeContactDetails ? ($conversation->person_name ?: $conversation->chat_id) : (__('owner_whatsapp::app.conversation-number', ['id' => $conversation->id])) }}</td>
                            <td class="p-2">{{ $conversation->lead_title ?: '—' }}</td>
                            <td class="p-2">{{ $conversation->latest_activity ?: '—' }}</td>
                            <td class="p-2"><a class="text-blue-600" href="{{ route('admin.whatsapp.conversations.show', $conversation->id) }}">{{ __('owner_whatsapp::app.open') }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-gray-500">—</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <nav aria-label="Страницы диалогов" class="mt-3 flex items-center gap-4">
            @if ($conversations->previousPageUrl())<a rel="prev" class="underline" href="{{ $conversations->previousPageUrl() }}">← Назад</a>@endif
            <span>{{ $conversations->currentPage() }} из {{ $conversations->lastPage() }} · Диалогов: {{ $conversations->total() }}</span>
            @if ($conversations->nextPageUrl())<a rel="next" class="underline" href="{{ $conversations->nextPageUrl() }}">Далее →</a>@endif
        </nav>
    </div>
    @if ($canManageWhatsApp && in_array($status, ['STARTING', 'SCAN_QR_CODE'], true))
        @pushOnce('scripts')
            <script>
                window.setTimeout(() => window.location.reload(), {{ $status === 'STARTING' ? 3000 : 20000 }});
            </script>
        @endPushOnce
    @endif
</x-admin::layouts>
