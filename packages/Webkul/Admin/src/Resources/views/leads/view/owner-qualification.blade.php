@if (in_array((int) $lead->lead_pipeline_id, [2, 3, 4], true))
    @php
        $ownerQualification = \Illuminate\Support\Facades\Schema::hasTable('asm_owner_qualification_current')
            ? app(\App\Services\OwnerQualification::class)->summary((int) $lead->id)
            : null;
    @endphp
    <section aria-label="Квалификация" class="border-b border-gray-300 p-4 dark:border-gray-800">
        <h2 class="mb-2 font-semibold dark:text-white">Квалификация</h2>
        <p class="text-sm dark:text-gray-200">{{ $ownerQualification['label'] ?? 'Не подтверждена' }}</p>
        @if ($ownerQualification)
            <p class="mt-1 text-xs text-gray-500">Обновлено · {{ $ownerQualification['date'] }}</p>
            <p class="mt-1 text-xs text-gray-500">{{ $ownerQualification['delivery'] }}</p>
        @endif
        @if (bouncer()->hasPermission('leads.edit'))
            <form method="POST" action="{{ route('admin.leads.qualification.update', $lead->id) }}" class="mt-3 flex gap-2">
                @csrf
                <input type="hidden" name="revision" value="{{ $ownerQualification['revision'] ?? 0 }}">
                <input type="hidden" name="command" value="{{ bin2hex(random_bytes(12)) }}">
                <button type="submit" name="qualification" value="qualified" class="primary-button">Квал</button>
                <button type="submit" name="qualification" value="disqualified" class="secondary-button">Неквал</button>
            </form>
        @endif
    </section>
@endif
