# AUD-03 — Inventario funcional de los once módulos

> Avance posterior de M01: las brechas de borrador/presentador, matriz de precios y permisos ordinarios de vendedor descritas en esta auditoría histórica se atendieron en código; ver [estado vigente M01](M01-pos/README.md). Las instantáneas de datos y pruebas del levantamiento se conservan sin reinterpretarlas. El código nuevo requiere las migraciones documentadas y no implica despliegue ni cierre de las modalidades mixtas.


Estado: **COMPLETADO como auditoría**, 2026-12-06. Se identificaron capacidades completas en alcance acotado, parciales, defectuosas y ausentes mediante código, rutas registradas, permisos, persistencia, UI y pruebas. Ninguno de los once módulos se declara íntegramente terminado por esta auditoría.

## Evidencia y significado de los estados

- **Completa en alcance acotado**: comportamiento concreto recorre rutas, dominio y persistencia en pruebas; no implica todas las RN ni hardware.
- **Parcial**: existe un camino funcional, pero faltan criterios/canales/política o validación operativa.
- **Defectuosa en entorno local**: llamada de lectura o dependencia falla de forma reproducible con el código y esquema actuales.
- **Ausente**: no se encontró implementación de dominio/API/UI/pruebas del requisito tras inspeccionar ambos repositorios; una tabla, permiso o biblioteca no se cuenta como implementación.
- En el plan, funciones parcialmente implementadas permanecen PARCIAL; funciones ausentes pasan a PENDIENTE y las verificaciones físicas a EN_VALIDACION cuando corresponde. Solo AUD-02/AUD-03 se completan aquí.

Fuentes: [datos y sondeos locales](evidencia/AUD-02-datos-locales.json), [522 rutas pertinentes de 691 registradas](evidencia/AUD-03-rutas.json), [resultados reproducibles](evidencia/AUD-03-pruebas.json), archivos concretos indicados abajo. Las rutas JSON muestran middleware; la autorización de servicio se inspeccionó adicionalmente, no se deduce solo del middleware auth.

## Matriz de módulos

