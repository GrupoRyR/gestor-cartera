@use('App\Support\Formatting\FieldName')
@use('App\View\Components\Support\FieldStyle')
@use('Ryr\Ui\Support\Icons')

{{--
    Labelled text input (C.5). The id comes from the name when not given;
    old input wins over value after a failed submit (never for passwords);
    the validation error is read by the dot key of the name
    (clientes[0][email] → clientes.0.email). Extra attributes go to <input>.

    Brand 2.0: the long form of ryr/ui (x-ryr::field, x-ryr::label and a bare
    x-ryr::input) with our own hint and error, so ids, data-part and the
    described-by texts stay as they were. The package has no prefix or suffix
    and no file input: those keep a local box ([data-part=control]) styled with
    the --ryr-* variables in resources/css/app.css. TODO(ryr-ui): affixes and
    file inputs.
--}}
@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'hint' => null,
    'required' => false,
    'labelHidden' => false,
    'prefix' => null,
    'suffix' => null,
    'id' => null,
])

@php
    $key = FieldName::toKey($name);
    $id ??= FieldName::toId($name);
    $value = $type === 'password' ? null : old($key, $value);

    $error = isset($errors) ? $errors->first($key) : '';
    $hintId = filled($hint) ? "{$id}-hint" : null;
    $errorId = filled($error) ? "{$id}-error" : null;
    $describedBy = implode(' ', array_filter([$attributes->get('aria-describedby'), $hintId, $errorId]));

    // Types the package accepts; any other (file) renders the local box.
    $packageTypes = ['text', 'email', 'number', 'date', 'search', 'tel', 'url', 'password', 'time', 'month', 'datetime-local'];
    $local = filled($prefix) || filled($suffix) || ! in_array($type, $packageTypes, true);

    // Built here because a component tag only spreads a bag named $attributes.
    $attributes = $attributes->except('aria-describedby')->merge([
        'required' => (bool) $required,
        'aria-describedby' => $describedBy !== '' ? $describedBy : null,
    ]);
@endphp

<x-ryr::field data-part="field" :data-invalid="$errorId ? '' : null">
    <x-ryr::label :for="$id" :data-visually-hidden="$labelHidden ? '' : null">{{ $label }}</x-ryr::label>

    @if ($local)
        <div data-part="control" class="flex min-h-11 items-stretch overflow-hidden">
            @if (filled($prefix))
                <span data-part="prefix" class="flex items-center ps-3 text-[0.9375rem] font-medium text-fg-muted select-none">{{ $prefix }}</span>
            @endif

            <input {{ $attributes->merge([
                'type' => $type,
                'id' => $id,
                'name' => $name,
                'value' => $value,
                'aria-invalid' => $errorId ? 'true' : null,
            ])->class([
                'min-w-0 flex-1 px-3 py-2 '.FieldStyle::TEXT,
                'ps-2' => filled($prefix),
                'pe-2' => filled($suffix),
            ]) }}>

            @if (filled($suffix))
                <span data-part="suffix" class="flex items-center pe-3 text-[0.9375rem] font-medium text-fg-muted select-none">{{ $suffix }}</span>
            @endif
        </div>
    @else
        <div data-part="control">
            <x-ryr::input :name="$name" :type="$type" :value="$value" :id="$id" :error="$errorId ? $error : false" {{ $attributes }} />
        </div>
    @endif

    @if ($hintId)
        <p id="{{ $hintId }}" data-part="hint" class="ryr-hint">{{ $hint }}</p>
    @endif

    @if ($errorId)
        <p id="{{ $errorId }}" data-part="error" class="ryr-error">{!! Icons::svg('alert', 16) !!}<span>{{ $error }}</span></p>
    @endif
</x-ryr::field>
