{{--
    Link that looks like a button (C.5), drawn by <x-ryr::button href>
    (marca-ryr 2.0). Same variants as <x-ui.button>. An external link opens
    in a new tab, shows an arrow and says so to screen readers.
--}}
@props(['href', 'variant' => 'primary', 'icon' => null, 'iconOnly' => false, 'external' => false])

@php
    if (! in_array($variant, ['primary', 'secondary', 'ghost', 'danger'], true)) {
        throw new InvalidArgumentException("Unknown link-button variant [{$variant}]; use primary, secondary, ghost or danger.");
    }

    if ($iconOnly && blank($icon)) {
        throw new InvalidArgumentException('An icon-only link-button needs an icon.');
    }

    if (! $slot->hasActualContent()) {
        throw new InvalidArgumentException('A link-button needs text, even when only its icon is visible.');
    }

    // x-ryr::button drops aria-label unless the button is icon-only, so a caller's
    // label becomes hidden text and the visible text is hidden from assistive technology.
    $label = $attributes->get('aria-label');

    // Built here: a "}" inside {{ }} on a component tag ends the expression early.
    $attributes = $attributes->except('aria-label')->merge([
        'data-variant' => $variant,
        'data-icon-only' => $iconOnly ? 'true' : null,
        'target' => $external ? '_blank' : null,
        'rel' => $external ? 'noopener noreferrer' : null,
    ])->class(['ryr-btn--icon' => $iconOnly]);
@endphp

<x-ryr::button :href="$href" :variant="$variant" {{ $attributes }}>
    @if (filled($icon))
        <x-ui.icon :name="$icon" />
    @endif
    <span @if ($iconOnly) data-visually-hidden @endif @if (filled($label)) aria-hidden="true" @endif>{{ $slot }}</span>
    @if (filled($label))
        <span data-visually-hidden>{{ $label }}</span>
    @endif
    @if ($external)
        @unless ($iconOnly)
            <x-ui.icon name="external" class="size-4 opacity-70" />
        @endunless
        <span data-visually-hidden> (se abre en otra pestaña)</span>
    @endif
</x-ryr::button>
