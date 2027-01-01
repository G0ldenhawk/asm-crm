<x-admin::layouts>
    <x-slot:title>{{ $conversation->person_name ?: $conversation->chat_id }}</x-slot>
    <div class="p-4">
        <a href="{{ route('admin.whatsapp.index') }}" class="text-blue-600">← {{ __('owner_whatsapp::app.back') }}</a>
        <h1 class="my-3 text-xl font-bold">{{ $conversation->person_name ?: $conversation->chat_id }}</h1>
        <p class="mb-4">{{ __('owner_whatsapp::app.lead') }}: {{ $conversation->lead_title ?: '—' }}</p>
        @include('admin::leads.view.aidos-whatsapp', ['waConversations' => collect([$conversation]), 'waPersonId' => $conversation->person_id])
    </div>
</x-admin::layouts>
