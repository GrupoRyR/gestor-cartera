# Cobro

Correo de cobro por Microsoft Graph desde el buzón de cada empresa: cobro semanal de facturas vencidas (4.1), circularización mensual al cierre (4.2), lista de exclusión, plantilla editable, informe de entrega y bandeja de respuestas. Implementa los contratos `MailSender` y `MailboxReader` (`docs/arquitectura.md` §6.10 y §6.11).

## Pantallas

| Ruta | Nombre | Permiso | Qué hace |
|---|---|---|---|
| `GET /cobro/semanal` | `cobro.semanal.show` | `cobro.view` | Vista previa del próximo envío: quién lo recibe, quién no tiene correo, quién está excluido y cuándo sale. |
| `GET /cobro/semanal/{empresa}/correo/{cliente}` | `cobro.semanal.correo` | `cobro.view` | El correo de un cliente tal como saldría. |
| `POST /cobro/semanal/{empresa}/prueba` | `cobro.semanal.prueba` | `cobro.manage` | Envía el correo de un cliente, marcado como prueba, solo al usuario. |
| `GET /cobro/circularizacion` (y las mismas subrutas) | `cobro.circularizacion.*` | igual | Lo mismo para la circularización. |
| `POST /cobro/circularizacion/{empresa}/enviar-ahora` | `cobro.circularizacion.enviar-ahora` | `cobro.manage` | Envía la circularización del mes de la empresa, el único camino por el que sale (ver «Enviar circularización»). |
| `GET /cobro/respuestas` | `cobro.respuestas.index` | `cobro.replies` | Respuestas y rebotes, pendientes o leídos; se marcan con casillas. |
| `GET /cobro/respuestas/{mensaje}/outlook` | `cobro.respuestas.outlook` | `cobro.replies` | Abre el mensaje en Outlook en la web (ver «Abrir en Outlook»). |
| `POST /cobro/respuestas/{mensaje}/responder` | `cobro.respuestas.reply` | `cobro.replies` | Responde al cliente desde el buzón de la empresa (ver «Responder desde la app»). |
| `GET /cobro/lotes` | `cobro.lotes.index` | `cobro.view` | Informes de envío: enviados, rebotados, sin correo, excluidos y no enviados. Arriba, la última lectura de cada buzón (`cobro_mailbox_cursors`): un aviso si la última falló, con el error, o si no se lee desde hace más de una hora. Debajo, «Próximos envíos»: el cobro semanal de los próximos 14 días de las empresas a la vista, cada uno con «Cancelar envío» (pide el motivo y confirma) o, si está cancelado, quién, cuándo y por qué, con «Reanudar». No sale con el filtro de circularización. |
| `POST /cobro/lotes/proximos/cancelar` y `/reanudar` | `cobro.lotes.proximos.cancel` y `.resume` | `cobro.runs.cancel` | Cancela o reanuda un envío de «Próximos envíos» (empresa, fecha y, para cancelar, motivo). Solo acepta un envío de la lista: de una empresa a la vista, de los próximos 14 días y que no haya empezado. |
| `GET /cobro/lotes/{run}` | `cobro.lotes.show` | `cobro.view` | Un envío cliente por cliente, con el motivo del rebote leído del buzón. |
| `GET /cobro/informe` | `cobro.informe.index` | `cobro.view` | Informe de cobro: cada correo del cobro semanal y de la circularización, filtrable, con sus cifras (ver «Informe de cobro»). |
| `GET /cobro/informe/exportar` | `cobro.informe.export` | `cobro.export` | El informe de cobro en Excel, con los mismos filtros y sin páginas; 10 por minuto por usuario. |
| `GET /cobro/exclusiones` | `cobro.exclusiones.index` | `cobro.manage` | Lista de exclusión con casillas, motivo y fecha de vencimiento opcional. |
| `GET /cobro/plantillas` | `cobro.plantillas.edit` | `cobro.manage` | Asunto y textos del cobro semanal por empresa, con datos como `{cliente}`. |
| `GET /cobro/copias` | `cobro.copias.edit` | `cobro.manage` | Copias (CC) del cobro semanal y de la circularización por empresa: correos fijos, el asesor del cliente y los gerentes de cada grupo de SAP. |
| `GET /cobro/firma` | `cobro.firma.edit` | `cobro.manage` | Quién firma los correos de cada empresa: nombre, cargo, móvil y extensión del PBX (ver «Firma del correo»). |

Permisos (`CobroPermissionSeeder`): `cobro.view` y `cobro.export` para administrador, gerente y analista de cartera; `cobro.manage` y `cobro.replies` para gerente y analista. `cobro.runs.cancel` (cancelar o reanudar el cobro semanal de un día) para administrador, gerente y analista de cartera; nunca para tesorería ni asesores. El despliegue (`deploy/deploy.sh`) corre `db:seed --force`, que crea los permisos nuevos y deja los que ya existen.

## Informe de cobro

`/cobro/informe` lista, del más reciente al más antiguo, cada cliente de los envíos del cobro semanal y de la circularización de las empresas de la vista, 25 por página. Las fechas son las del día en que salió de verdad cada envío (`cobro_runs.started_at`), en Bogotá; sin fechas cubre los últimos 30 días hasta hoy, y con solo `desde`, hasta hoy (o solo ese día si `desde` es posterior a hoy). Filtros (en la URL, validados por `MailReportRequest`): `desde`, `hasta`, `empresa`, `cliente` (código, nombre o NIT), `asesor` (`SGX:12`: el código de SAP es por empresa), `tipo`, `estado` y `respondio` (`si` o `no`, entre los correos que llegaron al buzón).

