@use('App\Support\Formatting\FieldName')
@use('App\View\Components\Support\FieldStyle')
@use('Ryr\Ui\Support\Icons')

{{--
    Labelled <select> (C.5). Options are value => label, e.g.
    ClientStatus::options(); the value may be an enum case. Old input wins
    over value after a failed submit. Extra attributes go to <select>.

    Brand 2.0: the long form of ryr/ui (x-ryr::field, x-ryr::label and a bare
    x-ryr::select) with our own options, hint and error. The options go in the
    slot because the package marks the placeholder selected when there is no
    value. The package has no <select multiple>: it keeps a local box styled
    with the --ryr-* variables in resources/css/app.css. TODO(ryr-ui): multiple.
--}}
@props([
    'name',
    'label',
    'options',
    'value' => null,
    'placeholder' => null,
    'hint' => null,
    'required' => false,
    'labelHidden' => false,
    'id' => null,
])

@php
    $key = FieldName::toKey($name);
    $id ??= FieldName::toId($name);

    // A list of values supports <select multiple>.
    $current = old($key, $value);
    $selected = array_map(
        fn ($item): string => (string) ($item instanceof BackedEnum ? $item->value : $item),
        is_array($current) ? $current : ($current === null ? [] : [$current]),
    );

    $multiple = (bool) $attributes->get('multiple');

    $error = isset($errors) ? $errors->first($key) : '';
    $hintId = filled($hint) ? "{$id}-hint" : null;
    $errorId = filled($error) ? "{$id}-error" : null;
    $describedBy = implode(' ', array_filter([$attributes->get('aria-describedby'), $hintId, $errorId]));

    // Built here because a component tag only spreads a bag named $attributes.
    $attributes = $attributes->except('aria-describedby')->merge([
        'required' => (bool) $required,
        'aria-describedby' => $describedBy !== '' ? $describedBy : null,
    ]);
@endphp

<x-ryr::field data-part="field" :data-invalid="$errorId ? '' : null">
    <x-ryr::label :for="$id" :data-visually-hidden="$labelHidden ? '' : null">{{ $label }}</x-ryr::label>

    <div data-part="control">
        @if ($multiple)
            <select {{ $attributes->merge([
                'id' => $id,
                'name' => $name,
                'aria-invalid' => $errorId ? 'true' : null,
            ])->class('w-full min-w-0 appearance-none p-1.5 [&>option]:rounded-md [&>option]:px-2 [&>option]:py-1.5 [&>option:checked]:bg-brand-tint [&>option:checked]:font-semibold [&>option:checked]:text-brand-ink '.FieldStyle::TEXT) }}>
                @foreach ($options as $optionValue => $optionLabel)
                    <option value="{{ $optionValue }}" @selected(in_array((string) $optionValue, $selected, true))>{{ $optionLabel }}</option>
                @endforeach
            </select>
        @else
            <x-ryr::select :name="$name" :id="$id" :error="$errorId ? $error : false" {{ $attributes }}>
                @if ($placeholder !== null)
                    <option value="">{{ $placeholder }}</option>
                @endif

                @foreach ($options as $optionValue => $optionLabel)
                    <option value="{{ $optionValue }}" @selected(in_array((string) $optionValue, $selected, true))>{{ $optionLabel }}</option>
                @endforeach
            </x-ryr::select>
        @endif
    </div>

    @if ($hintId)
        <p id="{{ $hintId }}" data-part="hint" class="ryr-hint">{{ $hint }}</p>
    @endif

    @if ($errorId)
        <p id="{{ $errorId }}" data-part="error" class="ryr-error">{!! Icons::svg('alert', 16) !!}<span>{{ $error }}</span></p>
    @endif
</x-ryr::field>
