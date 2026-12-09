# Arquitectura del gestor de cartera

Referencia técnica de lo que dejó la Fase 0a: cómo se carga un módulo, qué contratos unen a los módulos, qué componentes Blade existen y con qué props, cómo se prueba y cómo se despliega. Describe el código tal como está; si algo de aquí no coincide con el código, manda el código y se corrige este documento.

El plan (alcance, módulos y sesiones) está en [`docs/prompt-gestor-cartera.md`](prompt-gestor-cartera.md); este documento no lo repite, lo enlaza por sección (A.3, C.2, C.4…).

## Ruta rápida según tu sesión

| Si eres… | Lee primero |
|---|---|
| Diseño (Fase 0b) | §1, §5, §8, §9 y §14 |
| Núcleo (Fase 0b) | §1, §3, §5, §6, §7, §11 y §12 |
| Un módulo de la Fase 1 o 2 | §1 a §4, §6, §7, §8 y §10 a §14 |
| Despliegue (Fase 3) | §10, §15 y §16 |

---

## 1. Qué está congelado

Estas piezas las usan todas las sesiones a la vez. **No se cambian dentro del PR de un módulo**: un cambio va en un PR aparte, coordinado con el usuario.

| Pieza | Dónde | Regla |
|---|---|---|
| Contratos entre módulos | `app/Modules/Core/Contracts/**` (interfaces, `Data`, `Enums`, `Events`, `Exceptions`) | Congelados (C.2). Núcleo puede **agregar** un contrato nuevo y avisarlo en su PR; nadie cambia los existentes. |
| Props de los componentes | `resources/views/components/**` (C.5 más `<x-ui.icon>`, `<x-ui.pagination>` y `<x-ui.money-input>`) | Diseño cambia el marcado y el estilo, nunca las props ni los contratos de §8.2. |
| Ganchos del cargador de módulos | `app/Support/Modules/ModuleServiceProvider.php` | `register()` y `boot()` son `final`; los módulos solo usan los ganchos de §3.3. |
| Fakes de los contratos | `tests/Fakes/**` | Cambian solo junto con su contrato. |

Si necesitas algo de esta tabla, detente y pídelo al usuario (regla de `CLAUDE.md`).

---

## 2. Mapa del repositorio y dueños

```
app/
  Models/User.php            ← identidad compartida (base)
  Modules/<Modulo>/          ← un directorio por módulo (§3)
  Providers/                 ← AppServiceProvider y ModulesServiceProvider (base)
  Support/
    Formatting/              ← Money, DateFormat, FieldName (base)
    Modules/                 ← cargador de módulos y PermissionSeeder (base)
    Navigation/              ← NavItem y NavRegistry (base)
bootstrap/  config/  routes/ ← base
database/                    ← migraciones, factory y seeder de la base
lang/es/                     ← traducciones del framework (base)
resources/
  css/  js/                  ← Diseño
  views/components/          ← layouts y componentes (Diseño)
  views/design/              ← galería /dev/componentes (Diseño)
  views/errors/              ← páginas 403, 404, 419, 429, 500 y 503 (base)
tests/
  Architecture/              ← reglas de fronteras (base)
  Fakes/                     ← fakes de los contratos (base)
  Fixtures/Modules/Demo/     ← módulo de ejemplo de las pruebas (base)
  Modules/<Modulo>/          ← pruebas de cada módulo
deploy/deploy.sh             ← despliegue en cPanel (base)
etl/  scripts/               ← robot de SAP (Ingesta)
legacy/                      ← solo lectura
```

**Dueños.** Las filas de la tabla C.3 del plan dicen qué archivos tiene cada sesión. Todo lo que no aparece en ninguna fila es de la **base** (Fase 0a): `bootstrap/`, `config/`, `routes/`, `app/Providers/`, `app/Support/`, `app/Models/User.php`, `database/` (raíz), `lang/es/`, `resources/views/errors/`, `tests/TestCase.php`, `tests/Pest.php`, `tests/Architecture/`, `tests/Fakes/`, `tests/Fixtures/`, `tests/Unit/`, `tests/Feature/` (salvo `Design/`), `composer.json`, `package.json` y sus lockfiles, `phpunit.xml`, `phpstan.neon`, `pint.json`, `.github/`, `deploy/`, `.env.example`, `.gitignore` y este documento. Ninguna sesión posterior los edita sin pedirlo.

> La fila de Diseño en C.3 nombra `resources/views/layouts/**`, pero los layouts viven en `resources/views/components/layouts/**` (son componentes `<x-layouts.*>`); ya quedan cubiertos por `resources/views/components/**`.

---

## 3. Anatomía de un módulo

### 3.1 Carpetas

Los ocho módulos ya tienen su esqueleto. Cada uno sigue esta forma:

```
app/Modules/<Modulo>/
  Providers/<Modulo>ServiceProvider.php   ← obligatorio, extiende ModuleServiceProvider
  Domain/                ← entidades y reglas, sin Laravel (convención; ninguna prueba lo verifica)
  Application/           ← casos de uso
  Infrastructure/        ← Eloquent, Graph, lectores de archivos
  Http/Controllers/  Http/Requests/
  routes/web.php  routes/api.php
  database/migrations/  database/seeders/  database/factories/
  resources/views/       ← vistas "<clave>::…"
  resources/lang/es/     ← traducciones "<clave>::…"
  config/<clave>.php     ← p. ej. config/cobro.php
tests/Modules/<Modulo>/Unit/
tests/Modules/<Modulo>/Feature/
```

- El nombre del directorio es el nombre del módulo en PascalCase (`/^[A-Z][A-Za-z0-9]*$/`). La **clave** es ese nombre en minúsculas (`Cobro` → `cobro`) y nombra rutas, vistas, traducciones y configuración.
- El espacio de nombres raíz es `App\Modules\<Modulo>`. Las sesiones de la Fase 2 que viven dentro de otro módulo usan subcarpetas propias: `app/Modules/Cobro/Circularizacion/` y `app/Modules/Bancos/Conciliacion/` (C.3).

### 3.2 Qué carga la base sin que hagas nada

`App\Providers\ModulesServiceProvider` (registrado en `bootstrap/providers.php`) descubre los módulos con `App\Support\Modules\ModuleRegistry` —**Core primero**, el resto en orden alfabético— y registra `App\Modules\<Modulo>\Providers\<Modulo>ServiceProvider` de cada uno. Un proveedor con otro nombre o en otra carpeta nunca se registra.

Cada proveedor extiende `App\Support\Modules\ModuleServiceProvider`, que deduce el módulo de la carpeta donde vive el proveedor y carga, si existen:

| Qué | Cómo queda |
|---|---|
| `config/<clave>.php` | Se fusiona bajo `config('<clave>.*')` en `register()`. Solo se carga el archivo con el nombre de la clave. |
| `database/migrations/` | Lo corre `php artisan migrate` junto con las demás. |
| `resources/views/` | `view('<clave>::carpeta.vista')`; componentes anónimos en `resources/views/components/` como `<x-<clave>::nombre>`. |
| `resources/lang/` | `__('<clave>::archivo.llave')`. |
| `routes/web.php` | Middleware `web`, prefijo `/<webPrefix()>`, nombres `<clave>.*`. |
| `routes/api.php` | Middleware `api`, prefijo `/api/<apiPrefix()>`, nombres `<clave>.api.*`. |
| `schedule()` | Se llama cuando el contenedor resuelve `Schedule`. |
| `navigation()` | Se llama cuando el contenedor resuelve `NavRegistry`. |

Las rutas no se vuelven a cargar cuando están cacheadas (`php artisan optimize` en el despliegue las cachea con todo lo demás). Usa controladores en `Http/Controllers`.

### 3.3 Ganchos

`register()` y `boot()` son `final`. El módulo solo sobrescribe estos métodos `protected`:

| Gancho | Cuándo corre | Para qué |
|---|---|---|
| `registerModule(): void` | Dentro de `register()`, después de fusionar la configuración | Bindings del contenedor, p. ej. la implementación de un contrato de Core. |
| `bootModule(): void` | Al final de `boot()` | Policies, listeners, comandos de Artisan, `User::resolveRelationUsing()` (solo Core). |
| `schedule(Schedule $schedule): void` | Al resolver `Schedule` | Tareas programadas (§10). |
| `navigation(NavRegistry $navigation): void` | Al resolver `NavRegistry` | Entradas del menú (§9). |
| `webPrefix(): string` | Al cargar rutas | Prefijo web sin barras; por defecto la clave. `''` sirve el módulo en la raíz. |
| `apiPrefix(): string` | Al cargar rutas | Prefijo después de `api/`, sin barras; por defecto la clave. `''` lo sirve directo en `/api`. |
| `module(): Module` | Siempre | El módulo: `name`, `path`, `namespace`, `key()`, `path('…')`, `providerClass()`, `seederClass('…')`. |

Ejemplo (nombres de clases ilustrativos):

```php
namespace App\Modules\Cobro\Providers;

use App\Modules\Cobro\Console\SendWeeklyNotices;
use App\Modules\Cobro\Http\Policies\ExclusionPolicy;
use App\Modules\Cobro\Infrastructure\Exclusion;
use App\Modules\Cobro\Infrastructure\GraphMailSender;
use App\Modules\Cobro\Infrastructure\SyncedMailboxReader;
use App\Modules\Core\Contracts\MailboxReader;
use App\Modules\Core\Contracts\MailSender;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Navigation\NavItem;
use App\Support\Navigation\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;

final class CobroServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->singleton(MailSender::class, GraphMailSender::class);
        $this->app->singleton(MailboxReader::class, SyncedMailboxReader::class);
    }

    protected function bootModule(): void
    {
        Gate::policy(Exclusion::class, ExclusionPolicy::class);
        $this->commands([SendWeeklyNotices::class]);
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('cobro:aviso-semanal')->weeklyOn(1, '08:00')->withoutOverlapping();
    }

    protected function navigation(NavRegistry $navigation): void
    {
        $navigation->add(new NavItem(
            key: 'cobro.lotes',
            label: 'Cobro',
            route: 'cobro.lotes.index',
            permission: 'cobro.view',
            group: 'Cobro',
            activePattern: 'cobro.*',
        ));
    }
}
```

**Qué se registra en `bootModule()`:**

- **Policies:** `Gate::policy(Modelo::class, Policy::class)`, o el atributo `#[UsePolicy(Policy::class)]` en el modelo. No dependas del descubrimiento automático: los modelos de un módulo no viven en `App\Models`.
- **Listeners:** `Event::listen(BatchAccepted::class, Listener::class)`. El descubrimiento automático de Laravel solo mira `app/Listeners`.
- **Comandos:** `$this->commands([...])`, con nombre `<clave>:<accion>` (p. ej. `cobro:aviso-semanal`).
- **Blade:** nada que registrar. Las vistas y los componentes anónimos del módulo ya cargan con su clave (`@include('cartera::partials.ficha')`, `<x-cartera::tarjeta-kanban>`).

### 3.4 Los ocho módulos

| Módulo | Identificador | URL web | Nombres web | URL API | Nombres API | Vistas y textos | Configuración | Migraciones |
|---|---|---|---|---|---|---|---|---|
| Core | `core` | `/` (raíz) | `core.*` | `/api/core/*` | `core.api.*` | `core::` | `config('core.*')` | `2026_10_01_*` |
| Ingesta | `ingesta` | `/ingesta/*` | `ingesta.*` | `/api/ingesta/*` | `ingesta.api.*` | `ingesta::` | `config('ingesta.*')` | `2026_10_02_*` |
| Cartera | `cartera` | `/cartera/*` | `cartera.*` | `/api/cartera/*` | `cartera.api.*` | `cartera::` | `config('cartera.*')` | `2026_10_03_*` |
| Asesores | `asesores` | `/asesores/*` | `asesores.*` | `/api/asesores/*` | `asesores.api.*` | `asesores::` | `config('asesores.*')` | `2026_10_04_*` |
| Cobro | `cobro` | `/cobro/*` | `cobro.*` | `/api/cobro/*` | `cobro.api.*` | `cobro::` | `config('cobro.*')` | `2026_10_05_*` |
| Bancos | `bancos` | `/bancos/*` | `bancos.*` | `/api/*` (sin segmento) | `bancos.api.*` | `bancos::` | `config('bancos.*')` | `2026_10_06_*` |
| Gerencia | `gerencia` | `/gerencia/*` | `gerencia.*` | `/api/gerencia/*` | `gerencia.api.*` | `gerencia::` | `config('gerencia.*')` | `2026_10_07_*` |
| Comisiones | `comisiones` | `/comisiones/*` | `comisiones.*` | `/api/comisiones/*` | `comisiones.api.*` | `comisiones::` | `config('comisiones.*')` | `2026_10_08_*` |

- **Core** sobrescribe `webPrefix()` con `''`: sirve `/`, `/login`, `/equipo`… Sus rutas no pueden empezar con la clave de otro módulo (`/cartera`, `/cobro`…).
- **Bancos** sobrescribe `apiPrefix()` con `''` porque Tesorería consulta `GET /api/recaudo` (Módulo 5, punto 9): `Route::get('recaudo', …)->name('recaudo')` queda como `GET /api/recaudo`, nombre `bancos.api.recaudo`. Bancos no puede usar en su API rutas que empiecen con la clave de otro módulo.
- El endpoint del robot, `POST /api/ingesta/{lote}`, cae solo en el prefijo de Ingesta.
- Los errores de `/api/*` responden JSON aunque el cliente no envíe `Accept: application/json` (`bootstrap/app.php`): 422 con `errors` y 401 sin redirigir a `/login`.
- Cada `routes/*.php` del esqueleto trae en un comentario cómo queda una ruta de ejemplo.

---

## 4. Reglas de C.2 aplicadas

| Punto de choque | Cómo se resolvió | Archivo |
|---|---|---|
| `bootstrap/providers.php` | Lista fija con `AppServiceProvider` y `ModulesServiceProvider`; este descubre los proveedores de `app/Modules/*`. Nadie la edita. | `app/Providers/ModulesServiceProvider.php`, `app/Support/Modules/ModuleRegistry.php` |
| `routes/web.php` y `routes/api.php` | Cada módulo carga sus rutas con prefijo y nombre propios. `routes/web.php` solo tiene `/dev/componentes`. | `app/Support/Modules/ModuleServiceProvider.php` |
| Menú de navegación | `NavRegistry` (singleton) se llena desde el gancho `navigation()`. | `app/Support/Navigation/*`, `app/Providers/AppServiceProvider.php` |
| Tareas programadas | Gancho `schedule()` con `callAfterResolving(Schedule::class, …)`. `routes/console.php` solo tiene la cola de la base. | `ModuleServiceProvider::boot()`, `routes/console.php` |
| Migraciones | Cada módulo carga las suyas; los prefijos viven en `config/modules.php` y una prueba de arquitectura falla si una migración no lo usa. | `config/modules.php`, `tests/Architecture/ModulesTest.php` |
| `composer.json`, `package.json` y lockfiles | Solo la Fase 0a. Ya traen las dependencias de A.3 y Alpine (la marca v2 usa Helvetica del sistema, sin paquetes de fuentes). | — |
| CSS, JS, layouts, componentes y `public/` | Solo Diseño. Tailwind escanea las vistas de los módulos con `@source`. | `resources/css/app.css` |
| `public/build` | Ignorado en `.gitignore`; el despliegue lo agrega con `git add -f` en su propio PR. | `.gitignore`, `deploy/deploy.sh` |
| Permisos y roles | Cada módulo tiene su `<Modulo>PermissionSeeder`; `DatabaseSeeder` los descubre. | `app/Support/Modules/PermissionSeeder.php`, `database/seeders/DatabaseSeeder.php` |
| Traducciones | Namespace por módulo (`__('cobro::mensajes.enviado')`). | `ModuleServiceProvider::boot()` |
| `.env.example` | Trae todas las variables previstas (§15). | `.env.example` |
| Contratos entre módulos | Viven en `Core/Contracts`; pruebas de arquitectura vigilan que se usen solo ellos. | `tests/Architecture/*` |
| Configuración por módulo *(adición)* | `config/<clave>.php` dentro del módulo, fusionado bajo su clave. | `ModuleServiceProvider::register()` |
| Seeders y factories por módulo *(adición)* | Entradas PSR-4 explícitas por módulo en `composer.json` (§12.4). | `composer.json` |

---

## 5. Interfaces entre las sesiones de la Fase 0b

Diseño y Núcleo trabajan en paralelo. El layout `<x-layouts.app>` ya está escrito contra lo que Núcleo debe entregar, y se degrada sin errores mientras Núcleo no esté en `main`.

### 5.1 Lo que Núcleo debe proveer