- **Cifras**, sobre todo lo filtrado y no solo la página: correos enviados (`enviado` + `rebotado`, como en Gerencia), fallidos, rebotados, clientes alcanzados (distintos entre los enviados), respuestas (clientes enviados con al menos un mensaje que no es rebote unido a su envío, por su id o por su `Message-ID`: `Infrastructure/Reports/ItemReplies`, la misma regla de `DatabaseMailRunResults`), tasa de respuesta y la mediana entre el envío y la primera respuesta (en horas por debajo de 48 h, si no en días).
- **Respuestas que envió el equipo:** los correos de categoría `respuesta` (`ReplySender`) enviados en esas fechas y empresas; los demás filtros no aplican.
- **Asesor:** Cobro no lo guarda. El filtro pide a `CarteraRepository::allClients()` los clientes de ese asesor y esa empresa una sola vez por consulta, y la columna muestra el asesor actual de cada cliente de la página (`client()`), o «—» si Core no lo conoce.
- **Excel** («Descargar Excel», solo con `cobro.export`): `/cobro/informe/exportar`, con los filtros de la página, baja todos los correos filtrados y no solo la página, del envío más reciente al más antiguo: fecha del envío, empresa, envío, código, cliente, NIT, asesor, resultado, valor, facturas, enviado, primera respuesta, horas hasta la primera respuesta y detalle (motivo del rebote, del fallo o de la exclusión). Las fechas van en hora de Bogotá y el texto siempre como texto, nunca como fórmula. Lee los correos de 500 en 500 por id (`MailReport::allItems()`) y el asesor con una sola pasada de `allClients()` por empresa, no con un `client()` por fila. Cada descarga queda en la auditoría (`cobro.mail_report.exported`, con las filas y los filtros) y el limitador `cobro-exports` permite 10 por minuto por usuario.

## Tareas programadas y colas

| Comando | Cuándo (hora de Colombia) | Qué hace |
|---|---|---|
| `cobro:sincronizar-buzones` | Cada 5 minutos | Lee con una consulta delta de Graph los correos nuevos de la bandeja de entrada de cada buzón y guarda solo los que se unen a un envío, con su envío y su cliente; registra la respuesta en la bitácora. Lo demás no se guarda (ver «Cómo se unen las respuestas»). «N mensajes nuevos» cuenta solo los guardados. Una empresa sin credencial de Graph que pueda usar se salta sin que el comando falle: avisa en la consola en cada ejecución y en el registro como mucho una vez al día; la otra se sigue leyendo. Con credencial, un error de Graph sí hace fallar el comando. |
| `cobro:cobro-semanal` | Según cada empresa (`cobro.weekly.schedules`): Segurex martes y viernes 17:00; Derivados martes y jueves 17:00, una hora después de la carga del robot de las 16:00 | Para cada empresa de `cobro.weekly.companies` (Segurex y Derivados), cada una con su plantilla y sus copias: prepara el envío y pone en cola un trabajo `SendRunItem` por cliente. El programador tiene una tarea por empresa de la lista (`--empresa=SGX`), con sus días y su hora; una empresa fuera de la lista no tiene tarea aunque tenga horario. Correrlo de nuevo el mismo día no envía nada. No hay paso de aprobación: sale a la hora programada. La vista previa (`/cobro/semanal`) muestra el próximo envío de la empresa elegida. |
| `cobro:circularizacion-lista` | Todos los días a las 09:00 | No envía correos. Cada día resuelve los avisos de meses anteriores de cada empresa. Desde el quinto día hábil del mes (`cobro.circularizacion.business_day`), a cada empresa de `cobro.circularizacion.companies` cuya foto del cierre del mes anterior ya llegó y cuya circularización del mes no ha salido, le avisa por la campana a quien tenga `cobro.manage` y la empresa asignada que la circularización está lista para revisar. Avisa una vez al mes por empresa; no avisa mientras el formato esté en borrador. Si la foto no ha llegado, lo deja en el registro y vuelve a intentar al día siguiente. |
| `cobro:circularizacion` | A mano, solo para emergencias | No está programado: la circularización sale con el botón «Enviar circularización». Envía de verdad la circularización del mes con la foto del cierre del mes anterior (ver «Circularización»); `--empresa=SGX` limita las empresas, `--con-corte-actual` la envía con la última carga cuando la foto no va a llegar y `--aun-en-borrador` permite probar el motor con un formato en borrador. Usa el mismo envío del mes que el botón, así que nunca sale dos veces. |
| `cobro:cerrar-envios-interrumpidos` | Cada 10 minutos | Marca «No se pudo enviar» a los clientes que un proceso interrumpido dejó «enviando» más de 30 minutos, para que el envío se cierre y el informe lo muestre. |
| `cobro:diagnosticar-rebote` | A mano | Muestra cómo la regla de rebotes clasifica un mensaje del buzón, sin guardar nada (ver «Qué cuenta como rebote»). |
| `cobro:reclasificar-rebotes {--desde=} {--dry-run}` | A mano | Vuelve rebotes los informes de entrega guardados como respuestas, solo con lo guardado y con reglas estrictas (ver «Qué cuenta como rebote»). |

**Derivados entra al cobro semanal**: el primer martes o viernes después de desplegar sale de verdad para sus clientes vencidos desde `COBRO_MAILBOX_SDC`. Antes, confirma que ese buzón está en el alcance de Graph (ver «Microsoft Graph») y envíate una prueba desde `/cobro/semanal`.

**Cancelar el cobro de un día**: un envío del cobro semanal de una empresa se puede cancelar antes de que empiece, con un motivo (`SlotCancellations`, tabla `cobro_cancelaciones`, una fila por empresa, tipo y fecha). `cobro:cobro-semanal` lo salta, programado o a mano: avisa en la consola y en el registro, y no prepara el envío. Reanudarlo antes de la hora borra la fila. La bitácora guarda las dos acciones (`cobro.weekly.slot_cancelled` y `cobro.weekly.slot_resumed`) con quién, la fecha y el motivo. Un envío que ya empezó o cuya hora pasó no se puede cancelar ni reanudar, y tampoco en los 2 minutos antes de su hora (`SlotCancellations::CLOSES_MINUTES_BEFORE`): revisar y guardar no son atómicos con la tarea programada, así que una cancelación de las 16:59:59 podría guardarse cuando la tarea de las 17:00 ya buscó. «Próximos envíos» lo dice en vez de mostrar los botones.

**Clientes en jurídico**: ni el cobro semanal ni la circularización mensual le escriben a un cliente en estado «Jurídico», en ninguna empresa. Queda en el envío como «Excluido», con el motivo «Cliente en cobro jurídico», en la vista previa y en el informe, sin agregarlo a la lista de exclusión. El estado se lee al preparar el envío.

Cada trabajo reclama su cliente antes de enviar (pendiente → enviando), así que un reintento nunca le manda dos correos al mismo cliente. Los trabajos salen escalonados a `cobro.send_per_minute` correos por minuto (25 por defecto; Exchange Online acepta 30 por minuto por buzón) y el limitador `cobro-mail` queda de respaldo: 300 clientes tardan unos 12 minutos en salir. El informe muestra en español por qué no salió un correo; el detalle técnico queda en el registro.

## Cómo se unen las respuestas