| Módulo / estado global | Capacidad completa en alcance acotado y evidencia | API, web y Flutter inspeccionados | Permisos / límites | Brechas frente al plan |
| --- | --- | --- | --- | --- |
| **M01 POS — PARCIAL** | Venta de efectivo con precio servidor, cambio, UUID, recibo persistido y conciliación; `CashierResolutionTest`, `CashierReceiptPdfTest`, `AuthorizationTest`, `PosCatalogCaptureTest`. Alta web conserva carrito y recupera respuesta ambigua; pruebas Node/Chrome previas. | `routes/cashier.php`, `CashierController`, `CashierService`, `SaleService`; `/api/cashier` y equivalente sesión, `/cashier`; Blade/JS POS; app `features/pos/{pos_model,pos_screen}.dart`, pruebas `test/features/pos/`. | `sales.record_own`, `prices.view`, `sales.view_own`, ubicación autorizada; `products.manage` para alta/override/permanente; cancelación con revisor independiente. | Sin selección persistente cliente/tipo ni matriz por tipo; sin crédito/consignación mixta, abonos de venta, transferencia, descuentos/bonificaciones POS. Carrito web no durable; alta Flutter ausente. Confirmación física del faltante no se guarda como evidencia explícita en el contrato de cierre. Borradores preexistentes desconectados. Impresora/Safari/iPad reales pendientes. |
| **M02 Catálogo — PARCIAL; búsqueda administrativa recuperada al cierre** | Producto principal/presentación física, importación por REF/Handle y reparación reversible preservan referencias; `ProductCsvTest`, `ProductCatalogRepairTest`, `ProductCatalogSearchTest`, `ProductSearchTest`. Coincidencias sin selección automática en alta web. | `ProductPresentationController`, `ProductCsvController`, `ProductSearchController`; `/api/products/catalog`, `/products/{id}/presentations`, `/products/csv/*`, `/products/search/*`; `/settings/products`; Flutter `features/products_csv/` y `product_csv_test.dart`. | `products.view/manage`; precios visibles según `prices.view` y reglas existentes; alta/guardado no concede permisos. | Familias/alias extendidos implementados y lectura funcional al cierre; inicialmente fallaban 42S02/42S22 y se observaron recuperados tras actualizarse el esquema durante esta auditoría. Matriz lista/tipo vacía y no usada por POS; equivalencias no verificadas; bandeja de pendientes ausente. El catálogo no se marca completo por tener CRUD. |
| **M03 Inventario — PARCIAL** | Movimiento trazable, conteos, transferencia con recepción, disponibilidad/reservas/protección y compensación; `OperationalInventoryTest`, `InventoryCountTest`, `InventorySupplyTest`, `InventoryAreasTest`, `InventoryConcurrencyTest`, `CommerceInventoryTest`. Conciliación de venta probada en CashierResolutionTest. | `routes/inventory_api.php`, `InventoryOperationsController`, `OperationalInventoryController`, servicios Inventory; `/inventory`, `/inventory/kardex`, `/inventory/transfers`, preparaciones; app `features/inventory/`, pruebas `inventory_test.dart`. | InventoryAccess + WarehouseScope; `inventory.view/adjust/dispatch/return`, ajustes request/approve independientes; `events.prepare`. | Tablas de movimientos/saldos vacías localmente; no hubo conteo físico. DP-26/27/28 y reasignación autorizada DP-24 siguen abiertas. No certificar unidades/equivalencias por leer su nombre. Faltan criterios transversales POS y aprobación de política. |
| **M04 Accesibilidad — PARCIAL** | Preferencias por usuario, tamaños/contraste, fallback sin imagen, foco y viewport; web `cashier-accessibility.html`, pruebas Node; Flutter tests POS incluyen escalados 1.5/3.2 y goldens horizontal/vertical. | `cashier-pos.css`, `pos-preferences.js`, `pos-viewport.js`, Blade/JS; Flutter `pos_screen.dart`, `pos_redesign_test.dart`, `pos_test.dart`. No servicio API independiente necesario. | Respeta permisos de venta; preferencias no los sustituyen ni cambian importes. | Falta lector de pantalla real, usuarios con debilidad visual, hardware y Safari/iPad reales. Alta web añadida; alta móvil ausente. No se certifica accesibilidad de todos los módulos. |
| **M05 Consignación propia — PARCIAL** | Custodia/entrega/devolución, abonos y aplicaciones explícitas, reversiones, conciliación y aislamiento por cuenta; `CommercialTest`, `CommercialConcurrencyTest`. | `/api/commercial/accounts`, `/commercial`; `CommercialController`, Account/Operation/StatementService; app `features/commercial/{data,presentation}` y pruebas comerciales. | CommercialAccess, membresía vigente, `commercial.report/receive/deliver/prices/finance/review/view_all` y permiso de movimiento; técnico no confirma unilateralmente dinero. | No integrado a modalidad mixta POS. Momento de deuda DP-31 y reparto DP-15A no aprobados. Existe operación legada `sale`/consumer_amount y métodos deposit/other: no se toma como requisito nuevo ni se elimina sin revisión; RN-013/016 requieren delimitar el flujo. Local hay cuenta/miembro, cero operaciones reales. |
| **M06 Permisos — PARCIAL** | Unión de roles/concesiones, denegaciones, revocación vigente, último admin, scopes, aislamiento entre actores y aprobación independiente; `AuthorizationTest`, pruebas comerciales/móviles/captura, Flutter `core/authorization/authorization_test.dart`. | `/authorization`, `/api/authorization/*`, `AuthorizationAdmin`, `AuthorizationService`, Gate, InventoryAccess y scopes; app `core/authorization/`, router/workspace. | Roles reales root/admin/user; defaults del catálogo de permisos mientras permissions_configured=false; no asumir perfiles instalados. Gestión privilegiada principalmente web. | Vendedor por defecto no puede alta/override de precio existente: aún depende de products.manage. Sin permisos/políticas completos de crédito, descuento/bonificación o excepción física POS. Matriz completa de esas acciones exige requisitos pendientes. |
| **M07 Etiquetas — PARCIAL** | Conservación de SKU/barcode y resolución exacta de código en catálogo/POS probadas por ProductSearchTest/ProductCatalogSearchTest y tests POS. | Códigos en ProductPresentationCatalog/ProductSearch; entrada manual/lector como teclado en web y diálogo de código Flutter. | Acceso a catálogo/POS según permisos; código no concede permisos. | Sin módulo de selección múltiple/generación de etiquetas PDF QR/barras ni pruebas de impresión. QR ya existe como campo tras aplicarse la migración local durante la auditoría; no hay cámara decodificadora/NFC por disponer de un icono. Un PDF de recibo no es PDF de etiquetas. |
| **M08 Entregas/eventos — PARCIAL** | Preparación/picking/despacho/recepción/devolución, evidencia, protocolo/checklist versionado, incidencias y cierre; `TechnicianMobileApiTest`, `MobileMilestoneTest`, `MobileAccountApiTest`, `OperationalInventoryTest`, `EventCancellationTest`. | `/api/events/{event}/dispatches`, `/event-dispatches`, `/event-returns`, `/technician/...`; servicios EventDispatch/EventReturn/TechnicianReceipt y Mobile*; web preparación/eventos; app dispatch_receipt, material_control, event_progress. | `events.prepare`, `inventory.dispatch/return`, mobile.receive/record/return/attach/incident/close; asignación de evento vigente, ámbitos y revisión independiente. | Series/activos existentes no equivalen a trazabilidad completa por lote. Falta definir exigencia aplicable de lote y verificar operación física; tablas de despachos/devoluciones locales vacías. Reasignaciones y requisitos DP-24 pendientes. |
| **M09 Activos/NFC — PARCIAL** | Activos por serial/código, custodia, devolución e incidencias; EventInventoryAssetService, CaptureService; pruebas de activos individuales en CaptureTest y TechnicianMobileApiTest. | `/inventory-captures/assets`, capturas/entregas/devoluciones; AdminEquipmentService; UI captura/equipos y app inventario/materiales. | Artículo retornable/individual activo, identificador único, inventory.capture y movimiento autorizado; custodia/condición evitan entrega incompatible. | NFC ausente: sin vínculo de etiqueta/lector/escritor ni dependencia/plugin/ruta/prueba NFC en ambos repositorios. Catálogo de equipos no sustituye registro individual completo de mantenimiento. Sin activos reales locales; pruebas físicas e historial integral por trabajador pendientes. |
| **M10 IA inventario — PARCIAL** | Texto, imagen/PDF y voz → borrador editable, coincidencias/ambigüedades, confirmación humana, fallo de proveedor sin movimiento y evidencia privada; CaptureTest/CaptureConcurrencyTest; Flutter capture_view_model/encrypted_store. | `/api/inventory-captures/*`, `/inventory/intelligent`; CaptureService/CatalogResolver/StructuredCaptureClient/OpenAiCaptureInterpreter; app intelligent_inventory. | inventory.capture y confirmación según operación; regulado exige permiso/referencia/evidencia/revisión en ese flujo. Propietario/revisor/ámbito; cifrado local por usuario en app. | Adaptador HTTP probado con respuestas simuladas; no se invocó proveedor real ni se validó gasto/latencia/transcripción con hardware. Tablas de familias instaladas pero vacías; no constituyen integración familiar completa del resolver IA. No afirmar que IA certifica identidad/seguridad. |
| **M11 IA eventos/cotización — PENDIENTE** | Solo existe infraestructura administrativa de eventos/paquetes y documentos PDF de cotización/contrato; pruebas de eventos/paquetes no cubren IA conceptual. | EventController, AdminEventService, PdfQuoteFiller, builder de paquetes y pantallas de eventos existentes. Búsqueda de adaptadores IA en ambos repositorios solo encuentra inventario/cuentas comerciales. | Permisos de evento/documentos existentes; ninguno constituye autorización para IA comercial nueva. | Ausentes captura conceptual, tres propuestas, revisión/aprobación y experiencia pública limitada; sin API/UI/dominio/pruebas de IAE-01–06. No confundir estados quote/quotation o PDF con generación IA de propuestas. |

