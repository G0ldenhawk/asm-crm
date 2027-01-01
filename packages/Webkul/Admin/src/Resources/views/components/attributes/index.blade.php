@props([
    'customAttributes' => [],
    'entity'           => null,
    'canAddNew'        => true,
])

@foreach ($customAttributes as $attribute)
    @php
        $validations = [];

        if ($attribute->is_required) {
            $validations[] = 'required';
        }

        if ($attribute->type == 'price') {
            $validations[] = 'decimal';
        }

        $validations[] = $attribute->validation;

        $validations = implode('|', array_filter($validations));

        $key = 'installer::app.seeders.attributes.'.$attribute->entity_type.'.'.str_replace('_', '-', $attribute->code);
        $label = trans($key);
        if ($label === $key) {
            $label = $attribute->name;
        }

        $value = isset($entity) ? $entity[$attribute->code] : null;
        if ($attribute->entity_type === 'persons' && in_array($attribute->code, ['first_name', 'last_name']) && isset($entity) && ! $entity->attribute_values->contains('attribute_id', $attribute->id)) {
            $parts = preg_split('/\s+/u', trim((string) $entity->name), 2);
            $value = $parts[$attribute->code === 'first_name' ? 0 : 1] ?? '';
        }
    @endphp

    <x-admin::form.control-group class="mb-2.5 w-full">
        <x-admin::form.control-group.label
            for="{{ $attribute->code }}"
            :class="$attribute->is_required ? 'required' : ''"
        >
            {{ $label }}

            @if ($attribute->type == 'price')
                <span class="currency-code">({{ core()->currencySymbol(config('app.currency')) }})</span>
            @endif
        </x-admin::form.control-group.label>

        @if (isset($attribute))
            <x-admin::attributes.edit.index
                :attribute="$attribute"
                :validations="$validations"
                :value="$value"
                :can-add-new="$canAddNew"
            />
        @endif

        <x-admin::form.control-group.error :control-name="$attribute->code" />
    </x-admin::form.control-group>
@endforeach