`GraphMailSender` crea un borrador en el buzón de la empresa y lo envía, porque `sendMail` no devuelve identificadores. Así guarda el `internetMessageId` y el `conversationId` de cada envío en `cobro_sent_messages`. La sincronización une cada mensaje recibido, en este orden:

1. por la misma conversación de Graph;
2. si es un rebote, por el `Message-ID` del envío que cita en su texto;
3. si es una respuesta, por el remitente, al último envío a esa dirección en los últimos 90 días. Un remitente de nuestros dominios (los de los buzones de `cobro.mailboxes`, `COBRO_TENANT_DOMAINS` y los del inquilino de la empresa del buzón, los mismos de «Qué cuenta como rebote») nunca se une por este paso: los destinatarios de un envío incluyen sus copias (CC), donde va el equipo interno, y cualquier correo suyo se uniría al último envío del cliente. Una respuesta interna dentro de la conversación de un envío sí se une por el paso 1.

**Lo que no se une a ningún envío no se guarda.** El buzón de cada empresa es también el buzón de trabajo del departamento, así que la bandeja de `/cobro/respuestas` solo recibe respuestas y rebotes de un envío del cobro. Un correo sin relación, un informe de nuestro Exchange o de otro servidor que no cita ningún envío y el correo interno fuera de la conversación de un envío se quedan solo en Outlook: no hay fila, ni bitácora, ni rebote. La migración `2026_10_05_000010_delete_unlinked_cobro_inbound_messages` borra una sola vez los mensajes guardados antes de esta regla que no están unidos a ningún envío, en todos los buzones, y dice en la consola y en el registro cuántos borró de cada buzón. No se pueden recuperar desde la app, pero siguen en Outlook.

Un rebote unido marca su cliente como «Rebotado» en el informe, con el código SMTP y la dirección que falló. Si el informe nombra varias direcciones del envío, cuenta primero la del cliente (Para) y después las copias. Si la dirección que falló es una copia (CC), el cliente sí recibió el correo: queda «Enviado» y la dirección queda en el registro.

### Qué cuenta como rebote

El remitente y el asunto no prueban nada: cualquiera puede escribir «Undeliverable: …» desde cualquier dirección (hallazgo S-24 de la auditoría). Por eso `BounceDetector::classify()` exige que Exchange le haya dado al mensaje la clase de un informe de no entrega, `REPORT.<clase>.NDR`. Exchange solo la pone cuando el correo trae de verdad la estructura DSN (un `multipart/report` con su parte `message/delivery-status`); una respuesta común queda como `IPM.Note`. Además, el mensaje debe ser uno de estos dos:

1. **Un informe de nuestro Exchange**: el encabezado `X-MS-Exchange-Organization-AuthAs` dice `Internal` (Exchange lo borra en el correo que entra de afuera), el remitente es `postmaster` o `MicrosoftExchange` seguido de 32 dígitos hexadecimales, y su dominio es exactamente el de uno de los buzones de `cobro.mailboxes` (hoy `segurex.com` y `derivadoscol.com`) o uno de `COBRO_TENANT_DOMAINS` o de los dominios del inquilino de la empresa del buzón (`COBRO_TENANT_DOMAINS_SGX` o `COBRO_TENANT_DOMAINS_SDC`); un subdominio no cuenta.
2. **Un informe de otro servidor**: el remitente es un buzón de sistema (`postmaster`, `mailer-daemon`, `mail-daemon` o `mail.delivery.subsystem` y sus variantes sin puntos) de cualquier dominio y el texto cita el `Message-ID` de uno de nuestros envíos. Si solo coincide la conversación y no cita ningún `Message-ID`, no es un rebote.

Los dos marcan el envío como «Rebotado» sin más confirmación. Todo lo demás es una respuesta normal: un asunto «Undeliverable:» con clase `IPM.Note`, los avisos de retraso (`*.Delayed.DR`), las confirmaciones de entrega (`*.DR`) y las respuestas automáticas.