| Qué | Detalle | Estado hoy |
|---|---|---|
| `core.login` | `GET /login`: página de ingreso con Microsoft, con `<x-layouts.guest>`. `bootstrap/app.php` ya manda a los invitados a `/login` (`redirectGuestsTo('/login')`). | No existe: un invitado que pide una ruta con `auth` termina en 404. |
| Callback de Microsoft | `GET /auth/microsoft/callback` (nombre sugerido `core.auth.callback`); debe coincidir con `MICROSOFT_REDIRECT_URI`. El driver `microsoft` de Socialite ya está registrado en `AppServiceProvider` y configurado en `config/services.php` (`microsoft`); sin `MICROSOFT_TENANT_ID`, construirlo lanza `RuntimeException` (nunca cae en `common`). Además, el callback verifica que el claim `tid` del usuario que ingresó sea igual al tenant configurado y rechaza el ingreso si no lo es. | No existe. |
| Inicio | `GET /` (nombre sugerido `core.inicio`): inicio según el rol. `bootstrap/app.php` manda ahí a los usuarios con sesión que abren una página solo para invitados (`redirectUsersTo('/')`); el logo del layout enlaza a `url('/')`. | No existe. |
| `core.logout` | `POST /logout`. El layout muestra «Salir» solo si `Route::has('core.logout')`. | No existe: el botón no aparece. |
| `core.empresa.cambiar` | `POST /empresa` con el campo `empresa` = `SGX`, `SDC` o `grupo`. `grupo` equivale a `switchTo(null)`. Ante `CompanyNotAvailable`, redirige atrás con el flash `error`. El layout muestra el selector solo si la ruta existe y `count(available()) > 1`: un formulario con un botón por opción (`name="empresa"`, `value` = `SGX`, `SDC` o `grupo`) y `aria-pressed="true"` en la activa. | No existe: el selector no aparece. |
| Binding de `CurrentCompany` | `registerModule()` de Core enlaza `CurrentCompany` y el resto de sus contratos (§6). El layout lee `palette()`, `available()` y `active()`. | Sin binding: el layout usa `BrandPalette::neutral()`. |
| Sin rol | Pantalla neutra que pide solicitar acceso (A.5). | — |

### 5.2 Lo que Diseño consume y respeta

- La marca entra por `resources/views/components/layouts/partials/head.blade.php`: `BrandPalette::toCssVariables()` en `:root` y `toCssVariables(dark: true)` bajo `prefers-color-scheme: dark`. Los componentes leen solo `--brand-*`.
- El encabezado sigue la marca v2 (skill `frontend-marca-sgx-sydc-v2`): fondo `--brand-head` con texto blanco, y la barra del navegador (`theme-color`) toma `head` y `darkHead` de la paleta. Muestra el logo de la empresa activa (`public/icons/marcas/segurex-blanco.png`, blanco, directo sobre el encabezado; `public/icons/marcas/sdc.png` sobre una placa blanca) con `alt` = nombre de la empresa. La vista de grupo y `<x-layouts.guest>` no muestran logo de empresa: la marca nunca junta las dos. Quien tiene una sola empresa ve solo el logo, sin selector.
- Para probar SGX, SDC y el grupo, Diseño usa `FakeCurrentCompany` (§7) e inicia sesión: el layout solo consulta `CurrentCompany` cuando hay usuario.
- Los nombres de íconos que Diseño dibuje se convierten en el vocabulario de `NavItem::$icon` y de la prop `icon` (§8.2).

---

## 6. Contratos (C.4)

Todos viven en `App\Modules\Core\Contracts`. Son PHP sin base de datos, sin HTTP y sin facades (§14.4).

### 6.1 Resumen

| Contrato | Lo implementa | Fase | Fake | ¿Filtra por usuario? |
|---|---|---|---|---|
| `CurrentCompany` | Core | 0b | `FakeCurrentCompany` | Es la sesión del usuario |
| `CarteraRepository` | Core | 0b | `FakeCarteraRepository` | Sí |
| `CompromisoService` | Core | 0b | `FakeCompromisoService` | Sí |
| `GestionLogger` | Core | 0b | `FakeGestionLogger` | Sí |
| `AuditLogger` | Core | 0b | `FakeAuditLogger` | No; registra al actor |
| `ClientStatusService` | Core | 1 | — (dobles propios o la implementación de Core) | Sí |
| `ClientAssignmentService` | Core | F1-B | — (dobles propios o la implementación de Core) | Sí |
| `IngestaSink` | Ingesta | 1 | `FakeIngestaSink` | No; autoriza quien llama |
| `MailSender` | Cobro | 1 | `FakeMailSender` | No |
| `MailboxReader` | Cobro | 1 | `FakeMailboxReader` | Sí |
| `RecaudoProvider` | Bancos | 1 | `FakeRecaudoProvider` | No; autoriza quien llama |
| `MailRunResultsProvider` | Cobro | 2 | `FakeMailRunResultsProvider` | No; autoriza quien llama |
| `AvisoService` | Core | Ajustes finales | `FakeAvisoService` | No; quien llama elige los destinatarios |

Mientras el dueño de un contrato no esté en `main`, la interfaz no tiene binding: pruébala con su fake. El código de `app/` nunca importa `Tests\Fakes` (en producción ese namespace no existe: `composer install --no-dev`).

### 6.2 Regla de alcance

La definen `CarteraRepository` y la siguen `CompromisoService`, `GestionLogger` y `MailboxReader`:

- **Empresas:** las de `CurrentCompany::scope()`; si la consulta trae `companies`, esas, recortadas a `CurrentCompany::available()`.
- **Clientes:** `asesor` ve los suyos (su asesor de SAP está vinculado a él); `gerente_comercial`, los de los asesores de su equipo; `gerente_cartera`, `analista_cartera`, `admin` y `superadmin`, todos.
- Sin usuario autenticado el resultado es vacío, salvo con `CarteraRepository::asSystem()`, que es solo para tareas programadas, colas y listeners, **nunca para controladores**.
- Un registro fuera del alcance se comporta como si no existiera: `null`, lista vacía o `RecordNotFound`.

### 6.3 `CurrentCompany`

Empresa activa del usuario: SGX, SDC o la vista de grupo (todas las que puede ver). Vive en la sesión; la marca sale de aquí, nunca del dominio del correo. Las empresas se listan en el orden de `CompanyCode`.

| Método | Qué hace |
|---|---|
| `active(): ?Company` | Empresa activa; `null` en la vista de grupo y para invitados. |
| `isGroup(): bool` | Si está en la vista de grupo; siempre `false` para invitados. |
| `scope(): array` | `list<Company>` que cubre la vista: la activa, o todas las disponibles en grupo; vacía para invitados. |
| `available(): array` | `list<Company>` que el usuario puede elegir; vacía para invitados. |
| `switchTo(?CompanyCode $code): void` | Cambia la empresa por el resto de la sesión; `null` es la vista de grupo (exige dos empresas disponibles). Lanza `CompanyNotAvailable`. |
| `palette(): BrandPalette` | Paleta de la activa; neutra en grupo y para invitados. |
| `of(CompanyCode $code): Company` | Cualquier empresa con sus parámetros, sin importar el usuario; para jobs, colas y plantillas de correo. |

### 6.4 `CarteraRepository`

Lectura de clientes, facturas e instantáneas, con la regla de §6.2. Salvo que se diga otra cosa, las cifras salen de la última instantánea de cada empresa.

| Método | Qué hace |
|---|---|
| `asSystem(): CarteraRepository` | Copia sin alcance de usuario (todas las empresas si `companies` está vacío). Solo jobs, colas y listeners. |
| `closingSnapshot(CompanyCode $company, int $year, int $month): ?CarteraRepository` | Copia del sistema fijada a la foto del cierre del mes de esa empresa; `null` si esa foto no llegó. Ver «Foto del cierre». `InvalidArgumentException` si el mes no va de 1 a 12. |
| `paginateClients(ClientQuery $query, int $perPage = 25): LengthAwarePaginator` | Una página de `ClientSummary`; la página sale de `?page=`. `InvalidArgumentException` si `$perPage < 1`. |
| `allClients(ClientQuery $query): iterable` | Todos los `ClientSummary` que coinciden, en orden y de forma perezosa, para exportar. |
| `client(int $clientId): ?ClientDetail` | La ficha; `null` si no existe o está fuera del alcance. |
| `openInvoices(int $clientId): array` | `list<Invoice>` abiertas en la última instantánea, vencimiento más antiguo primero. |
| `totals(?ClientQuery $query = null): PortfolioTotals` | Totales y edades; `null` = todo el alcance. En grupo combina la última instantánea de cada empresa y `cutoffDate` es la más antigua. `PortfolioTotals::empty()` sin instantánea. |
| `history(CarbonImmutable $from, CarbonImmutable $to, ?ClientQuery $query = null): array` | `list<PortfolioTotals>`, uno por fecha de corte en el rango (inclusivo), ascendente. Ignora el orden de `$query`. `InvalidArgumentException` si `$from` es posterior a `$to`. |
| `advisors(): array` | `list<Advisor>` de las empresas del alcance que el usuario puede ver (un asesor se ve solo a sí mismo), por nombre. |

**Foto del cierre.** El robot de SAP corre a las 00:00, 05:00 y 12:00 y fecha cada carga con el día en que corre. La foto del fin del mes M es la carga de las 00:00 del día 1 de M+1: la del último día a las 12:00 deja fuera los pagos de la tarde, y las de las 05:00 y 12:00 del día 1 ya son del mes nuevo. Regla: la carga más temprana de la empresa con `cutoff_date` el día 1 del mes siguiente, importada (`portfolio_loads.created_at`) antes de las 03:00 de Bogotá. Vive solo en `Infrastructure\Portfolio\ClosingSnapshot`; cuando la fuente pase a las vistas de SAP (`v_cartera_fotos` fecha la foto el último día del mes), cambia ahí.

La copia que devuelve `closingSnapshot()` es como `asSystem()` (`asSystem()` la devuelve igual), pero:

- solo ve los clientes de esa empresa; una consulta con otras empresas sale vacía;
- `allClients()`, `paginateClients()`, `client()`, `openInvoices()` y `totals()` toman de esa carga el saldo, lo vencido y los días de mora, y filtran y ordenan con esas cifras; lo demás del cliente (nombre, estado, asesor, gestor, contactos) es el actual;
- `totals()->cutoffDate` es el último día del mes (31/10 para la foto del 1/11);
- `history()` devuelve solo esa carga.

### 6.5 `CompromisoService`

Compromisos de pago. Actúa como el usuario autenticado y sigue la regla de §6.2. **Escritura por empresa:** en SGX crea, edita y anula el asesor del cliente; en SDC, la analista y el gerente de cartera. **Cambio de estado:** además de quien escribe, la analista y el gerente de cartera marcan cualquier compromiso «Cumplido», «Abonado» o «Incumplido» en las dos empresas, también los que creó un asesor; en SGX no cambian fecha, monto ni notas. Nadie más cambia el estado: ni el superadmin (separación de funciones), ni el gerente comercial, ni un asesor fuera de sus clientes. La gerente y la analista leen todos. Cada escritura queda también en la bitácora del cliente (`ActivityType::Commitment`) y en la auditoría, con quién la hizo. Montos en pesos y mayores que cero.

Ciclo de vida: `create()` deja el compromiso `Pending`; la tarea diaria de Core, o un usuario con `markBroken()`, pasa a `Broken` un `Pending`; `markPartiallyPaid()` pasa a `PartiallyPaid` («Abonado») un `Pending` o un `Broken`; `Fulfilled`, `Cancelled` y `PartiallyPaid` son finales. Un `Broken` todavía se puede cumplir o abonar.

Abonado: el cliente pagó una parte y el resto queda como deuda vencida ordinaria. `Commitment::$paidAmount` guarda lo pagado (`paid_amount`, `decimal(18,2)`) y `$partiallyPaidAt` cuándo (`partially_paid_at`); los dos son `null` en los demás estados. El saldo pendiente no se guarda: `Commitment::remaining()` lo deriva (`amount − paidAmount`, redondeado a centavos) y es `null` salvo en un `PartiallyPaid` con monto pagado.

Aviso de saldo: `markPartiallyPaid()` envía, en su misma transacción, un aviso `commitment.remaining` (§6.18) que pide crear un compromiso nuevo por el saldo: título «Agro Arango: abonó $ 1.000.000, queda $ 1.500.000», cuerpo «Crea un nuevo compromiso por el saldo.», empresa del cliente, sujeto `client` con el id del cliente, `key` `commitment.remaining:{clientId}` y `data` `commitment_id`, `paid_amount` y `remaining`. Los destinatarios salen de los datos de hoy del cliente, no del asesor que guardó el compromiso; nunca usuarios inactivos o eliminados, y quien abonó no se excluye:

- **SGX** (escribe el asesor): el usuario vinculado al asesor actual del cliente, si la regla de escritura lo deja escribir; si no, el gestor del cliente (`manager_user_id`); si no, todos los `gerente_cartera` asignados a SGX.
- **SDC** (escribe la analista): el gestor del cliente; si no, todas las `analista_cartera` asignadas a SDC.

Sin destinatarios no se envía. `create()` resuelve, en su transacción, los avisos abiertos con la `key` del cliente: cualquier compromiso nuevo los da por hechos, para todos los destinatarios.

| Método | Qué hace | Lanza |
|---|---|---|
| `create(NewCommitment $commitment): Commitment` | Registra un compromiso `Pending` y resuelve los avisos de saldo abiertos del cliente. | `RecordNotFound`, `AuthorizationException`, `InvalidArgumentException` (monto) |
| `update(int $commitmentId, CommitmentChanges $changes): Commitment` | Cambia fecha, monto o notas de un `Pending`. | `RecordNotFound`, `AuthorizationException`, `InvalidArgumentException`, `DomainException` (no está `Pending`) |
| `markFulfilled(int $commitmentId, ?string $note = null): Commitment` | Marca `Fulfilled` un `Pending` o `Broken` (un pago tardío también cumple) y fija `fulfilledAt`. Regla de cambio de estado. | `RecordNotFound`, `AuthorizationException`, `DomainException` (ya final) |
| `markPartiallyPaid(int $commitmentId, float $paidAmount, ?string $note = null): Commitment` | Marca `PartiallyPaid` un `Pending` o `Broken`: guarda `paidAmount` (en centavos, mayor que cero y menor que el monto; si pagó todo, `markFulfilled()`) y `partiallyPaidAt`, y envía el aviso de saldo. Regla de cambio de estado. | `RecordNotFound`, `AuthorizationException`, `InvalidArgumentException` (monto pagado), `DomainException` (ya final) |
| `markBroken(int $commitmentId, ?string $note = null): Commitment` | Marca `Broken` un `Pending` antes que la tarea diaria (p. ej. el cliente avisa que no pagará), con nota opcional; el cliente se mueve igual que con la tarea diaria. Regla de cambio de estado. | `RecordNotFound`, `AuthorizationException`, `DomainException` (no está `Pending`) |
| `cancel(int $commitmentId, string $reason): Commitment` | Anula un `Pending` o `Broken` con motivo obligatorio. | `RecordNotFound`, `AuthorizationException`, `InvalidArgumentException` (motivo vacío), `DomainException` |
| `find(int $commitmentId): ?Commitment` | El compromiso; `null` si no existe o está fuera del alcance. | — |
| `paginate(CommitmentQuery $query, int $perPage = 25): LengthAwarePaginator` | Una página de `Commitment` (`?page=`). | `InvalidArgumentException` (`$perPage < 1`) |
| `createdBetween(list<int> $clientIds, CarbonImmutable $from, CarbonImmutable $to): array` | Cuándo se registraron los compromisos de esos clientes (`createdAt`) en `[$from, $to)`, en cualquier estado: `array<int, non-empty-list<CarbonImmutable>>` por id de cliente, del más antiguo al más nuevo. Sigue el alcance de `find()` en todas las empresas del usuario; los clientes fuera del alcance o sin compromisos en el rango no aparecen. Lo usa el informe de cobro para contar compromisos después de un envío. | `InvalidArgumentException` (`$to` anterior a `$from`) |

### 6.6 `GestionLogger`

Bitácora de cada cliente (gestiones): llamadas, notas, compromisos, descuentos, correos y cambios de estado. Sigue §6.2. Solo agrega y lee; el borrado lógico lo hacen las pantallas de Core.

| Método | Qué hace | Lanza |
|---|---|---|
| `log(NewActivity $activity): Activity` | Agrega una entrada del usuario autenticado, o del sistema (`Activity::$user = null`) si no hay nadie, p. ej. en un job. | `RecordNotFound` |
| `forClient(int $clientId, int $limit = 50): array` | `list<Activity>` del cliente, más reciente primero; vacía si no existe o está fuera del alcance. | `InvalidArgumentException` (`$limit < 1`) |
| `recent(int $limit = 20): array` | `list<Activity>` de todos los clientes del alcance, más reciente primero. | `InvalidArgumentException` |

