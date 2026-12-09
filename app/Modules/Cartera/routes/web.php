<?php

// Cartera web routes. CarteraServiceProvider adds the "web" middleware,
// the /cartera URL prefix and the "cartera." route-name prefix:
// Route::get('/', ...)->name('tablero') is GET /cartera named cartera.tablero.

use App\Modules\Cartera\Http\Controllers\AssignManagerController;
use App\Modules\Cartera\Http\Controllers\CallController;
use App\Modules\Cartera\Http\Controllers\ClientFileController;
use App\Modules\Cartera\Http\Controllers\ClientFileExportController;
use App\Modules\Cartera\Http\Controllers\ClientListController;
use App\Modules\Cartera\Http\Controllers\ClientListExportController;
use App\Modules\Cartera\Http\Controllers\CommitmentController;
use App\Modules\Cartera\Http\Controllers\CommitmentInboxController;
use App\Modules\Cartera\Http\Controllers\DashboardController;
use App\Modules\Cartera\Http\Controllers\KanbanController;
use App\Modules\Cartera\Http\Controllers\MoveClientController;
use App\Modules\Cartera\Http\Controllers\StoreManagementController;
use Illuminate\Support\Facades\Route;

// Portfolio manager and analyst (cartera.view); writing and exporting add
// their own permission on the routes that need it.
Route::middleware(['auth', 'can:cartera.view'])->group(function () {
    Route::get('/', DashboardController::class)->name('tablero');
    Route::get('clientes', ClientListController::class)->name('clientes.index');
    Route::get('clientes/{client}', ClientFileController::class)->whereNumber('client')->name('clientes.show');
    Route::get('kanban', KanbanController::class)->name('kanban');

    // Changing a status is for those with core.clients.change_status (Core's
    // permission); the board page and the client file both post here.
    Route::post('clientes/{client}/estado', MoveClientController::class)
        ->whereNumber('client')
        ->middleware('can:core.clients.change_status')
        ->name('clientes.estado');

    // The manager ("gestor") of clients, in bulk from the list or one by one
    // from the client file: Core's core.clients.assign permission.
    Route::middleware('can:core.clients.assign')->controller(AssignManagerController::class)->group(function () {
        Route::post('clientes/gestor', 'bulk')->name('clientes.asignar');
        Route::post('clientes/{client}/gestor', 'single')->whereNumber('client')->name('clientes.gestor');
    });

    // Notes and discounts offered: cartera.manage.
    Route::post('clientes/{client}/gestiones', StoreManagementController::class)
        ->whereNumber('client')
        ->middleware('can:cartera.manage')
        ->name('gestiones.store');

    // Calls to the client, with their invoices and follow-up: cartera.manage.
    Route::post('clientes/{client}/llamadas', CallController::class)
        ->whereNumber('client')
        ->middleware('can:cartera.manage')
        ->name('llamadas.store');

    // Excel exports of the client list and of one client file: cartera.export,
    // 10 a minute per user (cartera-exports, CarteraServiceProvider).
    Route::middleware(['can:cartera.export', 'throttle:cartera-exports'])->group(function () {
        Route::get('clientes/exportar', ClientListExportController::class)->name('clientes.exportar');
        Route::get('clientes/{client}/exportar', ClientFileExportController::class)->whereNumber('client')->name('clientes.exportar-ficha');
    });

    Route::get('compromisos', CommitmentInboxController::class)->name('compromisos.index');

    // Writing commitments is the analyst's and the manager's
    // (cartera.commitments.write), and
    // only for SDC clients: CompromisoService refuses the rest with a 403.
    Route::middleware('can:cartera.commitments.write')->controller(CommitmentController::class)->group(function () {
        Route::post('clientes/{client}/compromisos', 'store')->whereNumber('client')->name('compromisos.store');
        Route::put('compromisos/{commitment}', 'update')->whereNumber('commitment')->name('compromisos.update');
        Route::post('compromisos/{commitment}/anular', 'cancel')->whereNumber('commitment')->name('compromisos.anular');
    });

    // The analyst and the manager mark any commitment fulfilled, partially
    // paid or broken, in both companies (cartera.commitments.status).
    Route::middleware('can:cartera.commitments.status')->controller(CommitmentController::class)->group(function () {
        Route::post('compromisos/{commitment}/cumplir', 'fulfil')->whereNumber('commitment')->name('compromisos.cumplir');
        Route::post('compromisos/{commitment}/abonar', 'partiallyPay')->whereNumber('commitment')->name('compromisos.abonar');
        Route::post('compromisos/{commitment}/incumplir', 'breakOff')->whereNumber('commitment')->name('compromisos.incumplir');
    });
});