- **Los rebotes en texto plano ya no se detectan.** Un servidor que avisa del fallo con un correo común, sin la estructura DSN, cuenta como una respuesta normal: llega a la bandeja solo si está en la conversación del envío; si no, no se guarda y queda solo en Outlook. En los dos casos alguien debe leerlo y revisar el envío a mano.
- **Cómo se lee:** la consulta delta pide la clase de cada mensaje con `$expand=singleValueExtendedProperties($filter=id eq 'String 0x001A')`. Solo cuando la clase es de no entrega, la sincronización pide los encabezados del mensaje (`GET /users/{buzón}/messages/{id}?$select=internetMessageHeaders`). Si ese GET falla, el remitente cuenta como no autenticado: no puede ser un informe de nuestro Exchange, pero sí uno de otro servidor. Un mensaje sin clase queda como respuesta, salvo que sea de un remitente de sistema (ver «Mensajes sin clase»). Los dos casos dejan un `warning` en el registro con el buzón y el id de Graph, nunca con el contenido.
- **El dominio del inquilino:** si Exchange firma sus informes con el dominio de Microsoft 365 (`postmaster@gruporyr.onmicrosoft.com`), ponlo en `COBRO_TENANT_DOMAINS`, separado por comas si hay más de uno: `COBRO_TENANT_DOMAINS=gruporyr.onmicrosoft.com`. Vacía por defecto. Estos dominios solo cuentan como remitente de un informe de nuestro Exchange (con `AuthAs` `Internal` y clase de no entrega); no son buzones de la empresa ni dominios de copias.
- **El dominio del inquilino de cada empresa:** si una empresa tiene su buzón en otro inquilino (Derivados), sus dominios van en `COBRO_TENANT_DOMAINS_SDC` (para Segurex, `COBRO_TENANT_DOMAINS_SGX`), con el mismo formato: `COBRO_TENANT_DOMAINS_SDC=derivadoscol.onmicrosoft.com`. Opcionales y vacías por defecto. Se suman a `COBRO_TENANT_DOMAINS` solo para el buzón de esa empresa: un informe que llega al buzón de Derivados se juzga con los dominios comunes y los de Derivados, nunca con los de Segurex, y al revés. Están en `cobro.company_tenant_domains`.
- **Si Graph rechaza la clase:** cuando la primera página de una vuelta nueva falla con HTTP 400 o 501 (Graph no acepta la consulta, casi siempre por el `$expand`), la sincronización la pide una sola vez más sin el `$expand` y sigue la vuelta normal. Deja un `warning` por buzón y ejecución con el buzón y el código HTTP (`Graph refused the message class in the inbox delta query`), sin contenido. Otros errores (401, 403, 429, 5xx) y los enlaces guardados no se reintentan. `cobro:diagnosticar-rebote <buzón> --probar-delta` siempre prueba la consulta con el `$expand` y muestra el código con que Graph la rechaza (en producción, diciembre de 2026: HTTP 400).
- **Mensajes sin clase:** la consulta delta casi nunca trae la clase. Un mensaje sin clase cuyo remitente es un buzón de sistema (`postmaster`, `mailer-daemon`, `MicrosoftExchange…`, `mail.delivery.subsystem`) se pide una vez más a Graph, solo, con su clase y sus encabezados en una sola petición (ahí Graph sí acepta el `$expand`), y la regla decide como siempre. Un mensaje sin clase de cualquier otro remitente es de una persona: queda como respuesta, sin más peticiones. Si Graph no devuelve el mensaje, queda como respuesta y deja un `warning` con el buzón, el id de Graph y el código HTTP.
- **Rebotes guardados como respuestas:** hasta diciembre de 2026 los informes sin clase quedaron guardados como respuestas, y Graph ya no encuentra la mayoría (HTTP 404). `php artisan cobro:reclasificar-rebotes --desde=2026-11-01` los vuelve rebotes solo con lo guardado, y por eso de forma estricta: tienen que cumplirse las cuatro condiciones a la vez. Debe ser un remitente de informe (el de nuestro Exchange en uno de nuestros dominios, o un buzón de sistema de otro servidor), con un asunto de no entrega («Undeliverable:», «No se puede entregar:», etc.), un código de fallo permanente (`5.x.x`) y uno de los destinatarios del envío nombrado en el texto. Cada uno recibe su motivo y la dirección que falló, y dispara `BounceLinked`, así que su envío queda «Rebotado». Solo lee respuestas unidas a un envío y nunca vuelve a leer un rebote, así que correrlo otra vez no cambia nada más. Deja una entrada en la auditoría (`cobro.bounces.reclassified`) con los ids. `--dry-run` solo cuenta. La bitácora del cliente conserva la línea de «respuesta» que se escribió al guardarlo.
- **Una sola vuelta nueva:** Graph guarda la consulta dentro de los enlaces `@odata.nextLink` y `@odata.deltaLink`, así que la migración `2026_10_05_000007_reset_mailbox_cursors_for_bounce_class` los borra en `cobro_mailbox_cursors`. La siguiente sincronización vuelve a leer los últimos `cobro.sync.initial_days` días con la consulta nueva; los mensajes ya guardados se saltan por su id de Graph y se quedan como estaban, y los que no se unen a ningún envío no se guardan.
- **Riesgo que queda:** un cliente con su propio servidor de correo puede armar un informe DSN real que cite el `Message-ID` del envío que recibió y marcarlo como rebotado. Solo afecta la exactitud del informe.

**Antes de confiar en la regla, córrela una vez contra un rebote real** de cada buzón. Envía un correo de prueba desde el buzón a una dirección que no exista, copia el id de Graph del informe que llega y ejecuta:

```bash
php artisan cobro:diagnosticar-rebote SGX "<id de Graph>"
php artisan cobro:diagnosticar-rebote SGX --probar-delta
```

El primero muestra la clase del mensaje, `X-MS-Exchange-Organization-AuthAs`, el remitente, si trae `multipart/report`, los dominios propios y la decisión de la regla; nunca muestra el cuerpo ni el asunto. Debe decir «rebote de nuestro Exchange»: si el remitente llega con otro dominio (por ejemplo `…onmicrosoft.com`), agrégalo a `COBRO_TENANT_DOMAINS` (o, si solo lo usa esa empresa, a `COBRO_TENANT_DOMAINS_SGX` o `COBRO_TENANT_DOMAINS_SDC`) y vuelve a correrlo; la línea de dominios propios ya lo incluye. `--probar-delta` pide una sola página de un mensaje de la consulta delta con la clase y solo dice si Graph la aceptó y, si no, el código HTTP. El comando no escribe en la base ni mueve los enlaces de la sincronización.

### Abrir en Outlook

La bandeja y la pantalla de cada mensaje tienen el botón «Abrir en Outlook». El enlace no se guarda: cada clic le pide a Graph el `webLink` del mensaje (`GET /users/{buzón}/messages/{id}?$select=id,webLink`, con la credencial de la empresa) y redirige a él.

- **Si alguien movió el correo de carpeta**, su id de Graph cambió (la sincronización no pide ids inmutables) y Graph contesta 404. Entonces `MessageLocator` lo busca por su `internetMessageId`, que no cambia, y guarda el id nuevo. Si tampoco lo encuentra, la pantalla dice que ya no está en el buzón.
- **Solo redirige a Outlook en la web** (`outlook.office365.com` u `outlook.office.com`, con https). Otro enlace, o una falla de Graph, vuelve a la pantalla del mensaje con un aviso y deja un `warning` con el id del mensaje y el código HTTP, sin contenido.
- **Quien abre el enlace necesita acceso al buzón compartido** de la empresa en Outlook; si no lo tiene, Outlook no le muestra el correo.

### Responder desde la app

La pantalla de cada respuesta (no de un rebote) tiene el formulario «Responder desde la app», y la bandeja lleva a él con el enlace «Responder». Pueden responder el gerente y la analista de cartera (`cobro.replies`).

- **Cómo sale:** `ReplySender` hace estos pasos en Graph con la credencial de la empresa. Antes busca el mensaje igual que «Abrir en Outlook», por si lo movieron de carpeta.
  1. `createReply` sobre el mensaje del cliente: Graph arma el borrador para el remitente, en el mismo hilo y con el mensaje citado.
  2. `PATCH` del cuerpo del borrador con el texto escrito (escapado, con sus saltos de línea) y la firma de la empresa (ver «Firma del correo»), encima de la cita.
  3. Un `POST …/attachments` por cada imagen de la firma, en línea, para su referencia `cid:`.
  4. `send`.
- **Qué queda:** la respuesta se guarda en `cobro_sent_messages` con la categoría `respuesta`, así lo que el cliente conteste después se une a su ficha. El mensaje queda leído, la bitácora del cliente dice «Respuesta enviada a … por <nombre>» y la auditoría registra `cobro.reply.sent` con el usuario.
- **Si falla:** si Graph rechaza un paso, se borra el borrador y el texto escrito vuelve al formulario. Si el envío no recibe respuesta, el borrador queda en el buzón para revisarlo en Outlook, porque pudo haber salido. Una falla al guardar la bitácora o la auditoría después del envío se registra, pero la respuesta cuenta como enviada.

