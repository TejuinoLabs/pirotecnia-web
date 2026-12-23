# Preparación, salidas y recuperación de recursos

Implementación local de `CODEX_Preparacion_Eventos_Laravel_Flutter.md` (230 líneas, leído completo). Laravel y Flutter comparten API y casos de uso. No hubo migraciones en la base de negocio, publicaciones, push reales, commits ni despliegues. Se conservaron los cambios anteriores de precios y documentación.

Consultar [contratos](CONTRATOS.md), [aceptación y reproducción](ACEPTACION.md), [archivos](ARCHIVOS.md) y [evidencia sintética](evidencia/).

## Auditoría y reutilización

Laravel 12.53 / PHP 8.5.10, Blade/Alpine, Tailwind 4, Vite 7; Flutter 3.44.7 / Dart 3.12.2, Stacked/Provider/GetIt, Dio, GoRouter y Hive. Se conservaron arquitectura, autenticación, inventario y convenciones.

| Capacidad y archivo existente | Comportamiento previo / brecha | Integración comprobada |
|---|---|---|
| `OperationalInventoryController::preparations` | Referencia a InventoryAccess sin importar namespace; 500 reproducido | Import del servicio real; prueba de controlador, ruta, permisos, lista y error seguro |
| `EventPhysicalPreparation`, `EventPreparationService`, `RequirementAllocationService`, `InventorySupplyService` | Checklist, reserva, sustitución y surtido por evento | Tablero diario y captura rápida sobre los mismos requerimientos; preparar no descuenta stock |
| `EventDispatchService`, `TechnicianReceiptService`, `DeparturePassService` | Despacho, recepción y pase por evento | Padre multievento, entrega y recepción independientes; movimiento físico existente una sola vez |
| `EventReturnService`, `MobileReturnService` | Devolución sin separar recolección | Etapas parciales por custodio; guardas contra doble ingreso mediante formularios anteriores |
| `inventory_assets`, `EventInventoryAssetService`, `ProductIdentifierLookup` | Unidades y productos identificados | Kits físicos, seguimiento híbrido y etiquetas sobre las mismas referencias |
| `mobile_incidents`, `MobileAttachmentService`, `MobileNotificationService`, `AuditService` | Incidencias, archivos privados, avisos y bitácora | Revisión de responsabilidad, evidencia por origen, recordatorios deduplicados y corte histórico |
| `EventPdfDocument`, `whatsapp.event_details_pdf_view_api`, `EventCollectionSummary` | PDF real y fuente financiera | Tres documentos versionados, recibos y español; PDF anterior conservado |
| Flutter `MaterialControlRepository`, `ReceiptRepository`, `HttpClient`, `AppDataManager` | HTTP, UUID, sesión, caché y outbox | Extensión de la misma cola por usuario, sin replicar reglas de inventario |
| Flutter `MaterialControlScreen`, router, dashboard e inbox | Eventos, recepción y seguimiento | Acción contextual, orden compartida, notificaciones y perfiles en la misma app |

Se aplicaron estándares TejuinoLabs de arquitectura Laravel/Flutter, concurrencia, seguridad, errores API, accesibilidad y testing. Se hicieron incrementos sobre servicios existentes; no hay un segundo catálogo ni un segundo saldo de inventario.

## Módulos y decisiones

