<?php

// Replies and bounces read from the company inboxes.
return [

    'titulo' => 'Respuestas de clientes',
    'descripcion' => 'Lo que los clientes responden a los correos de cobro y los correos que rebotaron. Márcalos como leídos cuando los gestiones.',

    'filtros' => [
        'etiqueta' => 'Mostrar mensajes',
        'pendientes' => 'Pendientes',
        'leidas' => 'Leídas',
        'todas' => 'Todas',
    ],

    'tabla' => 'Mensajes recibidos',
    'columnas' => [
        'mensaje' => 'Mensaje',
        'cliente' => 'Cliente',
        'empresa' => 'Empresa',
        'recibido' => 'Recibido',
        'estado' => 'Estado',
        'acciones' => 'Acciones',
    ],
    'sin_cliente' => 'Sin cliente identificado',
    'sin_asunto' => '(sin asunto)',
    'rebote' => 'Rebote',
    'pendiente' => 'Pendiente',
    'leida' => 'Leída',
    'ver' => 'Ver',
    'ver_de' => 'el mensaje de :remitente',

    'acciones' => [
        'marcar_leidas' => 'Marcar como leídas',
        'marcar_pendientes' => 'Marcar como pendientes',
        'marcar_leida' => 'Marcar como leída',
        'marcar_pendiente' => 'Marcar como pendiente',
        'volver' => 'Volver a las respuestas',
        'ficha' => 'Ver ficha del cliente',
    ],

    'vacio' => [
        'pendientes' => [
            'titulo' => 'No tienes respuestas pendientes',
            'detalle' => 'Cuando un cliente responda un correo de cobro, aparecerá aquí.',
        ],
        'otros' => [
            'titulo' => 'No hay mensajes para mostrar',
            'detalle' => 'Prueba con otro filtro.',
        ],
    ],

    'detalle' => [
        'contexto' => 'Respuesta de cliente',
        'de' => 'De',
        'cliente' => 'Cliente',
        'recibido' => 'Recibido',
        'responde_a' => 'Responde a',
        'responde_a_detalle' => ':asunto, enviado el :fecha',
        'motivo_rebote' => 'Motivo del rebote',
        'correo_rebotado' => 'Correo que rebotó',
        'texto' => 'Texto del mensaje',
        'leida_por' => 'Leída por :nombre el :fecha',
        'sin_texto' => 'El mensaje no tiene texto.',
    ],

    'outlook' => [
        'abrir' => 'Abrir en Outlook',
        'abrir_de' => 'el mensaje de :remitente',
        'no_esta' => 'Este correo ya no está en el buzón de la empresa: puede que lo hayan borrado.',
        'fallo' => 'No pudimos abrir el correo en Outlook. Intenta de nuevo en unos minutos.',
    ],

    'responder' => [
        'enlace' => 'Responder',
        'enlace_de' => 'a :remitente',
        'titulo' => 'Responder desde la app',
        'descripcion' => 'Sale desde el buzón de la empresa, en el mismo hilo, con el mensaje del cliente citado debajo.',
        'texto' => 'Tu respuesta',
        'ayuda' => 'Escribe el saludo y el texto. La firma de cartera de la empresa se agrega sola al final.',
        'enviar' => 'Enviar respuesta',
        'falta_texto' => 'Escribe tu respuesta.',
        'fallo' => 'No pudimos enviar tu respuesta. Intenta de nuevo en unos minutos.',
        'enviada' => 'Le respondiste a :correos.',
        'bitacora' => 'Respuesta enviada a :correos por :nombre',
    ],

    'mensajes' => [
        'marca_uno' => 'Marca al menos un mensaje.',
        'leidas' => '{0} No se marcó ningún mensaje.|{1} Marcaste 1 mensaje como leído.|[2,*] Marcaste :total mensajes como leídos.',
        'pendientes' => '{0} No se marcó ningún mensaje.|{1} Marcaste 1 mensaje como pendiente.|[2,*] Marcaste :total mensajes como pendientes.',
    ],

    'bitacora' => [
        'respuesta' => 'Respuesta por correo de :remitente',
        'rebote' => 'Rebote del correo de cobro a :correo',
    ],

    'consola' => [
        'sin_graph' => ':empresa: Microsoft Graph no está configurado (GRAPH_TENANT_ID, GRAPH_CLIENT_ID y GRAPH_CLIENT_SECRET, o GRAPH_:codigo_TENANT_ID, GRAPH_:codigo_CLIENT_ID y GRAPH_:codigo_CLIENT_SECRET): no se lee su buzón.',
        'sin_graph_propia' => ':empresa: Microsoft Graph no está configurado (GRAPH_:codigo_TENANT_ID, GRAPH_:codigo_CLIENT_ID y GRAPH_:codigo_CLIENT_SECRET): no se lee su buzón.',
        'sincronizado' => ':empresa: :nuevos mensajes nuevos.',
        'fallo' => ':empresa: no se pudo leer el buzón. Revisa el registro de errores.',
    ],

    // cobro:reclasificar-rebotes.
    'reclasificar' => [
        'hecho' => 'Rebotes nuevos: :cambios de :revisados mensajes revisados.',
        'prueba' => 'Prueba: se marcarían :cambios de :revisados mensajes revisados; no se cambió nada.',
        'fecha_invalida' => 'La fecha de --desde debe ser AAAA-MM-DD, por ejemplo 2026-11-01.',
    ],

];
