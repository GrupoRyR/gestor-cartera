<?php

use App\Modules\Soportes\Application\Upload\NewReceipt;
use App\Modules\Soportes\Application\Upload\UploadReceipt;
use App\Modules\Soportes\Database\Seeders\SoportesPermissionSeeder;
use App\Modules\Soportes\Domain\ReceiptStatus;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use App\Modules\Soportes\Infrastructure\Models\ReceiptFile;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\ContractFakes;
use Tests\Modules\Soportes\Support\OverdueClient;
use Tests\Modules\Soportes\Support\SoportesUsers;

/*
 * A receipt that may duplicate another is marked, never refused: the same
 * file (sha256), or the same company, client, amount and payment date, in a
 * receipt that is not rejected.
 */
beforeEach(function () {
    $this->seed(SoportesPermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    $this->fakes = ContractFakes::install($this->app);
    Storage::fake('local');
    $this->client = OverdueClient::add($this->fakes->cartera, advisorCode: 10);
    $this->advisor = SoportesUsers::advisor();
});

/**
 * A small PDF whose bytes depend only on $tag: the same tag is the same file.
 */
function duplicatePdf(string $tag): UploadedFile
{
    return UploadedFile::fake()->createWithContent('comprobante.pdf', "%PDF-1.4
% {$tag}
%%EOF
");
}

/**
 * Uploads a receipt of the test client with the PDF of $file.
 */
function duplicateUpload(string $amount = '1250000.50', string $paidAt = '2026-11-18', string $file = 'a'): Receipt
{
    return app(UploadReceipt::class)->handle(new NewReceipt(
        clientId: test()->client->id,
        documentNumbers: ['FV-1001'],
        amount: $amount,
        paidAt: CarbonImmutable::parse($paidAt),
        files: [duplicatePdf($file)],
    ), test()->advisor);
}

describe('marking on upload', function () {
    it('stores the sha256 of each file', function () {
        $file = duplicatePdf('a');
        $expected = hash_file('sha256', $file->getPathname());

        $receipt = app(UploadReceipt::class)->handle(new NewReceipt(
            clientId: $this->client->id,
            documentNumbers: ['FV-1001'],
            amount: '1000',
            paidAt: CarbonImmutable::parse('2026-11-18'),
            files: [$file],
        ), $this->advisor);

        expect(ReceiptFile::query()->where('soporte_id', $receipt->id)->value('sha256'))->toBe($expected);
    });

    it('marks a second upload of the same file, whatever its data', function () {
        $first = duplicateUpload(amount: '1000');
        $second = duplicateUpload(amount: '2000', paidAt: '2026-11-17');

        expect($first->fresh()->possible_duplicate_of)->toBeNull()
            ->and($second->fresh()->possible_duplicate_of)->toBe($first->id)
            ->and($second->fresh()->status)->toBe(ReceiptStatus::Pending);
    });

    it('marks the same client, amount and payment date with another file, against the earliest receipt', function () {
        $first = duplicateUpload(file: 'a');
        duplicateUpload(file: 'b');
        $third = duplicateUpload(amount: '1250000.5', file: 'c');

        expect($third->fresh()->possible_duplicate_of)->toBe($first->id);
    });

    it('leaves a receipt unmarked when only the date or the amount matches, or the match was rejected', function () {
        $rejected = duplicateUpload(file: 'a');
        $rejected->forceFill(['status' => ReceiptStatus::Rejected, 'rejection_reason' => 'Ilegible.'])->save();

        $sameData = duplicateUpload(file: 'b');
        $otherDate = duplicateUpload(paidAt: '2026-11-17', file: 'c');
        $otherAmount = duplicateUpload(amount: '999', file: 'd');

        expect($sameData->fresh()->possible_duplicate_of)->toBeNull()
            ->and($otherDate->fresh()->possible_duplicate_of)->toBeNull()
            ->and($otherAmount->fresh()->possible_duplicate_of)->toBeNull();
    });

    it('never matches by file a receipt uploaded before files had a hash, but still by its data', function () {
        $legacy = Receipt::factory()->forClient($this->fakes->cartera->client($this->client->id)->summary)
            ->create(['amount' => '1250000.50', 'paid_at' => '2026-11-18']);
        ReceiptFile::query()->create(['soporte_id' => $legacy->id, 'path' => 'soportes/SGX/2026/11/viejo.pdf', 'original_name' => 'viejo.pdf', 'mime' => 'application/pdf', 'size' => 10]);

        $otherData = duplicateUpload(amount: '1000');
        $sameData = duplicateUpload(file: 'b');

        expect(ReceiptFile::query()->where('soporte_id', $legacy->id)->value('sha256'))->toBeNull()
            ->and($otherData->fresh()->possible_duplicate_of)->toBeNull()
            ->and($sameData->fresh()->possible_duplicate_of)->toBe($legacy->id);
    });

    it('matches the payment date whatever time of day the new receipt carries', function () {
        $first = duplicateUpload(file: 'a');
        $second = duplicateUpload(paidAt: '2026-11-18 15:30:00', file: 'b');

        expect($second->fresh()->possible_duplicate_of)->toBe($first->id);
    });
});

describe('the mark on screen', function () {
    beforeEach(function () {
        $this->original = duplicateUpload(file: 'a');
        $this->duplicate = duplicateUpload(file: 'b');
    });

    it('shows reviewers the mark in the inbox, and not advisors', function () {
        $mark = "Posible duplicado de #{$this->original->id}";

        $this->actingAs(SoportesUsers::analyst())->get('/soportes')->assertOk()->assertSee($mark);
        $this->actingAs($this->advisor)->get('/soportes')->assertOk()->assertDontSee('Posible duplicado');
    });

    it('shows reviewers the mark on the detail, with a link to the original and a one-step reject', function () {
        $html = $this->actingAs(SoportesUsers::analyst())->get("/soportes/{$this->duplicate->id}")->assertOk()->getContent();

        expect($html)->toContain("Posible duplicado de #{$this->original->id}")
            ->and($html)->toContain('href="'.route('soportes.show', $this->original).'"')
            ->and($html)->toMatch('/<input type="hidden" name="motivo" value="Duplicado de #'.$this->original->id.'">/')
            ->and($html)->toContain('Rechazar por duplicado');

        $original = $this->actingAs(SoportesUsers::analyst())->get("/soportes/{$this->original->id}")->getContent();

        expect($original)->not->toContain('Posible duplicado')
            ->and($original)->not->toContain('Rechazar por duplicado');
    });

    it('drops the mark once the original is rejected, so a valid receipt is not rejected as its duplicate', function () {
        $this->original->forceFill(['status' => ReceiptStatus::Rejected, 'rejection_reason' => 'Ilegible.'])->save();
        $analyst = SoportesUsers::analyst();

        $this->actingAs($analyst)->get('/soportes')->assertOk()->assertDontSee('Posible duplicado');

        $html = $this->actingAs($analyst)->get("/soportes/{$this->duplicate->id}")->assertOk()->getContent();

        expect($html)->not->toContain('Posible duplicado')
            ->and($html)->not->toContain('Rechazar por duplicado');
    });

    it('asks to confirm the duplicate reject in a dialog placed after the apply form', function () {
        $html = $this->actingAs(SoportesUsers::analyst())->get("/soportes/{$this->duplicate->id}")->assertOk()->getContent();

        expect($html)->toContain('data-modal-open="rechazar-duplicado"')
            ->and($html)->toMatch('/<dialog[^>]*id="rechazar-duplicado"/')
            ->and($html)->toContain("¿Rechazas este soporte como duplicado de #{$this->original->id}?")
            ->and($html)->toContain('<form id="rechazar-duplicado-form"')
            ->and($html)->toMatch('/<button[^>]*form="rechazar-duplicado-form"[^>]*type="submit"|<button[^>]*type="submit"[^>]*form="rechazar-duplicado-form"/')
            ->and(strpos($html, 'Marcar aplicado'))->toBeLessThan(strpos($html, 'data-modal-open="rechazar-duplicado"'));
    });

    it('points the mark to the next earlier match still standing once the original is rejected', function () {
        $third = duplicateUpload(file: 'c');
        $this->original->forceFill(['status' => ReceiptStatus::Rejected, 'rejection_reason' => 'Ilegible.'])->save();
        $analyst = SoportesUsers::analyst();

        expect($third->possible_duplicate_of)->toBe($this->original->id);

        $this->actingAs($analyst)->get('/soportes')->assertOk()
            ->assertSee("Posible duplicado de #{$this->duplicate->id}")
            ->assertDontSee("Posible duplicado de #{$this->original->id}");

        $html = $this->actingAs($analyst)->get("/soportes/{$third->id}")->assertOk()->getContent();

        expect($html)->toContain("Posible duplicado de #{$this->duplicate->id}")
            ->and($html)->toContain('value="Duplicado de #'.$this->duplicate->id.'"');
    });

    it('finds the standing matches of the whole inbox page in a fixed number of queries', function () {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs(SoportesUsers::analyst())->get('/soportes')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        duplicateUpload(file: 'c');
        $this->original->forceFill(['status' => ReceiptStatus::Rejected, 'rejection_reason' => 'Ilegible.'])->save();
        $queries(); // Warm-up: the first request also loads the permission cache.
        $few = $queries();

        // More receipts whose original is rejected, as if uploaded before.
        foreach (['d', 'e', 'f'] as $file) {
            duplicateUpload(file: $file)->forceFill(['possible_duplicate_of' => $this->original->id])->save();
        }

        expect(Receipt::query()->where('possible_duplicate_of', $this->original->id)->count())->toBe(5)
            ->and($queries())->toBe($few);
    });

    it('rejects the duplicate with the reason Duplicado once confirmed', function () {
        $this->actingAs(SoportesUsers::analyst())
            ->from(route('soportes.show', $this->duplicate))
            ->patch(route('soportes.reject', $this->duplicate), ['motivo' => "Duplicado de #{$this->original->id}"])
            ->assertRedirect(route('soportes.show', $this->duplicate));

        $rejected = $this->duplicate->fresh();

        expect($rejected->status)->toBe(ReceiptStatus::Rejected)
            ->and($rejected->rejection_reason)->toBe("Duplicado de #{$this->original->id}");
    });

    it('gives the advisor no mark and no reject, and refuses their reject', function () {
        $html = $this->actingAs($this->advisor)->get("/soportes/{$this->duplicate->id}")->assertOk()->getContent();

        expect($html)->not->toContain('Posible duplicado')
            ->and($html)->not->toContain('Rechazar por duplicado');

        $this->actingAs($this->advisor)
            ->patch(route('soportes.reject', $this->duplicate), ['motivo' => 'Duplicado'])
            ->assertForbidden();

        expect($this->duplicate->fresh()->status)->toBe(ReceiptStatus::Pending);
    });
});