- `EventPreparationBoard` / `EventPreparationOperations`: filtros locales, grupos con/sin responsable, consolidado por producto/unidad, captura versionada y extras justificados por evento/salida. Finalizar confirma solo requerimientos pendientes, conserva picking previo y detecta cambios de origen sin borrar avances.
- `EventDepartureService` / `EventDepartureAllocation` / `EventHandoffService`: orden del mismo responsable y compatibilidad revisada; partidas exclusivas/compartidas. Entregador distinto del receptor. Recibido empieza vacío. Diferencia bloquea conformidad; corrección exige verificar otra vez. Pase oficial y liberación parcial explícita convierten reserva sin duplicar salida.
- `EventCustodyService`: saldo derivado de movimientos confirmados. Propuesta retiene cantidad pero conserva al emisor como custodio. Recoger pasa custodia al recolector sin aumentar disponible. Ingresar útil vuelve a almacén; daño queda en cuarentena mediante el movimiento canónico y el bloqueo común.
- `EventCollectionService` / `EventCustodyTransferService`: parciales, fechas independientes, prórroga con motivo y operación conjunta atómica con dos recibos. Transferencias propias, receptor elegible, aceptación y autorización adicional de alto valor. Kit completo conserva composición y condición por movimiento y exige todos sus componentes; cambios de contenido obligan a revisión antes de otro préstamo.
- `EventKitService` / `EventAssetIdentityService`: plantillas versionadas, instancias y copia inmutable esperada/real. Separa faltante previo del pendiente nuevo. Individualizar 15 genéricos produce 10 genéricos + 5 identificados sin crear stock. Retención de identidades evita doble entrega. Mantenimiento conserva total físico y cambia disponibilidad por ubicación/condición.
- `EventCustodyReconciliationService` / `EventDepartureResolutionService`: reportar no devuelve stock. Consumo revisado solo para consumibles; pérdida requiere ajuste autorizado. Cierre exige conciliación, revisión de kit y diferencias resueltas; no cambia estado comercial ni reclama el kit al terminar el primer evento.
- `EventOperationIncidentService` / `EventOperationReminderService` / `EventOperationCutService`: detectada → revisión → investigación → decisión → cierre. Responsabilidad/costo requieren evidencia y decisión. Ingreso tardío corresponde al tramo del recolector. Corte inmutable con tiempos efectivos y de registro, movimientos diarios y saldos separados.
- `EventOperationDocumentService`: preparación, hoja del técnico y vale consolidado; revisión histórica, fuentes financieras existentes, recibos vinculados, español y QR autenticado. Enlace externo móvil conserva la convención anterior y revalida actor/permiso actuales.

Cantidades exactas en milésimas, decimales de tres posiciones en API; costos confirmados en centavos. Omisión significa sin verificar. UUID se reconoce antes de comparar la versión obsoleta causada por su propio éxito. Misma clave con contenido distinto genera conflicto. Permisos actuales se validan también al reintentar.

## Interfaces y persistencia

Panel: acceso de Eventos conservado y entrada Salidas y mi equipo; cinco pestañas de preparación, salidas/recepción, devoluciones, equipo en campo e incidencias/corte. Kits/activos en Inventario. JS bajo demanda, +/−, cantidad directa, autoguardado, borradores por usuario, reintento con UUID original y comparación de conflicto. Un guardado incierto retiene contenido y bloquea modificar esa captura hasta resolverlo.

Flutter: `EventOperationsScreen`, `EventOperationDetail`, formularios, controles extendidos, catálogo/detalle de equipo, revisión de kit, identificadores, PDF, evidencias y control usan el repositorio existente. Outbox durable ordenado por dependencia; conserva UUID tras reinicio/timeout. No muestra stock, pase ni custodia oficial antes del acuse. Corrección explícita tras comparar crea otra operación y conserva la anterior; un conflicto de clave idempotente no se sustituye automáticamente.

Evidencias móviles pendientes: Hive AES mediante `EncryptedCaptureStore`, clave en almacenamiento seguro, por usuario/operación; solo se eliminan tras acuse coincidente. Cambio de sesión/permisos limpia caché privada y nunca envía operaciones ajenas. JPG/PNG/WebP/PDF/MP4 hasta 10 MB; foto de activo solo imagen. Almacenamiento privado/retención del servidor existentes.

## Matriz de permisos

Además del permiso se valida actor activo, registro, ámbito de almacén, propiedad y transición. Ayudante o participante no firma por el responsable. Clientes usan `allowed_actions`.

| Acción | Capacidad principal y restricciones |
|---|---|
| Tablero, preparar, asignar, extra, kit, entrega | `events.prepare`, ámbito de evento/almacén |
| Recepción | `mobile.receive`, responsable real distinto del entregador |
| Pase y salida | `inventory.dispatch`, conformidad y pase vigentes |
| Mi custodia, reporte, proponer/aceptar | `mobile.receive`, cantidades propias o destinatario de la propuesta |
| Recoger, ingresar, prorrogar, conciliar | `inventory.return`, ámbito de almacén |
| Pérdida, autorización de alto valor, responsabilidad | `inventory.adjust`, motivo/evidencia según operación |
| Mantenimiento | `equipment.maintenance.manage`, unidad y ubicación autorizadas |
| Individualización | `inventory.adjust` |
| Plantillas, instancias y etiquetas | Autorización de inventario/preparación del servicio y ámbito |
| Expediente | Propio; otro empleado requiere `inventory.adjust` y ámbito |
| Importes/PDF financiero | Permiso financiero vigente de la proyección del evento |
| Configuración | `settings.manage` |
| Archivos y QR PDF | Autorización vigente del origen; QR requiere sesión |

