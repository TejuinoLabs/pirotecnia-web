# Paquetes comerciales y preparación por evento

Implementación local de la solicitud «Refactorización integral de paquetes comerciales y preparación de eventos». Diagnóstico: [DIAGNOSTICO.md](DIAGNOSTICO.md). Decisión: [ADR](../../adr/2026-12-31-paquetes-versionados-y-validacion-comercial.md).

## Uso

1. En **Configuración → Paquetes**, crear o abrir un paquete. El editor admite estándar, específico, configurable y personalizado.
2. Completar información comercial y requerimientos. Los genéricos no exigen producto ni cantidad. Si se captura una cantidad, indicar su unidad comercial. Las referencias son opcionales.
3. Configurar variantes por grupo, complementos, diferencias de precio y requerimientos condicionados a cada opción. Los equipos deben ser productos retornables del inventario central. Se pueden referenciar plantillas de kits existentes; se asignan desde su circuito habitual, sin crear reservas automáticamente.
4. Guardar borrador. Fotografías, videos, portada, descripciones y orden usan el gestor multimedia existente. Revisar la vista previa y publicar explícitamente. La publicación pública exige los permisos y derechos existentes y una fotografía autorizada.
5. Al crear el evento, elegir paquetes y sus opciones en el formulario existente. Un personalizado permite precio pactado. El detalle del evento permite agregar otros servicios, revisando versión, cantidad, opciones y condiciones. El total financiero y los anticipos del evento se revisan mediante su edición comercial; no se recalculan silenciosamente al agregar servicios.
6. En preparación, asignar productos reales desde requerimientos o desde búsqueda/escáner. Una primera selección para un genérico es **asignación**. Cambiar un producto anterior o agregar un adicional conserva motivo y autorización.
7. Confirmar cantidades físicas preparadas y validar expresamente los genéricos. Esa validación no convierte servicios en piezas. Cambiar la selección invalida la conformidad; preparar parcialmente o dividir filas no la invalida por sí solo. Validar sin productos exige supervisión, confirmación y justificación.
8. Entrega, recepción independiente del técnico, pases, retornos, incidencias y conciliación continúan en los circuitos existentes. No se duplica la salida ni se inventan existencias para artículos sin control.
9. Flutter usa la misma API y mantiene búsqueda, escáner continuo, captura por evento y cola persistente. En administración de paquetes consulta configuración e historial; la edición editorial completa se abre en el panel web.

## Arquitectura y fases ejecutadas

```mermaid
flowchart TD
    P[Paquete comercial] --> V[Versión publicada inmutable]
    V --> O[Opciones y requerimientos internos]
    V --> C[Contrato y precio pactado del evento]
    O --> R[Requerimientos históricos del evento]
    C --> R
    R --> A[Asignaciones físicas explícitas]
    R --> X[Validación administrativa independiente]
    A --> I[Reservas y picking existentes]
    I --> E[Entrega y acuse del técnico]
    E --> D[Retornos y custodia central]
    D --> F[Conciliación]
```

| Fase | Implementación |
|---|---|
| Auditoría | Modelos, escritores de contratos, preparación, publicación pública y móvil revisados antes de modificar el dominio. |
| Persistencia | Migración aditiva; versiones, campos comerciales, snapshots y validaciones. |
| Paquetes web | Listado filtrable y paginado; editor por secciones, clonación, reordenación, publicación, archivo, comparación y rebase de borrador. |
| Contratación | `PackageContracts`, `EventPackageContracting` y pivot `EventPackage`; varios servicios, opciones y precios fijados. |
| Preparación | Extensión de `EventRequirementService` y `EventRealPreparation`; genéricos, particulares y validación independiente. |
| Inventario | Mismos servicios de reservas, picking, despacho, custodia y retornos; sin asignaciones de referencias. |
| Flutter | Captura genérica, validación, consulta de contratos, formulario particular y consulta administrativa de versiones. |
| Publicación | Campos comerciales explícitos, opciones en organizador, estimaciones y cotizaciones vinculadas a versión. |
| Documentos/reportes | PDF comercial vigente; consolidado con cantidades comerciales separadas y validación; comparación de productos reales. |
| Verificación | Pruebas Laravel/Flutter, concurrencia MySQL desechable, recorrido conectado y revisión web responsive. |

