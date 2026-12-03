<?php

// Exclusion list: clients that receive no collection mail, one list per run.
return [

    'titulo' => 'Lista de exclusión',
    'descripcion' => 'Marca los clientes a los que no se les envía el cobro semanal, la circularización o ninguno de los dos. La exclusión puede vencer en una fecha.',

    'buscar' => [
        'etiqueta' => 'Buscar clientes',
        'campo' => 'Buscar por nombre o NIT',
        'todos' => 'Mostrar también clientes sin saldo vencido',
        'aplicar' => 'Buscar',
        'limpiar' => 'Limpiar',
    ],

    'clientes' => [
        'titulo' => 'Clientes',
        'descripcion' => 'Marca las casillas, elige de qué envío los excluyes, escribe el motivo y guarda. Si el cliente ya estaba excluido de ese envío, se actualizan el motivo y la fecha.',
        'tabla' => 'Clientes que puedes excluir',
        'columnas' => [
            'cliente' => 'Cliente',
            'empresa' => 'Empresa',
            'nit' => 'NIT',
            'vencido' => 'Vencido',
            'dias' => 'Días de mora',
            'estado' => 'En la lista',
        ],
        'excluido' => [
            'ambos' => 'Excluido de ambos envíos',
            'ambos_hasta' => 'Excluido de ambos envíos hasta el :fecha',
            'cobro_semanal' => 'Excluido del cobro semanal',
            'cobro_semanal_hasta' => 'Excluido del cobro semanal hasta el :fecha',
            'circularizacion' => 'Excluido de la circularización',
            'circularizacion_hasta' => 'Excluido de la circularización hasta el :fecha',
        ],
        'vacio' => [
            'titulo' => 'No hay clientes para mostrar',
            'detalle' => 'Prueba con otra búsqueda o muestra también los clientes sin saldo vencido.',
        ],
    ],

    'formulario' => [
        'envio' => 'Excluir de',
        'envios' => [
            'ambos' => 'Cobro semanal y circularización',
            'cobro_semanal' => 'Solo el cobro semanal',
            'circularizacion' => 'Solo la circularización',
        ],
        'motivo' => 'Motivo',
        'motivo_ayuda' => 'Por ejemplo: acuerdo de pago vigente, cliente en proceso jurídico.',
        'vence' => 'La exclusión vence el',
        'vence_ayuda' => 'Opcional. Después de esta fecha el cliente vuelve a recibir el cobro.',
        'guardar' => 'Excluir clientes marcados',
    ],

    'excluidos' => [
        'titulo' => 'Clientes excluidos',
        'descripcion' => 'Marca las exclusiones que ya no aplican y quítalas: el cliente vuelve a recibir ese envío.',
        'tabla' => 'Clientes en la lista de exclusión',
        'filtro' => [
            'etiqueta' => 'Filtrar por envío',
            'campo' => 'Envío',
            'todos' => 'Todos los envíos',
            'aplicar' => 'Filtrar',
        ],
        'columnas' => [
            'cliente' => 'Cliente',
            'empresa' => 'Empresa',
            'envio' => 'Envío',
            'motivo' => 'Motivo',
            'vence' => 'Vence',
            'por' => 'Excluido por',
            'desde' => 'Desde',
        ],
        'sin_vencimiento' => 'Sin fecha',
        'vencida' => 'Vencida',
        'quitar' => 'Quitar de la lista',
        'vacio' => [
            'titulo' => 'Aún no hay clientes excluidos',
            'detalle' => 'Todos los clientes con saldo vencido reciben el cobro.',
        ],
    ],

    'mensajes' => [
        'excluidos' => '{1} Excluiste 1 cliente del cobro.|[2,*] Excluiste :total clientes del cobro.',
        'quitados' => '{0} No se quitó ninguna exclusión.|{1} Quitaste 1 exclusión de la lista.|[2,*] Quitaste :total exclusiones de la lista.',
        'sin_clientes' => 'Ninguno de los clientes marcados está a tu alcance.',
    ],

    'validacion' => [
        'clientes' => 'clientes',
        'envio' => 'envío',
        'motivo' => 'motivo',
        'vence' => 'fecha de vencimiento',
        'exclusiones' => 'clientes excluidos',
        'marca_uno' => 'Marca al menos un cliente.',
    ],

];
