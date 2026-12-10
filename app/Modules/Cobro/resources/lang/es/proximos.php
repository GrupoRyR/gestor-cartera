<?php

// Upcoming weekly collection sends («Próximos envíos») and their cancellation.
return [

    'titulo' => 'Próximos envíos',
    'descripcion' => 'El cobro semanal de los próximos 14 días. Puedes cancelar el envío de un día, y reanudarlo, hasta :minutos minutos antes de su hora.',
    'tabla' => 'Próximos envíos del cobro semanal',
    'vacio' => 'No hay envíos del cobro semanal en los próximos 14 días.',
    'columnas' => [
        'fecha' => 'Fecha',
        'empresa' => 'Empresa',
        'estado' => 'Estado',
        'detalle' => 'Detalle',
        'acciones' => 'Acciones',
    ],
    'estados' => [
        'programado' => 'Programado',
        'cancelado' => 'Cancelado',
    ],
    'cancelado_por' => ':persona lo canceló el :fecha: :motivo',
    'alguien' => 'Alguien',
    'cancelar' => [
        'boton' => 'Cancelar envío',
        'de' => 'de :empresa del :fecha',
        'titulo' => 'Cancelar el cobro semanal',
        'texto' => 'No se enviará el cobro semanal de :empresa del :fecha. Puedes reanudarlo antes de esa hora.',
        'motivo' => 'Motivo',
        'motivo_ayuda' => 'Queda en la bitácora y en esta lista.',
        'volver' => 'Volver',
        'confirmar' => 'Cancelar envío',
    ],
    'reanudar' => 'Reanudar',
    'cerrado' => [
        'cancelar' => 'Ya no se puede cancelar: faltan menos de :minutos minutos.',
        'reanudar' => 'Ya no se puede reanudar: faltan menos de :minutos minutos.',
    ],
    'mensajes' => [
        'cancelado' => 'Cancelaste el cobro semanal de :empresa del :fecha.',
        'reanudado' => 'Reanudaste el cobro semanal de :empresa del :fecha.',
    ],

    'errores' => [
        'no_disponible' => 'Ese envío no está entre los próximos 14 días de tus empresas.',
        'sin_motivo' => 'Escribe por qué cancelas el envío.',
        'empezo' => 'Ese envío ya empezó; no se puede cancelar.',
        'paso' => 'La hora de ese envío ya pasó.',
        'cierra' => 'Ya no se puede cancelar ni reanudar: faltan menos de :minutos minutos para el envío.',
        'no_guardado' => 'No se pudo guardar el cambio. Inténtalo de nuevo; el envío sigue como estaba.',
        'ya_cancelado' => 'Ese envío ya está cancelado.',
        'no_cancelado' => 'Ese envío no está cancelado.',
    ],

];