### Persistencia y compatibilidad

`2027_01_23_000001_extend_versioned_commercial_packages.php` agrega:

- `package_versions`: configuración JSON validada, tipo, opciones, referencias, revisión, base, responsables y publicación.
- `packages`: tipo y versión vigente.
- `package_requirements` y `event_requirements`: versión, etiqueta, descripción, unidad/cantidad comercial, presentación y validación requerida.
- `event_package`: versión, snapshot contractual y opciones seleccionadas.
- `event_requirement_validations`: responsable, fecha, observaciones y huella de la selección aceptada.

Las tablas operativas y sus identificadores se reutilizan. No hay backfill automático, deducción por nombres, recálculo de saldos ni conversión masiva de plantillas. La primera publicación de un paquete con vínculos antiguos pide conservar lo que puede observarse, con procedencia explícita; no lo acredita como contrato original. Los vínculos antiguos duplicados bloquean la adopción hasta regularización con respaldo.

Los contratos publicados conservan nombre, descripción, versión, opciones, precio pactado y requerimientos, aunque cambie la plantilla. Los editores antiguos no pueden retirar o reescribir esos pivots. Las cotizaciones aceptadas sin versión fiable requieren regularización de requerimientos; no se completan usando la plantilla vigente.

La migración se ensayó en SQLite y MySQL desechable y se aplicó únicamente a Herd local. Se guardó respaldo privado previo de las tablas afectadas y se compararon todas sus columnas originales: 16 tablas conservan idénticos registros. La evidencia privada está en `/private/tmp/psr-package-local-migration-evidence.json`; contiene la referencia al respaldo protegido y no se incorpora al repositorio.

En una entrega futura: respaldar, revisar volumen y locks del motor real, aplicar expansión antes del uso y validar lectores. No ejecutar `migrate:fresh`, backfills ni un `down` tras crear contratos/versiones: la retirada exige preservar primero esa historia y preferir corrección hacia delante. No se ejecutó despliegue ni restauración en producción.

### Servicios y fronteras

- `PackageConfiguration`: validación de forma, cantidades, pertenencia de presentaciones, opciones y adopción explícita.
- `PackageEditions`: revisiones, publicación, bloqueo del paquete, duplicación, archivo y auditoría.
- `PackagePublicContent`: proyección comercial y nueva versión al publicar cambios comerciales; no promueve borradores multimedia a configuración contratatable.
- `PackageContracts`: opciones válidas, precio en centavos, snapshot y observaciones anteriores al versionado.
- `EventPackageContracting`: anexar servicios con revisión de contratos, transacción e idempotencia.
- `EventRequirementValidation`: conformidad independiente del picking, ligada a la composición física actual.
- `EventRealPreparationReport`: cantidades comerciales y estado de validación separados del ledger físico.

### API

Las rutas siguientes existen bajo `/api` para móvil y `/inventory/operations` para el panel autenticado:

| Método y ruta relativa | Finalidad |
|---|---|
| `GET packages/configuration` | Listado paginado y filtros. |
| `POST packages/configuration` | Crear paquete/borrador. |
| `GET packages/configuration/products` | Búsqueda central de productos y presentaciones. |
| `GET packages/{id}/configuration` | Configuración, historial, catálogo referenciado, kits y URL de edición. |
| `POST packages/{id}/configuration` | Guardar borrador con `expected_revision`. |
| `POST packages/{id}/configuration/{publish,duplicate,archive,rebase}` | Acciones explícitas e idempotentes. |
| `GET packages/{id}/versions/{version}` | Consultar una versión del paquete. |
| `GET packages/{id}/configuration/preview` | Vista comercial privada del borrador. |
| `GET/POST events/{id}/commercial-packages` | Consulta y contratación de otros servicios. |
| `POST events/{id}/preparation/operations/validate_real` | Validación administrativa del requerimiento. |
| `POST events/{id}/preparation/operations/add_requirement_real` | Requerimiento particular del evento. |

