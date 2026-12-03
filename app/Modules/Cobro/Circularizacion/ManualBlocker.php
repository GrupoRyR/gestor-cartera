<?php

namespace App\Modules\Cobro\Circularizacion;

/**
 * Why «Enviar circularización ahora» cannot send a company's run of the
 * month, in the order ManualCircularization checks them.
 */
enum ManualBlocker
{
    // The format is a draft (cobro.circularizacion.draft).
    case Draft;

    // The run of the month's slot already exists: sending or sent.
    case Started;

    // The closing snapshot of the month before has not arrived.
    case NoClose;
}
