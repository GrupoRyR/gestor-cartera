@use('App\Modules\Cobro\Domain\Runs\ItemStatus')
@use('App\Modules\Cobro\Domain\Runs\RunKind')
@use('App\Modules\Core\Contracts\Enums\PaymentReceiptStatus')
@use('App\Support\Formatting\DateFormat')
@use('Illuminate\Support\Facades\Route')

{{--
    GET /cobro/semanal (cobro.semanal.show), and its twin for each
    RunKind: the preview of the next run. $definition: RunDefinition;
    $companies: list<Company> of the definition the user may choose;
    $company: the selected ?Company (null when the user has none).
    With a company: $planned: list<PlannedItem>; $items: paginator of the
    PlannedItem filtered by $filter (?ItemStatus, ?estado=); $counts:
    ItemStatus value => clients; $amount: total to collect from pending
    clients; $nextRunAt: next scheduled moment (for the circularization,
    the month's slot until the button sends it); $cutoff: cutoff of the
    cartera the preview reads; $waitingClose: the month close a
    circularization still waits for (null when it arrived or the kind needs
    none); $runs: latest Run rows; $sendNow: ?ManualSend of «Enviar
    circularización» (circularization and cobro.manage only); $closeReview:
    ?CloseReview of the circularization's close (null without the close).
--}}
@php
    $kind = $definition->kind();
    $title = $kind->label();
@endphp

<x-layouts.app :title="$title">
    <x-ui.page-header :title="$title" :description="__('cobro::envios.vista.descripcion.'.$kind->value)" />

    @if ($company === null)
        <x-ui.empty icon="send" :title="__('cobro::envios.vista.sin_empresas.titulo')" :description="__('cobro::envios.vista.sin_empresas.detalle')" />
    @else
        @php
            $companyTabs = array_map(fn ($option) => [
                'key' => $option->code->value,
                'label' => $option->name,
                'href' => route($kind->route('show'), ['empresa' => $option->code->value]),
            ], $companies);
            $statusTabs = [
                ['key' => 'todos', 'label' => __('cobro::envios.vista.todos'), 'href' => route($kind->route('show'), ['empresa' => $company->code->value]), 'count' => count($planned)],
                ...array_map(fn (ItemStatus $status) => [
                    'key' => $status->value,
                    'label' => $status->label(),
                    'href' => route($kind->route('show'), ['empresa' => $company->code->value, 'estado' => $status->value]),
                    'count' => $counts[$status->value],
                ], [ItemStatus::Pending, ItemStatus::NoEmail, ItemStatus::Excluded]),
            ];
            $columns = [
                ['key' => 'client', 'label' => __('cobro::envios.vista.columnas.cliente')],
                ['key' => 'emails', 'label' => __('cobro::envios.vista.columnas.correos')],
                ['key' => 'invoices', 'label' => __('cobro::envios.vista.columnas.facturas'), 'align' => 'end'],
                ['key' => 'amount', 'label' => __('cobro::envios.vista.columnas.valor'), 'align' => 'end'],
                ['key' => 'status', 'label' => __('cobro::envios.vista.columnas.estado')],
                ['key' => 'actions', 'label' => __('cobro::envios.vista.columnas.acciones'), 'align' => 'end'],
            ];
            $testable = array_values(array_filter($planned, fn ($item) => $item->status !== ItemStatus::Excluded));
            $paidColumns = [
                ['key' => 'client', 'label' => __('cobro::envios.vista.columnas.cliente')],
                ['key' => 'invoice', 'label' => __('cobro::envios.revision.columnas.factura')],
                ['key' => 'payment', 'label' => __('cobro::envios.revision.columnas.pago')],
                ['key' => 'date', 'label' => __('cobro::envios.revision.columnas.fecha')],
                ['key' => 'amount', 'label' => __('cobro::envios.revision.columnas.descontado'), 'align' => 'end'],
            ];
            $receiptColumns = [
                ['key' => 'client', 'label' => __('cobro::envios.vista.columnas.cliente')],
                ['key' => 'date', 'label' => __('cobro::envios.revision.columnas.fecha')],
                ['key' => 'invoices', 'label' => __('cobro::envios.revision.columnas.facturas')],
                ['key' => 'amount', 'label' => __('cobro::envios.vista.columnas.valor'), 'align' => 'end'],
                ['key' => 'status', 'label' => __('cobro::envios.vista.columnas.estado')],
            ];
        @endphp

        <div class="flex flex-col gap-6">
            @if (count($companyTabs) > 1)
                <x-ui.tabs :label="__('cobro::envios.vista.empresas')" :items="$companyTabs" :current="$company->code->value" />
            @endif

            @unless ($definition->sendsOnSchedule())
                <x-ui.alert tone="warning" :title="__('cobro::envios.vista.borrador.titulo')">
                    {{ __('cobro::envios.vista.borrador.detalle') }}
                </x-ui.alert>
            @endunless

            @if ($waitingClose !== null)
                <x-ui.alert tone="warning" :title="__('cobro::envios.vista.sin_cierre.titulo')">
                    {{ __('cobro::envios.vista.sin_cierre.detalle', ['cierre' => DateFormat::date($waitingClose), 'corte' => DateFormat::date($cutoff)]) }}
                </x-ui.alert>
            @endif

            <div class="grid grid-cols-1 gap-3 min-[22rem]:grid-cols-2 md:gap-4 lg:grid-cols-4">
                <x-ui.stat
                    :label="__('cobro::envios.vista.proximo')"
                    :value="match (true) {
                        ! $definition->sendsOnSchedule() => __('cobro::envios.vista.pausado'),
                        $waitingClose !== null => __('cobro::envios.vista.proximo_sin_cierre', ['cierre' => DateFormat::date($waitingClose)]),
                        $kind === RunKind::Circularization => __('cobro::envios.vista.proximo_boton', ['fecha' => DateFormat::date($nextRunAt)]),
                        default => __('cobro::envios.vista.proximo_detalle', ['fecha' => DateFormat::date($nextRunAt), 'hora' => $nextRunAt->format('H:i')]),
                    }"
                    :hint="__('cobro::envios.vista.corte', ['fecha' => DateFormat::date($cutoff)])"
                />
                <x-ui.stat :label="__('cobro::envios.vista.a_enviar')" :value="number_format($counts[ItemStatus::Pending->value], 0, ',', '.')" tone="success" />
                <x-ui.stat :label="__('cobro::envios.vista.sin_correo')" :value="number_format($counts[ItemStatus::NoEmail->value], 0, ',', '.')" :tone="$counts[ItemStatus::NoEmail->value] > 0 ? 'warning' : 'neutral'" />
                <x-ui.stat :label="__('cobro::envios.vista.valor')">
                    <x-ui.money :value="$amount" />
                </x-ui.stat>
            </div>

            {{-- Above the client table, so the button shows without scrolling. --}}
            @can('cobro.manage')
                @if ($sendNow !== null)
                    <x-ui.card :title="__('cobro::envios.ahora.titulo')" :description="__('cobro::envios.ahora.descripcion')">
                        @if ($sendNow->canSend())
                            <x-ui.button icon="send" data-modal-open="circularizacion-enviar-ahora">{{ __('cobro::envios.ahora.boton') }}</x-ui.button>
                        @else
                            <div class="flex flex-wrap items-center gap-3">
                                <x-ui.button icon="send" disabled aria-describedby="circularizacion-enviar-ahora-motivo">{{ __('cobro::envios.ahora.boton') }}</x-ui.button>
                                <p id="circularizacion-enviar-ahora-motivo" class="text-sm">{{ $sendNow->reason() }}</p>
                            </div>
                        @endif
                    </x-ui.card>

                    @if ($sendNow->canSend())
                        <x-ui.modal id="circularizacion-enviar-ahora" :title="__('cobro::envios.ahora.confirmar.titulo')">
                            <form id="circularizacion-enviar-ahora-form" method="POST" action="{{ route($kind->route('enviar-ahora'), ['empresa' => $company->code->value]) }}" class="flex flex-col gap-2">
                                @csrf
                                <p>{{ trans_choice('cobro::envios.ahora.confirmar.clientes', $sendNow->pending, ['total' => number_format($sendNow->pending, 0, ',', '.'), 'empresa' => $company->code->label(), 'corte' => DateFormat::date($sendNow->close)]) }}</p>
                            </form>
                            <x-slot:footer>
                                <x-ui.button variant="secondary" data-modal-close>{{ __('cobro::envios.ahora.confirmar.cancelar') }}</x-ui.button>
                                <x-ui.button type="submit" form="circularizacion-enviar-ahora-form" icon="send">{{ __('cobro::envios.ahora.confirmar.enviar') }}</x-ui.button>
                            </x-slot:footer>
                        </x-ui.modal>
                    @endif
                @endif
            @endcan

            @if ($closeReview !== null)
                <x-ui.card :title="__('cobro::envios.revision.pagadas.titulo')" :description="__('cobro::envios.revision.pagadas.descripcion')">
                    @if ($closeReview->paid === [])
                        <p class="text-sm">{{ __('cobro::envios.revision.pagadas.vacio') }}</p>
                    @else
                        <div class="flex flex-col gap-2">
                            <x-ui.table :caption="__('cobro::envios.revision.pagadas.titulo')" :caption-hidden="true" :columns="$paidColumns">
                                @foreach ($closeReview->paid as $paid)
                                    <tr>
                                        <td class="min-w-44">
                                            <span class="font-semibold">{{ $closeReview->clientName($paid->clientId) }}</span>
                                            <span class="block text-sm">{{ $paid->clientCode }}</span>
                                        </td>
                                        <td>{{ $paid->invoiceNumber }}</td>
                                        <td>{{ $paid->paymentNumber }}</td>
                                        <td>{{ DateFormat::date($paid->paidOn) }}</td>
                                        <td data-align="end"><x-ui.money :value="$paid->cents / 100" /></td>
                                    </tr>
                                @endforeach
                            </x-ui.table>
                            <p class="text-sm">{{ __('cobro::envios.revision.pagadas.total') }} <x-ui.money :value="$closeReview->paidCents() / 100" /></p>
                        </div>
                    @endif
                </x-ui.card>

                <x-ui.card :title="__('cobro::envios.revision.soportes.titulo')" :description="__('cobro::envios.revision.soportes.descripcion')">
                    @if ($closeReview->receipts === [])
                        <p class="text-sm">{{ __('cobro::envios.revision.soportes.vacio') }}</p>
                    @else
                        <div class="flex flex-col gap-2">
                            <x-ui.table :caption="__('cobro::envios.revision.soportes.titulo')" :caption-hidden="true" :columns="$receiptColumns">
                                @foreach ($closeReview->receipts as $receipt)
                                    <tr data-receipt="{{ $receipt->id }}">
                                        <td class="min-w-44">
                                            <span class="font-semibold">{{ $closeReview->clientName($receipt->clientId) }}</span>
                                            <span class="block text-sm">{{ $receipt->clientCode }}</span>
                                        </td>
                                        <td>{{ DateFormat::date($receipt->paidAt) }}</td>
                                        <td class="[overflow-wrap:anywhere]">{{ $receipt->invoiceNumbers === [] ? '—' : implode(', ', $receipt->invoiceNumbers) }}</td>
                                        <td data-align="end"><x-ui.money :value="$closeReview::cents($receipt->amount) / 100" /></td>
                                        <td><x-ui.chip :tone="$receipt->status === PaymentReceiptStatus::Pending ? 'warning' : 'info'">{{ $receipt->status->label() }}</x-ui.chip></td>
                                    </tr>
                                @endforeach
                            </x-ui.table>
                            <p class="text-sm">{{ __('cobro::envios.revision.soportes.total') }} <x-ui.money :value="$closeReview->receiptCents() / 100" /></p>
                        </div>
                    @endif
                </x-ui.card>
            @endif

            <x-ui.tabs :label="__('cobro::envios.vista.filtros')" :items="$statusTabs" :current="$filter?->value ?? 'todos'" />

            @if ($items->isEmpty())
                <x-ui.empty icon="send" :title="__('cobro::envios.vista.vacio.titulo')" :description="__('cobro::envios.vista.vacio.detalle')" />
            @else
                <div>
                    <x-ui.table :caption="__('cobro::envios.vista.tabla')" :caption-hidden="true" :columns="$columns">
                        @foreach ($items as $item)
                            @php($client = $item->candidate->client)
                            <tr data-client="{{ $client->id }}">
                                <td class="min-w-44">
                                    <span class="font-semibold">{{ $client->name }}</span>
                                    <span class="block text-sm">{{ $client->taxId }}</span>
                                </td>
                                <td class="[overflow-wrap:anywhere]">
                                    {{ $item->candidate->emails === [] ? '—' : implode(', ', $item->candidate->emails) }}
                                    @if ($item->candidate->emails !== [] && $item->candidate->cc !== [])
                                        <span class="mt-1 block text-sm">{{ __('cobro::envios.vista.con_copia', ['correos' => implode(', ', $item->candidate->cc)]) }}</span>
                                    @endif
                                </td>
                                <td data-align="end">{{ number_format($item->candidate->invoiceCount, 0, ',', '.') }}</td>
                                <td data-align="end"><x-ui.money :value="$item->candidate->amount" /></td>
                                <td>
                                    <x-ui.chip :tone="$item->status->tone()">{{ $item->status->label() }}</x-ui.chip>
                                    @if ($item->exclusionReason !== null)
                                        <span class="mt-1 block text-sm [overflow-wrap:anywhere]">{{ $item->exclusionReason }}</span>
                                    @endif
                                </td>
                                <td data-align="end">
                                    <x-ui.link-button
                                        :href="route($kind->route('correo'), ['empresa' => $company->code->value, 'cliente' => $client->id])"
                                        variant="ghost"
                                        icon="eye"
                                        :external="true"
                                    >{{ __('cobro::envios.vista.ver_correo') }}<span data-visually-hidden> {{ __('cobro::envios.vista.ver_correo_de', ['cliente' => $client->name]) }}</span></x-ui.link-button>
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>

                    <x-ui.pagination :paginator="$items" />
                </div>
            @endif

            @can('cobro.manage')
                @if ($testable !== [])
                    <x-ui.card :title="__('cobro::envios.prueba.titulo')" :description="__('cobro::envios.prueba.descripcion')">
                        <form method="POST" action="{{ route($kind->route('prueba'), ['empresa' => $company->code->value]) }}" class="flex flex-wrap items-end gap-3">
                            @csrf
                            <div class="min-w-[min(14rem,100%)] flex-1">
                                <x-ui.select
                                    name="cliente"
                                    :label="__('cobro::envios.prueba.cliente')"
                                    :options="collect($testable)->mapWithKeys(fn ($item) => [$item->candidate->client->id => $item->candidate->client->name])->all()"
                                    :required="true"
                                />
                            </div>
                            <x-ui.button type="submit" icon="send">{{ __('cobro::envios.prueba.enviar') }}</x-ui.button>
                        </form>
                    </x-ui.card>
                @endif
            @endcan

            @if ($runs->isNotEmpty())
                <x-ui.card :title="__('cobro::envios.vista.ultimos')">
                    <ul class="flex flex-col gap-2">
                        @foreach ($runs as $run)
                            <li class="flex flex-wrap items-center gap-2">
                                <x-ui.date :value="$run->scheduled_for" :time="true" />
                                <x-ui.chip :tone="$run->status->value === 'terminado' ? 'success' : 'info'">{{ $run->status->label() }}</x-ui.chip>
                                @if (Route::has('cobro.lotes.show'))
                                    <x-ui.link-button :href="route('cobro.lotes.show', $run)" variant="ghost" icon="history">{{ __('cobro::envios.vista.ver_informes') }}</x-ui.link-button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif
        </div>
    @endif
</x-layouts.app>
