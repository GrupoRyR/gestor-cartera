<?php

// Upcoming weekly collection sends («Próximos envíos») and their cancellation.
return [

    'titulo' => 'Próximos envíos',
    'descripcion' => 'El cobro semanal de los próximos 14 días.',
    'tabla' => 'Próximos envíos del cobro semanal',
    'vacio' => 'No hay envíos del cobro semanal en los próximos 14 días.',
    'columnas' => [
        'fecha' => 'Fecha',
        'empresa' => 'Empresa',
        'estado' => 'Estado',
        'detalle' => 'Detalle',
    ],
    'estados' => [
        'programado' => 'Programado',
        'cancelado' => 'Cancelado',
    ],
    'cancelado_por' => ':persona lo canceló el :fecha: :motivo',
    'alguien' => 'Alguien',

    'errores' => [
        'sin_motivo' => 'Escribe por qué cancelas el envío.',
        'empezo' => 'Ese envío ya empezó; no se puede cancelar.',
        'paso' => 'La hora de ese envío ya pasó.',
        'no_guardado' => 'No se pudo guardar el cambio. Inténtalo de nuevo; el envío sigue como estaba.',
        'ya_cancelado' => 'Ese envío ya está cancelado.',
        'no_cancelado' => 'Ese envío no está cancelado.',
    ],

];
