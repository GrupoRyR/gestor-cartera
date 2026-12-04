<?php

namespace App\Modules\Cobro\Infrastructure\Mail;

use App\Modules\Core\Contracts\Data\MailAttachment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use RuntimeException;

/**
 * The company logo of the Cobro mail frame (<x-cobro::correo>, design C),
 * from the brand v2 skill (resources/marca): Segurex's white logo on the
 * gray band, and the Derivados logo, which carries its own white plate.
 * It travels inside the mail as an inline attachment that the frame shows
 * with <img src="cid:{id}">: Outlook blocks remote images by default.
 */
final class MailLogo
{
    /**
     * Content id, file and display size (width, height) per company.
     *
     * @var array<string, array{string, string, int, int}>
     */
    private const array LOGOS = [
        // 374 x 60 px (twice the display size), shown 30 px high.
        'SGX' => ['sgx-membrete', 'segurex-blanco.png', 187, 30],
        // 220 x 54 px, shown 40 px high.
        'SDC' => ['sdc-membrete', 'sdc.png', 163, 40],
    ];

    /**
     * The logo of $company for the frame: content id and display size.
     *
     * @return array{cid: string, width: int, height: int}
     */
    public static function for(CompanyCode $company): array
    {
        [$cid, , $width, $height] = self::LOGOS[$company->value];

        return ['cid' => $cid, 'width' => $width, 'height' => $height];
    }

    /**
     * The inline attachment the frame's cid: refers to, named after its
     * content id: a client that lists inline images must not show two
     * sdc.png files (the Derivados signature image has that name).
     */
    public static function attachment(CompanyCode $company): MailAttachment
    {
        [$cid, $file] = self::LOGOS[$company->value];
        $path = dirname(__DIR__, 2).'/resources/marca/'.$file;
        $bytes = is_file($path) ? file_get_contents($path) : false;

        return new MailAttachment(
            "{$cid}.png",
            'image/png',
            $bytes === false ? throw new RuntimeException("The mail logo {$file} is missing.") : $bytes,
            contentId: $cid,
        );
    }
}
