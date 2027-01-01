@props([
    'customAttributes' => [],
    'entity' => null,
    'allowEdit' => false,
    'url' => null,
])

<div class="flex flex-col gap-1">
    @foreach ($customAttributes as $attribute)
        @if (view()->exists($typeView = 'admin::components.attributes.view.' . $attribute->type))
            @php
                $key = 'installer::app.seeders.attributes.'.$attribute->entity_type.'.'.str_replace('_', '-', $attribute->code);
                $label = trans($key);
                $label = $label === $key ? $attribute->name : $label;
                $value = isset($entity) ? $entity[$attribute->code] : null;
                if ($attribute->entity_type === 'persons' && in_array($attribute->code, ['first_name', 'last_name']) && isset($entity) && ! $entity->attribute_values->contains('attribute_id', $attribute->id)) {
                    $parts = preg_split('/\s+/u', trim((string) $entity->name), 2);
                    $value = $parts[$attribute->code === 'first_name' ? 0 : 1] ?? '';
                }
            @endphp
            <div class="grid grid-cols-[1fr_2fr] items-center gap-1">
                <div class="label min-w-0 dark:text-white">{{ $label }}</div>

                <div class="min-w-0 break-words font-medium dark:text-white">
                    @include ($typeView, [
                        'attribute' => $attribute,
                        'value' => $value,
                        'allowEdit' => $allowEdit,
                        'url' => $url,
                    ])
                </div>
            </div>
        @endif
    @endforeach
</div>