## Registro de defectos y brechas

| ID | Tipo y prioridad | Evidencia / reproducción | Impacto y siguiente acción |
| --- | --- | --- | --- |
| AUD-F01 | Defecto local observado inicialmente; **resuelto al cierre**, P0 | Primera lectura: familias 42S02 y términos 42S22 por migración pendiente. Última lectura: esquema actualizado y ambos sondeos OK. Registro de observaciones y JSON final. | No requiere volver a ejecutar migración en esta base. Verificar despliegue por entorno antes de operar; esta auditoría no migró ni atribuyó el cambio a un actor. Familias/alias sin datos locales aún requieren validación operativa. CAT-03/04, POS-02. |
| AUD-F02 | Código incompleto/desconectado, P0 | PosDraftService y PosQuickCaptureService preexistentes requieren PosDraftPresenter ausente; resolver contenedor falla. No hay rutas para ellos; la migración 2026_12_12 ya aparece aplicada al cierre, con tablas vacías. | No presentarlos como carrito persistente. Completar integración y pruebas como POS-03, sin aplicar la migración como sustituto. |
| AUD-F03 | Dominio ausente, P0 | clients no tiene tipo; SaleService valida client_id en users; ClientType relaciona ventas. POS no acepta ni consulta client_type_id; price_lists/items vacíos. | RN-003/005 y POS-05/15 no están resueltos. Acordar identidad cliente canónica y matriz usando IDs reales; no copiar tipos del seeder ni crear catálogo paralelo. |
| AUD-F04 | Brecha de permisos, P0 | CashierService exige products.manage para price_override; alta web también. Perfil cashier solo tiene venta/lectura/precios/cancel.request. | RN-009 no se cumple para vendedor ordinario. Definir concesiones separadas de precio temporal, alta y permanente, respetando DP-33 y sin otorgamiento masivo. POS-16 / ACL-02/04. |
| AUD-F05 | Modalidades/pagos ausentes del POS, P0 | CashierService valida method únicamente cash; partidas no tienen modalidad; rechazo de efectivo insuficiente; descuento/tax/total cliente prohibidos. | Crédito, consignación mixta, pagos parciales, transferencia y descuento autorizados pendientes. M05 no prueba integración POS. DP-29/30/31/15A/34/35/36 continúan abiertos. |
| AUD-F06 | Evidencia de existencia física incompleta, P0 | SaleService recibe allowUnrecordedStock=true del cajero; crea conciliación sin entradas ficticias, pero contrato de cierre no solicita ni conserva confirmación física explícita del faltante. | Conservar motor de discrepancias; definir y auditar autorización/confirmación física conforme POS-06 y DP-28. No interpretar stock administrativo cero como imposibilidad física ni como confirmación de entrega real. |
| AUD-F07 | Diferencia con alcance confirmado, P1 | OperationService acepta sale, consumer_amount y cash/transfer/deposit/other; documentación comercial incluye flujo legado más amplio que RN-013/016. | Delimitar reportes propios/consignación frente a reventa excluida. No agregar reventa ni métodos nuevos y no borrar historial/funciones existentes automáticamente. CON-03/06 y decisiones de negocio. |
| AUD-F08 | Funciones ausentes, P2/P3 | Sin generador de etiquetas, integración NFC ni IA para propuestas de eventos en rutas/controladores/clientes/pruebas. | ETQ-01/03/05, NFC-02 e IAE-01–06 pendientes; reutilizar catálogos y activos al implementarlos. |
| AUD-F09 | Límite de validación, transversal | Suites Laravel/Flutter/Node aprobadas, datos operativos locales vacíos en áreas indicadas, proveedores y hardware sin usar. | Mantener parciales módulos y QA físicos, no declarar producción operativa ni cumplimiento legal certificado. |
| AUD-F10 | Documentación histórica desactualizada | docs/authorization/MATRIX.md describe POS sin mercancía regulada por esa vía; CashierResolutionTest verifica venta conservando requires_document_review=true. | Para estado vigente usar código, prueba específica y docs/POS_RESOLUTION.md. Revisión de requisitos legales/documentales queda con responsable; no inventar bloqueos ni declarar cumplimiento por una bandera. |