### 6.7 `AuditLogger`

Bitácora de auditoría inmutable de toda la plataforma: nunca se actualiza ni se borra. La implementación agrega el actor (usuario o sistema), la IP, el navegador y la hora.

El modelo bloquea todo camino de escritura de Eloquent sobre una entrada existente, también `saveQuietly()`, `deleteQuietly()` y `withoutEvents()`; el constructor de consultas no pasa por él, así que nunca lo uses sobre `audit_logs`. La llave foránea de `user_id` es `restrictOnDelete()`: el borrado definitivo de un usuario con entradas falla, y como los usuarios se borran de forma lógica, la entrada sigue apuntando a ellos.

Cada entrada lleva un hash encadenado con la anterior (HMAC con una llave derivada de `APP_KEY`), y `core:verificar-auditoria` recalcula la cadena cada noche: si alguien cambia, borra o inserta filas por fuera del modelo, la revisión falla y avisa por correo a `CORE_AUDIT_ALERT_RECIPIENTS`. Detecta, no impide. Al rotar `APP_KEY`, la vieja debe quedar en `APP_PREVIOUS_KEYS`. El detalle está en `app/Modules/Core/README.md`.

```php
public function record(
    string $action,                     // "<module-key>.<entity>.<verb>", p. ej. "cobro.exclusion.created"
    ?string $subjectType = null,        // p. ej. "client" o "cobro_exclusion"
    int|string|null $subjectId = null,
    array $changes = [],                // campo => ['old' => …, 'new' => …]; al crear o borrar, campo => valor
    array $context = [],                // datos extra, p. ej. el lote o el motivo
): void;
```

Lanza `InvalidArgumentException` si `$action` no sigue el patrón (minúsculas, `snake_case`, tres segmentos o más). Nunca incluyas secretos ni tokens en `$changes` o `$context`.

### 6.8 `IngestaSink`

Recibe los lotes del robot (y las cargas manuales) y guarda el historial. No filtra por usuario: quien llama autoriza.

| Método | Qué hace | Lanza |
|---|---|---|
| `receive(IncomingBatch $batch): LoadRecord` | Valida, guarda una instantánea con fecha (nunca sobrescribe), registra la carga `Accepted` y despacha `BatchAccepted` una vez. Idempotente por `batchId`: un lote repetido devuelve la carga original y no despacha nada. Un lote rechazado queda en el historial como `Rejected` con su error, no guarda nada más y su `batchId` se puede reenviar. | `InvalidBatch` |
| `rows(int $loadId): iterable` | Filas de la carga en el orden recibido, de forma perezosa; vacío si fue rechazada. | `RecordNotFound` |
| `latest(Dataset $dataset, CompanyCode $company): ?LoadRecord` | Instantánea vigente: la carga `Accepted` con el corte más reciente (en empate, la última recibida). | — |
| `history(?Dataset $dataset = null, ?CompanyCode $company = null, int $limit = 30): array` | `list<LoadRecord>` aceptadas y rechazadas, más reciente primero; `null` no filtra. | `InvalidArgumentException` |

**Formato de las filas.** Un arreglo asociativo por fila, con las columnas `snake_case` de `etl/esquema.py` (los nombres «pg»), en el orden que envió el robot:

- `cartera` (`Dataset::Receivables`), una fila por cuota de factura: `slp_code`, `email_asesor`, `codigo_sn`, `nombre_sn`, `nit`, `grupo`, `municipio`, `cuenta_visible`, `tipo_doc`, `documento`, `documento_base`, `referencia_1`, `no_referencia`, `asesor`, `total_plazos`, `no_plazo`, `condicion_pago`, `fecha_contabilizacion`, `fecha_vencimiento`, `fecha_documento`, `dias`, `limite_credito`, `importe_original`, `base_gravable`, `saldo_base`, `saldo_vencido`, `valor_abonado`, `sin_vencer`, `valor_cheques`, `d_0_30`, `d_31_60`, `d_61_90`, `d_91_120`, `d_121_150`, `d_151_180`, `d_mas_180`, `saldo`, `rango`.
- `asesores` (`Dataset::Advisors`): `slp_code`, `nombre`, `email`, `activo`, `clientes`.
- `contactos`, `ventas`, `recaudos`, `cruces`, `maestro_clientes` y `maestro_vendedores`: las columnas que Ingesta agregue a `etl/esquema.py` junto con sus consultas, con las mismas reglas.

**Valores:** columnas enteras como `int`; numéricas como cadena decimal con punto y sin separador de miles (`"1234567.89"`), para que los consumidores conserven montos exactos; fechas como `"Y-m-d"`; texto como `string`; un valor ausente es `null`.

**Firma del robot.** Cada petición del robot lleva un HMAC-SHA256 (`RequestSigner`) sobre el timestamp, `POST`, la ruta y el SHA-256 del cuerpo. La ruta es la de la ruta de Laravel que la atiende, con sus parámetros puestos (`/api/ingesta/cartera`, `/api/ingesta/reportes`): `VerifyRobotSignature` la arma desde la plantilla de la ruta, nunca desde la URL de la petición, así que un subdirectorio o un proxy no la rompen y una firma hecha para una ruta se rechaza en otra. Para los lotes la cadena es la misma de siempre (`/api/ingesta/{lote}`), la que firma `etl/sinks/http_sink.py`.

**Reportes de falla.** `POST /api/ingesta/reportes` (`ingesta.api.reportes.store`, mismo límite y misma firma) recibe un objeto JSON de hasta 8 KB cuando el robot no pudo cargar un lote: `report_id` y `run_id` (UUID), `company`, `dataset`, `slot` y `occurred_at` (ISO 8601 con desfase), `stage` (`FailureStage`, las etapas de `etl/run_etl.py`), `cause` (`FailureCause`), `transient`, `attempt`, `max_attempts` (hasta 10), `final` y `message`. El servidor pone el origen `robot`. `RecordLoadFailure` limpia el mensaje, lo corta a 300 caracteres y lo guarda en `ingesta_load_failures` una vez por `report_id`: 201 si es nuevo, 200 con `duplicate: true` si se repite. Un reporte nuevo con `final: true` pone en la cola `SendLoadFailureAlert`, que avisa por correo a `ingesta.alert_recipients` una sola vez por empresa, lote y hora programada (`ingesta_load_alerts`), y antes deja un aviso `ingesta.carga` en la campana (§6.18) de esos destinatarios y de los administradores, con su propio reclamo, que lleva al historial de cargas. Es interno de Ingesta, no un contrato; el formato completo está en el README del módulo.

### 6.9 Flujo de `BatchAccepted`

Los consumidores nunca llaman `receive()`: escuchan el evento y leen las filas.

```
Robot ──POST /api/ingesta/{lote} (HMAC sobre la ruta)──▶ Ingesta arma IncomingBatch
        └─ IngestaSink::receive() valida, guarda y registra LoadRecord (Accepted)
            └─ event(new BatchAccepted($load))          ← una vez por lote aceptado
                ├─ Core: cartera, asesores, contactos
                └─ Comisiones: ventas, recaudos, cruces, maestro_clientes, maestro_vendedores
                    └─ app(IngestaSink::class)->rows($event->load->id)
```

```php
// En bootModule() de Core:
Event::listen(BatchAccepted::class, ImportReceivablesSnapshot::class);

// El listener filtra por dataset y va a la cola si el trabajo es pesado:
final class ImportReceivablesSnapshot implements ShouldQueue
{
    public function handle(BatchAccepted $event): void
    {
        if ($event->load->dataset !== Dataset::Receivables) {
            return;
        }

        foreach (app(IngestaSink::class)->rows($event->load->id) as $row) {
            // ...
        }
    }
}
```

`BatchAccepted` tiene una sola propiedad: `public readonly LoadRecord $load`. No se despacha para un `batchId` repetido ni para un lote rechazado.

Ingesta también lo escucha (`LoadNotices`): cada carga aceptada, del robot o manual, resuelve los avisos `ingesta.carga:{empresa}:{lote}` de su empresa y lote. Además, `ingesta:vigilar-carga` corre 30 minutos después de cada hora de `etl/horarios.json` y, si desde esa hora no llegó ninguna carga aceptada de cartera (de cualquier origen) ni un reporte final de falla, avisa por correo y en la campana con el mismo aviso, que también resuelve la siguiente carga aceptada.

### 6.10 `MailSender`

Envía correo por Microsoft Graph (`sendMail`) desde el buzón de cada empresa: `segurex.info@segurex.com` para SGX y `derivados.info@derivadoscol.com` para SDC. La app solo tiene permisos de Graph sobre esos dos buzones.

| Método | Qué hace | Lanza |
|---|---|---|
| `send(OutgoingMail $mail): SentMail` | Envía en el momento; para envíos masivos, pon en cola el job que llama. Con `OutgoingMail::$clientId` guarda los ids para unir respuestas y rebotes. **No** escribe la bitácora: quien manda correo a un cliente registra `ActivityType::EmailSent`. | `MailNotSent` (no se envió nada) |

### 6.11 `MailboxReader`

Respuestas y rebotes de los buzones, unidos al cliente por conversación, Message-ID enviado o remitente. Lee lo que Cobro ya sincronizó: nunca llama a Graph al pintar una página. Sigue §6.2.

| Método | Qué hace | Lanza |
|---|---|---|
| `forClient(int $clientId, int $limit = 20): array` | `list<InboundMail>` del cliente, más reciente primero; vacía si no existe o está fuera del alcance. | `InvalidArgumentException` |
| `unreadCount(?CompanyCode $company = null): int` | Mensajes sin leer (respuestas y rebotes unidos a un envío, con cliente o sin él; los demás no se guardan) de una empresa, o de las de `CurrentCompany::scope()` con `null`. | — |

### 6.12 `RecaudoProvider`

Recaudo: suma de créditos bancarios por fecha de movimiento. Los movimientos llegan al día siguiente (día vencido), así que el día actual normalmente falta. No filtra por usuario. Fechas por día calendario en America/Bogota; rangos inclusivos; montos en pesos.

| Método | Qué hace | Lanza |
|---|---|---|
| `daily(CarbonImmutable $from, CarbonImmutable $to, ?CompanyCode $company = null): array` | `list<DailyCollection>`, una por día y empresa con al menos un crédito, por fecha y luego empresa. | `InvalidArgumentException` |
| `weekly(CarbonImmutable $from, CarbonImmutable $to, ?CompanyCode $company = null): array` | `list<WeeklyCollection>` por semana ISO (lunes a domingo) y empresa. Solo suma días del rango (la primera y la última semana pueden ser parciales); omite semanas sin créditos. | `InvalidArgumentException` |

### 6.13 Objetos de datos (`Contracts\Data`)

Todos son `final readonly`. Los campos van en el orden del constructor; los que tienen valor por defecto lo muestran.

**Empresa, marca y usuarios**

| Clase | Campos | Métodos |
|---|---|---|
| `Company` | `code: CompanyCode`, `name: string`, `graceDays: int`, `palette: BrandPalette`, `features: list<CompanyFeature> = []` | `has(CompanyFeature): bool` |
| `BrandPalette` | `accent`, `button`, `ink`, `text`, `tint`, `head`, `darkAccent`, `darkInk`, `darkText`, `darkTint`, `darkHead` (todos `string` hex `#rgb`, `#rrggbb` o `#rrggbbaa`; si no, `InvalidArgumentException`). Marca v2 (skill `frontend-marca-sgx-sydc-v2`) | `neutral()`, `official(CompanyCode)`, `toCssVariables(bool $dark = false): array` → `--brand-accent`, `--brand-button`, `--brand-ink`, `--brand-text`, `--brand-tint`, `--brand-head`; en oscuro todas menos `--brand-button` toman su variante `dark*` |
| `UserRef` | `id: int`, `name: string`, `email: string` | — |

`graceDays` son los días después del vencimiento antes de que la factura cuente como vencida para el estado del cliente (SGX 15 y SDC 5 por defecto; Core los guarda como parámetro). Las edades de la deuda los ignoran.

`features` son las funciones que usa la empresa (`config('core.companies.<CODE>.features')`; ver `CompanyFeature` en §6.14): SGX todas, SDC ninguna. Pregunta con `$company->has(CompanyFeature::Soportes)` o, para las empresas a la vista, `CompanyFeature::Soportes->inAny($currentCompany->scope())`. El middleware de ruta `company.feature:<valor>`, que registra Core, responde 404 cuando a todas las empresas de `CurrentCompany::scope()` les falta la función (`CompanyFeature::isOffIn()`; en la vista de grupo basta con una que la tenga). Un usuario sin empresas, como un rol solo de módulo, pasa. Va después de `auth`.

**Cartera**

| Clase | Campos | Métodos |
|---|---|---|
| `ClientSummary` | `id: int`, `company: CompanyCode`, `code: string` (OCRD.CardCode), `name: string`, `taxId: string` (NIT), `status: ClientStatus`, `balance: float`, `overdue: float`, `maxDaysOverdue: int`, `advisor: ?Advisor = null`, `manager: ?UserRef = null` (gestor responsable), `lastActivityAt: ?CarbonImmutable = null`, `group: ?string = null` (grupo de SAP, la columna `grupo` del robot; el mismo valor que `ClientDetail::$group`) | — |
| `ClientDetail` | `summary: ClientSummary`, `creditLimit: ?float = null` (cupo), `group: ?string = null`, `city: ?string = null`, `paymentTerms: ?string = null`, `contacts: list<Contact> = []` | `emails(): list<string>` (únicos, principales primero) |
| `Contact` | `name: ?string = null`, `email: ?string = null`, `phone: ?string = null`, `position: ?string = null`, `isPrimary: bool = false` | — |
| `Invoice` | `id: int`, `company: CompanyCode`, `clientId: int`, `documentNumber: string`, `documentType: string`, `issuedAt: CarbonImmutable`, `dueAt: CarbonImmutable`, `amount: float`, `balance: float`, `daysOverdue: int`, `advisorCode: ?int = null`, `amountBeforeTax: ?float = null`, `balanceBeforeTax: ?float = null` | — |
| `Advisor` | `company: CompanyCode`, `code: int` (OSLP.SlpCode), `name: string`, `email: ?string = null`, `active: bool = true`, `userId: ?int = null` | — |
| `ClientQuery` | `search: ?string = null`, `statuses: list<ClientStatus> = []`, `advisorCode: ?int = null`, `companies: list<CompanyCode> = []`, `onlyOverdue: bool = false`, `inactiveSince: ?CarbonImmutable = null`, `sort: string = 'name'`, `direction: string = 'asc'`, `managerUserId: ?int = null`, `unassigned: bool = false`, `group: ?string = null` (solo ese grupo de SAP tras quitar espacios de los extremos, comparado como lo hace la base: MySQL no distingue mayúsculas ni tildes; pásale un valor leído de `ClientSummary::$group`; vacío no filtra) | `SORTS` = `name`, `balance`, `overdue`, `days_overdue`, `status`, `last_activity`; `DIRECTIONS` = `asc`, `desc` |
| `PortfolioTotals` | `cutoffDate: ?CarbonImmutable`, `total: float`, `overdue: float`, `clientCount: int`, `overdueClientCount: int`, `aging: AgingBuckets` | `empty()`, `overduePercent(): float` (0 a 100) |
| `AgingBuckets` | `notDue`, `days1To30`, `days31To60`, `days61To90`, `over90` (todos `float = 0`) | `total()`, `overdue()` |

`daysOverdue` va del vencimiento al corte: positivo = vencida, 0 = vence en el corte, negativo = aún no vence. `amountBeforeTax` y `balanceBeforeTax` son el valor y el saldo sin IVA (`base_gravable` y `saldo_base` del lote `cartera`); `null` cuando la instantánea no los trae (cargas manuales y anteriores). `managerUserId` deja los clientes de ese gestor («Mi cartera») y `unassigned`, los que no tienen («Sin asignar»). `ClientQuery` y `CommitmentQuery` lanzan `InvalidArgumentException` con un `sort` o `direction` no permitido, y `ClientQuery` también si llegan `managerUserId` y `unassigned` juntos; los empates se resuelven por nombre y luego id (clientes) o por id (compromisos).

**Compromisos y bitácora**

