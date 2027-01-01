<x-admin::form.control-group.controls.inline.text
    type="inline"
    ::name="'{{ $attribute->code }}'"
    :value="$value ?? ''"
    :value-label="$value == '' ? '--' : $value"
    position="left"
    rules="{{ $attribute->is_required ? 'required|' : '' }}{{ $attribute->validation }}"
    :label="$attribute->name"
    :placeholder="$attribute->name"
    ::errors="errors"
    :url="$url"
    :allow-edit="$allowEdit"
/>
