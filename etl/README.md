# Robot de SAP del gestor de cartera

El robot extrae datos de SAP Business One (HANA, esquema `SEGUREX`) y los publica en el gestor de cartera (Laravel, módulo Ingesta). Corre en un equipo de Segurex con la VPN Sophos, programado en el Programador de tareas de Windows.

## Qué hace

Cada corrida tiene dos fases, a propósito:

1. **Con VPN:** conecta Sophos, ejecuta en HANA la consulta de cada lote y baja la VPN, aunque algo falle.
2. **Sin VPN:** valida cada lote, guarda el respaldo CSV y publica.

El perfil de la VPN es de túnel completo: con ella arriba, el tráfico hacia Laravel saldría por la red corporativa. Por eso nunca se publica con la VPN conectada.

Al final deja el resultado de cada lote en `etl/state/ultima_ejecucion.json` y, si algo falló, envía un correo de alerta (si configuraste el SMTP).

## Destinos

| Destino | Papel | Qué recibe |
|---|---|---|
| Laravel (`INGESTA_URL`) | Principal | Todos los lotes de `ETL_LOTES`, por HTTPS firmado con HMAC. |
| CSV local (`etl/out`) | Auditoría y plan B | Cada lote extraído; conserva los últimos 30 de cada uno. |
| Supabase (`SUPABASE_DB_URL`) | Respaldo del portal anterior | Solo cartera y asesores, igual que antes. Déjalo vacío cuando el portal anterior se apague. |

Necesitas al menos un destino: Laravel completo (`INGESTA_URL`, `INGESTA_KEY_ID` e `INGESTA_SECRET`) o Supabase.

### Cómo publica en Laravel

- `POST {INGESTA_URL}/api/ingesta/{lote}`, con el cuerpo JSON por columnas y comprimido con gzip.
- La firma es HMAC-SHA256 de la hora, la ruta y el hash del cuerpo exacto que se envía. Laravel rechaza una firma vencida (más de 5 minutos de diferencia), así que el reloj de este equipo debe estar en hora.
- El `batch_id` sale del contenido: si el robot reenvía la misma extracción, Laravel responde «duplicado» y no la carga dos veces.
- Reintenta hasta 3 veces (a los 2, 5 y 10 segundos) si no hubo respuesta o si Laravel respondió 5xx.
- Un 429 (Laravel limitó las peticiones) se reintenta aparte: espera lo que diga `Retry-After` (60 segundos si no viene), hasta 3 veces y 10 minutos de espera en total. Después el lote queda fallido y se avisa como cualquier otro fallo.
- El resto de 4xx (firma, lote desconocido, cuerpo inválido) no se reintenta: el lote queda fallido con el mensaje de Laravel.
- La fecha de corte es el día en Colombia (UTC−5) en que empieza la extracción de HANA: si la corrida extrae antes de medianoche y publica después, el lote conserva el día de la extracción.

### Cómo reporta una falla a la app

Cuando una empresa se queda sin cartera, el robot se lo cuenta a la app con `POST {INGESTA_URL}/api/ingesta/reportes` (`etl/reporte.py`), con la misma llave HMAC de los lotes y JSON sin comprimir. La app guarda el reporte, envía la alerta por correo y deja el aviso en la campana.