| Clase | Campos |
|---|---|
| `Commitment` | `id: int`, `company: CompanyCode`, `clientId: int`, `clientName: string`, `advisorCode: ?int`, `amount: float`, `dueDate: CarbonImmutable`, `status: CommitmentStatus`, `notes: ?string`, `createdBy: UserRef`, `createdAt: CarbonImmutable`, `fulfilledAt: ?CarbonImmutable = null` |
| `NewCommitment` | `clientId: int`, `dueDate: CarbonImmutable`, `amount: float`, `notes: ?string = null` |
| `CommitmentChanges` | `dueDate: ?CarbonImmutable = null`, `amount: ?float = null`, `notes: ?string = null` (`null` deja el campo igual; las notas no se pueden borrar así) |
| `CommitmentQuery` | `clientId: ?int = null`, `advisorCode: ?int = null`, `statuses: list<CommitmentStatus> = []`, `dueFrom: ?CarbonImmutable = null`, `dueTo: ?CarbonImmutable = null`, `companies: list<CompanyCode> = []`, `sort: string = 'due_date'`, `direction: string = 'asc'`; `SORTS` = `due_date`, `amount`, `created_at` |
| `Activity` | `id: int`, `clientId: int`, `clientName: string`, `type: ActivityType`, `summary: string`, `details: ?string`, `result: ?string`, `user: ?UserRef`, `occurredAt: CarbonImmutable`, `metadata: array<string, scalar\|null> = []` |
| `NewActivity` | `clientId: int`, `type: ActivityType`, `summary: string`, `details: ?string = null`, `result: ?string = null`, `occurredAt: ?CarbonImmutable = null` (null = ahora), `metadata: array<string, scalar\|null> = []` (p. ej. `['commitment_id' => 12]`) |

**Ingesta, correo y recaudo**

| Clase | Campos |
|---|---|
| `IncomingBatch` | `dataset: Dataset`, `company: CompanyCode`, `cutoffDate: CarbonImmutable`, `source: LoadSource`, `batchId: string` (único entre datasets y empresas), `rows: list<array<string, scalar\|null>>`, `receivedBy: ?int = null` (usuario de una carga manual) |
| `LoadRecord` | `id: int`, `dataset: Dataset`, `company: CompanyCode`, `cutoffDate: CarbonImmutable`, `source: LoadSource`, `status: LoadStatus`, `rowCount: int`, `total: ?float`, `overdue: ?float` (solo cartera: suma de `saldo` y de `saldo` con `dias > 0`), `receivedAt: CarbonImmutable`, `receivedBy: ?UserRef = null`, `error: ?string = null` |
| `OutgoingMail` | `company: CompanyCode`, `to: list<string>`, `subject: string`, `html: string`, `cc: list<string> = []`, `replyTo: ?string = null`, `attachments: list<MailAttachment> = []`, `clientId: ?int = null`, `category: string = 'general'` (p. ej. `cobro_semanal`, `circularizacion`, `prueba`, `alerta`). Lanza `InvalidArgumentException` sin destinatarios o con uno vacío. |
| `MailAttachment` | `filename: string`, `contentType: string`, `content: string` (bytes crudos, sin base64), `contentId: ?string = null`. Con `contentId` el adjunto va en línea y el HTML lo muestra con `<img src="cid:{contentId}">` (solo PNG: Outlook y Gmail no muestran SVG); `isInline()` lo dice. El `contentId` solo admite letras, números, `.`, `_`, `@` y `-`; si no, lanza `InvalidArgumentException`. |
| `SentMail` | `mailbox: string`, `internetMessageId: string` (con `< >`), `conversationId: ?string`, `sentAt: CarbonImmutable` |
| `InboundMail` | `id: string`, `company: CompanyCode`, `clientId: ?int`, `from: string`, `subject: string`, `preview: string`, `receivedAt: CarbonImmutable`, `isBounce: bool = false`, `bounceReason: ?string = null`, `conversationId: ?string = null`, `read: bool = false`, `url: ?string = null` |
| `DailyCollection` | `date: CarbonImmutable`, `company: CompanyCode`, `total: float`, `byBank: array<string, float>` (llave = valor de `Bank`), `movementCount: int` |
| `WeeklyCollection` | `weekStart: CarbonImmutable` (lunes), `weekEnd: CarbonImmutable` (domingo), `company: CompanyCode`, `total: float`, `byBank: array<string, float>` |
| `MailRunResults` | `company: CompanyCode`, `kind: MailRunKind`, `from: CarbonImmutable`, `to: CarbonImmutable` (solo fecha, inclusivas), `runs: int` (lotes programados en el período), `sent: int` (clientes cuyo correo recibió el buzón: `enviado` o `rebotado`), `bounced: int` (rebotó en un destinatario propio; la copia que rebota no cuenta), `withoutEmail: int` (clientes sin correo), `failed: int` (clientes cuyo envío falló: `fallido`), `replies: int` (clientes enviados que respondieron al menos una vez; un rebote no es respuesta). Métodos: `empty(CompanyCode, MailRunKind, from, to)` y `delivered(): int` (`sent − bounced`). Lanza `InvalidArgumentException` con un conteo negativo o con más rebotes o respuestas que envíos. |

### 6.14 Enums (`Contracts\Enums`)

Todos son `string` y usan el trait `HasOptions`: `label()` da el texto en español y `Enum::options()` devuelve `valor => etiqueta` para `<x-ui.select>` y reglas de validación.

| Enum | Caso → valor («etiqueta») |
|---|---|
| `CompanyCode` | `SGX` → `SGX` («Segurex Latam»), `SDC` → `SDC` («Soluciones y Derivados»). La vista de grupo no es un caso: los contratos la representan con `null`. |
| `CompanyFeature` (sin `HasOptions` ni `label()`; valor = llave de `core.companies.<CODE>.features`) | `Soportes` → `soportes` (soportes de pago), `AdvisorPortal` → `advisor_portal` (el asesor ve su propia cartera), `Comisiones` → `comisiones`, `AdvisorWritesCommitments` → `advisor_writes_commitments` (el asesor del cliente escribe sus compromisos; si no, cartera). Métodos `inAny(list<Company>): bool` e `isOffIn(list<Company>): bool` (a todas les falta; falso con la lista vacía). |
| `ClientStatus` (orden = columnas del Kanban) | `Current` → `al_dia` («Al día»), `DueSoon` → `por_vencer` («Por vencer»), `Overdue` → `vencida` («Vencida»), `Committed` → `compromiso` («Compromiso»), `Defaulted` → `incumplido` («Incumplido»), `PaymentReceived` → `pago_recibido` («Pago recibido»), `Legal` → `juridico` («Jurídico») |
| `CommitmentStatus` | `Pending` → `pendiente` («Pendiente»), `Fulfilled` → `cumplido` («Cumplido»), `Broken` → `incumplido` («Incumplido»), `Cancelled` → `anulado` («Anulado»), `PartiallyPaid` → `abonado` («Abonado») |
| `ActivityType` | `Call` → `llamada` («Llamada»), `Note` → `nota` («Nota»), `Commitment` → `compromiso` («Compromiso de pago»), `DiscountOffered` → `descuento` («Descuento ofrecido»), `EmailSent` → `correo_enviado` («Correo enviado»), `EmailReceived` → `correo_recibido` («Correo recibido»), `StatusChange` → `cambio_estado` («Cambio de estado»), `System` → `sistema` («Sistema») |
| `Dataset` (valor = segmento `{lote}`) | `Receivables` → `cartera` («Cartera»), `Advisors` → `asesores` («Asesores»), `Contacts` → `contactos` («Contactos»), `Sales` → `ventas` («Ventas»), `Collections` → `recaudos` («Recaudos»), `Offsets` → `cruces` («Cruces»), `CustomerMaster` → `maestro_clientes` («Maestro de clientes»), `SalesRepMaster` → `maestro_vendedores` («Maestro de vendedores») |
| `LoadSource` | `Robot` → `robot` («Robot»), `Manual` → `manual` («Carga manual») |
| `LoadStatus` | `Accepted` → `aceptada` («Aceptada»), `Rejected` → `rechazada` («Rechazada») |
| `Bank` | `Bogota` → `bogota` («Banco de Bogotá»), `Davivienda` → `davivienda` («Davivienda»), `Bancolombia` → `bancolombia` («Bancolombia»), `Miami` → `miami` («Miami») |
| `MailRunKind` (valor = tipo de lote de Cobro y categoría de `OutgoingMail`) | `WeeklyCollection` → `cobro_semanal` («Cobro semanal»), `Circularization` → `circularizacion` («Circularización») |
| `Role` (valor = rol de Spatie) | `Admin` → `admin` («Administrador»), `PortfolioManager` → `gerente_cartera` («Gerente de cartera»), `PortfolioAnalyst` → `analista_cartera` («Analista de cartera»), `SalesAdvisor` → `asesor` («Asesor comercial»), `SalesManager` → `gerente_comercial` («Gerente comercial»), `Treasury` → `tesoreria` («Tesorería»), `SuperAdmin` → `superadmin` («Superadministrador»; `options()` no lo incluye) |

En `ClientStatus`, los estados automáticos (`Current`, `DueSoon`, `Overdue`, `PaymentReceived`) se recalculan con cada instantánea y los días de gracia; los manuales (`Committed`, `Defaulted`, `Legal`) sobreviven a nuevas instantáneas mientras el cliente tenga saldo. Las reglas son de Core.

### 6.15 Excepciones (`Contracts\Exceptions`)

Todas extienden `ContractException` (abstracta, `RuntimeException`), así que se pueden atrapar como familia. Sus mensajes son para logs (inglés); el módulo muestra su propio texto en español.

| Excepción | Cuándo | Datos |
|---|---|---|
| `RecordNotFound` | Id inexistente o fuera del alcance (se ven igual a propósito). Un controlador responde 404 (`abort(404)`). | `$type`, `$id`; `RecordNotFound::for(string $type, int\|string $id)` |
| `CompanyNotAvailable` | `switchTo()` con una empresa o vista de grupo no disponible. | `$company: ?CompanyCode`; `forCompany()`, `groupView()` |
| `InvalidBatch` | `IngestaSink::receive()` rechazó el lote. | `errors(): array<string, list<string>>` con llaves tipo `rows.3.saldo` |
| `MailNotSent` | Graph no aceptó el correo; la causa va en `getPrevious()`. Nunca trae credenciales. | — |

Los contratos también lanzan `InvalidArgumentException`, `DomainException` e `Illuminate\Auth\Access\AuthorizationException` (Laravel responde 403).

### 6.16 Convenciones

- **Montos:** `float` en pesos colombianos, para mostrar y sumar. Las filas de ingesta traen cadenas decimales exactas; Comisiones calcula con aritmética exacta sobre ellas, no con `float`.
- **Fechas:** `CarbonImmutable`; las de solo fecha están al inicio del día en America/Bogota.
- **DTO:** `final readonly`; para «cambiar» uno, crea otro.
- **Listas:** `list<…>` en orden documentado; las páginas son `Illuminate\Contracts\Pagination\LengthAwarePaginator` que leen `?page=`. `<x-ui.pagination>` conserva en sus enlaces la búsqueda, los filtros y el orden de la URL actual.
- **Ids:** los de cliente, compromiso, factura y carga son ids de la plataforma, no de SAP (`ClientSummary::$code` es el código de SAP).

### 6.17 `MailRunResultsProvider`

Resultados de los lotes de correo de Cobro (cobro semanal y circularización) por empresa, tipo y período: clientes enviados, rebotados, sin correo, con envío fallido y que respondieron. Lo implementa Cobro con las tablas del informe de entrega; una respuesta se une al envío del cliente por su id o, si el cliente no lo guardó, por su Message-ID. No filtra por usuario: autoriza quien llama (p. ej. el tablero de gerencia).

Un lote entra en el período cuando su fecha programada, como día calendario en America/Bogota, cae en el rango; los dos extremos son inclusivos y de `$from` y `$to` solo cuenta la fecha. Los correos de prueba nunca son lotes, así que nunca cuentan. Las respuestas cuentan cuando lleguen, aunque sea después del período.

| Método | Qué hace | Lanza |
|---|---|---|
| `results(CompanyCode $company, MailRunKind $kind, CarbonImmutable $from, CarbonImmutable $to): MailRunResults` | Suma los lotes de la empresa y el tipo programados en el período; todo en cero si no hay ninguno. | `InvalidArgumentException` (`$from` posterior a `$to`) |

### 6.18 `AvisoService`

Avisos dentro de la plataforma (la campana del layout). Un módulo envía un `Aviso` y Core guarda un `Notice` por destinatario en la tabla `notices`. No filtra por usuario: quien llama elige los destinatarios (ids de `users`). Lo implementa `Infrastructure\Notices\EloquentAvisoService`, registrado como **singleton** para que los resolvedores de enlaces sobrevivan a la petición y a cada job de un worker.

Cada aviso tiene dos estados independientes:

- **No leído → leído:** el destinatario lo abrió o lo marcó en la campana. Solo lo cambia la bandeja de Core.
- **Abierto → resuelto («hecho»):** lo que pedía ya no hace falta (p. ej. se saldó el compromiso). El módulo que lo envió llama `resolve()` con la `key` que le dio; se resuelve para todos los destinatarios, lo hayan leído o no.

| Método | Qué hace | Lanza |
|---|---|---|
| `send(Aviso $aviso): void` | Guarda un aviso no leído y abierto por cada destinatario distinto. Escribe dentro de la transacción de quien llama, sin esperar el commit: si esa transacción se deshace, no queda ningún aviso. | — (`Aviso` valida al construirse) |
| `resolve(string $key): int` | Marca `resolved_at` en todos los avisos abiertos con esa `key` y devuelve cuántos. Los ya resueltos conservan su fecha; no toca la lectura. | — |
| `linkUsing(string $kind, Closure $resolver): void` | Registra a dónde lleva un aviso de ese tipo: `fn (Notice $notice): ?string` devuelve la URL para el usuario con sesión, o `null` para pasar. Varios por tipo: corren en el orden de registro y gana la primera URL; sin respuesta, el aviso no tiene enlace. | — |

`Aviso` lanza `InvalidArgumentException` si no hay destinatarios o alguno no es un entero positivo (los repetidos se descartan), si `kind` (hasta 40) o `title` (hasta 160) están en blanco o son muy largos, si `company` no es un código de tres letras mayúsculas (`SGX`, `SDC`), si `subjectType` pasa de 20 o si `key` está en blanco o pasa de 80. Usa como `kind` la clave del módulo con un sufijo (`cartera.compromiso`) y como `key` algo que identifique lo que el aviso pide (`commitment:12:partial`).

Los resolvedores se registran en `bootModule()`:

```php
protected function bootModule(): void
{
    $this->app->make(AvisoService::class)->linkUsing(
        'commitment.remaining',
        fn (Notice $notice): ?string => $notice->subjectType === 'client' && $notice->subjectId !== null
            ? route('cartera.clientes.show', $notice->subjectId)
            : null,
    );
}
```

El primer tipo de aviso es `commitment.remaining`, que Core envía al abonar un compromiso (§6.5) con sujeto `client`. Core no registra su enlace: lo registran los módulos que muestran la ficha del cliente. Cartera lo registra (`Application/Commitments/RemainingBalanceLink`): lleva a su ficha a quien tiene `cartera.view` y, si además escribe los compromisos de la empresa del cliente, abre «Nuevo compromiso» con el saldo como valor. Asesores también (`Application/Commitments/RemainingBalanceLink`): lleva a su ficha a quien tiene `asesores.view`, solo en las empresas de `asesores.commitment_companies`, y abre «Nuevo compromiso» con el saldo a quien tiene `asesores.manage`. Cada uno devuelve `null` sin el permiso de ver de su módulo, así que el asesor recibe el enlace de Asesores y el equipo de cartera el de Cartera.

La bandeja (listar, contar los no leídos, marcar como leído y resolver el enlace de un aviso) es interna de Core y no está en el contrato: `EloquentAvisoService::forUser()`, `latest()`, `unreadCount()` (no leídos y abiertos), `markRead()` (`null` si el aviso no es del usuario), `markAllRead()` y `link()`.

**La campana y la página.** El layout pinta `<x-core::notice-bell />` antes del menú de la cuenta, solo para un usuario guardado (no para invitados ni para el usuario de la galería). El número de la campana cuenta los avisos **no leídos y abiertos** (`unreadCount()`): uno resuelto nunca suma ni se ve como no leído; arriba de 9 muestra «9+». El panel lista los 10 más nuevos (`latest()`), con el botón «Marcar todo como leído» si hay alguno sin leer y el enlace «Ver todos» a `GET /avisos` (`core.avisos.index`): 20 por página, pestañas «Todos» y «No leídos» (`?filtro=no-leidos`) y la empresa del aviso. Cada aviso enlaza a `GET /avisos/{notice}` (`core.avisos.open`), que lo marca como leído y redirige a `link()` o, sin resolvedor que responda, a `/avisos`; el aviso de otro usuario da 404 sin tocarlo. `POST /avisos/leer-todos` (`core.avisos.read-all`) marca leídos todos los del usuario.

---

## 7. Fakes para pruebas

`tests/Fakes` tiene un fake en memoria por contrato. Úsalos mientras el módulo real no esté en `main` y siempre que una prueba no deba depender de otro módulo.

### 7.1 Instalar

