<?php

namespace App\Modules\Cobro\Infrastructure\Mail;

use App\Modules\Cobro\Domain\Runs\NoticeData;
use App\Modules\Cobro\Domain\Runs\RenderedMail;
use App\Modules\Cobro\Domain\Templates\Placeholders;
use App\Modules\Cobro\Domain\Templates\SpanishList;
use App\Modules\Cobro\Domain\Templates\TemplateContent;
use App\Modules\Cobro\Infrastructure\Signatures\SignatureImages;
use App\Modules\Cobro\Infrastructure\Signatures\SignatureStore;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\MailAttachment;
use App\Support\Formatting\DateFormat;
use App\Support\Formatting\Money;
use Carbon\CarbonImmutable;

/**
 * Renders a collection mail: fills the template placeholders with the
 * client's data, splits the texts in paragraphs (blank lines) and renders
 * the mail view. Texts stay plain: html() escapes them and only turns
 * **text** into bold, so a value can never inject HTML. Every mail opens
 * with the frame's company logo (MailLogo) and ends with the company's
 * signature ($signatureHtml in the view); their images travel as the
 * RenderedMail's inline attachments.
 */
final class NoticeRenderer
{
    public const string SIGNATURE_VIEW = 'cobro::correos.firma';

    public function __construct(
        private readonly SignatureStore $signatures,
    ) {}

    /**
     * The company's signature (cobro::correos.firma: the person of
     * /cobro/firma and the fixed company data) as HTML, with the inline
     * images it refers to.
     *
     * @return array{html: string, attachments: list<MailAttachment>}
     */
    public function signature(Company $company): array
    {
        return [
            'html' => view(self::SIGNATURE_VIEW, [
                'company' => $company,
                'person' => $this->signatures->for($company->code),
                'images' => SignatureImages::for($company->code),
            ])->render(),
            'attachments' => SignatureImages::attachments($company->code),
        ];
    }

    /**
     * @param  string  $view  Mail view, e.g. cobro::correos.cobro-semanal.
     * @param  bool  $test  A test send: "[Prueba]" subject and banner.
     * @param  bool  $draft  A format under review: "[Borrador]" subject and banner.
     */
    public function render(string $view, Company $company, NoticeData $data, TemplateContent $template, bool $test = false, bool $draft = false): RenderedMail
    {
        $values = self::values($company, $data);
        $subject = trim((string) preg_replace('/\s+/u', ' ', str_replace('**', '', Placeholders::fill($template->subject, $values))));

        if ($draft) {
            $subject = (string) __('cobro::correos.borrador_asunto', ['asunto' => $subject]);
        }

        if ($test) {
            $subject = (string) __('cobro::correos.prueba_asunto', ['asunto' => $subject]);
        }

        $intro = self::paragraphs(Placeholders::fill($template->intro, $values));
        $closing = self::paragraphs(Placeholders::fill($template->closing, $values));
        $signature = $this->signature($company);

        $html = view($view, [
            'company' => $company,
            'data' => $data,
            'subject' => $subject,
            // Plain-text paragraphs (the view escapes them) and the same as
            // safe HTML with **bold** applied; a view uses one or the other.
            'intro' => array_map(fn (string $paragraph): string => str_replace('**', '', $paragraph), $intro),
            'closing' => array_map(fn (string $paragraph): string => str_replace('**', '', $paragraph), $closing),
            'introHtml' => array_map(self::html(...), $intro),
            'closingHtml' => array_map(self::html(...), $closing),
            'signatureHtml' => $signature['html'],
            'test' => $test,
            'draft' => $draft,
        ])->render();

        // In the order the HTML shows them: the frame's logo, then the signature.
        return new RenderedMail($subject, $html, attachments: [MailLogo::attachment($company->code), ...$signature['attachments']]);
    }

    /**
     * The value of each placeholder for this client.
     *
     * @return array<string, string>
     */
    public static function values(Company $company, NoticeData $data): array
    {
        $overdue = $data->overdueInvoices();

        return [
            'cliente' => $data->clientName,
            'nit' => $data->taxId,
            'empresa' => $company->name,
            'total_vencido' => Money::format($data->overdue()),
            'facturas' => (string) count($overdue),
            'factura_o_facturas' => (string) __(count($overdue) === 1 ? 'cobro::correos.la_factura' : 'cobro::correos.las_facturas'),
            'numeros_facturas' => SpanishList::join(array_map(fn (Invoice $invoice): string => $invoice->documentNumber, $overdue)),
            'vencimientos' => SpanishList::join(array_values(array_unique(array_map(fn (Invoice $invoice): string => DateFormat::date($invoice->dueAt), $overdue)))),
            'fecha_corte' => $data->cutoffDate === null ? '—' : DateFormat::date($data->cutoffDate),
            'fecha_cierre' => $data->cutoffDate === null ? '—' : self::dateInWords($data->cutoffDate),
            'fecha_cierre_del' => $data->cutoffDate === null ? '—' : self::dateInWords($data->cutoffDate, yearJoiner: 'del'),
            'dia_mes_cierre' => $data->cutoffDate === null ? '—' : self::dayAndMonthInWords($data->cutoffDate),
        ];
    }

    /**
     * The date in Spanish words, month in lowercase: "31 de mayo de 2026",
     * or "31 de mayo del 2026" with "del" as the year joiner. Read in the
     * application timezone, like DateFormat, so it names the same day as
     * {fecha_corte}.
     */
    public static function dateInWords(CarbonImmutable $date, string $yearJoiner = 'de'): string
    {
        return self::dayAndMonthInWords($date)." {$yearJoiner} ".self::local($date)->year;
    }

    /**
     * The day and month in Spanish words, month in lowercase and no year:
     * "30 de noviembre". Same timezone as dateInWords().
     */
    public static function dayAndMonthInWords(CarbonImmutable $date): string
    {
        $local = self::local($date);

        return "{$local->day} de {$local->monthName}";
    }

    private static function local(CarbonImmutable $date): CarbonImmutable
    {
        return $date->setTimezone(config()->string('app.timezone'))->locale('es');
    }

    /**
     * Paragraphs separated by blank lines, each trimmed; line breaks inside
     * a paragraph stay.
     *
     * @return list<string>
     */
    private static function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return array_values(array_filter(
            array_map('trim', preg_split('/\n\s*\n/u', $text) ?: []),
            fn (string $paragraph): bool => $paragraph !== '',
        ));
    }

    /**
     * A plain-text paragraph as safe HTML: escaped first, then line breaks
     * as <br> and **text** as bold.
     */
    private static function html(string $paragraph): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', nl2br(e($paragraph), false));
    }
}
