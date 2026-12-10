@use('App\Modules\Cobro\Providers\CobroServiceProvider')
@use('App\Support\Formatting\DateFormat')

{{--
    «Próximos envíos» on /cobro/lotes: the weekly collection sends of the
    next 14 days (UpcomingSends::for()). $sends: list of
    {company: CompanyCode, slot: CarbonImmutable, cancellation: ?SlotCancellation};
    $isGroup: shows each send's company. A cancelled send shows who
    cancelled it, when and why.
--}}
@php
    $columns = [
        ['key' => 'date', 'label' => __('cobro::proximos.columnas.fecha')],
        ...($isGroup ? [['key' => 'company', 'label' => __('cobro::proximos.columnas.empresa')]] : []),
        ['key' => 'status', 'label' => __('cobro::proximos.columnas.estado')],
        ['key' => 'detail', 'label' => __('cobro::proximos.columnas.detalle')],
    ];
@endphp

<x-ui.card :title="__('cobro::proximos.titulo')" :description="__('cobro::proximos.descripcion')">
    @if ($sends === [])
        <p class="text-sm text-fg-muted">{{ __('cobro::proximos.vacio') }}</p>
    @else
        <x-ui.table :caption="__('cobro::proximos.tabla')" :caption-hidden="true" :columns="$columns">
            @foreach ($sends as $send)
                @php
                    $local = $send['slot']->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m-d H:i');
                    $cancellation = $send['cancellation'];
                @endphp
                <tr data-upcoming="{{ $send['company']->value }}-{{ $local }}">
                    <td><x-ui.date :value="$send['slot']" :time="true" /></td>
                    @if ($isGroup)
                        <td><x-ui.chip :dot="false">{{ $send['company']->value }}</x-ui.chip></td>
                    @endif
                    <td>
                        <x-ui.chip :tone="$cancellation === null ? 'info' : 'warning'">{{ __($cancellation === null ? 'cobro::proximos.estados.programado' : 'cobro::proximos.estados.cancelado') }}</x-ui.chip>
                    </td>
                    <td class="text-sm">
                        @if ($cancellation !== null)
                            {{ __('cobro::proximos.cancelado_por', [
                                'persona' => $cancellation->canceller->name ?? __('cobro::proximos.alguien'),
                                'fecha' => DateFormat::dateTime($cancellation->created_at),
                                'motivo' => $cancellation->reason,
                            ]) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</x-ui.card>