```php
use Tests\Fakes\ContractFakes;

$fakes = ContractFakes::install($this->app);
```

Enlaza los once fakes como instancias del contenedor y devuelve un `ContractFakes` con las propiedades `currentCompany`, `cartera`, `compromisos`, `gestiones`, `audit`, `ingesta`, `mail`, `mailbox`, `recaudo`, `mailRuns` y `avisos`. Los fakes vienen conectados: cartera, compromisos y buzón siguen a `currentCompany`; compromisos y bitácora conocen los clientes de `cartera` y respetan su alcance.

> **Ojo:** `currentCompany` arranca con SGX activa y SGX y SDC disponibles. Un cliente SDC no aparece hasta que cambies de empresa: `$fakes->currentCompany->switchTo(CompanyCode::SDC)` o `switchTo(null)` para la vista de grupo.

### 7.2 Constructores `Make::…`

`Tests\Fakes\Make` arma datos de contrato con valores colombianos de ejemplo. Todos los argumentos son opcionales y con nombre. Los ids salen de una secuencia compartida (no afirmes su valor exacto) y las fechas son relativas a `now()` (usa `travelTo()` para fijarlas).

| Método | Devuelve | Valores por defecto útiles |
|---|---|---|
| `Make::company()` | `Company` | SGX, gracia 15 (SDC: 5), paleta oficial |
| `Make::userRef()` | `UserRef` | «María Paula Rojas» |
| `Make::advisor()` | `Advisor` | SGX, «Carlos Pérez», activo |
| `Make::contact()` | `Contact` | «Laura Martínez», `tesoreria@cliente.example`, no principal |
| `Make::client()` | `ClientSummary` | SGX, «Ferretería El Tornillo SAS», `Current`, saldos en 0 |
| `Make::clientDetail()` | `ClientDetail` | Un cliente nuevo, cupo 50.000.000 y un contacto principal |
| `Make::invoice()` | `Invoice` | `clientId: 1`, 1.000.000, vence hoy menos `daysOverdue`, sin valores antes de IVA |
| `Make::commitment()` | `Commitment` | `Pending`, 2.500.000, vence en 7 días |
| `Make::activity()` | `Activity` | Llamada; sin usuario si es `System` o `bySystem: true` |
| `Make::loadRecord()` | `LoadRecord` | Cartera SGX, robot, aceptada, corte hoy |
| `Make::inboundMail()` | `InboundMail` | Respuesta de `tesoreria@cliente.example` al cliente 1 |
| `Make::dailyCollection()` | `DailyCollection` | Ayer, SGX, 12.500.000 en Bancolombia |
| `Make::nextId()` | `int` | Siguiente id de la secuencia |

### 7.3 Ayudas de cada fake

| Fake | Preparar | Afirmar o inspeccionar |
|---|---|---|
| `FakeCurrentCompany` | `new FakeCurrentCompany(?CompanyCode $active = SGX, array $available = [SGX, SDC], array $graceDays = ['SGX' => 15, 'SDC' => 5])`, `::group()`, `::guest()`, `switchTo()`. Como el contrato, lanza `CompanyNotAvailable` con una activa que no está disponible o con `$active = null` y una sola empresa (la vista de grupo exige dos; sin empresas es un invitado). | Métodos del contrato |
| `FakeCarteraRepository` | `addClient(ClientDetail $client, Invoice ...$invoices)`, `addAdvisor(Advisor ...)`, `addHistory(PortfolioTotals ...)`, `addClosingSnapshot(CompanyCode $company, int $year, int $month, CarteraRepository $snapshot)`, `restrictToAdvisor(?int $code)`, propiedad `cutoffDate` | Métodos del contrato |
| `FakeCompromisoService` | `actingAs(UserRef)`, `knowClient(int $id, string $name, CompanyCode $company = SGX, ?int $advisorCode = null)`, `add(Commitment ...)`, `denyAuthorization(bool $deny = true)` | `all()`, `cancellationReason(int)`, `assertCreated(?callable $filter = null)`, `assertNothingCreated()` |
| `FakeGestionLogger` | `actingAs(?UserRef)` (`null` = sistema), `knowClient(int, string)`, `add(Activity ...)` | `logged()`, `assertLogged(ActivityType $type, ?int $clientId = null)`, `assertNothingLogged()` |
| `FakeAuditLogger` | — (valida el patrón de `$action`) | `entries()` (`list<AuditEntry>`), `assertRecorded(string $action, ?callable $filter = null)`, `assertNothingRecorded()` |
| `FakeIngestaSink` | `failNextWith(InvalidBatch)` | `received()`, `assertReceived(Dataset $dataset, ?CompanyCode $company = null)`, `assertNothingReceived()` |
| `FakeMailSender` | `failNextWith(MailNotSent)`; constante `MAILBOXES` | `sent()`, `receipts()`, `assertSent(?callable $filter = null, ?int $times = null)`, `assertSentTo(string $email)`, `assertNothingSent()` |
| `FakeMailboxReader` | `add(InboundMail ...)` | Métodos del contrato |
| `FakeRecaudoProvider` | `addDaily(DailyCollection ...)` (`weekly()` se calcula de ahí) | Métodos del contrato |
| `FakeMailRunResultsProvider` | `add(CompanyCode $company, MailRunKind $kind, CarbonImmutable $scheduledFor, int $sent = 0, int $bounced = 0, int $withoutEmail = 0, int $failed = 0, int $replies = 0)`, una llamada por lote (`results()` suma los del período, por día calendario de Bogotá) | Métodos del contrato |
| `FakeAvisoService` | `linkUsing()` como el contrato | `sent()` (`list<Aviso>`), `assertSent(string $kind, ?int $userId = null)`, `assertNothingSent()`, `resolvedKeys()`, `assertResolved(string $key)`, `link(Notice $notice)` |

Diferencias con las implementaciones reales que conviene saber:

- `FakeCarteraRepository` filtra `managerUserId` y `unassigned` con `ClientSummary::$manager`. Calcula `totals()` con las **facturas** agregadas, no con `balance` ni `overdue` del `ClientSummary`; `history()` ignora la consulta. Sin usuario autenticado no vacía resultados: se comporta como una analista que ve todo. `addClient()` lanza `InvalidArgumentException` si una factura es de otro cliente o empresa: créala con `clientId:` y `company:`. `closingSnapshot()` no aplica la regla de Core: devuelve el repositorio que registraste con `addClosingSnapshot()` para esa empresa y mes (otro fake con las facturas del cierre), o `null`.
- `FakeCompromisoService` no escribe en `gestiones` ni en `audit`: afirma esas escrituras en tu propio código, no como efecto del servicio. Su usuario por defecto es `UserRef(1, 'Usuario de prueba', 'prueba@example.com')`. No conoce la regla por empresa ni la de cambio de estado: todo usuario escribe salvo con `denyAuthorization()`. `markBroken()` solo acepta un `Pending` (`DomainException` si no) y no mueve el estado del cliente. `markPartiallyPaid()` sigue las reglas del contrato (`Pending` o `Broken`; monto pagado mayor que cero y menor que el monto, en centavos) pero no envía ni resuelve avisos.
- `FakeIngestaSink` despacha `BatchAccepted` con `event()`: los listeners registrados corren de verdad. Para solo afirmar el despacho, usa `Event::fake([BatchAccepted::class])`.
- `FakeMailboxReader::forClient()` no emula el alcance por cliente.
- `FakeMailSender` numera los envíos: el N-ésimo devuelve `<fake-N@gestor-cartera.test>` y `fake-conversation-N`.
- `FakeAvisoService` no guarda filas: `resolve()` cuenta, como la real, un aviso por destinatario de cada `Aviso` abierto con esa `key`, y lo marca resuelto. No tiene bandeja; `link()` corre los resolvedores como la real. Los que registran los módulos en `bootModule()` quedan en la implementación real, no en el fake.

### 7.4 Emular el alcance de un asesor

`restrictToAdvisor($code)` deja visibles solo los clientes cuyo `advisor->code` es ese; con `null` se levanta. `asSystem()` devuelve una copia sin alcance que comparte los datos del fake original. Así se escriben las pruebas de aislamiento antes de que exista Core:

```php
use App\Modules\Core\Contracts\Data\ClientQuery;
use Tests\Fakes\ContractFakes;
use Tests\Fakes\Make;

it('muestra al asesor solo sus clientes', function () {
    $fakes = ContractFakes::install($this->app);

    $fakes->cartera
        ->addClient(Make::clientDetail(Make::client(name: 'Cliente propio', advisor: Make::advisor(code: 10))))
        ->addClient(Make::clientDetail(Make::client(name: 'Cliente ajeno', advisor: Make::advisor(code: 20))))
        ->restrictToAdvisor(10);

    $names = array_map(fn ($client) => $client->name, [...$fakes->cartera->allClients(new ClientQuery)]);

    expect($names)->toBe(['Cliente propio'])
        ->and($fakes->cartera->asSystem()->totals()->clientCount)->toBe(2);
});
```

---

## 8. Componentes Blade

Los crea la Fase 0a como stubs funcionales sin estilo; Diseño les da el aspecto sin cambiar sus props. La galería `GET /dev/componentes` (nombre `dev.componentes`, vista `design.gallery`) los muestra con sus estados **solo en local**; en cualquier otro entorno responde 404.

### 8.1 Props

En Blade, una prop `camelCase` se pasa en `kebab-case`: `:icon-only="true"`, `caption-hidden`, `label-hidden`, `sort-by`, `sort-direction`, `empty-message`, `trend-label`. «Obligatoria» significa sin valor por defecto.

| Componente | Prop | Tipo | Por defecto | Notas |
|---|---|---|---|---|
| `<x-layouts.app>` | `title` | `?string` | `null` | `<title>`: «título · nombre de la app». Slot: contenido. Atributos extra van a `<body>`. |
| `<x-layouts.guest>` | `title` | `?string` | `null` | Paleta neutra siempre, sin navegación y sin logos de empresa (el encabezado muestra el nombre de la app). Slot: contenido. |
| `<x-ui.page-header>` | `title` | `string` | obligatoria | El único `<h1>` de la página. Slot `actions`. |
| | `context` | `?string` | `null` | Línea corta sobre el título. |
| | `description` | `?string` | `null` | |
| `<x-ui.card>` | `title` | `?string` | `null` | Con título es `<section>` nombrada por su encabezado (id `<id>-title`); sin título, `<div>`. |
| | `description` | `?string` | `null` | |
| | `level` | `int` | `2` | Nivel del encabezado: 2, 3 o 4. Slots: por defecto (cuerpo), `actions`, `footer`. |
| `<x-ui.stat>` | `label` | `string` | obligatoria | |
| | `value` | `?string` | `null` | Ya formateado; vacío muestra «—». Un slot no vacío lo reemplaza (p. ej. `<x-ui.money>`). |
| | `hint` | `?string` | `null` | |
| | `trend` | `?string` | `null` | `up`, `down`, `flat` o `null`. |
| | `trendLabel` | `?string` | `null` | Texto para lectores de pantalla; por defecto «Sube», «Baja» o «Sin cambios». |
| | `tone` | `string` | `'neutral'` | `neutral`, `success`, `warning`, `danger`. |
| | `href` | `?string` | `null` | Con enlace, todo el bloque es `<a>`. |
| `<x-ui.chip>` | `tone` | `string` | `'neutral'` | `neutral` (gris: códigos de empresa y estados apagados), `success`, `warning`, `danger`, `info`. Slot: texto obligatorio. |
| | `dot` | `bool` | `true` | Punto de color decorativo. |
| `<x-ui.button>` | `variant` | `string` | `'primary'` | `primary`, `secondary`, `ghost`, `danger`. |
| | `type` | `string` | `'button'` | `button`, `submit`, `reset`. |
| | `icon` | `?string` | `null` | Nombre de ícono. |
| | `iconOnly` | `bool` | `false` | Exige `icon`; el texto del slot queda oculto a la vista pero nombra el botón. Slot: texto obligatorio. |
| `<x-ui.link-button>` | `href` | `string` | obligatoria | |
| | `variant` | `string` | `'primary'` | Igual que el botón. |
| | `icon` | `?string` | `null` | |
| | `iconOnly` | `bool` | `false` | Exige `icon`. Slot: texto obligatorio. |
| | `external` | `bool` | `false` | Abre en otra pestaña (`rel="noopener noreferrer"`) y lo anuncia. |
| `<x-ui.table>` | `caption` | `string` | obligatoria | También nombra la región con scroll. |
| | `captionHidden` | `bool` | `false` | Oculta el caption a la vista. |
| | `columns` | `array` | `[]` | Cada una: `['key' => string, 'label' => string, 'sortable' => bool, 'align' => 'start'\|'center'\|'end']`. |
| | `sortBy` | `?string` | `null` | `key` de la columna activa. |
| | `sortDirection` | `string` | `'asc'` | `asc` o `desc`. |
| | `emptyMessage` | `string` | `'No hay registros para mostrar.'` | Se muestra si el slot está vacío. Slots: por defecto (filas `<tr>`), `footer` (filas de `<tfoot>`). Atributos extra van a `<table>`. |
| `<x-ui.empty>` | `title` | `string` | obligatoria | |
| | `description` | `?string` | `null` | |
| | `icon` | `?string` | `null` | Slot: acciones (qué hacer). |
| `<x-ui.alert>` | `tone` | `string` | `'info'` | `info`, `success`, `warning`, `danger`. Los dos primeros usan `role="status"`; los otros, `role="alert"`. |
| | `title` | `?string` | `null` | |
| | `dismissible` | `bool` | `false` | Se cierra con Alpine. Slot: cuerpo. |
| `<x-ui.input>` | `name` | `string` | obligatoria | Admite `clientes[0][email]`. |
| | `label` | `string` | obligatoria | |
| | `type` | `string` | `'text'` | Con `password` nunca repinta el valor. |
| | `value` | `mixed` | `null` | `old()` gana después de un envío fallido. |
| | `hint` | `?string` | `null` | |
| | `required` | `bool` | `false` | |
| | `labelHidden` | `bool` | `false` | |
| | `prefix` | `?string` | `null` | |
| | `suffix` | `?string` | `null` | |
| | `id` | `?string` | `null` | Por defecto, derivado de `name`. Atributos extra van a `<input>`. |
| `<x-ui.select>` | `name` | `string` | obligatoria | |
| | `label` | `string` | obligatoria | |
| | `options` | `array` | obligatoria | `valor => etiqueta`, p. ej. `ClientStatus::options()`. |
| | `value` | `mixed` | `null` | Escalar, enum o lista (para `multiple`); `old()` gana. |
| | `placeholder` | `?string` | `null` | Opción vacía al inicio. |
| | `hint` | `?string` | `null` | |
| | `required` | `bool` | `false` | |
| | `labelHidden` | `bool` | `false` | |
| | `id` | `?string` | `null` | Atributos extra van a `<select>`. |
| `<x-ui.checkbox>` | `name` | `string` | obligatoria | Admite listas (`clientes[]`). |
| | `label` | `string` | obligatoria | |
| | `value` | `string\|int\|BackedEnum` | `'1'` | |
| | `checked` | `?bool` | `null` | Después de un envío fallido (hay old input) manda `old()`, aun sobre `checked`: una casilla ausente queda sin marcar. Sin old input, `checked` (`null` = sin marcar). |
| | `hint` | `?string` | `null` | |
| | `id` | `?string` | `null` | Por defecto, de `name` y `value`. Atributos extra van a `<input>`. |
| `<x-ui.textarea>` | `name` | `string` | obligatoria | |
| | `label` | `string` | obligatoria | |
| | `value` | `?string` | `null` | `old()` gana. |
| | `rows` | `int` | `4` | |
| | `hint` | `?string` | `null` | |
| | `required` | `bool` | `false` | |
| | `labelHidden` | `bool` | `false` | |
| | `id` | `?string` | `null` | Atributos extra van a `<textarea>`. |
| `<x-ui.modal>` | `id` | `string` | obligatoria | |
| | `title` | `string` | obligatoria | |
| | `open` | `bool` | `false` | Abre al cargar la página (p. ej. tras un error de validación). Slots: por defecto (cuerpo), `footer`. |
| `<x-ui.tabs>` | `label` | `string` | obligatoria | `aria-label` del `<nav>`. |
| | `items` | `array` | obligatoria | Cada uno: `['key' => string, 'label' => string, 'href' => string, 'count' => ?int]`. |
| | `current` | `?string` | `null` | `key` de la pestaña activa (`aria-current="page"`). |
| `<x-ui.badge-state>` | `state` | `ClientStatus\|string` | obligatoria | Un `string` debe ser un valor de `ClientStatus`. |
| `<x-ui.money>` | `value` | `int\|float\|string\|null` | obligatoria | Cadena numérica permitida (`"1234567.89"`). |
| | `currency` | `string` | `'COP'` | `COP` o `USD`. |
| | `decimals` | `?int` | `null` | `null` = 0 en COP y 2 en USD. |
| | `fallback` | `string` | `'—'` | Para `null` o `''`. |
| `<x-ui.date>` | `value` | `DateTimeInterface\|string\|null` | obligatoria | |
| | `time` | `bool` | `false` | Agrega `HH:MM`. |
| | `fallback` | `string` | `'—'` | Para `null` o texto vacío (sin `<time>`). |
| `<x-ui.icon>` *(adición)* | `name` | `string` | obligatoria | Se pinta como `data-icon="<name>"`. |
| | `label` | `?string` | `null` | Sin etiqueta es decorativo (`aria-hidden`); con ella, `role="img"`. |
| `<x-ui.pagination>` *(adición)* | `paginator` | `Illuminate\Contracts\Pagination\Paginator` | obligatoria | No pinta nada si todo cabe en una página; con `LengthAwarePaginator` muestra «Página X de Y». Sus enlaces conservan la query de la URL actual (búsqueda, filtros, orden), salvo el parámetro de página. |
| | `label` | `string` | `'Paginación'` | `aria-label` del `<nav>`. |
| `<x-ui.money-input>` *(adición)* | `name` | `string` | obligatoria | Campo de monto: un `<x-ui.input>` de texto que muestra pesos al estilo colombiano mientras se escribe (`1.234.567,50`). Ver «Montos en formularios» en §8.2. |
| | `label` | `string` | obligatoria | |
| | `value` | `mixed` | `null` | Limpio: dígitos y, si hay centavos, punto decimal (`1234567.5`); nunca una cifra con formato. `old()` gana. |
| | `decimals` | `int` | `0` | `0` (pesos enteros, teclado numérico) a `2` (centavos, teclado decimal). Otro valor lanza `InvalidArgumentException`. |
| | `hint` | `?string` | `null` | |
| | `required` | `bool` | `false` | |
| | `labelHidden` | `bool` | `false` | |
| | `prefix` | `?string` | `'$'` | |
| | `suffix` | `?string` | `null` | |
| | `id` | `?string` | `null` | Por defecto, derivado de `name`. Atributos extra van al `<input>` (p. ej. `form`). |