Las operaciones nuevas exigen UUID `request_id`; borradores usan revisión y preparación conserva `expected_version`. Contratar usa la revisión de los vínculos, versión elegida, cantidad de servicios, `selected_options`, condiciones/motivo y precio pactado opcional. Un reintento conserva exactamente UUID y payload. Una revisión obsoleta responde conflicto; no se fuerza una nueva escritura automática.

Se mantienen las acciones existentes de asignación, preparación, faltantes, liberación, entrega y conciliación. La creación administrativa de evento acepta `selected_options` y `agreed_price`, sin copiar productos de referencia.

Rutas públicas: catálogo y detalle existentes, opciones en organizador y `GET /paquetes/catalogo.pdf`. El PDF reutiliza Dompdf, desactiva PHP y recursos remotos y solo incorpora multimedia pública autorizada local compatible; los videos son enlaces, no archivos embebidos. Fotografías WebP o mayores al límite seguro permanecen accesibles desde el enlace a la galería.

### Autorización y auditoría

Se reutilizan permisos existentes: `packages.manage`, `website.packages.manage`, `website.publish`, `events.manage`, `events.contract.view`, `events.prices.update`, facultades de preparación, `events.supervise` e inventario. Se validan evento y almacén en backend. La consulta operativa omite precios y diferencias comerciales; la financiera exige su facultad correspondiente.

Se auditan borradores, publicaciones, rebase, observaciones heredadas, contratación, validación y operaciones reales. Los eventos no otorgan por nombre de rol facultades adicionales. La interfaz refleja permisos y la API vuelve a verificarlos.

## Verificación reproducible

```sh
php -d memory_limit=1G vendor/bin/phpunit --no-progress tests/Feature/Packages tests/Feature/Inventory tests/Feature/Events tests/Feature/Website/CommercialOrganizerTest.php tests/Feature/Website/OrganizerFlowTest.php tests/Feature/Website/PackageShowcaseTest.php
PSR_RUN_MYSQL_TESTS=1 php -d memory_limit=1G vendor/bin/phpunit --no-progress tests/Integration/EventRealPreparationMysqlTest.php tests/Integration/PackagePublicationMysqlTest.php
npm run build
```

En Flutter:

```sh
flutter analyze --no-pub lib/features/employee/material_control lib/features/admin/shared/presentation/package_configuration.dart lib/features/admin/shared/presentation/admin_editor.dart lib/features/admin/shared/presentation/admin_record_detail.dart
flutter test --no-pub test/features/event_real_preparation_test.dart test/features/preparation_inventory_resolution_test.dart test/features/preparation_format_test.dart test/features/event_operations_outbox_test.dart
```

Las pruebas conectadas exigen el arnés sintético, nunca la base de negocio:

1. Compilar assets y copiarlos a un directorio temporal con `manifest.json`.
2. Ejecutar `PSR_EVENT_BUILD_PATH=/private/tmp/<build> php tests/Browser/create-package-version-fixture.php`. La salida contiene únicamente la ruta del manifiesto y los IDs sintéticos.
3. Iniciar `PSR_EVENT_FIXTURE_MANIFEST=<manifiesto> php -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php`.
4. En Flutter: `PSR_REAL_FIXTURE_MANIFEST=<manifiesto> flutter test --no-pub test/features/package_versions_connected_test.dart`.
5. En web: `node tests/Browser/package-configurator-e2e.mjs`. Esta prueba comprueba que la base es temporal antes de escribir.
6. Detener el servidor temporal. Los manifiestos contienen claves de prueba y deben permanecer privados fuera del repositorio.

Resultados y aceptación: [VALIDACION.md](VALIDACION.md).

## Límites explícitos

No hay costo histórico fiable por movimiento en este ledger: estimación de costo, costo consumido y rentabilidad se muestran como no disponibles. No se usa precio de venta ni costo actual para simularlos. Los datos financieros y pagos existentes se conservan.

La aplicación consulta versiones; la edición editorial completa continúa en web. No se ejecutó publicación remota, commit ni despliegue. La cámara requiere aceptación óptica en un teléfono real; los widgets, resolución de códigos, cola y transporte conectado sí se verificaron automáticamente.
