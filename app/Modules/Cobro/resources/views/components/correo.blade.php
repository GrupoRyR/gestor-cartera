@use('App\Modules\Cobro\Infrastructure\Mail\MailLogo')

{{--
    <x-cobro::correo>: the frame of every Cobro mail, design C «Membrete
    del manual» on brand v2 (skill frontend-marca-sgx-sydc-v2). Mail
    clients ignore stylesheets and CSS variables, so it uses inline styles
    and the Helvetica stack:
    - a thin band in the palette head color (the brand gray in Segurex,
      the deep blue in Derivados) with the company logo (MailLogo,
      an inline cid: image that NoticeRenderer attaches; Segurex's white
      logo, and the Derivados logo on its own white plate; white alt text,
      7.01:1 and 11.50:1), then a 3 px line in the company accent, only as
      a border;
    - no background on the body, the column or the table rows, so the
      mail takes the client's own background and Outlook's light or dark
      mode applies;
      long text in the palette's text color;
    - the test and draft banners, tint behind ink;
    - a footer with a #e3e0dd line and #6a6b6e text (5.33:1 on white).
    The column follows the width of the invoice tables (up to 1000 px).
    $company: Company; $title: the <title>; $draft: shows the draft banner;
    $test: shows the test banner.
--}}
@props(['company', 'title', 'draft' => false, 'test' => false])

@php
    $palette = $company->palette;
    $logo = MailLogo::for($company->code);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;font-family:Helvetica,Arial,'Helvetica Neue',sans-serif;font-size:14px;line-height:1.45;color:{{ $palette->text }};">
    <table data-marco="empresa" role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:1000px;border-collapse:collapse;">
        <tr>
            <td data-membrete="{{ $company->code->value }}" style="padding:10px 16px;background:{{ $palette->head }};border-bottom:3px solid {{ $palette->accent }};">
                <img src="cid:{{ $logo['cid'] }}" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}" alt="{{ $company->name }}" style="display:block;border:0;width:{{ $logo['width'] }}px;height:{{ $logo['height'] }}px;color:#ffffff;font-size:16px;font-weight:bold;">
            </td>
        </tr>
        @if ($test)
            <tr>
                <td data-banner="prueba" style="padding:10px 16px;background:{{ $palette->tint }};color:{{ $palette->ink }};font-size:13px;font-weight:bold;">
                    {{ __('cobro::correos.prueba') }}
                </td>
            </tr>
        @endif
        @if ($draft)
            <tr>
                <td data-banner="borrador" style="padding:10px 16px;background:{{ $palette->tint }};color:{{ $palette->ink }};font-size:13px;font-weight:bold;">
                    {{ __('cobro::correos.borrador') }}
                </td>
            </tr>
        @endif
        <tr>
            <td style="padding:20px 16px 8px;">
                {{ $slot }}
            </td>
        </tr>
        <tr>
            <td data-pie="empresa" style="padding:12px 16px;border-top:1px solid #e3e0dd;color:#6a6b6e;font-size:12px;">
                {{ __('cobro::correos.pie', ['empresa' => $company->name]) }}
            </td>
        </tr>
    </table>
</body>
</html>
