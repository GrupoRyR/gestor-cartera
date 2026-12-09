<?php

use Illuminate\Support\Facades\Route;

// Comisiones web routes. ComisionesServiceProvider adds the "web" middleware,
// the /comisiones URL prefix and the "comisiones." route-name prefix:
// Route::get('/', ...)->name('index')
// becomes GET /comisiones named comisiones.index.
//
// Each area of the module keeps its routes in routes/web/<area>.php, so the
// screens of one area are added without touching another area's file. A
// missing file is skipped: the area is not built yet.
//
// Every page needs a company in view that uses commissions
// (core.companies.<CODE>.features): with SDC selected they answer 404.
Route::middleware(['auth', 'company.feature:comisiones'])->group(function () {
    foreach (['liquidacion', 'presupuesto', 'ajustes', 'parametros', 'informes', 'auditoria'] as $area) {
        if (is_file($file = __DIR__."/web/{$area}.php")) {
            require $file;
        }
    }
});
