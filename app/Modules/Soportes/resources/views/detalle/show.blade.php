@use('App\Modules\Soportes\Domain\ReceiptStatus')

{{--
    GET /soportes/{soporte} (soportes.show): one receipt. $receipt: Receipt
    with invoices (oldest due date first), files, uploader and reviewer.
    The invoices are the copies taken at upload. Each file links to the
    authorized download (soportes.files.download); a JPG or PNG is also
    shown in the page and a PDF opens in another tab, both through the
    inline route (soportes.files.show), never in a frame: the app forbids
    framing (X-Frame-Options DENY, frame-ancestors 'none'). A reviewer who
    may still decide (ReceiptPolicy::review) gets the apply and reject
    forms (soportes.apply, soportes.reject), which come back here. A receipt
    marked possible_duplicate_of shows reviewers (soportes.review) a warning
    linking to the earlier receipt and, while they may still decide,
    «Rechazar por duplicado» after the apply form: a dialog asks to confirm
    before it rejects with the reason «Duplicado de #N». Both go once
    receipt N is rejected.
--}}
@php
    $columns = [
        ['key' => 'document', 'label' => __('soportes::detalle.facturas.columnas.documento')],
        ['key' => 'type', 'label' => __('soportes::detalle.facturas.columnas.tipo')],
        ['key' => 'due', 'label' => __('soportes::detalle.facturas.columnas.vencimiento')],
        ['key' => 'days', 'label' => __('soportes::detalle.facturas.columnas.dias'), 'align' => 'end'],
        ['key' => 'balance', 'label' => __('soportes::detalle.facturas.columnas.saldo'), 'align' => 'end'],
    ];

    $duplicateOf = auth()->user()?->can('soportes.review') ? $receipt->standingDuplicateOf() : null;
@endphp

