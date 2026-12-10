@use('App\Modules\Cobro\Infrastructure\Runs\SlotCancellations')
@use('App\Modules\Cobro\Providers\CobroServiceProvider')
@use('App\Support\Formatting\DateFormat')

{{--
    «Próximos envíos» on /cobro/lotes: the weekly collection sends of the
    next 14 days (UpcomingSends::for()). $sends: list of
    {company: CompanyCode, slot: CarbonImmutable, cancellation: ?SlotCancellation};
    $isGroup: shows each send's company. A cancelled send shows who
    cancelled it, when and why. With cobro.runs.cancel each send
    has «Cancelar envío» (a dialog that asks for the reason) or, once
    cancelled, «Reanudar», until 2 minutes before it ($send['open']); then
    a line says it can no longer change. After a failed cancel the same dialog opens again
    with the error.
--}}
@php
    $columns = [
        ['key' => 'date', 'label' => __('cobro::proximos.columnas.fecha')],
        ...($isGroup ? [['key' => 'company', 'label' => __('cobro::proximos.columnas.empresa')]] : []),
        ['key' => 'status', 'label' => __('cobro::proximos.columnas.estado')],
        ['key' => 'detail', 'label' => __('cobro::proximos.columnas.detalle')],
        ['key' => 'actions', 'label' => __('cobro::proximos.columnas.acciones'), 'align' => 'end'],
    ];
@endphp

<x-ui.card :title="__('cobro::proximos.titulo')" :description="__('cobro::proximos.descripcion', ['minutos' => SlotCancellations::CLOSES_MINUTES_BEFORE])">
    {{-- A send that left the list while the page was open (it started, or its hour passed). --}}
    @error('fecha')
        <x-ui.alert tone="danger" class="mb-4">{{ $message }}</x-ui.alert>
    @enderror

    @if ($sends === [])
        <p class="text-sm text-fg-muted">{{ __('cobro::proximos.vacio') }}</p>
    @else
        <x-ui.table :caption="__('cobro::proximos.tabla')" :caption-hidden="true" :columns="$columns">
            @foreach ($sends as $send)
                @php
                    $local = $send['slot']->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m-d H:i');
                    $modal = 'cancelar-envio-'.$send['company']->value.'-'.$send['slot']->format('YmdHi');
                    $names = ['empresa' => $send['company']->label(), 'fecha' => DateFormat::dateTime($send['slot'])];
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
                    <td data-align="end">
                        @can('cobro.runs.cancel')
                            @if (! $send['open'])
                                <span class="text-sm text-fg-muted">{{ __($cancellation === null ? 'cobro::proximos.cerrado.cancelar' : 'cobro::proximos.cerrado.reanudar', ['minutos' => SlotCancellations::CLOSES_MINUTES_BEFORE]) }}</span>
                            @elseif ($cancellation === null)
                                <x-ui.button variant="ghost" icon="close" data-modal-open="{{ $modal }}">{{ __('cobro::proximos.cancelar.boton') }}<span data-visually-hidden> {{ __('cobro::proximos.cancelar.de', $names) }}</span></x-ui.button>
                            @else
                                <form method="POST" action="{{ route('cobro.lotes.proximos.resume') }}">
                                    @csrf
                                    <input type="hidden" name="empresa" value="{{ $send['company']->value }}">
                                    <input type="hidden" name="fecha" value="{{ $local }}">
                                    <x-ui.button type="submit" variant="ghost" icon="check">{{ __('cobro::proximos.reanudar') }}<span data-visually-hidden> {{ __('cobro::proximos.cancelar.de', $names) }}</span></x-ui.button>
                                </form>
                            @endif
                        @endcan
                    </td>
                </tr>
            @endforeach
        </x-ui.table>

        @can('cobro.runs.cancel')
            @foreach ($sends as $send)
                @continue($send['cancellation'] !== null || ! $send['open'])
                @php
                    $local = $send['slot']->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m-d H:i');
                    $modal = 'cancelar-envio-'.$send['company']->value.'-'.$send['slot']->format('YmdHi');
                    $reopen = $errors->has('motivo') && old('empresa') === $send['company']->value && old('fecha') === $local;
                @endphp
                <x-ui.modal :id="$modal" :title="__('cobro::proximos.cancelar.titulo')" :open="$reopen">
                    <form id="{{ $modal }}-form" method="POST" action="{{ route('cobro.lotes.proximos.cancel') }}" class="flex flex-col gap-4">
                        @csrf
                        <input type="hidden" name="empresa" value="{{ $send['company']->value }}">
                        <input type="hidden" name="fecha" value="{{ $local }}">
                        <p>{{ __('cobro::proximos.cancelar.texto', ['empresa' => $send['company']->label(), 'fecha' => DateFormat::dateTime($send['slot'])]) }}</p>
                        <x-ui.input name="motivo" :id="$modal.'-motivo'" :label="__('cobro::proximos.cancelar.motivo')" :hint="__('cobro::proximos.cancelar.motivo_ayuda')" :required="true" maxlength="500" />
                    </form>
                    <x-slot:footer>
                        <x-ui.button variant="secondary" data-modal-close>{{ __('cobro::proximos.cancelar.volver') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" :form="$modal.'-form'" icon="close">{{ __('cobro::proximos.cancelar.confirmar') }}</x-ui.button>
                    </x-slot:footer>
                </x-ui.modal>
            @endforeach
        @endcan
    @endif
</x-ui.card>