## Estado por tareas del backlog

Estas clasificaciones identifican qué falta; ninguna brecha nueva modifica una regla de negocio por sí misma.

| Tareas | Estado auditado y razón |
| --- | --- |
| POS-01–07, 10–17 | PARCIAL: núcleo efectivo/stock/precio/alta web probado; faltan persistencia, tipo, permisos ordinarios, otros canales y validación física según cada tarea. POS-04-WEB conserva su alcance previo completo. |
| POS-08/09/18/19/20 | PENDIENTE en POS; servicios comerciales legados no implementan modalidades mixtas. Decisiones DP condicionan diseño, no se inventan. POS-21 DIFERIDO y POS-22 FUERA_DE_ALCANCE. |
| CAT-01/03/04/05/06/08 | PARCIAL: CRUD, importación/reparación y búsqueda implementados con pruebas; familias/alias extendidos recuperaron lectura al actualizarse el esquema durante la auditoría; matriz/equivalencias y validación integral aún faltan. CAT-02 PARCIAL por esquema/listas legadas sin resolución integrada; CAT-07 PENDIENTE, sin bandeja de alta/regularización. |
| INV-01–08 | PARCIAL: motor probado; falta validar operación real/unidades, políticas DP y confirmación de discrepancias POS. |
| ACC-01–05 | PARCIAL entre canales (preferencias/layout/foco existentes; alta web solo). ACC-06 EN_VALIDACION: suites/goldens sí, lectores de pantalla y dispositivos reales pendientes. |
| CON-01–07 | PARCIAL: cuentas, custodia, aplicaciones, conciliación y app existentes; falta adecuación al alcance y DP-31, integración POS y muestras reales de operación. |
| ACL-01–05 | PARCIAL: inventario/matriz y pruebas RBAC existentes; acciones comerciales nuevas y vendedor ordinario aún incompletos. La auditoría del estado existente sí está finalizada. |
| ETQ-01/03/05 | PENDIENTE: módulo/PDF/validación de etiquetas ausentes. ETQ-02/04 PARCIAL: códigos y resolución textual existentes, unicidad integral/generación QR/hardware pendientes. |
| ENT-01–04/06 | PARCIAL: motor y clientes probados, operación física sin comprobar; ENT-05 PENDIENTE: no hay trazabilidad integral por lote verificada. |
| NFC-01/03/04/05 | PARCIAL: activos/custodia/incidencias existentes en inventario, sin conjunto NFC completo; NFC-02 PENDIENTE. |
| IAI-01–06 | PARCIAL: implementación probada con proveedor simulado y revisión manual; límites de despliegue/familias/costos/hardware pendientes. |
| IAE-01–06 | PENDIENTE: ninguna implementación encontrada del requisito IA conceptual. |