- **Cuándo:** si la corrida falla por la configuración, la VPN, HANA o un lote base, o si la cartera de una empresa falla al validarse, respaldarse o publicarse en Laravel. Se envía un reporte por empresa que falló. Un fallo de Supabase no se reporta: la cartera ya llegó a la app.
- **Qué lleva:** la empresa, el lote (`cartera`), la etapa que falló, la causa (`vpn`, `ruta_hana`, `red`, `credenciales`, `datos`, `configuracion` o `inesperado`), si un reintento podría servir y el mensaje del error sin contraseñas, rutas, cadenas de conexión ni IPs, cortado a 300 caracteres.
- **La hora programada** (`slot`) es la franja de `etl/horarios.json` más reciente a la hora en que empezó la corrida, en hora de Bogotá y respetando los días (la de las 16:00 solo cuenta los martes, jueves y viernes). Si ninguna franja aplica, es la hora de inicio truncada al minuto.
- **Un reporte por intento fallido** (ver «Reintentos»): todos llevan el mismo `run_id` y cada uno su `report_id`. `attempt` es el número del intento y `max_attempts` los intentos que la corrida todavía podía hacer al reportar. `final` es `false` si sigue un reintento y `true` en el último; en un reporte final `max_attempts` es igual a `attempt`. La app solo alerta con `final=true`.
- Los fallos de otros lotes que no frenan la cartera (un lote de mejor esfuerzo, o asesores al publicarse en Laravel) no se reportan todavía; siguen en el correo y en `ultima_ejecucion.json`.
- No se reporta en `--diagnostico` ni sin Laravel configurado (`INGESTA_URL`, `INGESTA_KEY_ID` e `INGESTA_SECRET`).
- Un reporte que no se puede enviar (sin red, firma rechazada, 4xx o 5xx) solo queda en el log: no se reintenta ni se guarda para después, y nunca cambia el resultado de la corrida. Si la carga no llega, el vigilante de la app avisa igual.

### Reintentos

El Programador de tareas de Windows no vuelve a correr el robot cuando termina con código 1, así que el robot reintenta por su cuenta:

- Hasta 3 intentos en total (`ETL_REINTENTOS=2`), con 10 minutos entre uno y otro (`ETL_ESPERA_REINTENTO_MIN`). Antes de cada reintento baja y vuelve a levantar la VPN si la abrió el robot; un túnel ajeno que siga arriba (el robot de cuentas por pagar comparte la VPN) no se toca y se reutiliza.
- **Tope:** ningún reintento empieza después de la franja de la corrida más 20 minutos (`ETL_TOPE_REINTENTO_MIN`). Por ejemplo, en la franja de las 05:00, si el intento 1 falla a las 05:08 el 2 empieza a las 05:18; si ese falla, el 3 empezaría después de las 05:20 y no se intenta.
- **Solo se reintenta una falla pasajera:** cuentan las mismas fallas que se reportan (el aborto de la corrida o de una empresa, o su cartera) y se reintenta si todas son de causa `vpn`, `ruta_hana` o `red`. Una de `credenciales`, `datos`, `configuracion` o `inesperado` corta en ese intento. Los lotes de mejor esfuerzo y Supabase no cuentan: ni impiden reintentar la cartera ni provocan un reintento si la cartera llegó.
- **Solo se reintentan las empresas que fallaron**; las que ya publicaron no se vuelven a correr. Una empresa reintentada vuelve a extraer y publicar todos sus lotes: como el `batch_id` sale del contenido, lo que Laravel ya había recibido igual responde «duplicado».
- El correo de alerta, el archivo `ultima_ejecucion.json` y el código de salida cuentan solo el resultado final: 0 si un reintento sale bien y 1 si se acaban los intentos. Los intentos intermedios solo quedan en el log y en los reportes a la app.
- `--diagnostico` hace un solo intento. Con `ETL_REINTENTOS=0` el robot se porta como antes: un intento y un reporte final.
- Con los topes de abajo la corrida termina dentro de la hora que le da la tarea de Windows.

## Configuración

Copia `etl/.env.example` como `etl/.env` y complétalo. El `.env` nunca se sube a Git; los secretos se ocultan en los logs.