### 8.2 Reglas comunes

- **Atributos:** los que no son props pasan al elemento principal (`class`, `id`, `x-*`, `data-*`, `disabled`, `form`…). En los campos de formulario van al `<input>`, `<select>` o `<textarea>`, no al contenedor.
- **Ganchos para Diseño:** el marcado expone `data-part`, `data-tone`, `data-variant`, `data-state`, `data-icon`, `data-icon-only`, `data-trend`, `data-negative`, `data-invalid`, `data-align` y `data-disabled`. Diseño estiliza con ellos y no cambia lo que significan.
- **Colores (marca v2, skill `frontend-marca-sgx-sydc-v2`):** los títulos (página, tarjeta, diálogo, estado vacío, caption de tabla) usan `text-fg`; el texto largo, `text-brand-text` (lo hereda del `<body>`); el secundario, `text-fg-muted`; el texto de marca (enlaces, pestaña activa, línea de contexto), `text-brand-ink`; etiquetas y avisos de marca, `bg-brand-tint text-brand-ink` (el chip `neutral` sigue gris, porque también nombra empresas y estados); los botones, `bg-brand-button text-brand-on-button`. `--brand-accent` va solo en íconos, barras, bordes y puntos, nunca como texto pequeño. Los estados usan los tokens `status-*`. Las vistas de pantalla de los módulos siguen las mismas reglas (`tests/Feature/Design/DesignRulesTest.php` lo comprueba). Una sola familia (Helvetica), sin fuente de display ni tracking negativo.
- **Correos (marca v2, `references/documentos.md` de la skill):** los clientes de correo ignoran las hojas de estilo y las variables CSS, así que las vistas de correo usan estilos en línea: `font-family:Helvetica,Arial,'Helvetica Neue',sans-serif;` y los valores de un `BrandPalette`, nunca un hex de empresa. Una empresa por correo: el del cliente (cobro semanal, circularización) y el aviso de plantilla toman la paleta de la empresa que lo envía; la alerta de Ingesta, la de la empresa sin carga; la aprobación de Comisiones, la de Segurex; la alerta de auditoría y el aviso de rol de asesor, la neutra. Los avisos internos van en una columna de 600 px con la franja `head` y texto blanco, borde `accent`, títulos en `ink`, texto largo en `text` y el enlace como botón `button` con texto blanco; los correos del cliente conservan el formato de cada empresa, con el encabezado de la tabla en `button` (Segurex) o `tint` con `ink` (SDC). Los grises son los neutros de `tokens.css` (`#f5f4f3`, `#e3e0dd`, `#6a6b6e`) y los estados, `#b42318` sobre `#fde7e4` y `#1d7a46` sobre `#e5f3eb`. Sin imágenes: el logo en los correos es trabajo aparte. `DesignRulesTest` comprueba la fuente, los hex de empresa y las imágenes.
- **PDF (marca v2, `references/documentos.md` de la skill):** dompdf no lee variables CSS, así que los PDF de Comisiones (consolidado y recaudo, con el `BrandPalette` de Segurex) y el estado de cuenta de Asesores (con el de la empresa del cliente) llevan su `<style>` con los valores de la paleta, nunca un hex de empresa: la franja `head` con el título en blanco y una regla `accent`, la línea de versión de Comisiones en `text` y la de generación en `#6a6b6e`, títulos, totales y notas en `ink`, texto largo en `text`, encabezados de tabla en `tint` con `ink` y líneas `#e3e0dd`. La fuente es `font-family: Helvetica, Arial, "Helvetica Neue", sans-serif;`: Helvetica es una fuente base de dompdf, así que el PDF no incrusta archivos de fuente y conserva tildes, ñ, «—» y «·». Sin imágenes: la configuración de dompdf (`chroot` a sus fuentes, sin acceso remoto) y las pruebas que exigen PDF sin imágenes no cambian; el logo es trabajo aparte. `DesignRulesTest` comprueba la fuente, los hex de empresa y las imágenes de esas vistas.
- **Valores inválidos:** los componentes fallan en voz alta. `alert`, `button`, `card`, `chip`, `link-button`, `stat`, `table` y `pagination` lanzan `InvalidArgumentException` con un tono, variante, tipo, nivel, tendencia, dirección, alineación o paginador no válido, o sin el texto obligatorio; `money` y `date` también, con un monto o una fecha que no se pueden leer; `badge-state` lanza `ValueError` (`ClientStatus::from()`).
- **Texto solo para lectores de pantalla:** el atributo `data-visually-hidden` (regla en `resources/css/app.css`). Lo usan los botones de solo ícono, las pistas de orden de la tabla, los captions ocultos y las etiquetas con `labelHidden`.
- **Íconos que los componentes ya piden:** `close` (alerta descartable y modal), `sort`, `sort-asc`, `sort-desc` (tabla), `trend-up`, `trend-down`, `trend-flat` (stat). Diseño debe dibujarlos.
- **Modal:** cualquier elemento con `data-modal-open="<id>"` abre el `<dialog>` con ese id; uno con `data-modal-close` cierra su diálogo (`resources/js/app.js`). `:open="true"` lo abre al cargar (`data-modal-autoopen`).

  ```blade
  <x-ui.button data-modal-open="nuevo-compromiso">Nuevo compromiso</x-ui.button>
  <x-ui.modal id="nuevo-compromiso" title="Nuevo compromiso" :open="$errors->any()">…</x-ui.modal>
  ```

- **Llamadas desde Alpine:** usa `window.apiFetch(url, options)` (`resources/js/app.js`), no `fetch()` suelto. Agrega `Accept: application/json`, `X-Requested-With: XMLHttpRequest` y `X-CSRF-TOKEN` (de `<meta name="csrf-token">`, que pintan los layouts), envía la cookie de sesión (`credentials: 'same-origin'`) y convierte a JSON un `body` que sea un objeto o un arreglo (con `Content-Type: application/json`); `FormData` y los textos van tal cual. Los encabezados que pases ganan. Devuelve el `Response` de `fetch()`: revisa `response.ok` (un 422 trae `errors`).

  ```blade
  <div x-data="{
      guardando: false,
      error: null,
      async excluir() {
          this.guardando = true;
          const response = await apiFetch('{{ route('cobro.exclusiones.store') }}', {
              method: 'POST',
              body: { cliente_id: 12, motivo: 'Acuerdo de pago vigente' },
          });
          this.error = response.ok ? null : (await response.json()).message;
          this.guardando = false;
      },
  }">
      <x-ui.button x-on:click="excluir" x-bind:disabled="guardando">Excluir del cobro</x-ui.button>
      <p x-show="error" x-text="error"></p>
  </div>
  ```

- **Pestañas:** son enlaces; no hay paneles del lado del cliente. Cada pestaña es una URL.
- **Orden de tablas:** el encabezado ordenable enlaza a la URL actual con `?sort=<key>&direction=asc|desc` y quita `?page`. Son los mismos nombres de `ClientQuery` y `CommitmentQuery`; usa como `key` un valor de su `SORTS`.
- **Paginación:** siempre `<x-ui.pagination :paginator="$clientes" />`, nunca `->links()`.
- **Mensajes flash:** los layouts pintan `session('status')` como alerta `success` y `session('error')` como alerta `danger`. Redirige con `->with('status', 'Compromiso guardado.')`.
- **Formatos** (`App\Support\Formatting`):
  - `Money::format($value, $currency = 'COP', $decimals = null, $fallback = '—')`: `$ 1.234.567` (espacio sin corte U+00A0), `-$ 1.234.567`, `US$ 1.234,57`.
  - `DateFormat::date()` → `15/10/2026`, `DateFormat::dateTime()` → `15/10/2026 14:05`, `DateFormat::iso()` para `datetime`; todo convertido a America/Bogota.
  - `FieldName::toKey('clientes[0][email]')` → `clientes.0.email`; `FieldName::toId()` → `clientes-0-email`. Con valor, `toId('clientes[]', 'C-001')` → `clientes-C-001`; si el valor trae caracteres que no sirven en un id, se limpia y se le agrega su `crc32b` para que `C900.123` y `C900-123` no compartan id.
  - Úsalos también en exportaciones, para que pantalla y archivo coincidan.
- **Scripts en línea:** las páginas salen con una `Content-Security-Policy` que solo deja correr los scripts del mismo dominio y los que llevan el nonce de la petición (`app/Modules/Core/README.md`, «Content-Security-Policy»). Un `<script>` en línea lleva `nonce="{{ Vite::cspNonce() }}"`; si su código está dentro de `@verbatim`, la etiqueta va fuera del bloque, porque Blade no interpreta nada dentro de `@verbatim`. Atributos como `onclick=""` y enlaces `javascript:` no corren: usa Alpine. Una prueba de Core falla si una vista tiene un `<script>` en línea sin nonce.
- **Estilos en módulos:** Tailwind escanea las vistas de los módulos (`@source` en `resources/css/app.css`). Nada de `<style>`, CSS propio ni colores fijos; los colores salen de `--brand-*` a través de los componentes. Si falta un componente, se pide.
- **Montos en formularios:** `<x-ui.money-input>`, con el script `resources/js/money-input.js`. El contrato con el servidor es la cifra limpia, en las dos direcciones.
  - **Valor inicial limpio:** `value` va sin separadores de miles y con centavos solo si los hay (`1234567`, `1234567.50`). El script le da formato al cargar la página.
  - **Envío limpio:** en el evento `formdata`, el script cambia el valor de cada campo por la cifra limpia (`1.234.567,50` → `1234567.50`), en formularios POST y GET, también en un campo asociado con el atributo `form`. El campo sigue mostrando la cifra con formato.
  - **Al escribir:** punto para miles y coma para decimales. Un `.` tecleado donde cabe un decimal se vuelve `,`. Los decimales se recortan a `decimals`; con `0`, la coma y lo que sigue se descartan.
  - **Al pegar:** la cifra se lee en su propia notación. Con punto y coma, el último separador es el decimal. Con solo puntos, el último es decimal si lo siguen 1 o 2 dígitos: `1234567.50` de Excel o SAP queda `1.234.567,50`, no `123.456.750`. Varias comas son miles; una sola es la coma decimal.
  - **Old input y valores restaurados:** un valor impreso que no cambió se lee como limpio, salvo si tiene forma de miles (`1.500`, `12.345.678`). Ese es old input escrito sin el script, y se lee como texto escrito, igual que lo lee `PesosInput` de Asesores en el servidor. Cualquier otro punto es decimal. Un valor que el navegador restauró (botón atrás, autocompletar) también se lee como texto escrito.
  - **Campos agregados después:** un `MutationObserver` da formato a los campos que entran al documento después de cargar (un fragmento traído, una fila clonada).
  - **Sin cambios en el servidor:** sin el script, el usuario escribe dígitos y el servidor los recibe tal cual. Por eso, pasar un campo de monto a este componente no cambia ninguna regla de validación (`numeric`, `gt:0` o el parser del módulo). Con `decimals = 0`, un valor con centavos se muestra y se envía sin ellos.

  ```blade
  <x-ui.money-input name="compromiso[valor]" label="Valor comprometido" :decimals="2" :value="$valorSugerido" :required="true" />
  ```

- **Enums en formularios:** `<x-ui.select name="estado" label="Estado" :options="ClientStatus::options()" :value="$estado" />`.

---

## 9. Navegación

Cada módulo agrega sus entradas desde `navigation()`; el layout las lee por usuario.

**`NavItem`** (`App\Support\Navigation\NavItem`, `final readonly`):

| Campo | Tipo | Por defecto | Uso |
|---|---|---|---|
| `key` | `string` | obligatorio | Único, p. ej. `cartera.tablero`. |
| `label` | `string` | obligatorio | Texto en español, tipo oración. |
| `route` | `string` | obligatorio | Nombre de ruta. |
| `icon` | `?string` | `null` | Nombre del set de íconos de Diseño. |
| `permission` | `?string` | `null` | Habilidad del Gate (la responde Spatie). |
| `group` | `string` | `'General'` | Sección de la barra lateral. |
| `order` | `int` | `100` | Menor va primero; empates por etiqueta. |
| `activePattern` | `?string` | `null` | Patrón de `routeIs()`; por defecto, `route`. |
| `mobile` | `bool` | `false` | También en la barra inferior del celular. |
| `badge` | `?Closure(): ?int` | `null` | Contador junto a la etiqueta; `null` lo oculta. |

Métodos: `url()`, `isActive(?Request $request = null)` y `badgeCount()`.

**`NavRegistry`** (singleton):

- `add(NavItem ...$items)` es atómico: una llave repetida lanza `InvalidArgumentException` y no agrega ninguna.
- `has(string $key)`, `all()` (por `order` y luego `label`).
- `visibleTo(?Authenticatable $user)`: los invitados no ven nada; se omiten las entradas cuya ruta no existe y las que el Gate niega.
- `groupedFor($user)`: grupos en el orden de su primera entrada. `mobileFor($user)`: solo `mobile: true`.
- `menuFor($user)`: `['groups' => groupedFor(), 'mobile' => mobileFor()]` con una sola pasada de `visibleTo()`; el layout lo usa para revisar cada ruta y cada permiso una vez por página.

El layout ejecuta cada `badge` una vez por página: que sea una consulta barata y devuelva `null` cuando no hay nada que contar (un `0` sí se muestra).

```php
// use App\Modules\Core\Contracts\MailboxReader;

protected function navigation(NavRegistry $navigation): void
{
    $navigation->add(
        new NavItem(key: 'cartera.tablero', label: 'Tablero', route: 'cartera.tablero',
            permission: 'cartera.view', group: 'Cartera', order: 10, mobile: true),
        new NavItem(key: 'cartera.respuestas', label: 'Respuestas de clientes', route: 'cartera.respuestas',
            permission: 'cartera.view', group: 'Cartera', order: 20,
            badge: fn (): ?int => app(MailboxReader::class)->unreadCount() ?: null),
    );
}
```

---

## 10. Tareas programadas y colas

- **Gancho:** cada módulo programa sus tareas en `schedule(Schedule $schedule)` de su proveedor. Nunca en `routes/console.php`.
- **Base** (`routes/console.php`): `queue:work --stop-when-empty --tries=3 --max-time=50` cada minuto, `withoutOverlapping(5)` y `runInBackground()`; `queue:prune-failed --hours=720` diario. El candado vence a los 5 minutos (el worker sale a los 50 segundos), así que un worker que el hosting mate deja la cola parada minutos, no un día.
- **Cron de cPanel** (una sola línea, la configura el despliegue):

  ```
  * * * * * cd ~/<carpeta-app> && php artisan schedule:run >> /dev/null 2>&1
  ```