## Copias del cobro semanal y de la circularización

Cada correo del cobro semanal y de la circularización mensual lleva en copia (CC), en este orden y sin repetir direcciones ni repetir las del cliente:

1. los correos fijos de la empresa;
2. el asesor del cliente (su correo en SAP, `OSLP.Email`), si la casilla está marcada y SAP lo tiene activo;
3. los gerentes del grupo de SAP del cliente (`OCRG.GroupName`, por ejemplo `DISTRIBUCION` o `CONS. RESIDENCIAL`). El grupo se compara sin importar mayúsculas, tildes ni espacios; un cliente sin grupo no copia a ningún gerente.

Se editan en `/cobro/copias` y se guardan en `cobro_copias`, una fila por empresa (cada cambio queda en la auditoría como `cobro.copies.updated`; «Volver a las copias por defecto» borra la fila y queda como `cobro.copies.reset`). Mientras una empresa no guarde las suyas se usan las de `config('cobro.copias')`, que están vacías: sin correos fijos, sin asesor y sin gerentes, para que ningún correo de un empleado quede en el código (auditoría S-31).

**Antes del primer envío, guardar las copias en /cobro/copias**, para Segurex y para Derivados. Si un envío arranca sin copias guardadas, sale sin copias y deja el aviso `cobro.copies.not_saved` en el registro, con la empresa, la clase de envío y el id del envío. La vista previa no deja aviso.

Las dos clases de correo usan las mismas copias de la empresa: lo que se guarde en `/cobro/copias` aplica a ambas. La vista previa del envío muestra las copias de cada cliente; la prueba que se envía el usuario no lleva copias.

Las copias solo pueden ir a los dominios de `config('cobro.copy_domains')` (`segurex.com` y `derivadoscol.com`, una sola lista para las dos empresas). El dominio es lo que va después de la última `@` y debe coincidir exactamente, sin importar mayúsculas: `ana@mail.segurex.com` no cuenta.

- `/cobro/copias` rechaza los correos de otros dominios con el mensaje «Solo se permiten copias a correos de segurex.com o derivadoscol.com: …» y muestra esos dominios en la ayuda de cada campo.
- Justo antes de enviar, `SendRunItem` quita de la copia cualquier otro correo: filas guardadas antes de esta regla o un asesor de SAP con otro dominio. Deja un aviso `cobro.copies.dropped` en el registro con la empresa, el envío, cuántos correos quitó y solo sus dominios (no las direcciones, por minimización de datos de la Ley 1581). `GraphMailSender` no filtra, porque lo comparten otros módulos.

## Marco del correo

El cobro semanal y la circularización van en el mismo marco (`resources/views/components/correo.blade.php`), el diseño C «Membrete del manual» que eligió el usuario:

- **Encabezado:** una franja delgada en el color de encabezado de la paleta (el gris de la marca `#58595B` en Segurex, el azul profundo en Derivados) con el logo de la empresa y, debajo, una línea de 3 px en su color de acento (naranja en Segurex, azul en Derivados; nunca los dos). Segurex usa su logo blanco; Derivados, su logo a color, que trae su propia placa blanca.
- **Logo en línea:** los PNG están en `resources/marca/` (`segurex-blanco.png`, `sdc.png`). `Infrastructure/Mail/MailLogo.php` da su `contentId` (`sgx-membrete`, `sdc-membrete`) y su tamaño fijo, y `NoticeRenderer` lo adjunta en línea antes de las imágenes de la firma. Outlook bloquea las imágenes remotas, por eso no se usa una URL.
- **Sin fondo fijo:** ni el cuerpo, ni la columna, ni las filas de la tabla llevan color de fondo (solo las facturas vencidas del cobro semanal, en rojo claro), así que el correo toma el de Outlook en modo claro u oscuro. El texto va en el color de texto de la empresa.
- **Tablas:** encabezado claro `#f5f4f3` con una línea de 2 px en el acento y líneas `#e3e0dd`.
- **Pie:** una línea `#e3e0dd` y el texto en `#6a6b6e`.
- Los avisos de prueba y de borrador quedan bajo la franja.

## Firma del correo

El cobro semanal, la circularización y las respuestas desde la app terminan con la firma de cartera de su empresa, con sus imágenes. En `/cobro/firma` (`cobro.manage`) se cambian, por empresa, los datos de la persona: nombre, cargo, móvil y extensión del PBX. Así, cuando otra persona lleve la cartera, no hay que tocar código.

- Mientras nadie guarde otros datos, firma la persona de `cobro.firma` (María Paula Alvarez, Auxiliar de Cartera, en las dos empresas).
- Guardar y volver a los datos por defecto queda en la auditoría (`cobro.signature.updated` y `cobro.signature.reset`), con los campos que cambiaron.
- La parte de la empresa no se edita: razón social, dirección, PBX, correo, web y, en Segurex, el aviso legal (`resources/lang/es/firma.php`, clave `correo`).
- **Cómo se ve:** la vista `correos/firma.blade.php` arma la firma de cada empresa como la firman hoy. Segurex: despedida, persona, razón social y dirección, móvil, PBX, correo, web, la franja de redes y el logo, la nota del medio ambiente y el aviso legal. Derivados: despedida, persona, móvil, PBX, correo, razón social y dirección, y su imagen, sin aviso legal.
- **Imágenes en línea:** los PNG están en `resources/firmas/` (`sgx-redes.png`, `sgx-logo.png`, `sdc.png`). Cada correo los lleva como adjuntos en línea (`MailAttachment` con `contentId`) y el HTML los muestra con `<img src="cid:…">`, con su ancho, su alto y un texto alternativo; Outlook y Gmail bloquean las imágenes externas y no muestran SVG. Suman unos 100 KB por correo. La prueba que te envías también los lleva.
- **Vistas previas:** el navegador no lee `cid:`, así que la vista previa del correo y la de la plantilla muestran las mismas imágenes como `data:` (lo permite la política de seguridad de la app). Nunca se envía ese HTML.
- **Las plantillas ya no llevan la firma:** los textos por defecto terminan antes de «Cordialmente». La migración `2026_10_05_000009` cortó la firma escrita de las plantillas guardadas solo cuando era exactamente una de las de antes. Si alguien la había editado, la dejó y avisó en la consola y en el registro: quítala a mano en `/cobro/plantillas` para que no salga dos veces.
- Las respuestas desde la app también la llevan, entre el texto y el mensaje citado del cliente (ver «Responder desde la app»).