| Variable | Para qué |
|---|---|
| `SOPHOS_*` | Usuario y conexión de la VPN Sophos. |
| `HANA_*` | Servidor, usuario y esquema de SAP HANA. La conexión va cifrada por defecto; ver «Conexión cifrada a HANA». |
| `HANA_USER_<EMPRESA>`, `HANA_PASSWORD_<EMPRESA>` | Usuario y contraseña de HANA de cada empresa (`HANA_USER_SGX`, `HANA_PASSWORD_SDC`...): en SAP cada empresa tiene el suyo y ninguno entra a la otra. Si una empresa no los define, usa `HANA_USER` / `HANA_PASSWORD`. Valen también con una sola empresa (la de `INGESTA_EMPRESA`). |
| `INGESTA_URL` | Raíz del gestor de cartera, sin `/api` (por ejemplo `https://cartera.segurex.com`). Debe ser `https://`; `http://` solo se acepta para un Laravel local. |
| `INGESTA_KEY_ID`, `INGESTA_SECRET` | Par de la llave HMAC. Debe existir en `INGESTA_HMAC_KEYS` del `.env` de Laravel como `id:secreto`. El secreto debe tener al menos 32 bytes: Laravel ignora uno más corto y rechaza las firmas hechas con él. |
| `INGESTA_EMPRESA` | `SGX` (Segurex, por defecto) o `SDC` (Soluciones y Derivados). |
| `ETL_EMPRESAS` | Opcional y temporal. Empresas de una misma corrida, en orden (por ejemplo `SGX,SDC`); cada una necesita `HANA_SCHEMA_<EMPRESA>` y su usuario y contraseña (`HANA_USER_<EMPRESA>` / `HANA_PASSWORD_<EMPRESA>`, o `HANA_USER` / `HANA_PASSWORD`). Sin ella corre solo `INGESTA_EMPRESA` con `HANA_SCHEMA_<INGESTA_EMPRESA>` o, si no existe, `HANA_SCHEMA`, como siempre. Ver «Dos empresas en una corrida». |
| `HANA_SCHEMA_SGX`, `HANA_SCHEMA_SDC` | Esquema de SAP B1 de cada empresa cuando se usa `ETL_EMPRESAS` (`SEGUREX` y `HBT_SDERIVADOS`). |
| `INGESTA_TIMEOUT` | Segundos de espera por envío; por defecto 120. |
| `INGESTA_GZIP` | Comprimir el cuerpo; por defecto `true`. |
| `ETL_LOTES` | Lotes que se extraen y publican, separados por comas; por defecto `cartera,asesores`. |
| `ETL_REINTENTOS` | Reintentos tras el primer intento; por defecto 2 (de 0 a 5). Ver «Reintentos». |
| `ETL_ESPERA_REINTENTO_MIN` | Minutos entre intentos; por defecto 10 (de 0 a 30). |
| `ETL_TOPE_REINTENTO_MIN` | Minutos después de la franja tras los que no empieza ningún reintento; por defecto 20 (de 0 a 40). Un valor fuera de rango en estas tres es un error de configuración. |
| `SUPABASE_DB_URL` | Respaldo en Supabase (opcional). |
| `ALERTA_*` | Correo de alerta cuando algo falla (opcional). El robot verifica el certificado del servidor SMTP al hacer STARTTLS: con un certificado autofirmado o de otro nombre la alerta no sale. Ese error queda en `etl/logs/etl.log` y no cambia el resultado de la corrida. |

### Conexión cifrada a HANA

El robot conecta a HANA con TLS y valida el certificado del servidor. Se controla desde `etl/.env`:

| Variable | Por defecto | Para qué |
|---|---|---|
| `HANA_ENCRYPT` | `true` | Cifra la conexión. `false` solo si el servidor HANA no soporta TLS. |
| `HANA_SSL_VALIDATE` | `true` | Valida el certificado del servidor. `false` cifra, pero no detecta a un intermediario. |
| `HANA_SSL_TRUSTSTORE` | (vacío) | Ruta al certificado del servidor HANA (PEM) o al almacén de confianza, cuando Windows no confía en él. |

`HANA_ENCRYPT` y `HANA_SSL_VALIDATE` solo se apagan con `false`, `0` o `no`. Un valor que el robot no entiende, como un error de tipeo (`ture`), deja el cifrado encendido.

Antes de dejarla así, pruébala:

1. Desde `etl/`, corre `python run_etl.py --diagnostico`. El log debe decir `Conexion a HANA cifrada (TLS), validacion de certificado si.` y el diagnóstico debe terminar con `Diagnostico correcto (...). HANA: cifrado si, validacion de certificado si.`
2. Si falla con un error de certificado, pide a TI el certificado del servidor HANA, expórtalo a un archivo (por ejemplo `C:\robot\certs\hana.pem`), ponlo en `HANA_SSL_TRUSTSTORE` y vuelve a correr el diagnóstico.
3. Solo si el servidor no soporta TLS, pon `HANA_ENCRYPT=false` en `etl/.env` y avisa a TI. El log lo marca con un aviso «sin cifrar» en cada corrida.

