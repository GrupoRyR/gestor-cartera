<?php

use Symfony\Component\Finder\Finder;

/*
 * <x-ui.button> and <x-ui.link-button> render x-ryr::button, whose .ryr-btn
 * rule is unlayered: it beats every Tailwind utility that sets one of its
 * properties (display, justify-content, padding, min-height, border-radius,
 * font-size, line-height, white-space, position...). A caller class that
 * touches one of them is lost without a trace. Only the classes below are
 * known to work: they set a property .ryr-btn leaves alone, or
 * resources/css/app.css has a two-class rule that hands it back
 * (.ryr-btn.justify-start...). Add a class here only after checking it in
 * the browser, with its rule in app.css when it needs one.
 */
const BUTTON_CLASS_ALLOWLIST = [
    'w-full',                 // width: not set by .ryr-btn
    'max-sm:w-full',          // width
    'max-sm:justify-center',  // the same value .ryr-btn already sets
    'justify-start',          // .ryr-btn.justify-start in app.css
    'justify-between',        // .ryr-btn.justify-between in app.css
    'px-3',                   // .ryr-btn.px-3 in app.css
    'absolute',               // .ryr-btn.absolute in app.css
    'end-1',                  // inset: not set by .ryr-btn
    'top-1',                  // inset
    'mt-3',                   // margin: not set by .ryr-btn
    '-me-2',                  // margin
];

/**
 * The attribute string of every <x-ui.button> and <x-ui.link-button> tag in
 * $blade. Tags may span lines, and a quoted value or a {{ }} / {!! !!} echo may
 * hold a ">" (=> or ->).
 *
 * @return list<string>
 */
function buttonTagAttributes(string $blade): array
{
    preg_match_all('/<x-ui\.(?:link-)?button(?![\w-])((?:\{\{.*?\}\}|\{!!.*?!!\}|[^>"\']|"[^"]*"|\'[^\']*\')*)\/?>/s', $blade, $matches);

    return $matches[1];
}

/**
 * Caller classes of a button tag, and whether part of them is dynamic
 * (:class, x-bind:class, @class or an echo inside class="...").
 *
 * @return array{classes: list<string>, dynamic: bool}
 */
function buttonTagClasses(string $attributes): array
{
    $static = preg_match('/(?:^|\s)class="([^"]*)"/', $attributes, $match) === 1 ? $match[1] : '';
    $dynamic = preg_match('/(?:^|\s)(?::|x-bind:)class\s*=|@class\s*\(/', $attributes) === 1 || str_contains($static, '{{');

    return [
        'classes' => preg_split('/\s+/', trim($static), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        'dynamic' => $dynamic,
    ];
}

it('reads button tags that span lines or hold arrows in their values', function () {
    $blade = <<<'BLADE'
        <x-ui.button
            variant="secondary"
            :href="route('x', ['a' => $b->c])"
            class="w-full  px-3"
        >Ir</x-ui.button>
        <x-ui.link-button :href="$url" class="mt-3" />
        <x-ui.button {{ $attributes->only('form') }} class="w-full">Enviar</x-ui.button>
        <x-ui.button-group class="hidden" />
        <x-ui.button :class="['py-1' => $compact]">Ver</x-ui.button>
        BLADE;

    $tags = array_map(buttonTagClasses(...), buttonTagAttributes($blade));

    expect($tags)->toBe([
        ['classes' => ['w-full', 'px-3'], 'dynamic' => false],
        ['classes' => ['mt-3'], 'dynamic' => false],
        ['classes' => ['w-full'], 'dynamic' => false],
        ['classes' => [], 'dynamic' => true],
    ]);
});

it('gives buttons only caller classes that survive the unlayered .ryr-btn', function () {
    $files = Finder::create()->files()->name('*.blade.php')->in([base_path('app'), resource_path('views')]);
    $problems = [];

    foreach ($files as $file) {
        foreach (buttonTagAttributes($file->getContents()) as $attributes) {
            $tag = buttonTagClasses($attributes);
            $where = str_replace('\\', '/', $file->getRelativePathname());

            if ($tag['dynamic']) {
                $problems[] = "{$where}: dynamic class, which this scan cannot check";
            }

            foreach (array_diff($tag['classes'], BUTTON_CLASS_ALLOWLIST) as $class) {
                $problems[] = "{$where}: {$class}";
            }
        }
    }

    expect($problems)->toBe([]);
});