- **Zona horaria:** `America/Bogota` (`APP_TIMEZONE`), así que `dailyAt('07:00')` es hora de Colombia.
- **Colas:** driver `database`. El hosting no tiene supervisor: la cola se vacía con la tarea de cada minuto. Mantén cada job corto (segundos) y parte el trabajo largo en varios jobs; usa `withoutOverlapping()` en tareas que no deben solaparse, con minutos de vencimiento acordes a lo que dura la tarea (`withoutOverlapping(10)`): por defecto el candado dura 24 horas si el proceso muere sin soltarlo.
- En pruebas, `QUEUE_CONNECTION=sync`: los jobs corren en el momento.

---

## 11. Roles, permisos y seeders

- **Roles:** los valores de `Role` (§6.14), que siguen A.5. Úsalos por el enum, no como texto suelto.
- **Permisos:** nombre `<clave-del-módulo>.<acción>`, p. ej. `cartera.view`, `cobro.send`, `comisiones.approve`. Se usan con `can:` en rutas, `$this->authorize()`, `@can` y `NavItem::$permission`.
- **Spatie sin equipos** (`'teams' => false` en `config/permission.php`): un rol es global al usuario. El acceso por empresa (SGX, SDC o ambas) es responsabilidad de Core y llega a los módulos por `CurrentCompany` y la regla de alcance.
- No hay un `Gate::before` para `admin` ni para `superadmin`: si un rol debe poder algo, recibe el permiso en el seeder.
- **`superadmin`:** ve y administra todo, con separación de funciones. La base del seeder le da cada permiso de cada módulo, sin que el módulo lo nombre. El módulo excluye en `superAdminExcludes()` dos clases de permisos:
  - los que cambian un comportamiento por defecto en vez de dar una capacidad (p. ej. con qué pestaña abre una lista): `cartera.clients.start_on_mine`;
  - los que romperían la separación de funciones: `cartera.commitments.write` y `cartera.commitments.status` (escribe y cambia el estado de los compromisos quien cobra) y `comisiones.approve` (aprueba otra persona, no quien calcula).

  Ve las dos empresas completas, igual que `admin`. Se asigna solo por consola (`core:superadmin`, ver `app/Modules/Core/README.md`). Un permiso nuevo llega al superadmin solo: quien lo agregue decide si va en `superAdminExcludes()`.

**Seeder de permisos.** Cada módulo tiene `App\Modules\<Modulo>\Database\Seeders\<Modulo>PermissionSeeder`, que extiende `App\Support\Modules\PermissionSeeder` y devuelve `permiso => roles`:

```php
use App\Modules\Core\Contracts\Enums\Role;

public function permissions(): array
{
    return [
        'cobro.view' => [Role::PortfolioManager, Role::PortfolioAnalyst],
        'cobro.send' => [Role::PortfolioAnalyst],
    ];
}
```

- Crea permisos y roles solo si faltan (guard `web`): correrlo dos veces es seguro.
- Acepta nombres de rol como `string` o como enum.
- Suma `superadmin` a cada permiso, salvo los que devuelva `superAdminExcludes()`:

```php
protected function superAdminExcludes(): array
{
    return ['cartera.clients.start_on_mine', 'cartera.commitments.write', 'cartera.commitments.status'];
}
```

**Descubrimiento.** `DatabaseSeeder` recorre los módulos (Core primero) y llama cada `<Modulo>PermissionSeeder` que exista; **solo con `APP_ENV=local`** llama después cada `<Modulo>DemoSeeder`. Los seeders de demostración usan factories y datos ficticios, nunca datos reales.

```bash
php artisan migrate --seed       # local
php artisan db:seed --force      # producción: solo permisos
```

`deploy/deploy.sh` corre `php artisan db:seed --force` después de las migraciones: los permisos nuevos llegan a producción junto con el código que los revisa. Por eso un `<Modulo>PermissionSeeder` debe seguir siendo idempotente y no sembrar nada distinto de permisos y roles.

---

## 12. Base de datos

### 12.1 Prefijos de migraciones

Son los de la última columna de §3.4 (C.6): de `2026_10_01_*` (Core) a `2026_10_08_*` (Comisiones). Están en `config/modules.php` (`migration_prefixes`) y los vigila `tests/Architecture/ModulesTest.php`. Ordena las tuyas con el sufijo: `2026_10_03_000001_create_…`, `2026_10_03_000002_…`. La base usa `0001_01_01_*`.

### 12.2 Tablas de la base

| Migración | Tablas |
|---|---|
| `0001_01_01_000000` | `users`, `password_reset_tokens`, `sessions` |
| `0001_01_01_000001` | `cache`, `cache_locks` |
| `0001_01_01_000002` | `jobs`, `job_batches`, `failed_jobs` |
| `0001_01_01_000003` | `permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions` |

**`users`** es la tabla de identidad compartida y su dueña es la base:

| Columna | Tipo |
|---|---|
| `id` | id |
| `name` | string |
| `email` | string, único (sin espacios y en minúsculas) |
| `microsoft_id` | string, nullable, único (oid de Entra ID) |
| `is_active` | boolean, por defecto `true` |
| `email_verified_at` | timestamp nullable |
| `password` | string nullable (no hay contraseñas propias) |
| `remember_token` | string nullable |
| `created_at`, `updated_at` | timestamps |
| `deleted_at` | borrado lógico |

`App\Models\User` usa `HasFactory`, `HasRoles` (Spatie), `Notifiable` y `SoftDeletes`; `fillable`: `name`, `email`, `microsoft_id`, `is_active`. `UserFactory` crea usuarios sin contraseña y con `microsoft_id`; estados `inactive()` y `withoutMicrosoftId()`.

**Crear usuarios.** `email` y `microsoft_id` son únicos aun con borrado lógico: una persona es una sola fila y la auditoría sigue apuntando a ella. El modelo guarda el correo sin espacios y en minúsculas (`User::normalizeEmail()`), así que `Ana@Segurex.com` y `ana@segurex.com` son la misma persona. Por eso, todo camino que crea usuarios (el primer ingreso con Microsoft, la pantalla de equipo, un seeder) usa `restoreOrCreate()` (o `createOrRestore()`) con el correo normalizado, nunca `create()`: si la persona fue borrada, la restaura en la misma fila en vez de fallar por el índice único.

```php
$user = User::withTrashed()->restoreOrCreate(
    ['email' => User::normalizeEmail($email)],
    ['name' => $name, 'microsoft_id' => $oid],
);
```

### 12.3 Quién toca qué tabla

- **Core** puede agregar columnas a `users` con sus propias migraciones `2026_10_01_*`, y agrega relaciones con `User::resolveRelationUsing()` desde `bootModule()`, sin editar la clase.
- **Los demás módulos** no dependen de los detalles de `App\Models\User`: guardan el id (`foreignId('created_by')->constrained('users')`) y entre módulos se pasan `UserRef` o el id. Autorizar con el usuario autenticado (`$user->can('cobro.send')`) sí está bien.
- **Ningún módulo altera tablas de otro.** Si necesita un dato extra, crea una tabla propia con llave foránea.
- **Empresa:** guárdala como el valor de `CompanyCode` (`$table->string('company', 3)` con cast `'company' => CompanyCode::class`).
- **Recomendación:** nombra tus tablas con la clave del módulo (`cobro_envios`, `bancos_movimientos`) para que dos módulos no choquen. Core, dueño de las entidades compartidas, puede usar nombres sin prefijo.
- **Modelos estrictos** fuera de producción (`Model::shouldBeStrict()`): la carga diferida (N+1), los atributos descartados por asignación masiva y los atributos inexistentes lanzan excepción. Carga relaciones con `with()` y declara `fillable`.
- **Fechas inmutables:** `Date::use(CarbonImmutable::class)`, así que los casts de fecha y `now()` devuelven `CarbonImmutable`, como los contratos.
- En producción, `migrate:fresh`, `db:wipe` y similares están prohibidos (`DB::prohibitDestructiveCommands()`).

### 12.4 Seeders y factories de un módulo

| Carpeta | Namespace |
|---|---|
| `app/Modules/<Modulo>/database/seeders/` | `App\Modules\<Modulo>\Database\Seeders` |
| `app/Modules/<Modulo>/database/factories/` | `App\Modules\<Modulo>\Database\Factories` |

`composer.json` ya trae una entrada PSR-4 explícita para cada una de las 16 carpetas: el directorio es `database` en minúscula y en Linux (CI y el servidor) la regla general `App\` → `app/` no lo encontraría. Un modelo del módulo enlaza su factory con `#[UseFactory(ClienteFactory::class)]`, porque Laravel solo la adivina en `Database\Factories`.

---

## 13. Textos y traducciones

- **Namespace del módulo:** `resources/lang/es/<archivo>.php` se lee con `__('<clave>::<archivo>.<llave>')`, p. ej. `__('cobro::mensajes.enviado')`. Las vistas igual: `view('cobro::lotes.index')`.
- **`lang/es/`** (base) traduce el framework: `auth`, `pagination`, `passwords` y `validation`. `validation.php` ya trae nombres de atributos comunes (`email` → «correo electrónico», `amount` → «valor»…). Para tus campos usa `attributes()` en el FormRequest o tus propias traducciones; no edites `lang/es`.
- **Idioma:** `APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es`, `APP_FAKER_LOCALE=es_CO`.
- **Reglas de texto:** interfaz en español, tuteando y en tipo oración, sin mayúsculas sostenidas. Código, identificadores y comentarios en inglés. Los enums traen su etiqueta en `label()`.
- Los mensajes de las excepciones de contrato son para logs; al usuario se le muestra un texto propio del módulo.

---

## 14. Pruebas y calidad

### 14.1 Dónde van

| Qué | Carpeta |
|---|---|
| Pruebas de un módulo | `tests/Modules/<Modulo>/Unit` y `tests/Modules/<Modulo>/Feature` |
| Diseño | `tests/Feature/Design` |
| Base | `tests/Unit`, `tests/Feature`, `tests/Architecture` |

Suites de `phpunit.xml`: `Unit`, `Feature`, `Modules` y `Architecture`. Todas extienden `Tests\TestCase` (`tests/Pest.php`).

### 14.2 Qué hace `Tests\TestCase`

- `LazilyRefreshDatabase`: migra la base en memoria solo cuando una prueba la toca y envuelve cada prueba en una transacción.
- `Http::preventStrayRequests()`: cualquier llamada HTTP sin `Http::fake()` falla. Ninguna prueba toca Graph, SAP ni bancos.
- `withoutVite()`: las vistas se pintan sin `public/build`.

`phpunit.xml` fija SQLite en memoria, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `MAIL_MAILER=array`, y fuerza vacíos `MICROSOFT_CLIENT_SECRET` y `GRAPH_CLIENT_SECRET`, aunque `.env` tenga credenciales. Para Graph usa `Http::fake()` con respuestas grabadas.

### 14.3 Comandos

| Comando | Hace |
|---|---|
| `composer format` | Pint corrige el estilo. |
| `composer lint` | `pint --test` y Larastan nivel 6 (`phpstan.neon`: `app/`, `bootstrap/app.php`, `config/`, `database/`, `routes/`, `tests/Fakes/`). |
| `composer test` | `config:clear` y `php artisan test` (todas las suites). |
| `php artisan test tests/Modules/Cobro` | Solo tu módulo, mientras trabajas. |

Larastan nivel 6 pide arreglos e iterables tipados (`list<Invoice>`, `array<string, float>`). Larastan rechaza `env()` fuera de `config/` y `app/Modules/*/config/` (`configDirectories` en `phpstan.neon`): el resto lee `config('<clave>.*')`, porque en producción la configuración queda cacheada.

### 14.4 Pruebas de arquitectura

`tests/Architecture/ContractsTest.php`:

- Los contratos no usan `Illuminate\Database`, `Illuminate\Http` ni `Illuminate\Support\Facades`, ni nada del resto de la app.
- Las clases de `Data` son `final` y `readonly`; los enums, de tipo `string`; las excepciones extienden `RuntimeException`.
- Los diez contratos de C.4 son interfaces.

`tests/Architecture/ModulesTest.php`:

- Core no usa ningún otro módulo.
- Cada módulo usa a otro solo por `App\Modules\Core\Contracts`.
- Cada módulo tiene su proveedor y extiende `ModuleServiceProvider`.
- Las migraciones de cada módulo empiezan con su prefijo.
- `App\Support` no usa módulos, salvo los contratos de Core.
- En `App` no quedan `dd`, `dump`, `ray`, `var_dump` ni `die`.

### 14.5 CI (`.github/workflows/ci.yml`)

Corre en cada PR y en cada push a `main`; ningún PR se fusiona en rojo.

| Job | Qué hace |
|---|---|
| Lint | PHP 8.3, `composer install`, `composer lint`. |
| Tests | PHP 8.3 con MySQL 8.0 como servicio; copia `.env.example`, genera la llave y corre `composer test` con `DB_*` de MySQL. |
| Assets | Node 22, `npm ci`, `npm run build`. Solo comprueba que compila; nunca se sube. |
| Compilados (solo en PR) | Falla si el PR cambia algo en `public/build/` (`git diff` contra la rama destino) y su rama no empieza con `deploy/` (§16). |

En tu equipo las pruebas corren en SQLite en memoria; CI las corre en MySQL 8. Evita SQL propio de un motor y prueba en CI lo que dependa de él.

---

## 15. Configuración y variables de entorno

Los secretos viven solo en `.env` (en el servidor, con `chmod 600`). `.env.example` trae todas las variables con comentarios. En producción, después de editar `.env` corre `php artisan config:cache` (o el despliegue completo): la configuración queda cacheada.