### Rotar la llave HMAC

Sin cortar las cargas:

1. En Laravel, agrega el par nuevo junto al viejo: `INGESTA_HMAC_KEYS=k2026a:<viejo>,k2026b:<nuevo>` y corre `php artisan config:cache`. El secreto nuevo debe tener al menos 32 bytes; por ejemplo, `php -r "echo bin2hex(random_bytes(32));"`.
2. En `etl/.env`, cambia `INGESTA_KEY_ID=k2026b` e `INGESTA_SECRET=<nuevo>`.
3. Cuando las cargas lleguen firmadas con la llave nueva, quita el par viejo en Laravel y vuelve a cachear la configuración.

## Lotes

Cada lote es una consulta de `etl/queries` y su contrato de columnas en `etl/esquema.py` (nombres, tipos, columnas obligatorias, llave natural y si admite 0 filas). Ese archivo es la fuente de verdad: Laravel lo replica, así que cualquier cambio de columnas va en los dos lados.

- **Cartera y asesores** son la base. Si su consulta falla, cambia de columnas o la cartera llega vacía, se aborta toda la corrida y no se publica nada.
- **Los demás lotes** son de mejor esfuerzo: si uno falla, se registra, se avisa al final y la corrida termina con código 1, pero la cartera se publica igual.
- Un lote que no admite 0 filas y llega vacío no se envía; Laravel conserva su última carga.

**Cuentas por cobrar por empresa.** `cartera.sql` filtra `JDT1.Account` con las cuentas de Segurex (`13050505`, `13051005`), así corre tal cual en el Query Manager. Con `INGESTA_EMPRESA=SDC` el robot reemplaza esa lista (la que precede al marcador `-- @cuentas_por_cobrar`) por las de Derivados (`13050501`, `13051005`). Las cuentas de cada empresa están en `CUENTAS_POR_COBRAR` de `config.py`; si cambias la lista del `.sql`, cambia también ahí (una prueba lo verifica). Los otros lotes no filtran por cuenta.

**Campos que solo existen en Segurex.** `ventas.sql` lee `OINV.U_SGX_IdPedidoApp`, un campo de usuario que no existe en `HBT_SDERIVADOS`. Con `INGESTA_EMPRESA=SDC` el robot reemplaza esa expresión (la que precede al marcador `-- @id_pedido_app`) por `CAST(NULL AS NVARCHAR(254))`, igual que con las cuentas. La expresión de cada empresa está en `ID_PEDIDO_APP` de `config.py`. Si el marcador falta, la consulta falla en vez de correr con el campo de Segurex.

**Dos empresas en una corrida.** Con `ETL_EMPRESAS=SGX,SDC` el robot conecta la VPN una sola vez y, dentro, extrae primero Segurex (`HANA_SCHEMA_SGX`) y luego Derivados (`HANA_SCHEMA_SDC`), cada una con todos sus lotes y con sus propias consultas por empresa. Luego publica cada empresa en Ingesta con su código. Es temporal, hasta que lo reemplace el robot de Bases SAP.

- Cada empresa abre su propia conexión a HANA con su usuario, su contraseña y su esquema. Si una no logra conectarse (por ejemplo, la contraseña vencida), la otra se publica igual.
- Si una empresa falla (HANA, validación, contrato o Laravel), la otra se publica igual; el log y el aviso por correo dicen cuál falló (`SDC/cartera`) y la corrida termina con código 1.
- Los CSV de `etl/out` llevan la empresa en el nombre (`SGX_cartera_…csv`, `SDC_cartera_…csv`); con una sola empresa se llaman como siempre.
- El archivo de estado trae un bloque por empresa en `empresas`.
- El respaldo de Supabase es solo de Segurex: Derivados no se escribe ahí, para no pisar sus tablas.
- Laravel guarda cada carga con su empresa y el `batch_id` lleva la empresa, así que Derivados no pisa a Segurex. Las dos usan la misma llave HMAC.

`ETL_LOTES` decide qué lotes corren. Agrega un lote nuevo solo después de validar su consulta con datos reales.

