<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;

/**
 * What «Enviar circularización ahora» would do for a company now: the
 * month's slot (the scheduled run it replaces), the close it reads, how
 * many clients would get the mail, or why it cannot send.
 */
final readonly class ManualSend
{
    public function __construct(
        public CompanyCode $company,
        public CarbonImmutable $slot,
        public CarbonImmutable $close,
        public ?ManualBlocker $blocker = null,
        public int $pending = 0,
    ) {}

    public function canSend(): bool
    {
        return $this->blocker === null;
    }

    public function blockedBy(ManualBlocker $blocker): self
    {
        return new self($this->company, $this->slot, $this->close, $blocker);
    }

    /**
     * The reason it cannot send, for the screen; null when it can.
     */
    public function reason(): ?string
    {
        $month = $this->slot->setTimezone(CobroServiceProvider::TIMEZONE);

        return match ($this->blocker) {
            null => null,
            ManualBlocker::Draft => __('cobro::envios.ahora.motivo.borrador'),
            ManualBlocker::Started => __('cobro::envios.ahora.motivo.iniciado', [
                'mes' => "{$month->monthName} de {$month->year}",
                'empresa' => $this->company->label(),
            ]),
            ManualBlocker::NoClose => __('cobro::envios.ahora.motivo.sin_cierre', ['cierre' => DateFormat::date($this->close)]),
        };
    }
}
