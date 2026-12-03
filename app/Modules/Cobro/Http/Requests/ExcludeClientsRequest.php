<?php

namespace App\Modules\Cobro\Http\Requests;

use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /cobro/exclusiones: the marked clients (clientes[]), the run they
 * are excluded from (envio: a RunKind value, or "ambos", the default), the
 * reason (motivo) and the optional last day of the exclusion (vence), today
 * or later in Bogotá.
 */
final class ExcludeClientsRequest extends FormRequest
{
    /** The envio choice that excludes from every run. */
    public const string BOTH = 'ambos';

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $today = CarbonImmutable::now(CobroServiceProvider::TIMEZONE)->format('Y-m-d');

        return [
            'clientes' => ['required', 'array', 'min:1', 'max:500'],
            'clientes.*' => ['integer', 'min:1'],
            'envio' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::choices()))],
            'motivo' => ['required', 'string', 'max:500'],
            'vence' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$today}"],
        ];
    }

    /**
     * The envio options of the form, "ambos" first.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        return [
            self::BOTH => __('cobro::exclusiones.formulario.envios.ambos'),
            RunKind::Weekly->value => __('cobro::exclusiones.formulario.envios.cobro_semanal'),
            RunKind::Circularization->value => __('cobro::exclusiones.formulario.envios.circularizacion'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'clientes.required' => __('cobro::exclusiones.validacion.marca_uno'),
            'clientes.min' => __('cobro::exclusiones.validacion.marca_uno'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'clientes' => __('cobro::exclusiones.validacion.clientes'),
            'envio' => __('cobro::exclusiones.validacion.envio'),
            'motivo' => __('cobro::exclusiones.validacion.motivo'),
            'vence' => __('cobro::exclusiones.validacion.vence'),
        ];
    }

    /**
     * @return list<int>
     */
    public function clientIds(): array
    {
        return array_values(array_unique(array_map('intval', (array) $this->validated('clientes'))));
    }

    /**
     * The runs to exclude the clients from: both when envio is empty.
     *
     * @return list<RunKind>
     */
    public function runs(): array
    {
        $choice = $this->validated('envio');

        return is_string($choice) && $choice !== self::BOTH ? [RunKind::from($choice)] : RunKind::cases();
    }

    public function expiresOn(): ?CarbonImmutable
    {
        $value = $this->validated('vence');

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, CobroServiceProvider::TIMEZONE)->startOfDay() : null;
    }
}