| Lote | Consulta | Lo consume | Llave natural | Admite 0 filas |
|---|---|---|---|---|
| `cartera` | `cartera.sql` | Core | (ninguna) | No: aborta la corrida |
| `asesores` | `asesores.sql` | Core | `slp_code` | No: no se envía y se conserva la carga anterior |
| `contactos` | `contactos_clientes.sql` | Core | `codigo_sn`, `contacto_id` | No |
| `ventas` | `ventas.sql` | Comisiones | `tipo_objeto`, `doc_entry`, `linea` | Sí |
| `recaudos` | `recaudos.sql` | Core (SGX y SDC, circularización) y Comisiones (SGX) | `doc_entry_pago`, `linea` | Sí |
| `cruces` | `cruces.sql` | Comisiones | `numero_cruce`, `linea` | Sí |
| `maestro_clientes` | `maestro_clientes.sql` | Comisiones | `codigo_cliente` | No |
| `maestro_vendedores` | `maestro_vendedores.sql` | Comisiones | `slp_code` | No |

Ventas, recaudos y cruces traen el mes en curso más los últimos 7 días del mes anterior, hasta hoy; incluyen los documentos anulados con su estado. `recaudos.sql` no tiene nada propio de la empresa: corre igual en SGX y SDC. Trae también cuándo se creó cada pago en SAP (`fecha_creacion` y `hora_creacion`, entero HHMMSS), para que Core reste de la foto del cierre solo los pagos creados después de ella. La circularización necesita `recaudos` en `ETL_LOTES`. Las notas crédito de ventas llegan con signo negativo. Los maestros traen todos los registros, activos o no.

### Confirmado con Miguel

- **Canal:** es el grupo del cliente (`OCRG.GroupName`, unido por `OCRD.GroupCode`), en `maestro_clientes` y en `ventas` (el cliente de la factura). Es el mismo valor que la columna «Grupo» de la cartera.
- **Id pedido app:** `OINV.U_SGX_IdPedidoApp`. Las notas crédito lo traen vacío, y Derivados también (el campo no existe en su base).
- **Líneas «Solo impuesto»:** las líneas con `TaxOnly = 'Y'` (`INV1`, `RIN1`) solo cobran el IVA y SAP no las cuenta como venta: `total`, `costo_unitario` y `costo_total` llegan en 0 (ganancia bruta 0, como en el Análisis de ventas de SAP). La línea se conserva con su cantidad y su IVA. El contrato de ventas no tiene una columna que las marque.
- **Período de ventas:** la fecha de la factura (`DocDate`), que llega en `fecha_contabilizacion`. `fecha_documento` (`TaxDate`) se conserva como referencia. La ventana de ventas también va por `DocDate`.
- **Cruces:** solo cruces de anticipos y compensaciones cliente-proveedor. Una reconciliación que no es ninguna de las dos no se extrae.
- **Zona del vendedor:** queda vacía; SAP no la maneja.

Valores de texto que Comisiones puede filtrar:

| Lote | Columna | Valores |
|---|---|---|
| `ventas` | `clase_documento` | `factura`, `nota_debito`, `nota_credito` |
| `ventas` | `estado_documento` | `anulado`, `anulacion`, `cerrado`, `abierto` |
| `recaudos` | `estado_pago` | `anulado`, `vigente` |
| `cruces` | `tipo_cruce` | `anticipo`, `cliente-proveedor` |
| `cruces` | `estado` | `anulado`, `vigente` |
| `maestro_clientes`, `maestro_vendedores` | `estado` | `activo`, `inactivo` |
| `contactos` | `principal`, `activo` | `Y`, `N` |

### Pendiente de validar con datos reales

Cada punto está marcado en su consulta con `VALIDAR CON DATOS REALES`. Valídalos con `--diagnostico` y el informe equivalente de SAP antes de agregar el lote a `ETL_LOTES`.

**contactos_clientes.sql**

