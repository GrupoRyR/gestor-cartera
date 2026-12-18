{{--
    <button> (C.5), drawn by <x-ryr::button> (marca-ryr 2.0). The slot text is
    mandatory: with icon-only it is visually hidden but still names the button
    for screen readers. Other attributes (disabled, form, name, value,
    data-modal-open...) pass through. The icon goes through <x-ui.icon>, which
    falls back to the local set for names the package lacks. The package's
    automatic «Enviando…» state on submit buttons is off (TODO(M-3): decide).
--}}
@props(['variant' => 'primary', 'type' => 'button', 'icon' => null, 'iconOnly' => false])

@php
    if (! in_array($variant, ['primary', 'secondary', 'ghost', 'danger'], true)) {
        throw new InvalidArgumentException("Unknown button variant [{$variant}]; use primary, secondary, ghost or danger.");
    }

    if (! in_array($type, ['button', 'submit', 'reset'], true)) {
        throw new InvalidArgumentException("Unknown button type [{$type}]; use button, submit or reset.");
    }

    if ($iconOnly && blank($icon)) {
        throw new InvalidArgumentException('An icon-only button needs an icon.');
    }

    if (! $slot->hasActualContent()) {
        throw new InvalidArgumentException('A button needs text, even when only its icon is visible.');
    }

    // x-ryr::button drops aria-label unless the button is icon-only, so a caller's
    // label becomes hidden text and the visible text is hidden from assistive technology.
    $label = $attributes->get('aria-label');

    // Built here: a "}" inside {{ }} on a component tag ends the expression early.
    $attributes = $attributes->except('aria-label')->merge([
        'data-variant' => $variant,
        'data-icon-only' => $iconOnly ? 'true' : null,
    ])->class(['ryr-btn--icon' => $iconOnly]);
@endphp

<x-ryr::button :variant="$variant" :type="$type" :loading="false" {{ $attributes }}>
    @if (filled($icon))
        <x-ui.icon :name="$icon" />
    @endif
    <span @if ($iconOnly) data-visually-hidden @endif @if (filled($label)) aria-hidden="true" @endif>{{ $slot }}</span>
    @if (filled($label))
        <span data-visually-hidden>{{ $label }}</span>
    @endif
</x-ryr::button>