| Variable | La usa | Nota |
|---|---|---|
| `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL` | Base | `APP_NAME` por defecto «Gestor de cartera». `APP_DEBUG=false` en producción. |
| `DEMO_LOGIN` | Base | `config('app.demo_login')`, `false` por defecto. Con `true` y `APP_ENV=local` existe `/dev/entrar`, que entra como un usuario de demostración sin Microsoft. Hacen falta las dos condiciones: un `.env` con `APP_ENV=local` copiado a un servidor no basta (auditoría S-11). En producción, `false` o fuera del `.env` (§16). |
| `APP_TIMEZONE` | Base | `America/Bogota`. |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE` | Base | `es`. |
| `APP_FAKER_LOCALE` | Factories | `es_CO`. |
| `LOG_CHANNEL`, `LOG_STACK`, `LOG_DAILY_DAYS`, `LOG_LEVEL` | Base | `LOG_STACK=daily` y `LOG_DAILY_DAYS=14`; son también los valores por defecto de `config/logging.php`. Sin `LOG_LEVEL`, producción registra desde `info` y los demás entornos desde `debug` (el canal `slack` sigue en `critical`). Si el `.env` de producción define `LOG_LEVEL`, manda ese valor: TI debe revisar que no diga `debug`. |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Base | `sqlite` en local (`database/database.sqlite`); `mysql` en producción. |
| `DB_TIMEZONE` | Base | Opcional; no está en `.env.example` y vale `-05:00` por defecto. Zona de la sesión de MySQL y MariaDB (`config/database.php`): las conversiones de `TIMESTAMP` y `NOW()`/`useCurrent()` siguen la hora de Colombia (sin horario de verano), no la del servidor de GoDaddy. SQLite la ignora. |
| `SESSION_DRIVER`, `SESSION_LIFETIME` | Base | `database`; 120 minutos. |
| `SESSION_SECURE_COOKIE` | Base | Por defecto `true` cuando `APP_URL` empieza por `https://`, y `false` si no (local). Un valor explícito gana; vacío cuenta como `false`. En producción, `true` o fuera del `.env`: `deploy/check-env.sh` rechaza cualquier otro (§16). |
| `SESSION_ENCRYPT` | Base | Por defecto `true`: la tabla `sessions` guarda los datos cifrados con `APP_KEY`. En producción, `true` o fuera del `.env` (§16). |
| CORS | Base | Apagado (`config/cors.php`, `paths` vacío): ningún navegador llama a la API, que usan el robot (HMAC) y Tesorería (token). |
| `QUEUE_CONNECTION` | Base | `database`. |
| `CACHE_STORE` | Base | `database`. |
| `MAIL_*` | Framework | Solo correo del framework (por defecto `log`). El correo de negocio va por Graph (`MailSender`). |
| `MICROSOFT_TENANT_ID`, `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_REDIRECT_URI` | Core | `config('services.microsoft')`: `tenant`, `client_id`, `client_secret`, `redirect`. El tenant limita el ingreso al directorio de la empresa: nunca `common`. Sin `MICROSOFT_TENANT_ID`, el driver no se construye (`RuntimeException`); la app arranca y `/up` responde igual. La URI apunta a `/auth/microsoft/callback`. |
| `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_CLIENT_SECRET` | Cobro | `config('cobro.graph.*')`. Registro aparte del de ingreso, solo de aplicación. `Mail.Send` y `Mail.ReadWrite` (crear el borrador permite guardar `internetMessageId` y `conversationId`) se conceden con [RBAC for Applications de Exchange Online](https://learn.microsoft.com/exchange/permissions-exo/application-rbac), limitados a los dos buzones; nunca como permiso de todo el tenant en Entra ID. La lista exacta la confirma la sesión de Cobro. |
| `GRAPH_SDC_TENANT_ID`, `GRAPH_SDC_CLIENT_ID`, `GRAPH_SDC_CLIENT_SECRET` | Cobro | `config('cobro.graph.companies.SDC.*')`. Opcionales. Registro de correo propio de Derivados, hecho en su inquilino (Derivados no comparte inquilino ni token con Segurex). Cuenta solo si las **tres** tienen valor. Derivados nunca usa la credencial común `GRAPH_*` (de otro inquilino): `cobro.graph.default_companies`, fijo en `['SGX']`, limita la común a Segurex. Sin las tres, Derivados no envía y su buzón no se lee. |
| `GRAPH_SGX_TENANT_ID`, `GRAPH_SGX_CLIENT_ID`, `GRAPH_SGX_CLIENT_SECRET` | Cobro | `config('cobro.graph.companies.SGX.*')`. Opcionales; solo si Segurex deja de usar la credencial común. Misma regla de las tres variables. Cada petición a Graph usa la credencial de la empresa dueña del buzón, y el token se guarda en caché cifrado por credencial. Sin credencial que pueda usar (la propia, o la común si está en `default_companies`), esa empresa no envía y `cobro:sincronizar-buzones` se salta su buzón sin fallar, con un aviso en el log como mucho una vez al día. |
| `COBRO_MAILBOX_SGX`, `COBRO_MAILBOX_SDC` | Cobro | `config('cobro.mailboxes.SGX')` (por defecto `segurex.info@segurex.com`) y `config('cobro.mailboxes.SDC')` (por defecto `derivados.info@derivadoscol.com`). |
| `COBRO_TENANT_DOMAINS` | Cobro | `config('cobro.tenant_domains')`. Opcional. Dominios del inquilino de Microsoft 365 (por ejemplo `gruporyr.onmicrosoft.com`), separados por comas, que firman los informes de no entrega de nuestro Exchange. No son buzones ni dominios de copias. |
| `COBRO_TENANT_DOMAINS_SGX`, `COBRO_TENANT_DOMAINS_SDC` | Cobro | `config('cobro.company_tenant_domains.SGX')` y `.SDC`. Opcionales. Igual que la anterior, pero de un solo inquilino: cada lista cuenta solo para el buzón de su empresa y se suma a `COBRO_TENANT_DOMAINS`, no lo reemplaza. |
| `INGESTA_HMAC_KEYS` | Ingesta | `config('ingesta.hmac_keys')`: pares `id-llave:secreto` separados por comas, en texto; Ingesta los interpreta. Cada secreto debe tener al menos 32 bytes: uno más corto se ignora con una advertencia en el log. |
| `INGESTA_HMAC_MAX_SKEW` | Ingesta | Segundos de diferencia de reloj aceptados; por defecto `300` (entero). |
| `INGESTA_ALERT_DEADLINE` | Ingesta | Hora límite de la carga diaria; por defecto `07:00`. |
| `CORE_AUDIT_ALERT_RECIPIENTS` | Core, Cobro | Correos separados por comas que reciben la alerta de `core:verificar-auditoria`, el aviso de Core cada vez que un ingreso da el rol `asesor` por coincidencia de correo con SAP y el aviso de Cobro con las diferencias de cada cambio de la plantilla del cobro semanal; `config('core.audit.alert_recipients')` y `config('cobro.template_alert_recipients')` los entregan como lista, sin espacios ni vacíos. Sin destinatarios, la falla, la asignación o el cambio quedan solo en el log. |
| `COMISIONES_APPROVAL_RECIPIENTS` | Comisiones | Correos separados por comas que reciben el consolidado de cada liquidación aprobada; `config('comisiones.approval_mail.recipients')` los entrega como lista, sin espacios ni vacíos. Sin destinatarios, la aprobación sigue y el correo queda como no enviado en el log y en la bitácora. |
| `INGESTA_ALERT_RECIPIENTS` | Ingesta | Correos separados por comas; `config('ingesta.alert_recipients')` los entrega como lista, sin espacios ni vacíos. |
| `BANCOS_IMPORT_PATH` | Bancos | Carpeta de los extractos; por defecto `bancos/entrada`. |
| `BANCOS_API_TOKEN` | Bancos | Token de Tesorería para `GET /api/recaudo`. Debe tener al menos 32 bytes: uno más corto, igual que uno vacío, deja la API cerrada (401 a todo) con una advertencia en el log. |
| `BANCOS_INGEST_TOKEN` | Bancos | Token de Tesorería para `POST /api/movimientos`, distinto del de lectura. Misma regla: al menos 32 bytes, o la API queda cerrada. |

**Copias del cobro.** Las copias (CC) del cobro semanal y de la circularización no tienen variable ni valores por defecto: antes del primer envío, guardar las copias en /cobro/copias, para cada empresa. Un envío sin copias guardadas sale sin copias y deja `cobro.copies.not_saved` en el log (auditoría S-31).

**Rotar la llave HMAC del robot** sin cortar las cargas:

1. Agrega el par nuevo junto al viejo: `INGESTA_HMAC_KEYS=k2026a:<viejo>,k2026b:<nuevo>` y corre `php artisan config:cache`. El secreto nuevo debe tener al menos 32 bytes (p. ej. `php -r "echo bin2hex(random_bytes(32));"`).
2. Cambia la llave del robot en su propio `.env` (`etl/.env`) para que firme con `k2026b`.
3. Cuando las cargas lleguen firmadas con la nueva, quita el par viejo y vuelve a cachear la configuración.

---

## 16. Despliegue

Se despliega de GitHub a cPanel (GoDaddy) con la skill `cpanel-deploy`. La primera instalación, el cron y el PR de compilados son de la sesión de Despliegue (Fase 3); los pasos remotos los ejecuta o autoriza el usuario.

**`public/build`.** Está en `.gitignore` y ningún módulo lo sube. El servidor no tiene Node, así que la sesión de despliegue compila (`npm ci && npm run build`) y lo agrega con `git add -f public/build` en un PR propio, desde una rama que empieza con `deploy/` (p. ej. `deploy/compilados-2026-10-15`), que el usuario fusiona antes de desplegar. CI rechaza cualquier otro PR que toque `public/build/` (§14.5). Como los módulos cambian vistas y clases de Tailwind, cada despliegue con cambios de interfaz necesita un compilado nuevo.

**`deploy/deploy.sh`** corre en el servidor por SSH, nunca desde un equipo ni desde un agente:

```bash
cd ~/<carpeta-app> && bash deploy/deploy.sh
```

1. **Revisa `.env` antes de tocar nada:** se niega a seguir si no existe, le pone `chmod 600` y corre `deploy/check-env.sh`.
2. `git fetch` y **se niega** a seguir si la rama upstream no tiene `public/build/manifest.json`.
3. `php artisan down --retry=60` (si ya existe `vendor/`); un `trap` garantiza `php artisan up` aunque algo falle.
4. `git merge --ff-only '@{upstream}'`: avanza exactamente al commit revisado en el paso 2, sin volver a hacer `fetch` (un `git pull` podría traer uno más nuevo sin compilados).
5. `composer install --no-dev --optimize-autoloader --no-interaction`.
6. `php artisan migrate --force`.
7. `php artisan db:seed --force`: sincroniza los permisos de cada módulo (§11).
8. `php artisan optimize` (cachea configuración, rutas, vistas y eventos).
9. `php artisan up`.

**`deploy/check-env.sh`** (auditoría S-30) lee el `.env` como lo lee Laravel: gana la primera definición de cada variable, se quitan las comillas y los comentarios al final de la línea, y un valor en blanco es una cadena vacía, que cuenta como `false`. Si encuentra algo inseguro, lista todos los problemas y el despliegue se detiene sin entrar en mantenimiento:

| Variable | Debe ser |
|---|---|
| `APP_ENV` | `production` o no estar |
| `APP_DEBUG`, `DEMO_LOGIN` | `false`, `0`, vacía o no estar |
| `APP_URL` | una dirección `https://` (obligatoria) |
| `SESSION_SECURE_COOKIE`, `SESSION_ENCRYPT` | `true`, `1` o no estar. Vacía cuenta como `false`. |

Se puede correr solo, sin desplegar: `bash deploy/check-env.sh` (lee `.env`) o `bash deploy/check-env.sh otra/ruta/.env`.

También rechaza esas seis variables si ya vienen en el entorno de la sesión SSH, porque Laravel no deja que el `.env` las reemplace. Por la misma razón no las definas con `SetEnv` en Apache ni en el editor de PHP de cPanel: la revisión no ve esos valores y le ganarían al `.env`. La revisión que corre es la del código que ya está en el servidor, antes de `git fetch`, así que una regla nueva de `check-env.sh` se aplica desde el despliegue siguiente.

El despliegue ya no corre `storage:link`. Ningún módulo usa el disco `public`, `config/filesystems.php` no define enlaces y el disco privado no se sirve por `/storage/{path}` (`'serve' => false`, auditoría S-27). Si un servidor ya tiene `public/storage` de un despliegue anterior, bórralo: hoy apunta a una carpeta vacía.

Variables opcionales: `PHP` (el mismo binario del cron) y `COMPOSER_BIN` (p. ej. `"php $HOME/composer.phar"`; con `~` no funciona, porque el valor no se expande). El script no compila assets ni contiene secretos.

**Servidor:**

- Document Root del dominio en cPanel: `<carpeta-app>/public`.
- Prueba de vida: `GET /up` responde 200 cuando la app arranca.
- Cron: la línea de §10.

**Lo que hace Apache** (`public/.htaccess`, auditoría S-01, S-06 y S-26):

- Redirige `http://` a `https://` con 301. La excepción es `/.well-known/`, porque AutoSSL de cPanel valida los certificados por `http`. La cabecera `X-Forwarded-Proto: https` cuenta como HTTPS, por si hay un proxy delante.
- Responde 403 a cualquier archivo o carpeta que empiece por punto (`.env`, `.git`, `.htaccess`), salvo `.well-known`.
- No lista directorios (`Options -Indexes`, sin depender de `mod_negotiation`).
- Agrega en toda respuesta `Strict-Transport-Security: max-age=31536000` (solo por HTTPS y sin `includeSubDomains`, porque los otros subdominios de la empresa no son de esta app), `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin` y `Permissions-Policy`, y quita `X-Powered-By`. La `Content-Security-Policy` no va aquí: la pone la app, porque necesita un nonce por página.

**Salvaguarda de la raíz** (`.htaccess` del repositorio, auditoría S-03): si el Document Root queda por error en `<carpeta-app>` y no en `public`, Apache responde 403 a todo, y `.env`, `.git`, `storage`, `etl` y `legacy` nunca se sirven. Usa `RewriteRule ^ - [F]` y no `Require all denied`: las reglas de reescritura no se heredan, y el `RewriteEngine On` de `public/.htaccess` las reemplaza. Un `Require` sí se heredaría y tumbaría también `public/`. Si después de desplegar todo el sitio responde 403, el hosting está heredando las reglas: revisa el Document Root antes que nada.

**Comprobar después de cada despliegue** (las pruebas leen los archivos pero no pueden levantar Apache):

```bash
curl -sI http://<dominio>/login | grep -iE '^(HTTP|location)'
curl -sI https://<dominio>/login | grep -iE '^(strict-transport|x-content-type|x-frame|referrer-policy|permissions-policy|x-powered-by)'
curl -s -o /dev/null -w '%{http_code}\n' https://<dominio>/.env
curl -s -o /dev/null -w '%{http_code}\n' https://<dominio>/build/
```

Lo esperado: un 301 hacia `https://`, las cinco cabeceras sin `X-Powered-By`, 403 en `/.env` y 403 o 404 en `/build/`, nunca un listado.

Si algo sale distinto, depende del hosting:

- **Todo el sitio responde 500:** el hosting no permite `Options` en `.htaccess` (`AllowOverride` sin `Options`). Antes la línea solo corría si existía `mod_negotiation`; ahora corre siempre. Pide a GoDaddy que permita `Options` o quita la línea `Options -Indexes` y deja el listado apagado desde cPanel (Indexes).
- **Falta `Strict-Transport-Security` pero la redirección funciona:** hay un proxy que termina el HTTPS delante de Apache, así que la variable `HTTPS` no existe. La cabecera la debe poner ese proxy. Además, el proxy debe reemplazar `X-Forwarded-Proto`: hoy la regla confía en lo que mande el cliente, y un cliente que la envíe por `http` se salta la redirección en su propia petición.

---

## 17. Decisiones de la Fase 0a

| Decisión | Por qué |
|---|---|
| Un proveedor que **descubre** los módulos (`ModulesServiceProvider`) en vez de listarlos en `bootstrap/providers.php` | Nadie edita un archivo compartido para agregar un módulo, y `make:provider` reescribe esa lista. |
| `register()` y `boot()` `final` en `ModuleServiceProvider` | Todos los módulos cargan igual; solo cambian los ganchos. |
| `App\Models\User` compartido, de la base | Una sola identidad para Socialite, Spatie y la sesión. Core la extiende con migraciones propias y `resolveRelationUsing()`. |
| Spatie **sin equipos** | El acceso por empresa necesita reglas propias (SGX, SDC, ambas, vista de grupo) y vive en Core detrás de `CurrentCompany`. |
| Microsoft Graph con el **cliente HTTP de Laravel**, sin SDK | Menos dependencias y se prueba con `Http::fake()` y respuestas grabadas, con `preventStrayRequests()` de red. |
| Identificadores en inglés y glosario (§18) | Regla del proyecto: código en inglés, interfaz en español. El glosario evita traducciones distintas del mismo término. |
| Montos `float` para mostrar; cadenas decimales en las filas de ingesta | Las pantallas suman y formatean; Comisiones necesita exactitud y la toma de las cadenas. |
| Fechas inmutables y modelos estrictos | Evitan mutaciones accidentales y detectan N+1 y atributos perdidos en desarrollo. |
| `/public/build` ignorado | Si cada PR trajera el compilado, todos chocarían entre sí. |
| Adiciones `<x-ui.icon>` y `<x-ui.pagination>` | Varios componentes necesitan íconos, y `->links()` traería vistas de paginación ajenas al diseño. |
| Core en la raíz y la API de Bancos en `/api` | `/`, `/login` y `/equipo` son del núcleo; Tesorería ya espera `GET /api/recaudo`. |

---

## 18. Glosario

| Término de negocio | En el código |
|---|---|
| Cartera | `CarteraRepository`, `PortfolioTotals`, `Dataset::Receivables` (`cartera`) |
| Cliente | `ClientSummary`, `ClientDetail`, `clientId` |
| Factura (cuota) | `Invoice` |
| Compromiso de pago | `Commitment`, `CompromisoService`, `CommitmentStatus` |
| Gestión, bitácora | `Activity`, `NewActivity`, `GestionLogger`, `ActivityType` |
| Bitácora de auditoría | `AuditLogger` |
| Recaudo (bancos) | `DailyCollection`, `WeeklyCollection`, `RecaudoProvider` |
| Recaudos (comisiones) | `Dataset::Collections` (`recaudos`) |
| Asesor | `Advisor`, `advisorCode` (OSLP.SlpCode), `Role::SalesAdvisor` |
| Gestor responsable | `ClientSummary::$manager` (`UserRef`) |
| Cruce | `Dataset::Offsets` (`cruces`) |
| Lote | `IncomingBatch`, `batchId`; el segmento `{lote}` es un valor de `Dataset` |
| Carga | `LoadRecord`, `LoadSource`, `LoadStatus` |
| Corte, fecha de corte | `cutoffDate` |
| Instantánea | snapshot (cada carga aceptada) |
| Cupo | `ClientDetail::$creditLimit` |
| NIT | `ClientSummary::$taxId` |
| Empresa | `Company`, `CompanyCode`, `CurrentCompany` |
| Grupo (vista de grupo) | `null` en los contratos, `isGroup()`; `grupo` en el formulario del selector |
| Estado del cliente | `ClientStatus` |
| Días de gracia | `Company::$graceDays` |
| Días de mora | `Invoice::$daysOverdue`, `ClientSummary::$maxDaysOverdue` |
| Saldo, vencido | `balance`, `overdue` |
| Edades de la deuda | `AgingBuckets` |
| Condición de pago | `ClientDetail::$paymentTerms` |
| Contacto | `Contact` |
| Respuesta, rebote | `InboundMail` (`isBounce`) |
| Banco | `Bank` |