- [ ] `principal`: compara `OCPR.Name` con `OCRD.CntctPrsn` (SAP guarda ahí el nombre, no el código). Revisar que coincidan exactamente y que cada cliente tenga un solo `Y`.
- [ ] Fila general: sale para todos los clientes, aunque no tengan correo ni teléfonos. Core ya decidió qué hacer con ella: la guarda solo si trae un correo válido o un teléfono; si no, la descarta (`app/Modules/Core/README.md`, «Contactos»). No hay nada que confirmar con Core.

**ventas.sql**

- [ ] `canal` e `id_pedido_app`: confirmar que llegan llenos (ver «Confirmado con Miguel»); en Derivados `id_pedido_app` es siempre `NULL`.
- [ ] `total`: con `--diagnostico` en SGX y SDC, comparar la suma del mes con el informe de SAP (las líneas «Solo impuesto» deben sumar 0).
- [ ] `pedido`: solo cuando la línea viene de un pedido (`BaseType` 17). Si la factura sale de una entrega, queda `NULL`.
- [ ] `ciudad_envio`: va en `NULL`; candidata `INV12.CityS` / `RIN12.CityS`.
- [ ] `costo_unitario` y `costo_total`: salen de `StockPrice`. Confirmar contra el margen del informe actual.
- [ ] `precio_lista`: es `PriceBefDi` (precio antes del descuento de la línea), no la lista de precios del artículo.

**recaudos.sql**

- [ ] Solo aplicaciones a facturas (`InvType` 13): quedan fuera las de facturas de anticipo, asientos y notas crédito.
- [ ] `fecha_factura`: es `DocDate`. Confirmar que no sea `TaxDate` y que coincida con ventas.
- [ ] `slp_code`: es el vendedor de la factura, no el asignado hoy al cliente.
- [ ] `comision_sap`: va en `NULL`; no se conoce su origen en Business One.
- [ ] `hora_creacion`: `ORCT.CreateTS` debe llegar como HHMMSS en hora de Bogotá (por ejemplo `143052`), no como HHMM. Revisarlo con `--diagnostico` en SGX y SDC.
- [ ] `estado_pago`: solo `Canceled = 'Y'` llega como `anulado`. En el diagnóstico de U-1, buscar filas de `ORCT` con `Canceled = 'C'` (reversas): hoy llegan como `vigente`. Core ya deja fuera de la circularización las líneas con valor aplicado cero o negativo.

**cruces.sql** (toda la consulta está por validar)

- [ ] Que los cruces que hoy se digitan a mano sean las reconciliaciones internas de tipo 0, 1 y 2.
- [ ] `tipo_cruce`: la regla de anticipo (línea de pago recibido) y de cliente-proveedor (línea de proveedor o documento de compras). Lo que no cumple ninguna de las dos queda fuera: confirmar que no se pierde ningún cruce digitado a mano.
- [ ] `codigo_proveedor`: el proveedor de la reconciliación o, si no hay, `OCRD.ConnBP` del cliente.
- [ ] `fecha_factura`: es `DocDate`, como en recaudos.
- [ ] `usuario`: va en `NULL`; no hay una columna confirmada en `OITR`.

**maestro_clientes.sql**

- [ ] `estado`: `inactivo` solo si el cliente está congelado (`frozenFor`); no mira los rangos de fechas.

**maestro_vendedores.sql**

- [ ] `canal`: va en `NULL`; no hay una columna conocida en `OSLP`.
- [ ] `fecha_modificacion`: va en `NULL`; revisar si la versión de SAP tiene `OSLP.UpdateDate`.

## Validar una consulta nueva

```powershell
.venv\Scripts\python.exe etl\run_etl.py --diagnostico --lotes ventas
```

El modo diagnóstico conecta la VPN, ejecuta la consulta, baja la VPN, guarda el CSV en `etl/out` y revisa cada fila contra el contrato de `esquema.py` (tipos y columnas obligatorias). No publica en ningún lado. `--lotes` reemplaza a `ETL_LOTES` en esa corrida; acepta varios separados por comas.

Para Derivados, pon `INGESTA_EMPRESA=SDC` en `etl/.env` y corre `--diagnostico --lotes cartera`: el CSV debe traer filas con «Cuenta visible» `13050501` o `13051005`, y ninguna `13050505`.