## Aviso de cambios en la plantilla

El cobro semanal sale solo a todos los clientes con saldo vencido, así que cada cambio de la plantilla avisa a TI y a control interno (hallazgo S-08 de la auditoría), en vez de pedir la aprobación de una segunda persona:

- **Cuándo:** al guardar la plantilla con algún texto distinto (guardar sin cambios no avisa) y al volver a los textos por defecto si los guardados eran otros.
- **A quién:** a los correos de `CORE_AUDIT_ALERT_RECIPIENTS`, los mismos de la alerta de la auditoría, que Cobro lee como `config('cobro.template_alert_recipients')`.
- **Desde dónde:** desde el buzón de la empresa de la plantilla (Segurex o Derivados), con la categoría `alerta`.
- **Qué dice:** la empresa, quién hizo el cambio (nombre y correo), cuándo (hora de Bogotá), si fue una edición o una vuelta a los textos por defecto, un enlace a la plantilla y, por cada texto que cambió, sus líneas con `−` (se quitó) y `+` (se agregó). Los textos van escapados: un enlace, un número de cuenta o una etiqueta HTML se ven tal como se escribieron.
- **Si falla:** lo envía el trabajo en cola `SendTemplateChangeNotice`, una sola vez. Sin destinatarios deja un `warning` en el registro y si Graph no lo acepta un `error`; en los dos casos la plantilla queda guardada.

## Microsoft Graph: lo que TI debe configurar

Variables de `.env` (`docs/arquitectura.md` §15): `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_CLIENT_SECRET`, `COBRO_MAILBOX_SGX`, `COBRO_MAILBOX_SDC` y, si hace falta, `COBRO_TENANT_DOMAINS`, `COBRO_TENANT_DOMAINS_SGX` y `COBRO_TENANT_DOMAINS_SDC` (dominios del inquilino común y del de cada empresa que firman los rebotes de Exchange, ver «Qué cuenta como rebote»).

**Una credencial por empresa.** Las tres variables `GRAPH_*` son la credencial común. Si el buzón de una empresa vive en otro inquilino (Derivados, `derivadoscol.com`), esa empresa usa su propio registro de aplicación con `GRAPH_SDC_TENANT_ID`, `GRAPH_SDC_CLIENT_ID` y `GRAPH_SDC_CLIENT_SECRET` (para Segurex, `GRAPH_SGX_*`), en `cobro.graph.companies`. La credencial propia solo cuenta si tiene **las tres** variables con valor. Si falta alguna, solo Segurex usa la común: `cobro.graph.default_companies` (fijo en `['SGX']`) dice qué empresas tienen su buzón en el inquilino de la común. Derivados nunca la usa, porque su inquilino responde 404 `ErrorInvalidUser`. Sin credencial que pueda usar, esa empresa no envía (el informe dice «La conexión con Microsoft 365 no está configurada.») ni se lee su buzón. Con solo las tres `GRAPH_*`, Segurex funciona como antes y Derivados espera a sus `GRAPH_SDC_*`. En el inquilino de cada empresa se repiten los pasos de abajo con su propio registro y su buzón.

1. Registrar en Entra ID una aplicación aparte de la de ingreso, de un solo inquilino, con un secreto de cliente. **No** agregarle permisos de Microsoft Graph ni dar consentimiento de administrador: un permiso de Entra ID abre todos los buzones del inquilino, y los de Exchange se suman a él en vez de limitarlo.
2. En Exchange Online PowerShell (rol Organization Management), crear el apuntador a la aplicación con los ids de **Aplicaciones empresariales** (no los de Registros de aplicaciones):

   ```powershell
   New-ServicePrincipal -AppId <id de la aplicación> -ObjectId <id de objeto del service principal> -DisplayName "Gestor de cartera - correo"
   ```

3. Limitar el alcance a los dos buzones, por ejemplo con un grupo de seguridad habilitado para correo que tenga solo a esos dos buzones como miembros directos:

   ```powershell
   New-ManagementScope -Name "Gestor de cartera - buzones" -RecipientRestrictionFilter "MemberOfGroup -eq '<nombre distintivo del grupo>'"
   ```

4. Asignar los dos roles de aplicación con ese alcance:

   ```powershell
   New-ManagementRoleAssignment -App <id de objeto del service principal> -Role "Application Mail.Send" -CustomResourceScope "Gestor de cartera - buzones"
   New-ManagementRoleAssignment -App <id de objeto del service principal> -Role "Application Mail.ReadWrite" -CustomResourceScope "Gestor de cartera - buzones"
   ```

5. Comprobar que solo alcanza esos buzones (`InScope` debe ser `True` para los dos y `False` para cualquier otro):

   ```powershell
   Test-ServicePrincipalAuthorization -Identity <id de la aplicación> -Resource segurex.info@<dominio>
   ```

`Application Mail.Send` permite enviar y `Application Mail.ReadWrite` crear el borrador (de ahí salen los identificadores), borrarlo si el envío falla y leer la bandeja de entrada. Los cambios de permisos tardan entre 30 minutos y 2 horas en aplicarse.

Protecciones de `GraphClient`:

- **Cada buzón con la credencial de su empresa**: `GraphClient` no hace peticiones sin empresa; quien lo usa pide `$graph->for($empresa)` (`GraphMailSender` con la empresa del correo, `MailboxSync` y `cobro:diagnosticar-rebote` con la del buzón). Así el token de un inquilino nunca viaja a un buzón del otro.
- **Token cifrado en la caché, uno por credencial**: el token de aplicación se guarda en la caché con la clave `cobro.graph.token.<sha256 de inquilino|id de cliente>` (nunca el secreto), cifrado con `APP_KEY`. Dos empresas con la credencial común comparten el mismo token; una con credencial propia tiene el suyo. Si no se puede descifrar (un token guardado en texto plano o una `APP_KEY` rotada), cuenta como si no estuviera y se pide uno nuevo. Un 401 de Graph borra solo el token de esa credencial. La clave única de antes (`cobro.graph.token`) se borra al guardar el primer token nuevo.
- **Solo URLs de Graph**: un enlace absoluto (el `@odata.nextLink` o `@odata.deltaLink` guardado en `cobro_mailbox_cursors`) solo se sigue si es `https`, con host exactamente `graph.microsoft.com`, sin usuario ni puerto y con ruta bajo `/v1.0/`. Cualquier otro se rechaza antes de leer el token, así que el token nunca sale hacia otro host; el error nombra el host, nunca la consulta. La sincronización borra entonces los dos enlaces del buzón y la siguiente vuelta empieza de nuevo, igual que cuando Graph responde 410.

