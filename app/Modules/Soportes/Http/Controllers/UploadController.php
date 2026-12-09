<?php

namespace App\Modules\Soportes\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\ClientQuery;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Soportes\Application\Upload\OpenInvoices;
use App\Modules\Soportes\Application\Upload\UploadReceipt;
use App\Modules\Soportes\Domain\Exceptions\ReceiptRefused;
use App\Modules\Soportes\Domain\PaymentMethod;
use App\Modules\Soportes\Http\Requests\StoreReceiptRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Upload of a payment receipt, in two steps on the same URL: without
 * ?cliente= the user searches their clients; with ?cliente={id} the
 * form shows that client's open invoices. The ?cliente= link also lets
 * other screens send the user straight to the form.
 */
final readonly class UploadController
{
    private const int PER_PAGE = 25;

    public function __construct(
        private CarteraRepository $cartera,
        private OpenInvoices $open,
        private UploadReceipt $upload,
    ) {}

    public function create(Request $request, CurrentCompany $current): View
    {
        if ($request->has('cliente')) {
            return $this->form($request->integer('cliente'), $current);
        }

        // Only the companies in view that use payment supports (SDC does not);
        // the route already answered 404 when there is none.
        $companies = array_values(array_map(
            fn (Company $company): CompanyCode => $company->code,
            array_filter($current->scope(), fn (Company $company): bool => $company->has(CompanyFeature::Soportes)),
        ));
        abort_if($companies === [], 404);

        $search = $request->string('buscar')->trim()->toString();

        return view('soportes::carga.clientes', [
            'clients' => $this->cartera->paginateClients(new ClientQuery(search: $search === '' ? null : $search, companies: $companies), self::PER_PAGE),
            'search' => $search,
            'isGroup' => $current->isGroup(),
        ]);
    }

    public function store(StoreReceiptRequest $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $receipt = $this->upload->handle($request->toNewReceipt(), $user);
        } catch (ReceiptRefused $e) {
            return redirect()->route('soportes.create', ['cliente' => $request->clientId()])
                ->withErrors([$e->field => __('soportes::carga.errores.'.$e->reason)])
                ->withInput($request->except('archivos'));
        }

        return redirect()->route('soportes.show', $receipt)->with('status', __('soportes::carga.resultado.cargado'));
    }

    /**
     * Step 2. A client the user may not see, or of a company without payment
     * supports, answers 404, as if it did not exist.
     */
    private function form(int $clientId, CurrentCompany $current): View
    {
        $client = $this->cartera->client($clientId);
        abort_if($client === null || ! $current->of($client->summary->company)->has(CompanyFeature::Soportes), 404);

        return view('soportes::carga.formulario', [
            'client' => $client->summary,
            'documents' => $this->open->byDocument($clientId),
            'methods' => PaymentMethod::options(),
            'today' => CarbonImmutable::now()->format('Y-m-d'),
        ]);
    }
}
