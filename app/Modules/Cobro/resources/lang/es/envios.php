<?php

// Runs of collection mail: preview, test send, console and errors.
return [

    'ejemplo' => [
        'cliente' => 'CLIENTE DE EJEMPLO SAS',
        'unidad' => 'DISTRIBUCION',
        'asesor' => 'ASESOR DE EJEMPLO',
    ],

    // Exclusion reason of a client in legal collection, in the run report.
    'excluido_juridico' => 'Cliente en cobro jurídico',

    'vista' => [
        'descripcion' => [
            'cobro_semanal' => 'Así queda el próximo envío a los clientes con facturas vencidas. Revisa quién lo recibe, abre el correo de cada cliente y envíate una prueba.',
            'circularizacion' => 'Así queda la circularización del próximo cierre, en el formato de cada empresa. Revisa quién la recibe, abre el correo de cada cliente y envíate una prueba.',
        ],
        'empresas' => 'Empresas',
        'proximo' => 'Próximo envío',
        'proximo_detalle' => ':fecha a las :hora (hora de Colombia)',
        'proximo_boton' => 'Lista para revisar el :fecha; la envías tú con el botón',
        'proximo_sin_cierre' => 'Espera la foto del cierre del :cierre; cuando llegue, la revisas y la envías con el botón',
        'pausado' => 'Pausado mientras el envío esté en borrador',
        'corte' => 'Corte de la cartera: :fecha',
        'sin_cierre' => [
            'titulo' => 'Falta la foto del cierre',
            'detalle' => 'Todavía no llega la foto del cierre del :cierre: esta vista previa usa la última carga, del :corte. El envío la espera.',
        ],
        'a_enviar' => 'Recibirán el correo',
        'sin_correo' => 'Sin dirección de correo',
        'excluidos' => 'Excluidos',
        'valor' => 'Valor a cobrar',
        'borrador' => [
            'titulo' => 'Envío en borrador',
            'detalle' => 'Este envío no sale en su fecha programada mientras esté en borrador. Puedes revisarlo y enviarte una prueba.',
        ],
        'filtros' => 'Filtrar clientes del envío',
        'todos' => 'Todos',
        'tabla' => 'Clientes del próximo envío',
        'columnas' => [
            'cliente' => 'Cliente',
            'correos' => 'Se envía a',
            'facturas' => 'Facturas',
            'valor' => 'Valor',
            'estado' => 'Estado',
            'acciones' => 'Acciones',
        ],
        'con_copia' => 'Con copia a: :correos',
        'ver_correo' => 'Ver correo',
        'ver_correo_de' => 'de :cliente',
        'vacio' => [
            'titulo' => 'Nadie recibiría este envío',
            'detalle' => 'Ningún cliente de esta empresa tiene facturas para este correo en la última cartera.',
        ],
        'sin_empresas' => [
            'titulo' => 'Este envío no aplica a tus empresas',
            'detalle' => 'Por ahora solo se envía para las empresas configuradas.',
        ],
        'ultimos' => 'Envíos anteriores',
        'ver_informes' => 'Ver informes de envío',
    ],

    'prueba' => [
        'titulo' => 'Enviarme una prueba',
        'descripcion' => 'Te llega el correo de un cliente del envío, marcado como prueba. No se le envía nada al cliente.',
        'cliente' => 'Cliente de la prueba',
        'enviar' => 'Enviarme la prueba',
        'enviada' => 'Te enviamos la prueba a :correo.',
        'sin_correo_usuario' => 'Tu usuario no tiene correo para recibir la prueba.',
        'sin_datos' => 'Ese cliente ya no tiene facturas para este correo.',
        'fallo' => 'No se pudo enviar la prueba. Revisa la conexión con Microsoft 365 o inténtalo más tarde.',
    ],

    'ahora' => [
        'titulo' => 'Enviar circularización',
        'descripcion' => 'Revisa la vista previa y envía la circularización de este mes. Solo sale con este botón, una vez al mes.',
        'boton' => 'Enviar circularización',
        'confirmar' => [
            'titulo' => '¿Enviar la circularización?',
            'clientes' => '{1} Se envía ya a 1 cliente de :empresa, con la cartera al cierre del :corte.|[0,*] Se envía ya a :total clientes de :empresa, con la cartera al cierre del :corte.',
            'cancelar' => 'Cancelar',
            'enviar' => 'Sí, enviar',
        ],
        'motivo' => [
            'borrador' => 'La circularización está en borrador: no se envía a los clientes.',
            'iniciado' => 'La circularización de :mes de :empresa ya se envió o se está enviando.',
            'sin_cierre' => 'Todavía no llega la foto del cierre del :cierre.',
        ],
        'fallo' => 'No se pudo enviar la circularización. No salió ningún correo; inténtalo de nuevo.',
        'fallo_en_cola' => 'La circularización de :empresa quedó guardada, pero algo falló al ponerla en cola. Revisa el informe de entrega antes de volver a intentarlo.',
        'en_cola' => '{1} :empresa: circularización en cola para 1 cliente.|[0,*] :empresa: circularización en cola para :total clientes.',
    ],

    'revision' => [
        'pagadas' => [
            'titulo' => 'Pagadas hasta el cierre, aplicadas después de la foto',
            'descripcion' => 'Pagos de SAP con fecha hasta el cierre que se aplicaron después de la foto. Ya están descontados: estas facturas salen del correo o muestran lo que falta.',
            'vacio' => 'Ningún pago de SAP hasta el cierre quedó aplicado después de la foto.',
            'total' => 'Total descontado:',
        ],
        'soportes' => [
            'titulo' => 'Soportes hasta el cierre por revisar',
            'descripcion' => 'Soportes pendientes, o aplicados, a los que no les corresponde un pago de SAP descontado: el cliente sigue en la circularización y su factura sigue en el correo, o el soporte no tiene facturas. Un aplicado sale si se pagó en el mes del cierre o se aplicó después. Revisa cada uno antes de enviar.',
            'vacio' => 'No hay soportes hasta el cierre por revisar.',
            'total' => 'Total de los soportes:',
        ],
        'columnas' => [
            'factura' => 'Factura',
            'facturas' => 'Facturas del soporte',
            'pago' => 'Pago SAP',
            'fecha' => 'Fecha de pago',
            'descontado' => 'Descontado',
        ],
    ],

    'bitacora' => [
        'enviado' => 'Correo de :tipo enviado a :correos',
    ],

    'errores' => [
        'inesperado' => 'Error inesperado al preparar el correo. Revisa el registro de errores.',
        'no_aceptado' => 'Microsoft 365 no aceptó el correo.',
        'sin_configurar' => 'La conexión con Microsoft 365 no está configurada.',
        'sin_respuesta' => 'Microsoft 365 no respondió a tiempo.',
        'limite' => 'Microsoft 365 frenó el envío por demasiados correos por minuto.',
        'permisos' => 'Microsoft 365 no dio acceso al buzón de la empresa. Revisa los permisos de la aplicación.',
        'destinatario' => 'Microsoft 365 rechazó la dirección de correo del cliente.',
        'codigo' => 'Microsoft 365 no aceptó el correo (código :codigo).',
        'interrumpido' => 'El envío se interrumpió y no se sabe si salió. Revisa los elementos enviados del buzón.',
    ],

    'consola' => [
        'borrador' => ':tipo: el envío está en borrador, no se envía nada. Usa --aun-en-borrador para probar el motor.',
        'ya_existe' => ':empresa: el envío de :tipo de esta fecha ya se preparó; no se envía de nuevo.',
        'cancelado' => ':empresa: el envío de :tipo del :fecha está cancelado (:motivo); no se envía.',
        'iniciado' => ':empresa: :tipo en cola para :en_cola clientes; :sin_correo sin correo y :excluidos excluidos.',
        'empresa_invalida' => 'La empresa :empresa no tiene este envío. Empresas válidas: :validas.',
        'interrumpidos' => '{0} No hay envíos interrumpidos.|{1} Se cerró 1 envío interrumpido.|[2,*] Se cerraron :total envíos interrumpidos.',
    ],

];
