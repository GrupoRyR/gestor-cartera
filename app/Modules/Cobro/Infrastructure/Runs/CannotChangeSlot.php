<?php

namespace App\Modules\Cobro\Infrastructure\Runs;

use RuntimeException;

/**
 * A scheduled send that can no longer be cancelled or resumed; the message
 * is the Spanish text the user sees.
 */
final class CannotChangeSlot extends RuntimeException
{
    public static function withoutReason(): self
    {
        return new self((string) __('cobro::proximos.errores.sin_motivo'));
    }

    public static function started(): self
    {
        return new self((string) __('cobro::proximos.errores.empezo'));
    }

    public static function passed(): self
    {
        return new self((string) __('cobro::proximos.errores.paso'));
    }

    public static function closing(): self
    {
        return new self((string) __('cobro::proximos.errores.cierra', ['minutos' => SlotCancellations::CLOSES_MINUTES_BEFORE]));
    }

    public static function notSaved(): self
    {
        return new self((string) __('cobro::proximos.errores.no_guardado'));
    }

    public static function alreadyCancelled(): self
    {
        return new self((string) __('cobro::proximos.errores.ya_cancelado'));
    }

    public static function notCancelled(): self
    {
        return new self((string) __('cobro::proximos.errores.no_cancelado'));
    }
}