Con `ETL_EMPRESAS=SGX,SDC`, `--diagnostico` hace las dos empresas en una sola conexión a la VPN y deja los CSV separados por empresa (`SGX_ventas_…csv` y `SDC_ventas_…csv`). Termina con código 1 si alguna falla.

Revisa el CSV y compara los totales con el informe equivalente de SAP antes de agregar el lote a `ETL_LOTES`.

## Activar el lote `contactos`

El robot no extrae `contactos` por defecto (`ETL_LOTES` trae `cartera,asesores`). Core lo importa desde #116, pero hasta que lo actives la tabla `contacts` solo tiene lo que se creó a mano en la plataforma, y el cobro sale «Sin correo». Hazlo en el PC del robot, con la VPN, desde la raíz del repositorio:

1. Valida la consulta (sección anterior):

   ```powershell
   .venv\Scripts\python.exe etl\run_etl.py --diagnostico --lotes contactos
   ```

   Con `ETL_EMPRESAS=SGX,SDC` revisa los dos CSV (`SGX_contactos_…csv` y `SDC_contactos_…csv`) y cierra los puntos de «Pendiente de validar» de `contactos_clientes.sql`. Si el lote sale con 0 filas, el robot no lo envía y no hay nada que activar.
2. Agrega `contactos` a `ETL_LOTES` en `etl/.env`, sin tocar las demás variables:

   ```text
   ETL_LOTES=cartera,asesores,contactos
   ```

3. Haz una corrida manual, o espera la tarea `CarteraWeb-ETL`:

   ```powershell
   .venv\Scripts\python.exe etl\run_etl.py
   ```

4. En la app, abre la ficha de varios clientes de cada empresa y confirma que aparecen sus contactos. Core los importa en la cola, que vacía el cron de cada minuto, así que puede tardar un minuto.

Cómo se comporta, para no asustarse:

- Cada lote **reemplaza** los contactos de SAP de los clientes vigentes de la empresa. Los que se crearon en la plataforma no se tocan, y un cliente que no llegue en el lote se queda sin contactos de SAP.
- Solo cuenta el lote más reciente de cada empresa. Un lote sin filas activas se ignora, para que una extracción fallida no borre todos los contactos.
- Repetir el lote deja los mismos contactos.

Antes de activarlo en producción, avisa a Cobro: desde ese momento el cobro semanal y la circularización tienen destinatarios y salen de verdad (`docs/despliegue.md`, paso 15 y §16).

## Pruebas

Desde la raíz del repositorio, solo con la biblioteca estándar:

```powershell
python -m unittest discover -s etl/tests -t etl -v
```

Las pruebas no usan la VPN, SAP, Laravel ni Supabase: trabajan con datos de muestra y transportes falsos. La única conexión real es a un servidor de prueba en `127.0.0.1`.

## Programación

`scripts/instalar_tarea.ps1` registra la tarea `CarteraWeb-ETL` con un disparador por cada horario de `etl/horarios.json`, el mismo archivo con el que la plataforma vigila que la carga llegue. Para cambiar una hora, cambia el archivo, despliega y vuelve a correr el script:

| Hora | Días | Para qué |
|---|---|---|
| 00:00 | todos | Corrida principal. |
| 05:00 | todos | Reintento antes de la alerta de Laravel de las 07:00. Repetir una extracción idéntica no duplica nada. |
| 12:00 | todos | Actualización de mediodía. |
| 16:00 | martes, jueves y viernes | Cartera fresca antes del cobro semanal de las 17:00 (SGX los martes y viernes; SDC los martes y jueves). |

Las horas evitan las 06:00 y las 12:30 del robot de cuentas por pagar, que comparte la VPN: si se solapan, uno le baja el túnel al otro. Se programan en la hora local del PC, que debe estar en la zona de Bogotá; si no lo está, el script avisa.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\instalar_tarea.ps1
powershell -ExecutionPolicy Bypass -File scripts\instalar_tarea.ps1 -SoloMostrar
powershell -ExecutionPolicy Bypass -File scripts\instalar_tarea.ps1 -Desinstalar
```

`-SoloMostrar` lista los disparadores que leería del archivo, sin registrar nada.