<x-layouts.app :title="$receipt->client_name">
    <x-ui.page-header :context="__('soportes::detalle.contexto')" :title="$receipt->client_name">
        <x-slot:actions>
            <x-ui.link-button :href="route('soportes.index')" variant="secondary" icon="chevron-left">{{ __('soportes::detalle.volver') }}</x-ui.link-button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-col gap-6">
        @if ($duplicateOf !== null)
            <x-ui.alert tone="warning" :title="__('soportes::detalle.duplicado.titulo', ['id' => $duplicateOf])">
                <p>{{ __('soportes::detalle.duplicado.texto') }}</p>
                <a href="{{ route('soportes.show', $duplicateOf) }}" class="mt-2 inline-flex items-center gap-2 font-semibold text-brand-ink underline underline-offset-4">{{ __('soportes::detalle.duplicado.ver', ['id' => $duplicateOf]) }}</a>
            </x-ui.alert>
        @endif

        <div class="grid items-start gap-6 lg:grid-cols-2">
            <x-ui.card :title="__('soportes::detalle.datos.titulo')">
                <dl class="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.cliente') }}</dt>
                        <dd class="font-semibold break-words">{{ __('soportes::detalle.datos.cliente_valor', ['nombre' => $receipt->client_name, 'codigo' => $receipt->client_code]) }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.empresa') }}</dt>
                        <dd class="font-semibold">{{ $receipt->company->label() }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.valor') }}</dt>
                        <dd class="font-semibold"><x-ui.money :value="$receipt->amount" /></dd>
                    </div>
                    <div>
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.fecha') }}</dt>
                        <dd class="font-semibold"><x-ui.date :value="$receipt->paid_at" /></dd>
                    </div>
                    <div>
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.metodo') }}</dt>
                        <dd class="font-semibold">{{ $receipt->method?->label() ?? __('soportes::detalle.datos.sin_metodo') }}</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.nota') }}</dt>
                        <dd class="break-words">{{ $receipt->note ?? __('soportes::detalle.datos.sin_nota') }}</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.datos.cargado_por') }}</dt>
                        <dd>{{ $receipt->uploader->name }} · <x-ui.date :value="$receipt->created_at" :time="true" /></dd>
                    </div>
                </dl>
            </x-ui.card>

            <x-ui.card :title="__('soportes::detalle.estado.titulo')">
                <dl class="grid gap-x-6 gap-y-3">
                    <div>
                        <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.estado.estado') }}</dt>
                        <dd><x-ui.chip :tone="$receipt->status->tone()">{{ $receipt->status->label() }}</x-ui.chip></dd>
                    </div>
                    @if ($receipt->status->isFinal())
                        <div>
                            <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.estado.revisado_por') }}</dt>
                            <dd>{{ $receipt->reviewer?->name ?? '—' }} · <x-ui.date :value="$receipt->reviewed_at" :time="true" /></dd>
                        </div>
                    @endif
                    @if ($receipt->status === ReceiptStatus::Applied)
                        <div>
                            <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.estado.recibo') }}</dt>
                            <dd class="font-semibold break-words">{{ $receipt->receipt_number ?? __('soportes::detalle.estado.sin_recibo') }}</dd>
                        </div>
                    @endif
                    @if ($receipt->status === ReceiptStatus::Rejected)
                        <div>
                            <dt class="text-sm text-fg-muted">{{ __('soportes::detalle.estado.motivo') }}</dt>
                            <dd class="break-words">{{ $receipt->rejection_reason }}</dd>
                        </div>
                    @endif
                </dl>

                @if (! $receipt->status->isFinal())
                    <p class="mt-4 text-sm text-fg-muted">{{ __('soportes::detalle.estado.pendiente') }}</p>
                @endif

                @can('review', $receipt)
                    <div class="mt-6 flex flex-col gap-6 border-t border-line pt-6">
                        <p class="text-sm text-fg-muted">{{ __('soportes::revision.descripcion') }}</p>

                        <form method="POST" action="{{ route('soportes.apply', $receipt) }}" aria-label="{{ __('soportes::revision.aplicar.titulo') }}" class="flex flex-col gap-4">
                            @csrf
                            @method('PATCH')
                            <x-ui.input
                                name="recibo"
                                :label="__('soportes::revision.aplicar.recibo')"
                                :hint="__('soportes::revision.aplicar.recibo_ayuda')"
                                maxlength="60"
                                autocomplete="off"
                            />
                            <div>
                                <x-ui.button type="submit" icon="check">{{ __('soportes::revision.aplicar.enviar') }}</x-ui.button>
                            </div>
                        </form>

                        @if ($duplicateOf !== null)
                            <div class="flex flex-col gap-2 border-t border-line pt-6">
                                <p class="text-sm text-fg-muted">{{ __('soportes::revision.duplicado.ayuda', ['id' => $duplicateOf]) }}</p>
                                <div>
                                    <x-ui.button variant="danger" icon="close" data-modal-open="rechazar-duplicado">{{ __('soportes::revision.duplicado.enviar') }}</x-ui.button>
                                </div>
                            </div>

                            <x-ui.modal id="rechazar-duplicado" :title="__('soportes::revision.duplicado.titulo')">
                                <form id="rechazar-duplicado-form" method="POST" action="{{ route('soportes.reject', $receipt) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="motivo" value="{{ __('soportes::revision.duplicado.motivo', ['id' => $duplicateOf]) }}">
                                    <p>{{ __('soportes::revision.duplicado.pregunta', ['id' => $duplicateOf]) }}</p>
                                </form>

                                <x-slot:footer>
                                    <x-ui.button variant="ghost" data-modal-close>{{ __('soportes::revision.duplicado.cancelar') }}</x-ui.button>
                                    <x-ui.button type="submit" variant="danger" form="rechazar-duplicado-form">{{ __('soportes::revision.duplicado.confirmar') }}</x-ui.button>
                                </x-slot:footer>
                            </x-ui.modal>
                        @endif

                        <form method="POST" action="{{ route('soportes.reject', $receipt) }}" aria-label="{{ __('soportes::revision.rechazar.titulo') }}" class="flex flex-col gap-4 border-t border-line pt-6">
                            @csrf
                            @method('PATCH')
                            <x-ui.textarea
                                name="motivo"
                                :label="__('soportes::revision.rechazar.motivo')"
                                :hint="__('soportes::revision.rechazar.motivo_ayuda')"
                                :required="true"
                                :rows="3"
                                maxlength="500"
                            />
                            <div>
                                <x-ui.button type="submit" variant="danger" icon="close">{{ __('soportes::revision.rechazar.enviar') }}</x-ui.button>
                            </div>
                        </form>
                    </div>
                @endcan
            </x-ui.card>
        </div>

        <x-ui.card :title="__('soportes::detalle.facturas.titulo')" :description="__('soportes::detalle.facturas.descripcion')">
            <x-ui.table :caption="__('soportes::detalle.facturas.tabla')" :caption-hidden="true" :columns="$columns">
                @foreach ($receipt->invoices as $invoice)
                    <tr>
                        <td class="font-semibold">{{ $invoice->document_number }}</td>
                        <td>{{ $invoice->document_type }}</td>
                        <td><x-ui.date :value="$invoice->due_at" /></td>
                        <td data-align="end">{{ $invoice->days_overdue > 0 ? number_format($invoice->days_overdue, 0, ',', '.') : __('soportes::carga.al_dia') }}</td>
                        <td data-align="end"><x-ui.money :value="$invoice->balance" /></td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.card>

        <x-ui.card :title="__('soportes::detalle.archivos.titulo')">
            <ul class="flex flex-col gap-6">
                @foreach ($receipt->files as $file)
                    @php($viewUrl = route('soportes.files.show', ['soporte' => $receipt, 'archivo' => $file->id]))
                    <li class="flex flex-col gap-3">
                        @if (in_array($file->mime, ['image/jpeg', 'image/png'], true))
                            <img src="{{ $viewUrl }}" alt="{{ __('soportes::detalle.archivos.imagen', ['nombre' => $file->original_name]) }}" loading="lazy" class="block h-auto max-w-full rounded-card border border-line">
                        @endif
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-semibold break-words">{{ $file->original_name }}</span>
                            <span class="text-sm text-fg-muted">{{ __('soportes::detalle.archivos.peso', ['kb' => number_format(max(1, (int) ceil($file->size / 1024)), 0, ',', '.')]) }}</span>
                            @if ($file->mime === 'application/pdf')
                                <a href="{{ $viewUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 font-semibold text-brand-ink underline underline-offset-4" aria-label="{{ __('soportes::detalle.archivos.ver_pdf_de', ['nombre' => $file->original_name]) }}">
                                    <x-ui.icon name="external" />{{ __('soportes::detalle.archivos.ver_pdf') }}
                                </a>
                            @endif
                            <a
                                href="{{ route('soportes.files.download', ['soporte' => $receipt, 'archivo' => $file->id]) }}"
                                class="inline-flex items-center gap-2 font-semibold text-brand-ink underline underline-offset-4"
                                aria-label="{{ __('soportes::detalle.archivos.descargar', ['nombre' => $file->original_name]) }}"
                            ><x-ui.icon name="download" />{{ __('soportes::detalle.archivos.descargar_corto') }}</a>
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    </div>
</x-layouts.app>