## Circularización (4.2)

**Sale solo con el botón.** La circularización del mes pertenece al quinto día hábil a las 9:00 a. m. (hora de Bogotá), para Segurex y Derivados (`cobro.circularizacion`, con `business_day` en 5 y `draft` en `false`). Día hábil es de lunes a viernes sin festivos de Colombia (`App\Support\Calendar\ColombianHolidays`); por ejemplo, en diciembre de 2026 es el lunes 7. Desde ese día nada sale solo: `cobro:circularizacion-lista` le avisa a cartera por la campana que la circularización de la empresa está lista para revisar (`Circularizacion/ReadyNotice.php`), con el enlace a su vista previa. El aviso les llega a los usuarios activos con `cobro.manage` que tienen esa empresa asignada (`company_user`). Los superadmin no lo reciben, porque no tienen empresas asignadas (ven todas sin asignación). Todos los días, aunque la foto no llegue o no haya a quién avisar, el comando resuelve los avisos de los meses anteriores de cada empresa: desde el día 1 la vista previa y el botón ya son del mes nuevo, así que la del mes anterior ya no se puede enviar desde la app. Mientras la foto del cierre no llegue, la vista previa dice «Espera la foto del cierre del …» en vez de «Lista para revisar». Si el botón envía el mes mientras el comando avisa, el comando resuelve también ese aviso. Cartera la revisa y la envía con «Enviar circularización». Al enviarla, el aviso queda resuelto. **Antes del primer envío real, envíate una prueba desde `/cobro/circularizacion` a un buzón interno** y revisa el correo de cada empresa.

`Circularizacion/CircularizationRun.php` define el envío: programación mensual, lote, envío e informe, con la misma lista de exclusión, el mismo informe de entrega y la misma bandeja de respuestas del cobro semanal. Cada cliente con saldo, salvo los que están en jurídico (ver «Clientes en jurídico»), recibe todas sus partidas abiertas (las notas crédito incluidas, como en el cobro semanal) con el total que debe.

**Sale con la foto del cierre, no con la última carga.** El robot corre a las 00:00, 05:00 y 12:00 y fecha cada carga con el día en que corre; la foto real del cierre del mes es la carga de las 00:00 del día 1 del mes siguiente. Core la entrega con `CarteraRepository::closingSnapshot(empresa, año, mes)` y su fecha de corte es el último día del mes. El envío lee de esa foto los saldos y las facturas; los contactos, el estado del cliente y el asesor son los de hoy. El envío guarda la fecha de la foto (`cobro_runs.cutoff_date`), el informe la muestra y cada correo del lote se arma con la misma foto aunque salga minutos después.

**Descuenta los pagos hechos hasta el cierre** (`Circularizacion/PaidByClose.php`). La foto ya no trae los pagos que SAP tenía al tomarla, pero un cliente que paga el último día del mes y cuyo pago SAP aplica después de la foto (el caso de noviembre de 2026) seguiría recibiendo esas facturas. Por eso, con la foto del cierre, la circularización resta a cada factura los pagos de SAP con fecha hasta el último día del mes, sin anular y creados en SAP después de que Core recibió la foto (`Core\Contracts\InvoicePayments::appliedAfterClose`, el lote `recaudos` del robot):

- Solo facturas de SAP (tipo de documento 13). Las notas crédito y los demás documentos quedan igual.
- Un pago cuenta para una factura cuando coinciden el número de factura y el código del cliente, porque dos series pueden repetir el número.
- Los pagos de una factura se suman en centavos enteros y se descuentan de sus cuotas (mismo número de documento), de la que vence primero a la última. La cuota que queda en cero sale del correo y la pagada en parte muestra lo que falta. El saldo nunca baja de cero y lo que sobra no pasa a otra factura.
- La vista previa (conteo y total), el envío guardado y cada correo usan la misma resta: `candidates()` y `notice()` pasan por `PaidByClose`. La vista previa pide los pagos una vez por empresa.
- El botón recalcula al enviar: un pago que SAP aplica entre la revisión y el envío cambia el correo frente a la vista previa. Es aceptado.
- Sin la foto del cierre, o con `--con-corte-actual`, no se resta nada: la última carga ya trae los pagos aplicados.
- Solo moneda local: la cartera lee `JDT1` (`etl/queries/cartera.sql:101`) con «Importe original» y «Saldo» en moneda local (líneas 88 y 100, sin columnas en moneda extranjera), y los pagos vienen en COP (`etl/queries/recaudos.sql:19`). Cuando la cartera traiga la moneda, las facturas en otra moneda no deben restarse; `PaidByClose` lo dice en su comentario.

Límites conocidos:

- «Después de la foto» se mide contra la hora en que Core recibió la foto, no contra la hora en que el robot consultó SAP (hasta unos 30 minutos antes). Un pago creado en SAP en ese hueco no está en la foto ni se resta, así que su factura sale con el saldo de más. Se arregla cuando el robot envíe su hora de extracción con la carga.
- El envío arma cada correo con `notice()`, que consulta los pagos una vez por cliente (unas 164 consultas en Segurex). Es aceptado.

**Revisión del cierre en la vista previa.** Con la foto del cierre, `/cobro/circularizacion` muestra dos tarjetas encima de la tabla de clientes (`CircularizationRun::closeReview()`, `Circularizacion/CloseReview.php`):