## Validación efectuada en esta ejecución

| Verificación | Resultado y alcance |
| --- | --- |
| `php -d memory_limit=512M vendor/bin/phpunit --colors=never` | **400 pruebas / 3963 aserciones aprobadas**, 52.055 s, 159.50 MB. SQLite aislado, proveedores sustituidos; no ventas reales. El límite de 128 MB no alcanza para la suite PDF, por eso se usó 512 MB solo en el comando. |
| `flutter test --no-pub --reporter expanded` en app | **209 pruebas aprobadas**, incluyendo POS, inventario, comercial, autorización, captura, recibos/materiales y eventos. Usa clientes/almacenamientos de prueba; no es integración móvil contra MySQL. |
| `node --test tests/Browser/*.test.mjs` | **18 pruebas aprobadas**, búsquedas asíncronas, viewport y alta rápida/reintentos. |
| Lectura MySQL local | 140 tablas inventariadas, 111 inspeccionadas, 262 FK comprobadas; contexto POS/familias/términos responden, sin migraciones pendientes al cierre; resolución de borrador falla por dependencia ausente. El registro de observaciones conserva los defectos iniciales de esquema. |
| Revisión estática conjunta | Modelos/migraciones/controladores/servicios/rutas/Blade/JS/Flutter/router/pruebas/documentos. Árbol app sin cambios. No se ejecutó IA ni se usó hardware. |

La primera invocación de Flutter fue detenida por permisos de escritura del caché del SDK; se repitió con acceso permitido al caché, usando --no-pub, sin cambiar dependencias. No se alteró configuración de aplicación para que pasaran las pruebas.

## Diagramas consolidados de la auditoría

```mermaid
flowchart TD
    A[Backlog M01 a M11] --> B[Rutas registradas y controladores]
    B --> C[Permisos de servicio y persistencia]
    C --> D[Blade, JS y Flutter]
    D --> E[Pruebas y sondeos de lectura]
    E --> F{Evidencia observada}
    F --> G[Capacidad acotada probada]
    F --> H[Parcial o ausente]
    F --> I[Defecto local reproducible]
    G --> J[Actualizar plan sin certificar hardware]
    H --> J
    I --> J
```

```mermaid
classDiagram
    CashierController --> CashierService
    CashierService --> SaleService
    ProductSearchController --> ProductSearchCatalog
    ProductSearchCatalog --> InventoryAccess
    CommercialController --> OperationService
    OperationService --> CommercialAccess
    IntelligentInventoryController --> CaptureService
    CaptureService --> InventoryMovementService
    CaptureService --> CaptureInterpreter
    OpenAiCaptureInterpreter ..|> CaptureInterpreter
    CaptureService --> InventoryAccess
    InventoryAccess --> AuthorizationService
```

```mermaid
flowchart LR
    A[Auditor]
    subgraph Revision[Auditoría funcional]
        B([Rastrear interfaz a persistencia y permisos])
        C([Ejecutar regresiones aisladas])
        D([Distinguir ausencias y defectos locales])
        E([Publicar estado y siguiente tarea])
    end
    A --> B
    A --> C
    A --> D
    A --> E
```

## Cierre y prioridad siguiente

AUD-03 está completo aunque los módulos permanezcan parciales o pendientes. Prioridad inmediata: completar persistencia del carrito y su recuperación AUD-F02; AUD-F01 se observó resuelto en la captura final sin intervención de esta auditoría; después identidad cliente/tipo y permisos AUD-F03/04. Los flujos de crédito/consignación/descuento deben esperar solo sus decisiones concretas, mientras se avanza en tareas independientes. Esta ejecución solo auditó y documentó: no migró, no implementó cambios funcionales adicionales y no desplegó.
