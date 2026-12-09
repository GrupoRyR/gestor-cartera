<?php

use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\Role;
use App\Modules\Soportes\Application\Inbox\VisibleReceipts;
use App\Modules\Soportes\Database\Seeders\SoportesPermissionSeeder;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use App\Support\Navigation\NavRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;
use Tests\Modules\Soportes\Support\OverdueClient;
use Tests\Modules\Soportes\Support\SoportesUsers;

/*
 * Soluciones y Derivados has no payment supports (core.companies.SDC.features):
 * with SDC selected the menu entry and every Soportes page are gone (404);
 * in the group view the inbox, its badge and the client picker leave SDC
 * out, and an upload for an SDC client is refused. Segurex is unchanged.
 */
beforeEach(function () {
    $this->seed(SoportesPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    $this->analyst = SoportesUsers::analyst();
});

function soportesMenuKeys(): array
{
    return collect(app(NavRegistry::class)->visibleTo(test()->analyst))->pluck('key')->all();
}

function soportesReceiptOf(CompanyCode $company, string $name): Receipt
{
    $client = Make::client(company: $company, name: $name, advisor: Make::advisor(company: $company, code: 10));
    test()->fakes->cartera->addClient(Make::clientDetail($client));

    return Receipt::factory()->forClient($client)->uploadedBy(SoportesUsers::advisor())->create();
}

describe('with SDC selected', function () {
    beforeEach(fn () => $this->fakes->currentCompany->switchTo(CompanyCode::SDC));

    it('hides the menu entry', function () {
        $this->actingAs($this->analyst);

        expect(soportesMenuKeys())->not->toContain('soportes.bandeja');
    });

    it('answers 404 on every Soportes page', function (string $method, string $uri) {
        $receipt = soportesReceiptOf(CompanyCode::SGX, 'Cliente Segurex SAS');

        $this->actingAs($this->analyst)
            ->call($method, str_replace('{id}', (string) $receipt->id, $uri))
            ->assertNotFound();
    })->with([
        'inbox' => ['GET', '/soportes'],
        'upload form' => ['GET', '/soportes/nuevo'],
        'upload' => ['POST', '/soportes'],
        'detail' => ['GET', '/soportes/{id}'],
        'file download' => ['GET', '/soportes/{id}/archivos/1'],
        'file view' => ['GET', '/soportes/{id}/archivos/1/ver'],
        'apply' => ['PATCH', '/soportes/{id}/aplicar'],
        'reject' => ['PATCH', '/soportes/{id}/rechazar'],
    ]);
});

describe('with SGX selected', function () {
    it('shows the menu entry and the inbox', function () {
        soportesReceiptOf(CompanyCode::SGX, 'Cliente Segurex SAS');
        $this->actingAs($this->analyst);

        expect(soportesMenuKeys())->toContain('soportes.bandeja');

        $this->get('/soportes')->assertOk()->assertSee('Cliente Segurex SAS');
    });
});

describe('in the group view', function () {
    beforeEach(fn () => $this->fakes->currentCompany->switchTo(null));

    it('lists and counts only the receipts of Segurex', function () {
        soportesReceiptOf(CompanyCode::SGX, 'Cliente Segurex SAS');
        soportesReceiptOf(CompanyCode::SDC, 'Cliente Derivados SAS');

        $this->actingAs($this->analyst)->get('/soportes')
            ->assertOk()
            ->assertSee('Cliente Segurex SAS')
            ->assertDontSee('Cliente Derivados SAS')
            ->assertViewHas('counts', ['pendiente' => 1, 'aplicado' => 0, 'rechazado' => 0]);

        expect(app(VisibleReceipts::class)->pendingCount($this->analyst))->toBe(1);
    });

    it('offers only the clients of Segurex to upload for', function () {
        OverdueClient::add($this->fakes->cartera, name: 'Cliente Segurex SAS');
        OverdueClient::add($this->fakes->cartera, company: CompanyCode::SDC, name: 'Cliente Derivados SAS');

        $this->actingAs($this->analyst)->get('/soportes/nuevo')
            ->assertOk()
            ->assertSee('Cliente Segurex SAS')
            ->assertDontSee('Cliente Derivados SAS');
    });

    it('answers 404 for the upload form of a client of Derivados', function () {
        $client = OverdueClient::add($this->fakes->cartera, company: CompanyCode::SDC, name: 'Cliente Derivados SAS');

        $this->actingAs($this->analyst)->get('/soportes/nuevo?cliente='.$client->id)->assertNotFound();
    });

    it('keeps a receipt of Derivados closed, even to whoever uploaded it', function () {
        $receipt = soportesReceiptOf(CompanyCode::SDC, 'Cliente Derivados SAS');
        $uploader = $receipt->uploader;

        expect($this->analyst->can('view', $receipt))->toBeFalse()
            ->and($this->analyst->can('review', $receipt))->toBeFalse()
            ->and($uploader?->can('view', $receipt))->toBeFalse();

        $this->actingAs($this->analyst)->get('/soportes/'.$receipt->id)->assertForbidden();
    });

    it('refuses an upload for a client of Derivados', function () {
        $client = OverdueClient::add($this->fakes->cartera, company: CompanyCode::SDC, name: 'Cliente Derivados SAS');

        $this->actingAs($this->analyst)->post('/soportes', [
            'cliente' => $client->id,
            'facturas' => ['FV-1001'],
            'valor' => '1000000',
            'fecha_pago' => '2026-11-19',
            'metodo' => 'pse',
            'archivos' => [UploadedFile::fake()->create('comprobante.pdf', 200, 'application/pdf')],
        ])->assertSessionHasErrors('cliente');

        expect(Receipt::query()->count())->toBe(0);
    });
});

it('keeps the superadmin out of Soportes with SDC selected', function () {
    $this->fakes->currentCompany->switchTo(CompanyCode::SDC);

    $this->actingAs(SoportesUsers::create(Role::SuperAdmin))->get('/soportes')->assertNotFound();
});