- **«Pagadas hasta el cierre, aplicadas después de la foto»**: cada línea de pago de SAP que se descontó, con cliente, factura, número de pago, fecha y lo que descontó, y el total. Cada línea descuenta como máximo lo que la factura todavía debía, así que el total cuadra con lo descontado. Un pago de más se ve solo hasta el saldo. Esta tarjeta también sirve para detectar un pago anterior a la foto que se descontó de más (por ejemplo, si la hora de creación de SAP no estuviera en hora de Bogotá): cartera ve el pago y la fecha y lo compara con SAP antes de enviar.
- **«Soportes hasta el cierre por revisar»**: soportes pendientes, o aplicados, a los que no les corresponde un pago de SAP descontado. Salen los soportes con fecha de pago hasta el día del cierre (`Core\Contracts\PaymentReceipts::byClose`) de clientes que siguen en la circularización, cuando alguna de sus facturas sigue en el correo o el soporte no tiene facturas. Van del más viejo al más nuevo, con el total. Ningún contrato cruza un soporte con un pago de SAP, así que la regla prefiere que sobre a que falte. `byClose` no tiene fecha mínima: los pendientes salen siempre, también los viejos, mientras su cliente esté en el correo, porque cartera tiene que revisarlos. Un aplicado sale solo si se pagó en el mes del cierre o se aplicó después del cierre, así que un soporte aplicado en un mes anterior (sin facturas, o parcial con la factura todavía abierta) no vuelve a salir cada mes. «Después del cierre» empieza a las 00:00 (Bogotá) del día siguiente al cierre, minutos antes de que Core reciba la foto, porque ningún contrato le da a Cobro la hora de la foto; un soporte aplicado en esos minutos también sale.

Los montos se suman en centavos enteros. Las tarjetas reutilizan lo que leyó la planificación de la misma petición, porque planificar a todos los clientes es lo lento de la pantalla: `candidates()` guarda, por empresa y fecha de cierre, lo descontado y las facturas que siguen en cada correo, y solo `RunPreviewController` lo lee, justo después de planificar. Sin esa planificación, `closeReview()` devuelve null y las tarjetas no salen. El envío, la consola y las colas no lo leen nunca. En un proceso de larga vida el dato quedaría viejo, pero ninguno lo lee.

**Espera la foto del cierre.** Mientras la foto del cierre del mes anterior no llegue para una empresa, el botón queda desactivado con el motivo y no se avisa por la campana; el aviso sale el día en que llega.

- La vista previa (`/cobro/circularizacion`) muestra la circularización del mes, con su fecha de corte, hasta que el botón la envía, también después del quinto día hábil; después muestra la del mes siguiente. Mientras la foto no llegue, usa la última carga y lo avisa.
- Si cartera no la envía en el mes, al empezar el mes siguiente el botón ya es del mes nuevo: la del mes anterior no se puede enviar desde la app.
- Emergencias, desde la consola: `php artisan cobro:circularizacion --empresa=SGX` la envía con la foto del cierre; con `--con-corte-actual`, con la última carga si la foto no va a llegar, y el correo dice ese corte (en Segurex «SGX-Circularización Cartera cierre al 6 de diciembre»). Una empresa sin foto no se envía y queda en la consola y en el registro (`Log::warning`); si ninguna sale, el comando termina con error.

**Enviar circularización.** Quien tenga `cobro.manage` envía la circularización del mes de una empresa desde su vista previa, después de confirmar cuántos clientes la reciben (`Circularizacion/ManualCircularization.php`); también antes del quinto día hábil si el cierre llegó antes. Es el envío del mes: se guarda con el quinto día hábil como día programado (`cobro_runs` es único por empresa, tipo y fecha programada), así que sale una sola vez al mes por empresa y `cobro:circularizacion` no la envía de nuevo (lo deja en el registro con `Log::info`). Sigue estas reglas: la foto del cierre del mes anterior, las copias de la empresa, sus exclusiones de la circularización activas el día en que sale y el borrador. El botón queda desactivado, con el motivo, si el envío está en borrador, si la circularización del mes ya se envió o se está enviando, o si la foto del cierre no ha llegado. Cada envío queda en la auditoría como `cobro.circularization.manual_started`, con la empresa, el mes y el corte, en la misma transacción que guarda el envío: si la auditoría falla, no se guarda ni sale nada y la pantalla lo avisa. La tarjeta del botón va arriba de la tabla de clientes. Planificar a todos los clientes es lo lento de la pantalla, así que se hace una sola vez por petición: el conteo del botón reutiliza la lista de la vista previa cuando lee el mismo cierre, y el envío planifica una vez al iniciar. El cobro semanal no tiene este botón. El envío guarda el día programado solo para la regla de uno al mes; el informe de cobro, el de entrega y la descarga lo fechan y lo filtran por el día en que salió (`cobro_runs.started_at`), así que aparece desde ese día.

El correo (`resources/views/circularizacion/estado-cartera.blade.php`) copia los textos y la tabla que cada empresa envía hoy, dentro del mismo marco de la marca que el cobro semanal (ver «Marco del correo»):

- Asunto `SGX-Circularización Cartera cierre al {dia_mes_cierre}` en Segurex y `Circularización de Cartera – Corte al {fecha_cierre_del}` en Derivados. `{dia_mes_cierre}` es el día y el mes del corte, sin el año, por ejemplo «30 de noviembre» (el último día real del mes). `{fecha_cierre}` es la fecha de corte en letras, por ejemplo «31 de mayo de 2026», y `{fecha_cierre_del}` la misma con «del», «31 de mayo del 2026». Las tres dan «—» si no hay corte; `{fecha_corte}` sigue siendo DD/MM/AAAA.
- Textos de cada empresa, palabra por palabra (con «usted», como los escriben), en `resources/lang/es/plantillas.php` (`por_defecto.circularizacion.SGX` y `.SDC`). La pantalla de plantillas todavía edita solo el cobro semanal.
- La tabla de cada empresa (`Circularizacion/CircularizationTable.php`) con sus columnas en el orden del original y el nombre de la empresa donde el original lleva el logo.
- Solo Segurex: el aviso en rojo bajo la tabla («…corresponde al cierre del 31 de mayo…», `Circularizacion/ClosingNotice.php`).
- Al final, la firma de cartera de la empresa, igual que en el cobro semanal (ver «Firma del correo»).
- Copias (CC): las mismas del cobro semanal de la empresa (ver «Copias del cobro semanal y de la circularización»).

Quedan por fuera las columnas Mora y Moneda, la marca de importancia alta y los logos de la tabla original: la cartera no trae esos datos y el contrato de envío no admite importancia. El logo de la empresa va en el encabezado del marco. No se escribe un «COP» fijo ni se deduce «Corriente».

`cobro.circularizacion.draft` se conserva para un formato futuro en revisión: en `true` el botón queda desactivado, no se avisa por la campana y los correos dicen «Borrador»; `--aun-en-borrador` permite probar el motor desde la consola.

## Pruebas

Ninguna prueba envía correo real ni llama a Graph: los flujos usan `FakeMailSender` (`ContractFakes`) y la integración con Graph usa respuestas grabadas en `tests/Modules/Cobro/Fixtures/graph` a través de `tests/Modules/Cobro/Support/GraphFake.php`.
