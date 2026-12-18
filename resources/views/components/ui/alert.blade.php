{{--
    Message box (C.5), drawn by <x-ryr::alert> (marca-ryr 2.0) with the
    package icon of its tone. Warnings and errors use role="alert";
    information and success use role="status". A dismissible alert closes
    with Alpine.
--}}
@props(['tone' => 'info', 'title' => null, 'dismissible' => false])

@php
    $variants = ['info' => 'info', 'success' => 'ok', 'warning' => 'warn', 'danger' => 'crit'];

    if (! isset($variants[$tone])) {
        throw new InvalidArgumentException("Unknown alert tone [{$tone}]; use info, success, warning or danger.");
    }

    // Built here: a "}" inside {{ }} on a component tag ends the expression early.
    $attributes = $attributes->merge([
        'role' => in_array($tone, ['warning', 'danger'], true) ? 'alert' : 'status',
        'data-tone' => $tone,
        'x-data' => $dismissible ? '{ open: true }' : null,
        'x-show' => $dismissible ? 'open' : null,
    ])->class(['relative pe-12' => $dismissible]);
@endphp

<x-ryr::alert :variant="$variants[$tone]" {{ $attributes }}>
    <div data-part="content" class="min-w-0">
        @if (filled($title))
            <p data-part="title" class="ryr-alert__title">{{ $title }}</p>
        @endif
        <div data-part="body" @class(['leading-snug', 'mt-0.5' => filled($title)])>{{ $slot }}</div>
    </div>

    @if ($dismissible)
        <x-ui.button variant="ghost" icon="close" :icon-only="true" x-on:click="open = false" class="absolute end-1 top-1">Cerrar aviso</x-ui.button>
    @endif
</x-ryr::alert>