Contratos previos permanecen. Devolución antigua rechazada en recursos con custodia nueva evita doble ingreso. Clientes móviles previos filtran rutas desconocidas mediante `AuthorizedNavigation.routes`.

## Configuración e histórico

`config/event_operations.php`: zona America/Mexico_City, aviso recolección/ingreso 12 h, escalamiento 24 h, transferencia vence 12 h, alto valor 100000 centavos. Configuración persistida editable con versión; escalamiento posterior al aviso. `EVENT_OPERATIONS_PUSH_ENABLED=false` por defecto. Scheduler `event-operations:maintain` cada 15 minutos sin solapamiento; avisos después del commit y revalidados por el job.

Once migraciones aditivas `2027_01_09_000001`–`000011`: asignación/versión; orden/entrega/custodia; recolección/ingreso/transferencia; kits/etiquetas; control/cortes; documentos; conciliación; retenciones de identidades; foto privada; versión de evidencia; copia del kit transferido. No se ejecutaron contra la base de negocio.

`event-operations:audit-history --actor=ID [--warehouse=ID]` es de solo lectura; distingue recepción explícita de encabezado ambiguo. No inventa custodia, pérdidas ni existencias. Simulación desde esquema anterior: 20.000 unidades, huella idéntica antes/después/repetición, un encabezado ambiguo y cero movimientos inventados.

## Actualización futura y reversión (no ejecutadas)

1. Respaldar y probar restauración; ejecutar auditoría de histórico y revisar ambigüedades en copia del motor destino. Esta entrega probó SQLite; repetir migración y concurrencia en MySQL/MariaDB de staging antes de activar allí.
2. Backend compatible primero y migraciones aditivas. Revisar permisos/ámbitos; push desactivado. No omitir guardas con formularios antiguos.
3. Compilar web, reiniciar workers y configurar scheduler existente. Verificar almacenamiento privado, retención y dominio de enlaces.
4. Versión móvil tras pruebas físicas; habilitación gradual con almacén/técnicos controlados, observar conciliación y auditoría.
5. Reversión: suspender nuevas capturas y retirar entrada UI manteniendo backend compatible, tablas, evidencias y guardas. No ejecutar rollback destructivo: `down()` rechaza borrar históricos. No restaurar backend antiguo que ignore custodia nueva: podría aceptar ingresos duplicados. Conciliar abiertos con backend compatible antes de intervención extraordinaria.

## Guía por rol

- Almacén: Hoy/Mañana → revisar responsable/faltantes → preparar/finalizar → seleccionar eventos compatibles → crear salida/asignar kit → entregar real. Después de recepción independiente, emitir pase y liberar salida física.
- Técnico: verificar cada cantidad, reportar diferencia y consultar acuse. Mi equipo muestra custodia/transferencias; declarar uso y regreso con evidencia. Reportar no significa entrega física.
- Recolector: abrir custodia real, recoger por línea, conservar recibo; ingresar después útiles/dañados. Operación conjunta genera dos registros atómicos. No recogido sigue con técnico; no ingresado, con recolector.
- Administrador: asignaciones, plazos, mantenimiento, decisiones y expedientes con evidencia. Corte por fecha/almacén con detalle conciliable. No se hacen descuentos de nómina automáticos.

## Hardware y servicios pendientes

QR, texto NDEF y código manual resuelven identidad autorizada; leer no cambia cantidades. Etiquetas opacas, revocables, sin datos personales. iOS CoreNFC con descripción/entitlement NDEF; Android NFC opcional con permiso, cancelación y deduplicación. Única dependencia nueva de cámara Flutter: `mobile_scanner 7.5.1`.

Builds no acreditan radio NFC/cámara: faltan Android/iPhone físicos, etiquetas NDEF (alta, repetición, cancelación/revocación), permiso cámara denegado/concedido, escaneo continuo y segundo plano, provisión iOS NFC, papel impreso y push/FCM real. Desconexión del sistema operativo queda para dispositivo; persistencia cifrada, timeout, reinicio, idempotencia y conflictos sí tienen pruebas automatizadas. No se sustituyen estos pendientes por resultados simulados.

Corrección posterior: [checklist manual de equipos, parciales e identidades](../correccion-checklist/README.md). Incluye causa raíz, contrato aditivo y evidencia conectada web/Flutter.

La ampliación posterior incorpora [preparación móvil y hoja digital con dos revisiones independientes](../hoja-digital/README.md), con su propia matriz de aceptación y evidencias.
