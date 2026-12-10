@use('App\Modules\Cobro\Domain\Runs\RunKind')
@use('App\Modules\Cobro\Domain\Runs\RunStatus')
@use('App\Support\Formatting\DateFormat')

{{--
    GET /cobro/lotes (cobro.lotes.index): the runs of the user's companies,
    newest first. $runs: paginator of Run with "<status>_count" for each
    reported ItemStatus; $kind: the ?RunKind filter (?tipo=); $isGroup:
    shows each run's company; $mailboxes: list of MailboxHealth, one per
    company inbox, shown above the runs; $upcoming: null, or the list of
    UpcomingSends::for() shown as «Próximos envíos», each send with
    «Cancelar envío» or «Reanudar» for cobro.runs.cancel.
--}}
@php
    $tabs = [
        ['key' => 'todos', 'label' => __('cobro::lotes.filtros.todos'), 'href' => route('cobro.lotes.index')],
        ...array_map(fn (RunKind $option) => [
            'key' => $option->value,
            'label' => $option->label(),
            'href' => route('cobro.lotes.index', ['tipo' => $option->value]),
        ], RunKind::cases()),
    ];
    $columns = [
        ['key' => 'date', 'label' => __('cobro::lotes.columnas.fecha')],
        ['key' => 'kind', 'label' => __('cobro::lotes.columnas.tipo')],
        ...($isGroup ? [['key' => 'company', 'label' => __('cobro::lotes.columnas.empresa')]] : []),
        ['key' => 'status', 'label' => __('cobro::lotes.columnas.estado')],
        ['key' => 'sent', 'label' => __('cobro::lotes.columnas.enviados'), 'align' => 'end'],
        ['key' => 'bounced', 'label' => __('cobro::lotes.columnas.rebotados'), 'align' => 'end'],
        ['key' => 'no_email', 'label' => __('cobro::lotes.columnas.sin_correo'), 'align' => 'end'],
        ['key' => 'excluded', 'label' => __('cobro::lotes.columnas.excluidos'), 'align' => 'end'],
        ['key' => 'failed', 'label' => __('cobro::lotes.columnas.fallidos'), 'align' => 'end'],
        ['key' => 'actions', 'label' => __('cobro::lotes.columnas.acciones'), 'align' => 'end'],
    ];
    $number = fn (int $value): string => number_format($value, 0, ',', '.');
@endphp

<x-layouts.app :title="__('cobro::lotes.titulo')">
    <x-ui.page-header :title="__('cobro::lotes.titulo')" :description="__('cobro::lotes.descripcion')" />

    <div class="flex flex-col gap-6">
        @if ($mailboxes !== [])
            <section data-mailbox-health aria-label="{{ __('cobro::lotes.buzones.etiqueta') }}" class="flex flex-col gap-2">
                @foreach ($mailboxes as $health)
                    @php
                        $names = ['empresa' => $health->company->name, 'buzon' => $health->mailbox];
                    @endphp
                    @if ($health->error !== null)
                        <x-ui.alert tone="warning" :title="__('cobro::lotes.buzones.fallo', $names)">
                            <p>{{ $health->syncedAt === null ? __('cobro::lotes.buzones.sin_lectura_correcta') : __('cobro::lotes.buzones.ultima_correcta', ['fecha' => DateFormat::dateTime($health->syncedAt)]) }}</p>
                            @if ($health->notConfigured())
                                <p class="mt-1">{{ __('cobro::lotes.buzones.sin_configurar') }}</p>
                            @else
                                <p class="mt-1 break-words font-mono text-sm">{{ $health->error }}</p>
                            @endif
                        </x-ui.alert>
                    @elseif ($health->stale())
                        <x-ui.alert tone="warning">{{ __('cobro::lotes.buzones.detenido', [...$names, 'fecha' => DateFormat::dateTime($health->syncedAt)]) }}</x-ui.alert>
                    @elseif ($health->syncedAt === null)
                        <p class="text-sm text-fg-muted">{{ __('cobro::lotes.buzones.nunca', $names) }}</p>
                    @else
                        <p class="text-sm text-fg-muted">{{ __('cobro::lotes.buzones.leido', [...$names, 'fecha' => DateFormat::dateTime($health->syncedAt)]) }}</p>
                    @endif
                @endforeach
            </section>
        @endif

        @if ($upcoming !== null)
            @include('cobro::lotes.proximos', ['sends' => $upcoming, 'isGroup' => $isGroup])
        @endif

        <x-ui.tabs :label="__('cobro::lotes.filtros.etiqueta')" :items="$tabs" :current="$kind?->value ?? 'todos'" />

        @if ($runs->isEmpty())
            <x-ui.empty icon="history" :title="__('cobro::lotes.vacio.titulo')" :description="__('cobro::lotes.vacio.detalle')" />
        @else
            <div>
                <x-ui.table :caption="__('cobro::lotes.tabla')" :caption-hidden="true" :columns="$columns">
                    @foreach ($runs as $run)
                        <tr data-run="{{ $run->id }}">
                            <td><x-ui.date :value="$run->started_at" :time="true" /></td>
                            <td>{{ $run->kind->label() }}</td>
                            @if ($isGroup)
                                <td><x-ui.chip :dot="false">{{ $run->company->value }}</x-ui.chip></td>
                            @endif
                            <td><x-ui.chip :tone="$run->status === RunStatus::Completed ? 'success' : 'info'">{{ $run->status->label() }}</x-ui.chip></td>
                            <td data-align="end">{{ $number($run->enviado_count) }}</td>
                            <td data-align="end">{{ $number($run->rebotado_count) }}</td>
                            <td data-align="end">{{ $number($run->sin_correo_count) }}</td>
                            <td data-align="end">{{ $number($run->excluido_count) }}</td>
                            <td data-align="end">{{ $number($run->fallido_count + $run->omitido_count) }}</td>
                            <td data-align="end">
                                <x-ui.link-button :href="route('cobro.lotes.show', $run)" variant="ghost" icon="eye">{{ __('cobro::lotes.ver') }}<span data-visually-hidden> {{ __('cobro::lotes.ver_de', ['fecha' => DateFormat::date($run->started_at)]) }}</span></x-ui.link-button>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>

                <x-ui.pagination :paginator="$runs" />
            </div>
        @endif
    </div>
</x-layouts.app>
