@use('App\Support\Formatting\FieldName')
@use('Ryr\Ui\Support\Icons')

{{--
    Labelled checkbox (C.5). The id comes from name and value, so every
    checkbox of a list (name="clientes[]") gets its own. After a failed
    submit (the session has old input) the state comes from old input, as in
    the other fields, even over an explicit checked: a key missing from old
    input means unchecked, because browsers do not send unchecked boxes.
    Otherwise the explicit checked applies (null means unchecked). Extra
    attributes go to <input>.

    Brand 2.0: renders x-ryr::checkbox with our id (FieldName keeps its crc32
    suffix for values that are not id-safe) and the package error turned off;
    the hint and the error are ours, so ids and described-by texts stay.
--}}
@props(['name', 'label', 'value' => '1', 'checked' => null, 'hint' => null, 'id' => null])

@php
    $key = FieldName::toKey($name);
    $value = (string) ($value instanceof BackedEnum ? $value->value : $value);
    $id ??= FieldName::toId($name, $value);

    if (request()->hasSession() && request()->session()->hasOldInput()) {
        $old = old($key);
        $checked = is_array($old)
            ? in_array($value, array_map(fn ($item): string => (string) $item, $old), true)
            : $old !== null && (string) $old === $value;
    }

    $error = isset($errors) ? $errors->first($key) : '';
    $hintId = filled($hint) ? "{$id}-hint" : null;
    $errorId = filled($error) ? "{$id}-error" : null;
    $describedBy = implode(' ', array_filter([$attributes->get('aria-describedby'), $hintId, $errorId]));

    // Built here because a component tag only spreads a bag named $attributes.
    $attributes = $attributes->except('aria-describedby')->merge([
        'aria-invalid' => $errorId ? 'true' : null,
        'aria-describedby' => $describedBy !== '' ? $describedBy : null,
    ]);
@endphp

<div data-part="field" class="min-w-0" @if ($errorId) data-invalid @endif>
    <x-ryr::checkbox :name="$name" :label="$label" :value="$value" :checked="(bool) $checked" :id="$id" :error="false" {{ $attributes }} />

    @if ($hintId)
        <p id="{{ $hintId }}" data-part="hint" class="ryr-hint">{{ $hint }}</p>
    @endif

    @if ($errorId)
        <p id="{{ $errorId }}" data-part="error" class="ryr-error">{!! Icons::svg('alert', 16) !!}<span>{{ $error }}</span></p>
    @endif
</div>
