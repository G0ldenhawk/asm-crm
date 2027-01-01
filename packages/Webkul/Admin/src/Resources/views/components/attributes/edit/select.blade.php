@php
    $options = $attribute->lookup_type
        ? app('Webkul\Attribute\Repositories\AttributeRepository')->getLookUpOptions($attribute->lookup_type)
        : $attribute->options()->orderBy('sort_order')->get();
@endphp

<x-admin::form.control-group.control
    type="select"
    id="{{ $attribute->code }}"
    name="{{ $attribute->code }}"
    rules="{{ $validations }}"
    :label="$attribute->name"
    :placeholder="$attribute->name"
    :value="old($attribute->code) ?? $value"
>
    @foreach ($options as $option)
        <option value="{{ $option->id }}">
            @php
                $stockLabels = [
                    'lead_source_id' => [1=>['Email','Электронная почта'],2=>['Web','Веб-сайт'],3=>['Web Form','Веб-форма'],4=>['Phone','Телефон'],5=>['Direct','Прямой контакт']],
                    'lead_type_id' => [1=>['New Business','Новый клиент'],2=>['Existing Business','Действующий клиент']],
                ];
                $stock = $stockLabels[$attribute->code][$option->id] ?? null;
            @endphp
            {{ app()->getLocale() === 'ru' && $stock && $option->name === $stock[0] ? $stock[1] : $option->name }}
        </option>
    @endforeach
</x-admin::form.control-group.control>