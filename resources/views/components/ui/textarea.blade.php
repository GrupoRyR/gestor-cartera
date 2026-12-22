@use('App\Support\Formatting\FieldName')
@use('Ryr\Ui\Support\Icons')

{{--
    Labelled <textarea> (C.5). Same id, old input and error rules as
    <x-ui.input>. Extra attributes go to <textarea>.

    Brand 2.0: the long form of ryr/ui (x-ryr::field, x-ryr::label and a bare
    x-ryr::textarea) with our own hint and error. rows is not a package prop,
    so it goes to the <textarea> as an attribute (4 by default).
--}}
@props([
    'name',
    'label',
    'value' => null,
    'rows' => 4,
    'hint' => null,
    'required' => false,
    'labelHidden' => false,
    'id' => null,
])

@php
    $key = FieldName::toKey($name);
    $id ??= FieldName::toId($name);
    $value = old($key, $value);

    $error = isset($errors) ? $errors->first($key) : '';
    $hintId = filled($hint) ? "{$id}-hint" : null;
    $errorId = filled($error) ? "{$id}-error" : null;
    $describedBy = implode(' ', array_filter([$attributes->get('aria-describedby'), $hintId, $errorId]));

    // Built here because a component tag only spreads a bag named $attributes.
    $attributes = $attributes->except('aria-describedby')->merge([
        'rows' => (int) $rows,
        'required' => (bool) $required,
        'aria-describedby' => $describedBy !== '' ? $describedBy : null,
    ]);
@endphp

<x-ryr::field data-part="field" :data-invalid="$errorId ? '' : null">
    <x-ryr::label :for="$id" :data-visually-hidden="$labelHidden ? '' : null">{{ $label }}</x-ryr::label>

    <div data-part="control">
        <x-ryr::textarea :name="$name" :value="$value" :id="$id" :error="$errorId ? $error : false" {{ $attributes }} />
    </div>

    @if ($hintId)
        <p id="{{ $hintId }}" data-part="hint" class="ryr-hint">{{ $hint }}</p>
    @endif

    @if ($errorId)
        <p id="{{ $errorId }}" data-part="error" class="ryr-error">{!! Icons::svg('alert', 16) !!}<span>{{ $error }}</span></p>
    @endif
</x-ryr::field>
