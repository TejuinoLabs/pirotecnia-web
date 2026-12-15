<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Entorno local: PHP 8.5

El entorno verificado de este proyecto utiliza PHP 8.5. Con Laravel Herd, el PHP
global de la terminal puede ser distinto del PHP aislado del sitio. Usa los
comandos del proyecto para mantener la misma versión en web y consola:

```sh
herd php -v
herd php artisan migrate
herd composer install
```

Si necesitas ejecutar directamente el binario instalado, también puedes usar
`php85 artisan migrate`. Ejecutar `php artisan migrate` con el PHP global 8.6
produce avisos de obsolescencia en las dependencias instaladas y puede impedir
el arranque por `DatabaseSessionHandler`/`SessionHandlerInterface`. No requiere
modificar `vendor` ni ocultar avisos: utiliza PHP 8.5 para este proyecto.

Para configurar otra instalación de Herd, ejecuta `herd isolate 8.5` desde este
directorio. Esto configura el sitio; en consola sigue utilizando `herd php`.
Consulta la [documentación de versiones PHP de Herd](https://herd.laravel.com/docs/macos/technology/php-versions).

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Inventario operativo y logística

La implementación sigue las fases 1–7 de `PIROTECNIA_INVENTARIO_PANEL_API.md`. El análisis del esquema original y los riesgos de adopción están en [INVENTORY_IMPLEMENTATION_ANALYSIS.md](INVENTORY_IMPLEMENTATION_ANALYSIS.md).

### Activación

```sh
php artisan migrate
npm run build
php artisan test
```

Las pruebas usan SQLite en memoria. La migración agrega tablas/campos y conserva las relaciones anteriores; no importa ni modifica automáticamente saldos de producción. No se han ejecutado migraciones sobre la base de trabajo durante esta implementación.

1. Entrar como `root` o `admin` a `/panel/inventories`, accesible desde el menú existente **Inventario**.
2. En **Catálogos**, crear ubicaciones de tipo almacén y daños. Para adoptar inventario anterior, asociar su registro a una ubicación y ejecutar **Importar saldo inicial** una sola vez. La apertura genera movimientos auditados y sincroniza posteriormente el saldo del pivote anterior.
3. Configurar categorías, atributos tipados, efectos, colores y perfiles. Editar artículos para añadir SKU, categoría, valor de referencia y comportamiento. Los campos heredados `product_role_id` y `unit` siguen siendo requeridos al crear un artículo por API.
4. Para equipo anterior, crear un artículo retornable enlazado con `legacy_equipment_id` y registrar su existencia por compra o ajuste. No se infieren existencias físicas a partir de equipo asignado a paquetes.
5. Crear compras y registrar recepciones parciales. La orden no aumenta inventario; la recepción sí. Las compras del panel anterior confirmadas después de adoptar el inventario principal se adaptan a recepción inmediata con Kardex. Las compras históricas ya confirmadas no se reciben de nuevo.
6. Agregar requerimientos a paquetes desde **Configuración → Paquetes → Requerimientos del paquete**. Los eventos nuevos conservan snapshots, restricciones y demanda; el stock insuficiente genera alertas y permite contratar el evento. Los eventos anteriores sin salida pueden importar requerimientos explícitamente desde preparación. Los que ya tienen checks de salida requieren conciliación previa.
7. En `/events/{event}/preparation`: asignar uno o varios SKU, confirmar picking, completar preparación, crear salida a un técnico asignado y confirmar salida física. Solo este último paso mueve producto al evento.
8. La app obtiene las líneas efectivamente despachadas desde la API de técnico y registra recepción/incidencias. Al regresar, conciliar cada línea entre consumido, devuelto, dañado y perdido; la suma debe coincidir con lo despachado. Los retornables no pueden declararse consumidos.

### Panel

| Ruta | Función |
| --- | --- |
| `/panel/inventories` | Inventario: balances, proyección, indicadores y ajustes |
| `/settings/products` | Configuración: creación y edición de productos |
| `/inventory/kardex` | Filtros y saldo reconstruido; corrección por movimiento inverso |
| `/panel/purchases` | Órdenes, recepción parcial y cancelación de pendientes |
| `/settings/inventory/{catalogo}` | Ubicaciones, categorías, atributos, efectos, colores y perfiles |
| `/settings/package-requirements` | Requerimientos abstractos, específicos y de perfil |
| `/panel/events/preparations` | Agenda de preparación |
| `/events/{event}/preparation` | Asignaciones, sustitución, picking, dispatch y devolución |
| `/settings/inventory-rules` | Protección y preferencias de asignación |
| `/inventory/audit` | Registro de acciones críticas |

Los listados muestran 15 registros por página y conservan los filtros. Las cantidades enteras se presentan sin decimales sobrantes. Los accesos anteriores redirigen a las pantallas canónicas.

### APIs y permisos

Se conserva Passport (`auth:api`). Las rutas nuevas usan los nombres plurales del documento, por ejemplo `/api/products`, `/api/purchases/{id}/receive`, `/api/packages/{id}/requirements`, `/api/events/{id}/inventory-coverage`, `/api/events/{id}/requirements/{id}/candidates`, `/api/event-dispatches/{id}/confirm` y `/api/event-returns/{id}/confirm`. Los endpoints de sesión del panel reutilizan los mismos controllers, servicios y permisos bajo `/inventory/operations` y requieren CSRF.

La API de catálogos usa `/api/inventory/catalogs/{categories|attributes|effects|colors|locations|profiles}`. Protección y asignación usan `/api/inventory-protection-rules` y `/api/allocation-rules`. Los registros usados se desactivan; los paquetes se archivan. No existen endpoints para borrar/editar movimientos ni auditorías.

Las asignaciones reciben `warehouse_location_id` y `allocations: [{product_id, quantity}]`. La cantidad puede repartirse entre varios SKU o capturarse en varias operaciones, sin exceder el requerimiento. Usar stock protegido requiere permiso y `override_reason`. Las sustituciones requieren `reason` y se bloquean después de iniciar el picking.

Los roles y pesos están en `config/inventory.php`. `root` y `admin` tienen acceso completo. Otros roles reciben los permisos configurados o concesiones individuales en `inventory_permissions`. La recepción técnica verifica que el usuario autenticado sea el destinatario de la salida.

Enviar `Idempotency-Key` en recepción de compra, confirmación de dispatch, recepción técnica, creación/confirmación de devoluciones. Se almacena respuesta y hash de payload por usuario/operación; reutilizar la clave con otro payload se rechaza. Las transacciones y bloqueos de producto serializan operaciones críticas. Las pruebas SQLite no sustituyen una prueba de concurrencia sobre MySQL.

### Reglas configurables

Los filtros de protección utilizan códigos de atributos y valores, por ejemplo `{"main_color":"blue"}` o `{"colors":{"operator":"contains","value":2}}`; son datos de configuración, no reglas hardcodeadas. Las excepciones `excluded_event_types` contienen IDs del catálogo de eventos. Las protecciones coincidentes usan el mayor mínimo protegido para evitar contar dos veces las mismas unidades.

`allocation_rules.condition_json` admite `category_id`, `event_type_id`, `package_id`, `profile_id`, `product_id`, `attributes` y `min_available`. `action_json` admite `score_delta` y `exclude`. Las preferencias `prefer_effect_variety` y `prefer_old_stock` pueden almacenarse en metadata del requerimiento. La tolerancia de valor es obligatoria por defecto; `value_is_hard_constraint:false` permite candidatos de excepción que reciben penalización.

La cobertura simula requerimientos por fecha sobre pools compatibles compartidos y considera compras con fecha esperada anterior al evento. Una cobertura dependiente de compra pendiente se marca como advertencia. La demanda de inventario proyecta SKU sin reservarlos físicamente; distribuye cantidades entre candidatos y considera asignaciones existentes. La decisión final siempre se valida al asignar y despachar.

### Límites del alcance

Ventas directas de productos y materiales y compras están implementadas. Los puestos temporales siguen fuera del alcance. La integración móvil se entrega como API; este repositorio no contiene el cliente móvil. La validación incluye pruebas de dominio/API, render de Blade y compilación de assets; se revisó visualmente Configuración en escritorio y móvil con datos de prueba.

La migración operativa permite reintentar una instalación interrumpida: conserva tablas compatibles existentes y agrega las columnas faltantes de productos, compras y eventos. Si adoptó tablas existentes, el rollback automático se detiene para preservar sus datos.

### Ventas y compras

Los menús **Ventas** y **Compras** reúnen creación, consulta, edición y cancelación, con listados paginados y filtros. La API está disponible en `/api/sales` y `/api/purchases`, con GET/POST y GET/PUT/DELETE por ID; el panel comparte esos servicios mediante `/inventory/operations`.

Una venta admite productos y materiales vendibles, cliente manual o registrado, almacén, cantidades, precios, descuento e impuesto monetarios. Los borradores no mueven existencias. Finalizar descuenta stock disponible, respetando asignaciones de eventos y protección. Editar una venta finalizada revierte sus movimientos y registra la nueva salida en una transacción. Cancelar devuelve las cantidades una sola vez y conserva el historial.

Una compra puede recibirse al registrarla (`status:received` y `warehouse_location_id`) o quedar pendiente para recepción parcial. Las entradas actualizan balances, Kardex y costo del artículo. Se pueden editar los conceptos antes de recibir; después solo los datos generales. Cancelar elimina la demanda pendiente y conserva las cantidades ya recibidas. Los artículos sin control de inventario se registran comercialmente sin movimientos físicos. Los registros anteriores a este flujo permanecen disponibles para consulta y requieren conciliación antes de editar su inventario.

La migración `2026_10_10_120000_create_operational_sales` agrega ventas operativas y sus partidas, conservando registros anteriores. Los permisos `sales.view` y `sales.manage` habilitan las operaciones. Creación y edición aceptan `Idempotency-Key` para evitar duplicar operaciones al reintentar.

### APIs móviles para técnicos

Las rutas están registradas en `routes/mobile_api.php`, protegidas con `auth:api` (Bearer/Passport) y límite de 120 solicitudes por minuto y usuario. `429` incluye `Retry-After`. El contrato preserva `/employee-events`, la recepción heredada y el wrapper original `{dispatches: [...]}`. `/event/{id}` comprueba asignación para empleados/técnicos; administradores conservan su consulta administrativa.

| Método | Ruta, relativa a `/api/technician` | Resultado |
|---|---|---|
| GET | `/events?status=upcoming&page=1&search=&from=&to=` | Eventos asignados, filtros y paginación de 20 |
| GET | `/events/{event}` | Snapshot comercial, contactos del evento y permisos |
| GET | `/events/{event}/protocol` | Bitácora versionada del evento con registros y excepciones |
| GET | `/events/{event}/dispatch` | Despachos propios, productos descriptivos, recepción e incidencias |
| POST | `/dispatches/{dispatch}/receive` | Recepción y creación atómica de incidencias por diferencias |
| POST | `/events/{event}/steps/{step}/records` | Registro de hito, versión, dependencia y modo de captura |
| PATCH | `/step-records/{record}` | Corrección del autor con revisión esperada e historial original |
| GET | `/events/{event}/timeline?page=1` | Bitácora estable y paginada de 50 registros |
| POST / GET | `/events/{event}/incidents` | Incidencias con evidencias; consulta paginada y filtro de estado |
| POST / GET | `/events/{event}/return-declarations` | Declaraciones, revisión del despacho y conciliación consultable |
| GET | `/sync/bootstrap?updated_since=&cursor=` | Snapshots autorizados, marca del servidor y revocaciones |
| POST | `/events/{event}/attachments` | Archivo multipart privado y metadatos de evidencia |
| GET | `/attachments/{attachment}` | Descarga autorizada, sin URL pública |
| POST | `/events/{event}/close` | Cierre administrativo con obligatorios y recepción validados |
| POST | `/events/{event}/steps/{step}/override` | Excepción de supervisor con permiso explícito y auditoría |

Todas las **nuevas escrituras** requieren `Idempotency-Key` UUID-v4 y `client_operation_id` idéntico. La clave es única por actor entre todas las acciones móviles: repetir ruta, método y payload devuelve la respuesta guardada; reutilizarla para otro contenido/acción devuelve `409 IDEMPOTENCY_KEY_CONFLICT`. El orden de las propiedades JSON no cambia su identidad. Se comprueba de nuevo la asignación antes de devolver una respuesta cacheada. La recepción existente conserva su contrato y clave opcional por compatibilidad.

Las fechas de entrada usan ISO-8601 UTC con `Z`; las respuestas también son UTC. Los horarios locales de los eventos se interpretan con `MOBILE_EVENT_TIMEZONE` (por defecto `America/Mexico_City`). `occurred_at` y `recorded_at` se guardan separados; el servidor rechaza horas incoherentes o con más de cinco minutos futuros. Las nuevas cantidades móviles son cadenas decimales de hasta tres decimales, sin notación científica ni redondeo. Las piezas y artículos retornables exigen enteros (`quantity_precision:0`); otras unidades permiten tres decimales. Una serie corresponde a una unidad identificada: `serial_numbers` contiene la serie disponible de la línea o una lista vacía. No se inventan series de unidades adicionales ni se reemplazan despachos por productos de paquete.

La bitácora predeterminada contiene tres hitos administrativos: llegada, revisión de recepción y conclusión. Se configura en `config/mobile.php`; el snapshot se congela al generar requerimientos del evento o, en eventos anteriores, en la primera consulta móvil. Las ediciones de plantilla no alteran snapshots creados. Las capturas manuales exigen motivo. Registrar un paso o su hora no acredita ejecución física de equipos. El cierre no omite pasos obligatorios, recepciones ni incidencias de severidad alta/crítica sin resolver. Las incidencias de seguridad deben activar en Flutter el aviso de detener actividades y contactar al responsable conforme a procedimientos internos; esta API no sustituye esos procedimientos ni concede al técnico permiso para resolverlas.

Los roles `technician` y el rol heredado `user` tienen permisos móviles de captura, recepción, incidencia, declaración, adjuntos, cierre y corrección propia; **siempre** requieren empleado asignado al evento. Un técnico no obtiene inventario global. El override exige rol `supervisor`, `admin` o `root`, asignación vigente y una fila explícita `mobile.override` en `inventory_permissions`, incluso para administradores. La corrección usa `expected_revision`; los conflictos de protocolo, revisión y estado devuelven `409` con `code`.

Las declaraciones comparan enteros de milésimas contra **lo recibido**, descontando declaraciones anteriores. La respuesta de consulta añade `reconciliations`, con revisión vigente y cantidades recibidas/declaradas/pendientes. Declarar no mueve stock. El almacén concilia físicamente mediante las rutas existentes de devoluciones, incluyendo faltantes de transporte, y su confirmación actualiza `warehouse_confirmed_at`, `warehouse_return_id` y estado de las declaraciones vinculadas. Puede corregir cantidades verificadas sin reescribir la declaración original.

Sincronización: `updated_since` se valida, pero se devuelve un **snapshot completo de lo autorizado**, por seguridad ante relojes incorrectos y nuevas asignaciones. El cursor cifrado pertenece al usuario, vence en una hora y conserva la misma marca `server_time` durante todas las páginas. Flutter debe guardar esa marca solo al terminar; aplicar `revoked_event_ids` para invalidar eventos retirados/eliminados y `deleted_records` para adjuntos vencidos. Las referencias e históricos no se borran por esta API. No existen endpoints simulados `/event/{id}/confirm`, `/arriving` ni `/finalize`: el estado administrativo procede de la bitácora versionada.

Adjuntos: JPEG, PNG, WebP y PDF, máximo 10 MiB por archivo, hasta 10 evidencias por registro, carga offline después de sincronizar el archivo. Solo IDs del mismo evento/autor y tipo de entidad, vigentes y sin asociación anterior. Retención por defecto de 30 días, configurable en `config/mobile.php`. Se guardan fuera del disco público y se descargan con Bearer, comprobando asignación y vencimiento. Ejecutar el scheduler Laravel para `mobile:prune-attachments` (diario); elimina archivos vencidos y conserva metadatos/tombstones para auditoría.

### Inventario por área y conteo sin compra

`inventory_locations.inventory_area` separa **polvorín** (`polvorin`), **puestos** (`stand`) y **materia prima** (`raw_material`). Los dos almacenes usan `type:warehouse`; los puestos usan `type:stand`. Las ubicaciones externas (evento, técnico, daños, etc.) usan `external` y no se confunden con existencias de las tres áreas. Configuración → Ubicaciones permite definir área y ubicación física. Las ubicaciones existentes de almacén quedan inicialmente como polvorín, sin trasladar cantidades; crea/clasifica las de materia prima y puestos según la operación real. Una ubicación con movimientos no puede cambiar de área: su traslado requiere movimientos auditados.

Inventario permite elegir área y ubicación, con listados paginados independientes. Compras, recepción de compras, ventas, carga inicial y correcciones seleccionan un destino/origen concreto, con el nombre del área. Una compra pendiente guarda `destination_location_id`; su proyección se muestra en esa área, sin duplicarla en las otras. Los artículos pueden estar físicamente en más de un área: la clasificación del saldo depende de la ubicación elegida, no de una inferencia del nombre del producto. Para una compra mixta recibida en distintas áreas, registra recepciones parciales por ubicación.

**Carga inicial / Corregir existencia** captura la cantidad física total (incluido cero), no una entrada adicional. Consulta el saldo vigente, requiere motivo y `expected_quantity`; si el saldo cambia devuelve `409 INVENTORY_COUNT_CONFLICT`. Solo la diferencia genera entrada/salida de ajuste en Kardex, con referencia `Carga inicial` o `Conteo físico`. No crea compras; un conteo sin diferencia conserva auditoría sin inventar movimientos. El permiso es `inventory.adjust`.

API compartida: `GET /api/inventory?inventory_area=polvorin&location_id=1`, `GET /api/inventory/balances/{product}?location_id=1` y `POST /api/inventory/counts`. El panel utiliza las mismas rutas bajo `/inventory/operations`.

```json
{"product_id":4,"location_id":1,"purpose":"initial","quantity":"25","expected_quantity":"0","notes":"Carga inicial por conteo físico"}
```

Para corregir cantidades existentes usa `purpose:correction`. Creación de compras/recepciones conserva `warehouse_location_id` como identificador compatible, que ahora admite almacén de polvorín/materia prima o puesto. La migración `2026_10_10_150000_create_mobile_operations` agrega los históricos móviles y `2026_10_10_160000_add_inventory_areas` la separación de áreas y destino de compras.


## Asistente de configuración inicial y operación sin existencias

En **Configuración → Asistente de configuración inicial** (`/settings/setup`), administradores y usuarios con permiso `system.setup` pueden guardar y retomar siete pasos con ejemplos de llenado:

1. Catálogos básicos: categorías, tipos de artículo, evento, cliente y experiencia.
2. Ubicaciones por polvorín, puestos y materia prima.
3. Productos con calibre, unidad y comportamiento; enlaces a paquetes, precios y equipamiento.
4. Vinculación de empleados con cuentas y habilitación de permisos técnicos móviles.
5. Creación de eventos mediante el formulario existente y asignación de técnicos.
6. Carga inicial por producto/ubicación, con Kardex y sin compra; opción de cargar después.
7. Revisión y finalización. Los ejemplos nunca se insertan automáticamente.

Ejecutar `php artisan migrate` para crear `application_setup_progress`. El asistente no crea despachos, compras ni existencias ficticias. La carga inicial rechaza saldos modificados o movimientos previos; para estos casos se utiliza **Inventario → Corregir existencia**.

Sin inventario, el panel, la agenda, los eventos asignados, el protocolo, las incidencias, la sincronización, las compras pendientes y las ventas en borrador siguen disponibles. Las ventas en borrador pueden omitir `warehouse_location_id`; finalizar una venta conserva la validación de ubicación y existencias. Las salidas, recepciones y devoluciones necesitan material o despachos reales.

Contratos para que el cliente móvil represente los estados vacíos:

- `GET /api/technician/events/{event}/dispatch` devuelve HTTP 200 con `dispatches: []`, `state: "pending_dispatch"` y un mensaje cuando el técnico asignado aún no tiene despachos. La autorización por asignación se conserva.
- El listado/detalle de eventos agrega `dispatch_status`. El detalle agrega `data.permissions.receive_dispatch` y `data.permissions.declare_return`, calculados para el usuario y sus despachos reales. El móvil debe mostrar el estado pendiente y utilizar estos permisos para habilitar los botones.
- `GET /api/employee-events` devuelve su contrato paginado habitual con `data.events: []` si la cuenta todavía no está vinculada a un empleado.

El cliente Flutter está en el repositorio vecino `../pirotecnia_san_rafael_app`. Su recepción de carga muestra el estado pendiente cuando la API devuelve una lista vacía y conserva los borradores y envíos locales. Las pruebas cubren la respuesta vacía sin tratarla como error o revocación de acceso.


## Seguimiento técnico por hitos (plantilla móvil v2)

Los eventos nuevos crean cinco pasos: llegada (`arrived`), revisión de recepción (`validation_rule: receipt_review`), instalación terminada (`installed`), detonación registrada (`detonated`) y evento finalizado (`finished`). Cada hito tiene un código único por protocolo y sus dependencias usan IDs reales. Son registros de actividades realizadas; estos endpoints no activan equipos.

Se mantienen las mismas rutas móviles. `GET /api/technician/events/{event}/protocol` conserva instrucciones, modos, evidencia y responsable, y agrega `milestone_code`, `validation_rule` y `requires_notes`. El estado es `not_started`, `in_progress` o `closed`. `GET /api/technician/events/{event}` y la sincronización agregan `operational_status`, `protocol_status` y `milestones` con ID del paso, estado, registro, hora ocurrida UTC y hora de confirmación. Los overrides se distinguen de hechos confirmados y no inventan una hora de realización.

Los cuatro hitos y el cierre requieren comentarios no vacíos (máximo 2000 caracteres). El servidor valida versión, asignación, permisos, responsable, dependencias, coherencia de horas, unicidad e idempotencia. La revisión de recepción utiliza una regla semántica y conserva su validación al renombrar o mover el paso. Registrar avances no mueve inventario ni cambia `logistics_status`. El cierre conserva las validaciones de incidencias y recepciones, registra comentarios y horas de cierre, y mantiene la conciliación de recursos independiente. La cronología utiliza la hora de cierre capturada; `closure` en el protocolo también contiene la confirmación del servidor.

La migración `2026_10_10_180000_add_mobile_milestone_contract.php` solo amplía el esquema; no reescribe snapshots existentes. Para actualizar un evento activo, abrir **Preparación del evento → Revisar / actualizar seguimiento técnico**. La pantalla muestra la versión y los códigos faltantes antes de aplicar una actualización con motivo, permiso `mobile.protocol.manage` y versión esperada. Conserva IDs, UUID, registros y pasos adicionales; agrega los hitos faltantes y audita el cambio. Los protocolos cerrados o con conclusión registrada se conservan como historial; las plantillas ambiguas requieren revisión administrativa.

También puede revisarse desde consola sin modificar datos:

```bash
php artisan mobile:upgrade-protocol 125
```

Para aplicar el plan de un evento, sustituir los IDs y la versión por los valores reales revisados:

```bash
php artisan mobile:upgrade-protocol 125 --apply --actor=9 --expected-version=1 --reason='Habilitar instalación y detonación para este evento'
```

Las capturas todavía no aceptadas con la versión anterior reciben `409 PROTOCOL_VERSION_CONFLICT` y se conservan para revisión en la cola móvil. Los reintentos de una captura que el servidor ya aceptó conservan la respuesta original de idempotencia. No se reutilizan IDs ni UUID.

La app Flutter vecina ya utiliza códigos de hito, comentarios, cola persistente por cuenta, orden por evento y revisión de conflictos. Una prueba adicional valida la plantilla v2 de cinco pasos con recepción como predecesora de instalación y cierre únicamente después de confirmar todos los pasos.

### Contrato de materiales del técnico (18 de octubre de 2026)

El listado heredado `/api/employee-events` y las lecturas móviles agregan `materials_status`. El detalle agrega contadores de líneas en `materials_summary` y `permissions.report_incident`. Los despachos propios `preparing` y `prepared` son consultables; recibirlos requiere estado `confirmed`. Se conserva el wrapper `{dispatches: [...]}`, los IDs de línea y el recibo consultable con sus series. Al cambiar de dispositivo, la custodia se reconstruye desde el recibo aceptado.

Los nuevos despachos tienen versión desde su creación. La recepción exige `expected_version`, cantidades en cadenas decimales, `Idempotency-Key` y un firmante diferente del encargado que entregó. La respuesta agrega `version` actualizada. Una versión obsoleta o identidad modificada devuelve `409 DISPATCH_VERSION_CONFLICT`; una serie ajena devuelve 422. Los registros anteriores a esta migración conservan versión nula y la recepción sin `expected_version`, sin inventar una firma histórica. Las discrepancias requieren notas y generan incidencias dentro de la misma transacción. Repetir una recepción con el mismo contenido y clave devuelve la respuesta original; otro contenido devuelve 409.

Almacén puede identificar unidades antes de firmar mediante `PUT /api/event-dispatches/{dispatch}/identity`, con permiso `inventory.dispatch`:

```json
{"expected_version":1,"items":[{"dispatch_item_id":123,"serial_numbers":["SR-001","SR-002"]}]}
```

Se exige una serie por unidad. Un concepto de dos unidades queda dividido en dos líneas de una unidad, conservando producto y asignación. La versión aumenta y los movimientos físicos siguen ocurriendo únicamente al confirmar la salida. Una entrega firmada no se edita mediante esta ruta.

`GET /api/technician/events/{event}/departure-pass` consulta el pase oficial, con autorización por asignación. No emite folios ni modifica pases al consultar. Devuelve `not_issued`, `blocked`, `valid`, `revoked` o `expired`, razones de bloqueo y hora UTC del servidor. Valida todas las cargas del técnico, sus versiones, cantidades, series, firmas independientes e incidencias; una recepción con diferencias no admite pase ordinario. La sincronización también incluye pases y conciliaciones.

Acciones de almacén/supervisión, disponibles también bajo `/inventory/operations` para sesión web:

- `POST /api/events/{event}/departure-passes`: permiso `inventory.departure.issue`; cuerpo `{technician_id, expires_at, dispatches:[{id,version}]}`. Exige la lista completa de despachos del técnico y vigencia UTC futura. Respuesta 201 con `data.id`, folio oficial y versión del pase.
- `POST /api/events/{event}/departure-passes/{pass}/revoke`: permiso `inventory.departure.revoke`; cuerpo `{expected_version, reason}`. Respuesta 200. Ambos comandos exigen `Idempotency-Key` UUID v4, conservan reintentos y auditan emisión/revocación. Un técnico no puede emitir ni revocar su propio pase, incluso si tiene permisos administrativos.

Los permisos se conceden a almacén/supervisión y administradores; el cliente técnico solo consulta. Cambios de carga, incidencias y devoluciones invalidan los pases existentes. La consulta vuelve a comprobar identidad y vigencia, por lo que una copia de un pase anterior no autoriza una carga modificada. Este flujo no habilita contingencias para que una persona firme entrega y recepción.

Las declaraciones móviles aceptan `serial_number` y exigen explicación por daños/extravío. Mantienen revisión optimista y saldo contra lo realmente recibido; declarar no mueve inventario ni confirma al almacén. La verificación física existente actualiza `warehouse_confirmed_at`; las cantidades declaradas y las verificadas se conservan separadas mediante `warehouse_quantities` en la conciliación. Tras la confirmación física no queda saldo pendiente de custodia, incluso si el almacén completó la conciliación sin nuevas declaraciones móviles. Daños se trasladan a ubicación de daños o cuarentena, sin sumarse a disponible vendible. El cierre de bitácora bloquea cantidades recibidas aún sin declarar y discrepancias materiales abiertas; la conclusión de la bitácora y el cierre contable de almacén conservan estados separados.

La cronología incorpora actores con nombre, preparación, entrega, pases, devoluciones físicas y conciliación, con fechas reales y paginación estable. Los hitos versionados y su migración explícita ya existentes se mantienen.

También se completaron `GET /api/profile`, `POST /api/update-profile` y `POST /api/change-password`. El cambio de contraseña valida la actual y confirmación (mínimo ocho caracteres), conserva el token Passport del dispositivo y revoca los demás tokens/refrescos y sesiones web. `GET /api/notifications` devuelve historial paginado del destinatario; `PATCH /api/notifications/{id}/read` marca lectura únicamente en su cuenta. Los recordatorios nuevos se conservan en base de datos con UUID y destinatario; no se reconstruye historial anterior de Firebase.

Migraciones requeridas: `2026_10_18_120000_add_materials_control_contract.php` y `2026_10_18_120001_create_notifications_table.php`. No reescriben snapshots ni mueven existencias históricas. El despliegue remoto y una prueba autenticada del cliente Flutter requieren realizarse en el entorno correspondiente.

### Integración del administrador móvil

El contrato del administrador móvil se implementa en `routes/admin_api.php` y en las rutas operativas existentes. Las rutas `/api/admin/*` exigen cuenta activa y rol real `root` o `admin`; empleados, equipos y tipos de cliente también comprueban esa autorización en sus controladores heredados. No se deducen privilegios desde un número de rol enviado por el cliente. La API devuelve errores JSON incluso sin `Accept`; conserva los formatos de listas existentes y respeta `page`.

| Ruta nueva | Operación |
|---|---|
| `GET/POST /api/admin/event-types`, `GET/PUT/DELETE /api/admin/event-types/{id}` | Tipos de evento |
| `GET/POST /api/admin/experience-levels`, `GET/PUT/DELETE /api/admin/experience-levels/{id}` | Niveles de experiencia |
| `GET /api/admin/product-roles` | IDs reales de roles de producto |
| `POST /api/admin/packages`, `PUT /api/admin/packages/{id}` | Paquete completo atómico e idempotente |
| `PUT /api/admin/events/{id}` | Edición comercial y cambios de contrato admitidos |
| `PUT /api/admin/events/{id}/employees` | Sustitución del conjunto de empleados |
| `POST /api/admin/events/{id}/{confirm,close,reopen,cancel}` | Transición explícita con `reason` obligatorio |
| `DELETE /api/events/{id}` | Cancelación lógica; conserva relaciones e historial |
| `POST /api/admin/media` | Imagen o video multipart con MIME real validado |

Los CRUD `/employees`, `/employee/{id}`, `/equipments`, `/equipment/{id}`, `/client-types` y `/client-type/{id}` devuelven representaciones JSON persistidas. Las bajas son lógicas. Empleado y usuario conservan IDs distintos; alta/edición de ambas entidades y sus roles se guardan juntos y la contraseña se cifra. Crear/modificar personal administrador requiere root; una cuenta root no puede administrarse como empleado. Las modificaciones de datos personales no eliminan roles secundarios existentes. No se desactiva ni cambia el rol de personal con asignaciones vigentes o custodia pendiente. Una baja revoca tokens y sesiones; las contraseñas y tokens de dispositivos no aparecen en las representaciones administrativas.

Las asignaciones validan IDs, estado activo y cuentas habilitadas, y rechazan eventos simultáneos en el mismo horario. La fecha de registro no se modifica al editar. Sin una hora de finalización/ventanas de traslado definidas, no se inventan bloqueos de agenda adicionales. Retirar asignados actualiza las lecturas/sincronización existentes y no permite abandonar custodia abierta. Cambiar paquete, cantidades, ubicación u horario con evidencia o preparación operativa devuelve 409. Los cambios de contrato permitidos regeneran requerimientos en la misma transacción, conservan los pasos del protocolo y aumentan explícitamente su versión. Reabrir conserva registros y UUID; una bitácora finalizada conserva su historia y no se convierte en una nueva ejecución.

`status` comercial (`pending`, `confirmed`, `closed`, `cancelled`), `package_id` y `event_type_id` se exponen también en el serializador legado. No se infiere confirmación por tener paquete o técnicos. El cierre administrativo exige conciliación de materiales y bitácora, devoluciones verificadas e incidencias resueltas. Cancelar libera reservas, archiva preparación pendiente e invalida pases, sin borrar Kardex ni evidencia. Las operaciones de inventario rechazan eventos cerrados/cancelados; reabrir una cancelación permite iniciar una nueva preparación sin reutilizar entregas canceladas.

El editor de paquetes admite `Idempotency-Key`, productos `{product_id,quantity}` y equipos `{equipment_id,quantity,required}`. Resuelve el ID de equipo legado a su producto operativo; una relación inválida devuelve 422 sin guardar parcialmente. Sustituye la selección del catálogo y conserva los requerimientos anteriores como versiones inactivas para que los eventos existentes mantengan sus snapshots. `required:false` es equipo recomendado y no genera una reserva obligatoria. Reglas avanzadas que el editor móvil no representa devuelven 409 y se editan en el panel. Las nuevas duraciones son cadenas numéricas de minutos; un texto histórico se conserva si no se modifica, sin reinterpretarlo como minutos.

El catálogo de equipo sincroniza su producto retornable. Una cantidad inicial positiva crea un movimiento auditado en el almacén identificado `EQUIPMENT-OPENING`; editar el catálogo después de registrar movimientos no puede sustituir saldos. Se requieren ajustes auditados. Los productos admiten `image_url` y `attributes.shape`, `attributes.duration` (segundos), `attributes.shots`, con limpieza mediante null. Se usan las columnas técnicas existentes y se eliminan copias de atributos anteriores que ocultarían la modificación. Editar estos datos no mueve existencias.

`GET /api/inventory/dashboard` utiliza cargas por lotes de stock, reservas, compras, atributos, restricciones y reglas. Calcula cobertura cronológica compartida sin consultas repetidas por producto y sin truncar el contador a 50 eventos. `active_employees` cuenta empleados `active`, excluyendo cuentas desactivadas y personal con rol root/admin. `upcoming_events` empieza en la fecha actual de la zona operativa y excluye cancelados/cerrados. Bajo stock usa disponible <= mínimo. Los ajustes de salida comprueban disponible, incluyendo reservas y protección, bajo bloqueo transaccional; la recepción y cancelación de compras/ventas conservan sus servicios anteriores.

Los medios se guardan en disco privado. Imágenes JPG/PNG/WebP: hasta 10 MB y dimensiones limitadas; videos MP4/MOV/WebM: hasta 50 MB. La respuesta `{id,url}` contiene una URL firmada válida 30 minutos; los detalles renuevan los enlaces y el video de paquete también se renueva al leerlo en el panel. No se publican fotos de personal en el directorio público. Una referencia local ausente o de otro tipo devuelve 422 al guardar. `admin:prune-media` elimina diariamente archivos sin referencia con más de 24 horas, comprobando las referencias bajo bloqueo para evitar competir con guardados. `public/.user.ini` fija `upload_max_filesize=50M` y `post_max_size=60M`; el servidor/proxy de despliegue también debe admitir el multipart completo.

Aplicar `2026_10_18_180000_add_admin_mobile_contract.php` antes de publicar las rutas. Las pruebas de login verifican credenciales reales contra la base de pruebas y sustituyen únicamente la emisión de tokens Passport; no certifican claves ni disponibilidad del despliegue remoto. No se realizó despliegue ni escrituras de negocio en producción.

### Captura de perfiles y reglas

Los perfiles y los requerimientos se capturan agregando condiciones con selectores de característica, comparación y valor. Los colores y efectos se eligen por nombre; los rangos usan Desde/Hasta y las listas permiten agregar valores individuales. Se puede marcar cada condición como obligatoria o preferencia. Las reglas de protección y asignación también usan campos, selectores y casillas. El formato de persistencia y los contratos de la API se conservan.

La comprobación de interacción del navegador se ejecuta con `node tests/Browser/run-inventory-constraints.mjs` (Node 22 y Chrome; `CHROME_BIN` permite indicar otra ubicación del ejecutable). Utiliza un perfil temporal y solicitudes simuladas, sin conectarse a la base de trabajo.

## Inventario inteligente

Captura con texto, voz, fotos y PDF, borradores recuperables, revisión y confirmación con Kardex, activos, devoluciones e incidencias. Acceso desde Inventario → Registrar con texto, voz o foto (`/inventory/intelligent`); integrado también en la app Flutter existente.

Diagnóstico, esquema, permisos, instalación, contratos, validación y límites en [docs/INTELLIGENT_INVENTORY.md](docs/INTELLIGENT_INVENTORY.md). Requiere aplicar la migración aditiva del 3 de diciembre de 2026 y configurar el proveedor IA en el backend. No se aplicó sobre la base de trabajo ni se desplegó.

## Distribuidores y Puestos

Cuentas comerciales con miembros, consignación/crédito, custodia integrada al Kardex, ventas reportadas, pagos y aplicaciones explícitas, devoluciones, conciliación y captura multimodal. Panel `/commercial` y experiencia integrada en Flutter. Diagnóstico, arquitectura, API, migración, permisos, pruebas y límites: [docs/COMMERCIAL_ACCOUNTS.md](docs/COMMERCIAL_ACCOUNTS.md).

## Roles y autorización

RBAC centralizado sobre los roles existentes, gestión de usuarios/múltiples roles en `/authorization`, navegación por permisos, alcances de eventos/almacenes/cuentas/puntos de venta y revisión independiente de ajustes/cancelaciones. [Auditoría inicial](docs/authorization/AUDIT.md), [arquitectura, migración y límites](docs/authorization/IMPLEMENTATION.md), [matriz verificable](docs/authorization/MATRIX.md).

## Inventario central

Diagnóstico, reglas compartidas, interfaces, API y despliegue: [implementación de inventario](docs/inventory/IMPLEMENTATION.md). Evidencia automatizada y recorrido de los 25 escenarios: [validación](docs/inventory/VALIDATION.md).

## Productos CSV

Importación revisada y exportación compatibles con el archivo de productos de 21 columnas, variantes por REF/Handle y conteos físicos opcionales. [Contrato, recuperación, permisos y validación](docs/PRODUCT_CSV.md).

### Consolidación de la importación existente

La corrección agrupa un producto comercial por Handle y reutiliza `product_presentations` por REF, conservando los IDs operativos y las existencias independientes. Incluye diagnóstico sin escrituras, respaldo verificado, aplicación explícita y reversión auditada. La reparación de datos reales requiere autorización: [auditoría](docs/product-catalog/AUDIT.md), [procedimiento y recuperación](docs/product-catalog/REPAIR.md), [validación y conciliación](docs/product-catalog/VALIDATION.md).

### Resolución de precio e inventario desde el POS

El POS web y Flutter permiten preparar productos sin precio o stock, resolver precios pendientes y guardar la tarifa de una presentación con autorización, conservando la conciliación de inventario y la auditoría. [Reglas, permisos, API y despliegue](docs/POS_RESOLUTION.md).

La cancelación desde el panel conserva el historial y libera reservas mediante el flujo administrativo existente. Operación y despliegue: [Cancelación de eventos](docs/EVENT_CANCELLATION.md).

## Solicitudes compartidas del catálogo

Las solicitudes tienen conversación cliente/equipo, propuestas versionadas, aceptación exacta, canales privados y avisos persistentes, independientes de los carritos POS. Ver [uso, arquitectura, despliegue y pruebas](docs/solicitudes/COLABORACION.md), [diagramas](docs/solicitudes/DIAGRAMAS.md) y [evidencia de rendimiento](docs/solicitudes/evidencia/rendimiento.json). Requiere la migración aditiva de colaboración, correo y scheduler; no agrega un servidor de broadcasting.

El catálogo público muestra cantidades con botones −/+ y guarda automáticamente los carritos de visitantes y cuentas: [comportamiento, migración y pruebas](docs/solicitudes/CARRITO_PUBLICO.md).

Los clientes pueden [modificar y reenviar una solicitud desde el carrito habitual](docs/solicitudes/REVISION_DESDE_CARRITO.md), conservando referencia, datos e historial, con un borrador privado separado de sus otros carritos.

El [seguimiento del cliente](docs/solicitudes/SEGUIMIENTO_SENCILLO.md) es compacto y permite entrar con el enlace privado; el código por correo es opcional.
